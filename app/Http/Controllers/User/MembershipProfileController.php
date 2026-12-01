<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMembershipProfileRequest;
use App\Models\CreditWallet;
use App\Models\MembershipPlan;
use App\Models\MembershipProfile;
use App\Models\User;
use App\Services\CreditService;
use App\Services\UpcomingOpenPlays;
use App\Services\UserAccessService;
use App\Support\CardPlanPurchaseRules;
use App\Support\GuardSessionState;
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

        $profile = MembershipProfile::query()
            ->with('days')
            ->where('user_id', auth()->id())
            ->first();

        $cardPlans = collect();
        if ($profile) {
            $cardPlans = MembershipPlan::query()
                ->where('type', 'card')
                ->orderBy('name')
                ->get()
                ->map(static function (MembershipPlan $plan) use ($isAdminViewingAsCustomer): MembershipPlan {
                    $plan->setAttribute('discount_label', MembershipPlanDiscountLabel::format($plan));
                    $plan->setAttribute('validity_label', CardPlanPurchaseRules::validityLabel($plan));
                    $plan->setAttribute(
                        'online_purchase_available',
                        ! $isAdminViewingAsCustomer && CardPlanPurchaseRules::isOnlinePurchasable($plan)
                    );
                    $plan->setAttribute(
                        'online_purchase_unavailable_label',
                        $isAdminViewingAsCustomer
                            ? 'Purchases are unavailable in Switch access.'
                            : 'Not available for online purchase yet.'
                    );

                    return $plan;
                })
                ->values();
        }

        return view('user.membership.index', [
            'profile' => $profile,
            'openPlays' => $profile ? $upcomingOpenPlays->forNext30Days() : [],
            'canJoinOpenPlays' => ! $isAdminViewingAsCustomer,
            'cardPlans' => $cardPlans,
            'userName' => $user->name,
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
        $sourcePrice = (float) $membershipPlan->price;
        $priceCents = (int) round($sourcePrice * 100);
        $creditablePrice = intdiv($priceCents, 100);
        $minimumCash = max(1, (int) config('credit.qr_minimum_php', 1));

        $preview = DB::transaction(function () use ($user, $creditService, $creditablePrice, $priceCents, $useCredits): array {
            $quote = $creditService->quoteAndSpendForGuestCheckout($user, $creditablePrice);
            $wallet = CreditWallet::query()
                ->where('user_id', auth()->id())
                ->lockForUpdate()
                ->first();
            $givenBalance = (int) ($wallet?->given_balance ?? 0);
            $reservedBalance = (int) ($wallet?->reserved_balance ?? 0);
            $givenUsed = $useCredits ? (int) $quote['given_used'] : 0;
            $reservedUsed = $useCredits ? (int) $quote['reserved_used'] : 0;
            $creditsApplied = $givenUsed + $reservedUsed;
            $amountDueCents = max(0, $priceCents - $creditsApplied * 100);
            $amountDue = $amountDueCents / 100;

            return [
                'given_balance' => $givenBalance,
                'reserved_balance' => $reservedBalance,
                'credits_applied' => $creditsApplied,
                'given_used' => $givenUsed,
                'reserved_used' => $reservedUsed,
                'amount_due' => $amountDue,
            ];
        });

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
            'payment_minimum_php' => $minimumCash,
            'payment_available' => $preview['amount_due'] <= 0 || $preview['amount_due'] >= $minimumCash,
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
                'skill_level' => $validated['skill_level'],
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
}
