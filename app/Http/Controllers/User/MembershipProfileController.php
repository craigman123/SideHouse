<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMembershipProfileRequest;
use App\Models\CustomerCoupon;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MembershipProfile;
use App\Models\User;
use App\Services\CreditService;
use App\Services\UpcomingOpenPlays;
use App\Services\UserAccessService;
use App\Support\CardPlanPurchaseRules;
use App\Support\CardPurchaseQuote;
use App\Support\GuardSessionState;
use App\Support\MembershipPlanExpiry;
use App\Support\MembershipPlanDiscountLabel;
use App\Support\MembershipPlanQrPayload;
use App\Support\QrCodeGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MembershipProfileController extends Controller
{
    private const PLAYING_DAYS = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    ];

    public function index(Request $request, UpcomingOpenPlays $upcomingOpenPlays)
    {
        $user = $request->user();
        $isAdminViewingAsCustomer = $user?->role === 'admin'
            && $request->session()->get(GuardSessionState::key('view_as', 'admin')) === 'customer';
        $showHeldCoupons = (bool) config('coupons.enabled') && ! $isAdminViewingAsCustomer;
        $heldCoupons = collect();
        if ($showHeldCoupons) {
            $today = CarbonImmutable::now('Asia/Manila')->toDateString();
            $heldCoupons = CustomerCoupon::query()
                ->with('plan')
                ->where('user_id', $user->user_id)
                ->orderByDesc('expires_at')
                ->orderByDesc('id')
                ->get()
                ->map(function (CustomerCoupon $coupon) use ($today): CustomerCoupon {
                    $expired = $coupon->expires_at !== null
                        && $coupon->expires_at->toDateString() < $today;
                    $statusLabel = match ($coupon->status) {
                        CustomerCoupon::STATUS_REDEEMED => 'Used',
                        CustomerCoupon::STATUS_RESERVED => 'Reserved',
                        CustomerCoupon::STATUS_AVAILABLE => $expired ? 'Expired' : 'Available',
                        CustomerCoupon::STATUS_EXPIRED => 'Expired',
                        CustomerCoupon::STATUS_REVOKED => 'Unavailable',
                        default => 'Unavailable',
                    };
                    $discountLabel = $coupon->discount_type === 'percentage'
                        ? number_format((float) $coupon->discount_value, 0).'% off'
                        : '₱'.number_format((float) $coupon->discount_value, 2).' off';

                    $coupon->setAttribute('display_status', strtolower($statusLabel));
                    $coupon->setAttribute('status_label', $statusLabel);
                    $coupon->setAttribute('discount_label', $discountLabel);
                    $coupon->setAttribute(
                        'expiry_label',
                        $coupon->expires_at === null
                            ? 'No expiry'
                            : ($expired
                                ? 'Expired '.$coupon->expires_at->format('M j, Y')
                                : 'Valid through '.$coupon->expires_at->format('M j, Y'))
                    );

                    return $coupon;
                });
        }

        $profile = MembershipProfile::query()
            ->with('days')
            ->where('user_id', auth()->id())
            ->first();

        $cardPlans = collect();
        $activeCards = collect();
        $customerCards = collect();
        if (! $isAdminViewingAsCustomer) {
            $today = CarbonImmutable::now('Asia/Manila')->toDateString();
            $customerCards = Membership::query()
                ->with(['plan', 'cardPurchase', 'giveaway'])
                ->where('user_id', auth()->id())
                ->whereIn('status', ['active', 'expired', 'cancelled'])
                ->whereHas('plan', fn ($query) => $query->where('type', 'card'))
                ->orderByDesc('expiry_date')
                ->orderByDesc('id')
                ->get()
                ->map(function (Membership $membership) use ($today): Membership {
                    $plan = $membership->plan;
                    $paidPrice = $membership->cardPurchase?->plan_price;
                    $isExpired = $membership->status === 'expired'
                        || $membership->expiry_date->toDateString() < $today;
                    $membership->setAttribute('discount_label', MembershipPlanDiscountLabel::format($plan));
                    $membership->setAttribute(
                        'expiry_label',
                        $isExpired
                            ? 'Expired '.$membership->expiry_date->format('M j, Y')
                            : 'Valid through '.$membership->expiry_date->format('M j, Y')
                    );
                    $membership->setAttribute(
                        'status_label',
                        $isExpired ? 'Expired' : ($membership->status === 'cancelled' ? 'Inactive' : 'Active')
                    );
                    $membership->setAttribute('can_activate_card', $membership->status === 'cancelled' && ! $isExpired);
                    $membership->setAttribute('can_deactivate_card', $membership->status === 'active' && ! $isExpired);
                    $membership->setAttribute(
                        'paid_price_label',
                        $membership->giveaway
                            ? 'Gifted'
                            : ($paidPrice === null ? 'No purchase recorded' : '₱'.number_format((float) $paidPrice, 2))
                    );
                    $membership->setAttribute('qr_svg_base64', base64_encode(QrCodeGenerator::svg(
                        MembershipPlanQrPayload::encode([
                            'type' => 'card',
                            'title' => $plan->name,
                            'description' => $plan->description ?? '',
                            'price' => $paidPrice ?? $plan->price,
                            'discount_type' => $plan->discount_type,
                            'discount_value' => $plan->discount_value,
                            'players' => $plan->players,
                            'expiry_date' => $membership->expiry_date->toDateString(),
                        ]),
                        220
                    )));

                    return $membership;
                });
            $activeCards = $customerCards
                ->filter(fn (Membership $membership): bool => $membership->status === 'active'
                    && $membership->expiry_date->toDateString() >= $today)
                ->values();
        }

        if ($profile) {
            $ownedPlanIds = $activeCards->pluck('membership_plan_id')->map(fn ($id) => (int) $id)->all();
            $cardPlans = MembershipPlan::query()
                ->where('type', 'card')
                ->orderBy('name')
                ->get()
                ->map(static function (MembershipPlan $plan) use ($isAdminViewingAsCustomer, $ownedPlanIds): MembershipPlan {
                    $isOwned = in_array((int) $plan->id, $ownedPlanIds, true);
                    $plan->setAttribute('discount_label', MembershipPlanDiscountLabel::format($plan));
                    $plan->setAttribute('validity_label', CardPlanPurchaseRules::validityLabel($plan));
                    $plan->setAttribute('is_owned', $isOwned);
                    $plan->setAttribute(
                        'online_purchase_available',
                        ! $isAdminViewingAsCustomer && ! $isOwned && CardPlanPurchaseRules::isOnlinePurchasable($plan)
                    );
                    $plan->setAttribute(
                        'online_purchase_unavailable_label',
                        $isOwned
                            ? 'Owned'
                            : ($isAdminViewingAsCustomer
                            ? 'Purchases are unavailable in Switch access.'
                            : 'Not available for online purchase yet.')
                    );

                    return $plan;
                })
                ->filter(static fn (MembershipPlan $plan): bool => $isAdminViewingAsCustomer
                    || $plan->is_owned
                    || $plan->online_purchase_available)
                ->values();
        }

        return view('user.membership.index', [
            'profile' => $profile,
            'openPlays' => $profile ? $upcomingOpenPlays->forNext30Days($isAdminViewingAsCustomer ? null : $user) : [],
            'canJoinOpenPlays' => ! $isAdminViewingAsCustomer,
            'cardPlans' => $cardPlans,
            'activeCards' => $activeCards,
            'customerCards' => $customerCards,
            'heldCoupons' => $heldCoupons,
            'showHeldCoupons' => $showHeldCoupons,
            'canEditMembershipProfile' => ! $isAdminViewingAsCustomer,
            'profileUpdateUrl' => route('user.membership.profile.update'),
            'profileDayNumbers' => $profile?->days->pluck('weekday')->map(fn ($day) => (int) $day)->all() ?? [],
            'userName' => $user->name,
            'rankLabels' => config('membership.ranks', ['member' => 'Member']),
            'playingDays' => self::PLAYING_DAYS,
            'skillLevels' => [
                'beginner' => 'Beginner',
                'intermediate' => 'Intermediate',
                'advanced' => 'Advanced',
                'competitive' => 'Competitive',
            ],
        ]);
    }

    public function cardPurchasePreview(
        Request $request,
        MembershipPlan $membershipPlan,
        CreditService $creditService,
        UserAccessService $userAccess
    ): JsonResponse {
        $user = $request->user();
        if (
            ! $user
            || $userAccess->isRealAdmin($user, $request)
            || $userAccess->realRole($user) !== 'user'
        ) {
            return response()->json([
                'message' => 'Switch back to your own account to view card purchase details.',
            ], 403);
        }

        $validated = $request->validate([
            'use_credits' => ['sometimes', 'boolean'],
        ]);

        $profile = MembershipProfile::query()
            ->where('user_id', auth()->id())
            ->first();
        if (! $profile) {
            return response()->json(['message' => 'Join as a member before viewing card purchase details.'], 403);
        }

        if (! CardPlanPurchaseRules::isOnlinePurchasable($membershipPlan)) {
            return response()->json(['message' => 'This Card plan is not available for online purchase.'], 422);
        }

        $useCredits = (bool) ($validated['use_credits'] ?? true);
        $preview = DB::transaction(
            fn (): array => CardPurchaseQuote::calculate($membershipPlan, $user, $creditService, $useCredits)
        );
        $sourcePrice = (float) $membershipPlan->price;
        $priceCents = $preview['price_cents'];

        return response()->json([
            'card' => [
                'name' => $membershipPlan->name,
                'discount_label' => MembershipPlanDiscountLabel::format($membershipPlan),
                'validity_label' => CardPlanPurchaseRules::validityLabel($membershipPlan),
                'plan_price_label' => '₱'.number_format($sourcePrice, 2),
                'checkout_price_label' => '₱'.number_format($sourcePrice, 2),
                'price_rounding_note' => $priceCents % 100 !== 0
                    ? 'Credits are applied in whole-peso increments.'
                    : '',
                'qr_svg_base64' => base64_encode(QrCodeGenerator::svg(MembershipPlanQrPayload::forPlan($membershipPlan), 256)),
            ],
            'credits' => [
                'given_balance' => $preview['given_balance'],
                'reserved_balance' => $preview['reserved_balance'],
                'available_balance' => $preview['given_balance'] + $preview['reserved_balance'],
                'given_balance_label' => '₱'.number_format($preview['given_balance'], 2),
                'reserved_balance_label' => '₱'.number_format($preview['reserved_balance'], 2),
                'available_balance_label' => '₱'.number_format($preview['given_balance'] + $preview['reserved_balance'], 2),
                'given_used' => $preview['given_used'],
                'reserved_used' => $preview['reserved_used'],
                'applied' => $preview['credits_applied'],
                'applied_label' => '₱'.number_format($preview['credits_applied'], 2),
            ],
            'amount_due' => $preview['amount_due'],
            'amount_due_label' => '₱'.number_format($preview['amount_due'], 2),
            'buyer_name' => $profile->contact_name,
            'use_credits' => $useCredits,
            'payment_minimum_php' => $preview['payment_minimum_php'],
            'payment_available' => $preview['payment_available'],
            'payment_warning' => $preview['payment_warning'],
        ]);
    }

    public function store(StoreMembershipProfileRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $userId = auth()->id();

        $profile = DB::transaction(function () use ($validated, $userId): MembershipProfile {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

            $existing = MembershipProfile::query()->where('user_id', $userId)->first();
            if ($existing) {
                return $existing;
            }

            $profile = MembershipProfile::query()->create([
                'user_id' => $userId,
                'rank' => 'member',
                'skill_level' => 'beginner',
                'contact_name' => $validated['name'],
                'contact_email' => $validated['email'],
                'contact_phone' => $validated['phone_number'],
                'joined_at' => CarbonImmutable::now('Asia/Manila'),
            ]);

            $profile->days()->createMany(array_map(
                static fn (int $weekday): array => ['weekday' => $weekday],
                $validated['playing_days'],
            ));

            return $profile;
        });

        $created = $profile->wasRecentlyCreated;
        $message = $created
            ? 'You are now a Side House member.'
            : 'You are already a member.';

        $request->session()->flash('success', $message);

        return response()->json(['message' => $message], $created ? 201 : 200);
    }

    public function update(StoreMembershipProfileRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $userId = auth()->id();

        DB::transaction(function () use ($validated, $userId): void {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $profile = MembershipProfile::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->firstOrFail();

            $profile->update([
                'contact_name' => $validated['name'],
                'contact_email' => $validated['email'],
                'contact_phone' => $validated['phone_number'],
            ]);

            $profile->days()->delete();
            $profile->days()->createMany(array_map(
                static fn (int $weekday): array => ['weekday' => $weekday],
                $validated['playing_days'],
            ));
        });

        $request->session()->flash('success', 'Membership profile updated.');

        return response()->json(['message' => 'Membership profile updated.']);
    }
}
