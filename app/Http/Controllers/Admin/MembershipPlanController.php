<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMembershipPlanRequest;
use App\Models\MembershipPlan;
use App\Support\QrCodeGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class MembershipPlanController extends Controller
{
    private const EXPIRING_SOON_DAYS = 7;

    public function adminIndex(): View
    {
        return $this->index(
            'layouts.app',
            'admin.memberships.index',
            'admin.memberships.store',
            'admin.memberships.summary',
            'admin.memberships.update',
            'admin.memberships.deactivate',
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
        string $membershipModalStylesheet
    ): View
    {
        $membershipPlans = $this->membershipPlans();

        return view('admin.memberships.index', [
            'membershipLayout' => $layout,
            'membershipIndexRoute' => $indexRoute,
            'membershipStoreRoute' => $storeRoute,
            'membershipSummaryRoute' => $summaryRoute,
            'membershipUpdateRoute' => $updateRoute,
            'membershipDeactivateRoute' => $deactivateRoute,
            'membershipModalStylesheet' => $membershipModalStylesheet,
            'membershipPlans' => $membershipPlans,
            'editingPlan' => $membershipPlans->firstWhere('id', old('editing_plan_id')),
        ]);
    }

    private function membershipPlans(): Collection
    {
        $timezone = config('app.timezone');
        $now = now($timezone);
        $today = $now->toDateString();
        $expiringSoonCutoff = $now->copy()
            ->startOfDay()
            ->addDays(self::EXPIRING_SOON_DAYS)
            ->endOfDay();

        return MembershipPlan::query()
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
            ->map(function (MembershipPlan $membershipPlan) use ($now, $timezone, $expiringSoonCutoff) {
                $expiryAtEndOfDay = $membershipPlan->expiry_date
                    ?->copy()
                    ->setTimezone($timezone)
                    ->endOfDay();
                $expiryStatus = 'active';

                if ($expiryAtEndOfDay?->lt($now)) {
                    $expiryStatus = 'expired';
                } elseif ($expiryAtEndOfDay?->lte($expiringSoonCutoff)) {
                    $expiryStatus = 'expiring-soon';
                }

                $membershipPlan->setAttribute('expiry_status', $expiryStatus);
                $membershipPlan->setAttribute('expiry_status_label', [
                    'active' => 'Active',
                    'expiring-soon' => 'Expiring soon',
                    'expired' => 'Expired',
                ][$expiryStatus]);
                $statusLabel = $membershipPlan->status === 'inactive'
                    ? 'Inactive'
                    : $membershipPlan->expiry_status_label;
                $membershipPlan->setAttribute('status_badge_label', $statusLabel);
                $membershipPlan->setAttribute(
                    'status_badge_class',
                    $membershipPlan->status === 'inactive' ? 'inactive' : $expiryStatus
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
            'price' => number_format((float) $validated['price'], 2, '.', ''),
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
        return json_encode([
            'type' => $membership['type'] ?? null,
            'title' => $membership['title'],
            'description' => $membership['description'],
            'price' => $membership['price'],
            'discount_type' => $membership['discount_type'],
            'discount_value' => $membership['discount_value'],
            'players' => $membership['players'],
            'expiry_date' => $membership['expiry_date'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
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
            'price' => $validated['price'],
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
