<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMembershipPlanRequest;
use App\Models\MembershipPlan;
use App\Services\UserAccessService;
use App\Support\ActivityLogger;
use App\Support\GuardSessionState;
use App\Support\MembershipPlanExpiry;
use App\Support\MembershipPlanQrPayload;
use App\Support\QrCodeGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class MembershipPlanController extends Controller
{
    private const PLAN_HAS_HISTORY_MESSAGE = "This plan has history and can't be deleted. Deactivate it instead.";

    public function adminIndex(): View
    {
        return $this->index(
            'layouts.app',
            'admin.memberships.index',
            'admin.memberships.store',
            'admin.memberships.summary',
            'admin.memberships.update',
            'admin.memberships.deactivate',
            'admin.memberships.destroy',
            'admin.memberships.giveaway.preview',
            'admin.memberships.giveaway',
            'admin.memberships.giveaway.suggestions',
            'admin.memberships.giveaway.list',
            'admin.memberships.giveaway.multi.preview',
            'admin.memberships.giveaway.multi',
            'css/shared/dashboard-base.css'
        );
    }

    public function ownerIndex(): View
    {
        return $this->index(
            'owner.layouts.app',
            'owner.memberships.index',
            'owner.memberships.store',
            'owner.memberships.summary',
            'owner.memberships.update',
            'owner.memberships.deactivate',
            'owner.memberships.destroy',
            'owner.memberships.giveaway.preview',
            'owner.memberships.giveaway',
            'owner.memberships.giveaway.suggestions',
            'owner.memberships.giveaway.list',
            'owner.memberships.giveaway.multi.preview',
            'owner.memberships.giveaway.multi',
            'css/owner/owner-base.css'
        );
    }

    public function adminStore(StoreMembershipPlanRequest $request): RedirectResponse
    {
        return $this->store($request, 'admin.memberships.index');
    }

    public function ownerStore(StoreMembershipPlanRequest $request): RedirectResponse
    {
        return $this->store($request, 'owner.memberships.index');
    }

    public function adminUpdate(
        StoreMembershipPlanRequest $request,
        MembershipPlan $membershipPlan
    ): RedirectResponse {
        return $this->update($request, $membershipPlan, 'admin.memberships.index');
    }

    public function ownerUpdate(
        StoreMembershipPlanRequest $request,
        MembershipPlan $membershipPlan
    ): RedirectResponse {
        return $this->update($request, $membershipPlan, 'owner.memberships.index');
    }

    public function adminDeactivate(MembershipPlan $membershipPlan): RedirectResponse
    {
        return $this->deactivate($membershipPlan, 'admin.memberships.index');
    }

    public function ownerDeactivate(MembershipPlan $membershipPlan): RedirectResponse
    {
        return $this->deactivate($membershipPlan, 'owner.memberships.index');
    }

    public function adminDestroy(Request $request, MembershipPlan $membershipPlan): JsonResponse
    {
        return $this->destroy($request, $membershipPlan, 'admin');
    }

    public function ownerDestroy(Request $request, MembershipPlan $membershipPlan): JsonResponse
    {
        return $this->destroy($request, $membershipPlan, 'owner');
    }

    public function adminSummary(StoreMembershipPlanRequest $request): JsonResponse
    {
        return $this->summary($request);
    }

    public function ownerSummary(StoreMembershipPlanRequest $request): JsonResponse
    {
        return $this->summary($request);
    }

    private function index(
        string $layout,
        string $indexRoute,
        string $storeRoute,
        string $summaryRoute,
        string $updateRoute,
        string $deactivateRoute,
        string $destroyRoute,
        string $giveawayPreviewRoute,
        string $giveawayRoute,
        string $giveawaySuggestionsRoute,
        string $giveawayListRoute,
        string $multiGiveawayPreviewRoute,
        string $multiGiveawayRoute,
        string $membershipModalStylesheet
    ): View {
        $membershipPlans = $this->membershipPlans();

        return view('admin.memberships.index', [
            'membershipLayout' => $layout,
            'membershipIndexRoute' => $indexRoute,
            'membershipStoreRoute' => $storeRoute,
            'membershipSummaryRoute' => $summaryRoute,
            'membershipUpdateRoute' => $updateRoute,
            'membershipDeactivateRoute' => $deactivateRoute,
            'membershipDestroyRoute' => $destroyRoute,
            'membershipGiveawayPreviewRoute' => $giveawayPreviewRoute,
            'membershipGiveawayRoute' => $giveawayRoute,
            'membershipGiveawaySuggestionsRoute' => $giveawaySuggestionsRoute,
            'membershipGiveawayListRoute' => $giveawayListRoute,
            'membershipMultiGiveawayPreviewRoute' => $multiGiveawayPreviewRoute,
            'membershipMultiGiveawayRoute' => $multiGiveawayRoute,
            'membershipModalStylesheet' => $membershipModalStylesheet,
            'membershipPlans' => $membershipPlans,
            'editingPlan' => $membershipPlans->firstWhere('id', old('editing_plan_id')),
            'couponsEnabled' => (bool) config('coupons.enabled'),
        ]);
    }

    private function membershipPlans(): Collection
    {
        $timezone = config('app.timezone');
        $today = now($timezone)->toDateString();

        $query = MembershipPlan::query();
        if (! config('coupons.enabled')) {
            $query->where(function ($query) {
                $query->where('type', '!=', 'coupon')
                    ->orWhereNull('type');
            });
        }

        return $query
            ->withCount('memberships')
            ->withCount(['memberships as current_members_count' => function ($query) use ($today) {
                $query->where('status', 'active')
                    ->where('expiry_date', '>=', $today)
                    ->whereHas('user');
            }])
            ->with(['memberships' => function ($query) use ($today) {
                $query->select(['id', 'membership_plan_id', 'user_id', 'start_date', 'expiry_date', 'status'])
                    ->where('status', 'active')
                    ->where('expiry_date', '>=', $today)
                    ->whereHas('user')
                    ->with('user:user_id,name')
                    ->orderByDesc('start_date')
                    ->orderByDesc('id')
                    ->limit(4);
            }])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(function (MembershipPlan $membershipPlan) {
                $expiry = MembershipPlanExpiry::resolve($membershipPlan->expiry_date);
                $expiryStatus = $expiry['status'];

                $membershipPlan->setAttribute('expiry_status', $expiryStatus);
                $membershipPlan->setAttribute('expiry_days_remaining', $expiry['days_remaining']);
                $membershipPlan->setAttribute('expiry_status_label', [
                    'active' => 'Active',
                    'expiring-soon' => 'Expiring soon',
                    'expired' => 'Expired',
                ][$expiryStatus]);
                $statusLabel = $expiryStatus === 'expired'
                    ? 'Expired'
                    : ($membershipPlan->status === 'inactive' ? 'Inactive' : $membershipPlan->expiry_status_label);
                $membershipPlan->setAttribute('status_badge_label', $statusLabel);
                $membershipPlan->setAttribute(
                    'status_badge_class',
                    $expiryStatus !== 'expired' && $membershipPlan->status === 'inactive'
                        ? 'inactive'
                        : $expiryStatus
                );
                $membershipPlan->setAttribute('qr_svg', QrCodeGenerator::svg($this->qrPayload([
                    'type' => $membershipPlan->type,
                    'title' => $membershipPlan->name,
                    'description' => $membershipPlan->description ?? '',
                    'price' => $membershipPlan->price,
                    'discount_type' => $membershipPlan->discount_type,
                    'discount_value' => $membershipPlan->discount_value,
                    'players' => $membershipPlan->type === 'card' ? $membershipPlan->players : null,
                    'expiry_date' => $membershipPlan->expiry_date?->toDateString(),
                ]), 256));

                return $membershipPlan;
            });
    }

    private function summary(StoreMembershipPlanRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $expiryDate = $validated['expiry_date'] ?? null;
        $membership = [
            'type' => $validated['type'],
            'title' => $validated['title'],
            'description' => $validated['description'] ?? '',
            'price' => number_format($validated['type'] === 'coupon' ? 0 : (float) $validated['price'], 2, '.', ''),
            'discount_type' => $validated['discount_type'],
            'discount_value' => number_format((float) $validated['discount_value'], 2, '.', ''),
            'players' => $validated['type'] === 'card' ? (int) $validated['players'] : null,
            'expiry_date' => $expiryDate,
            'status' => $validated['status'] ?? 'active',
            'created_at' => now()->format('M j, Y'),
        ];

        return response()->json([
            'membership' => $membership,
            'qr_svg' => QrCodeGenerator::svg($this->qrPayload($membership), 256),
        ]);
    }

    private function qrPayload(array $membership): string
    {
        return MembershipPlanQrPayload::encode($membership);
    }

    private function store(StoreMembershipPlanRequest $request, string $indexRoute): RedirectResponse
    {
        $validated = $request->validated();

        MembershipPlan::create($this->planAttributes($validated));

        return redirect()
            ->route($indexRoute)
            ->with('success', 'Membership plan created.');
    }

    private function update(
        StoreMembershipPlanRequest $request,
        MembershipPlan $membershipPlan,
        string $indexRoute
    ): RedirectResponse {
        $validated = $request->validated();
        $membershipPlan->update($this->planAttributes($validated, $membershipPlan));

        return redirect()
            ->route($indexRoute)
            ->with('success', 'Membership plan updated.');
    }

    private function deactivate(MembershipPlan $membershipPlan, string $indexRoute): RedirectResponse
    {
        $membershipPlan->update(['status' => 'inactive']);

        return redirect()
            ->route($indexRoute)
            ->with('success', 'Membership plan deactivated.');
    }

    private function destroy(
        Request $request,
        MembershipPlan $membershipPlan,
        string $laneRole
    ): JsonResponse {
        $actor = $request->user();
        $access = app(UserAccessService::class);
        if (
            ! $actor
            || $request->session()->has(GuardSessionState::key('view_as'))
            || $access->realRole($actor) !== $laneRole
            || $access->effectiveRole($actor, $request) !== $laneRole
        ) {
            abort(403);
        }

        $deletedPlan = DB::transaction(function () use ($actor, $membershipPlan): bool {
            $lockedPlan = MembershipPlan::query()
                ->whereKey($membershipPlan->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->hasPlanHistory($lockedPlan)) {
                return false;
            }

            $planName = (string) $lockedPlan->name;
            $planType = $lockedPlan->type;
            $planId = (int) $lockedPlan->getKey();
            $lockedPlan->delete();

            ActivityLogger::logStrict(
                'membership_plan.deleted',
                sprintf(
                    '%s deleted membership plan "%s" (%s).',
                    $actor->name,
                    $planName,
                    $planType ?? 'unset type',
                ),
                actor: $actor,
                subject: $lockedPlan,
                properties: [
                    'membership_plan_id' => $planId,
                    'plan_name' => $planName,
                    'plan_type' => $planType,
                ],
            );

            return true;
        });

        if (! $deletedPlan) {
            return response()->json(['message' => self::PLAN_HAS_HISTORY_MESSAGE], 422);
        }

        $request->session()->flash('success', 'Membership plan deleted.');

        return response()->json(['message' => 'Membership plan deleted.']);
    }

    private function hasPlanHistory(MembershipPlan $membershipPlan): bool
    {
        $planId = $membershipPlan->getKey();

        return $membershipPlan->memberships()->exists()
            || DB::table('card_purchases')->where('membership_plan_id', $planId)->exists()
            || DB::table('membership_giveaway_batches')->where('membership_plan_id', $planId)->exists()
            || DB::table('membership_giveaways')->where('membership_plan_id', $planId)->exists()
            || DB::table('customer_coupons')->where('membership_plan_id', $planId)->exists();
    }

    /**
     * Keep the legacy integer discount field current for signed-in booking
     * pricing, while fixed-amount plans explicitly disable that percentage.
     *
     * @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    private function planAttributes(array $validated, ?MembershipPlan $membershipPlan = null): array
    {
        $discountPercent = $validated['discount_type'] === 'percentage'
            ? (int) $validated['discount_value']
            : 0;

        return [
            'name' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'price' => $validated['type'] === 'coupon' ? 0 : $validated['price'],
            'type' => $validated['type'],
            'discount_type' => $validated['discount_type'],
            'discount_value' => $validated['discount_value'],
            'discount_percent' => $discountPercent,
            'players' => $validated['players'] ?? $membershipPlan?->players ?? 1,
            'expiry_date' => $validated['expiry_date'] ?? null,
            'status' => $validated['status'] ?? $membershipPlan?->status ?? 'active',
        ];
    }
}
