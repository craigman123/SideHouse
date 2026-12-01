<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMembershipProfileRequest;
use App\Models\MembershipPlan;
use App\Models\MembershipProfile;
use App\Models\User;
use App\Services\UpcomingOpenPlays;
use App\Support\GuardSessionState;
use App\Support\MembershipPlanDiscountLabel;
use App\Support\MembershipPlanExpiry;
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
                ->map(static function (MembershipPlan $plan): MembershipPlan {
                    $expiry = MembershipPlanExpiry::resolve($plan->expiry_date);
                    $expiryLabel = $plan->expiry_date?->format('M j, Y');
                    $durationDays = (int) $plan->duration_days;

                    $plan->setAttribute('discount_label', MembershipPlanDiscountLabel::format($plan));
                    $plan->setAttribute(
                        'validity_label',
                        $expiryLabel
                            ? ($expiry['status'] === 'expired' ? 'Expired '.$expiryLabel : 'Valid through '.$expiryLabel)
                            : ($durationDays > 0 ? $durationDays.' days from payment' : 'Validity not set')
                    );
                    $plan->setAttribute(
                        'online_purchase_available',
                        $plan->status === 'active'
                            && (float) $plan->price > 0
                            && $plan->discount_type === 'percentage'
                            && $expiry['status'] !== 'expired'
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
