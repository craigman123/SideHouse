<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\User;
use App\Services\UserAccessService;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MembershipCardController extends Controller
{
    public function deactivate(
        Request $request,
        Membership $membership,
        UserAccessService $userAccess
    ): JsonResponse {
        $user = $request->user();
        if (! $this->canManageCards($user, $request, $userAccess)) {
            return response()->json(['message' => 'Switch back to your own account to deactivate a Card.'], 403);
        }

        $result = DB::transaction(function () use ($membership, $user): array {
            User::query()->whereKey($user->user_id)->lockForUpdate()->firstOrFail();
            $ownedMembership = $this->lockedOwnedCard($membership, (int) $user->user_id);
            if (! $ownedMembership) {
                return ['status' => 404, 'message' => 'Card not found.'];
            }

            if ($ownedMembership->status === 'cancelled') {
                return ['status' => 200, 'message' => 'Card already deactivated.'];
            }

            $today = CarbonImmutable::now('Asia/Manila')->toDateString();
            if ($ownedMembership->status !== 'active' || $this->isExpired($ownedMembership, $today)) {
                return ['status' => 409, 'message' => 'Only an active Card can be deactivated.'];
            }

            $ownedMembership->update(['status' => 'cancelled']);
            $this->logCardAction($user, $ownedMembership, 'deactivate');

            return ['status' => 200, 'message' => 'Card deactivated.'];
        });

        if ($result['status'] === 200) {
            $request->session()->flash('success', $result['message']);
        }

        return response()->json(['message' => $result['message']], $result['status']);
    }

    public function activate(
        Request $request,
        Membership $membership,
        UserAccessService $userAccess
    ): JsonResponse {
        $user = $request->user();
        if (! $this->canManageCards($user, $request, $userAccess)) {
            return response()->json(['message' => 'Switch back to your own account to activate a Card.'], 403);
        }

        $result = DB::transaction(function () use ($membership, $user): array {
            User::query()->whereKey($user->user_id)->lockForUpdate()->firstOrFail();
            $ownedMembership = $this->lockedOwnedCard($membership, (int) $user->user_id);
            if (! $ownedMembership) {
                return ['status' => 404, 'message' => 'Card not found.'];
            }

            $today = CarbonImmutable::now('Asia/Manila')->toDateString();
            if ($ownedMembership->status === 'removed') {
                return ['status' => 409, 'message' => 'Removed Cards cannot be activated.'];
            }
            if ($ownedMembership->status !== 'cancelled') {
                return ['status' => 409, 'message' => 'Only an inactive Card can be activated.'];
            }
            if ($this->isExpired($ownedMembership, $today)) {
                return ['status' => 409, 'message' => 'Expired Cards cannot be activated.'];
            }

            $anotherActiveMembership = Membership::query()
                ->where('user_id', $user->user_id)
                ->where('membership_plan_id', $ownedMembership->membership_plan_id)
                ->where('status', 'active')
                ->whereDate('expiry_date', '>=', $today)
                ->where('id', '<>', $ownedMembership->id)
                ->lockForUpdate()
                ->first();
            if ($anotherActiveMembership) {
                return ['status' => 409, 'message' => 'You already have an active Card for this plan.'];
            }

            $ownedMembership->update(['status' => 'active']);
            $this->logCardAction($user, $ownedMembership, 'activate');

            return ['status' => 200, 'message' => 'Card activated.'];
        });

        if ($result['status'] === 200) {
            $request->session()->flash('success', $result['message']);
        }

        return response()->json(['message' => $result['message']], $result['status']);
    }

    public function neglect(
        Request $request,
        Membership $membership,
        UserAccessService $userAccess
    ): JsonResponse {
        $user = $request->user();
        if (! $this->canManageCards($user, $request, $userAccess)) {
            return response()->json(['message' => 'Switch back to your own account to remove a Card.'], 403);
        }

        try {
            $result = DB::transaction(function () use ($membership, $user): array {
                User::query()->whereKey($user->user_id)->lockForUpdate()->firstOrFail();
                $ownedMembership = $this->lockedOwnedCard($membership, (int) $user->user_id);
                if (! $ownedMembership) {
                    return ['status' => 404, 'message' => 'Card not found.'];
                }

                if ($ownedMembership->status === 'removed') {
                    return ['status' => 200, 'message' => 'Card already removed.'];
                }

                $ownedMembership->update(['status' => 'removed']);
                $this->logCardAction($user, $ownedMembership, 'neglect');

                return ['status' => 200, 'message' => 'Card removed from your memberships.'];
            });
        } catch (QueryException $exception) {
            if (! $this->isRemovedStatusConstraintViolation($exception)) {
                throw $exception;
            }

            return response()->json([
                'message' => 'Card removal is temporarily unavailable while the membership update is being applied. Please try again shortly.',
            ], 503);
        }

        if ($result['status'] === 200) {
            $request->session()->flash('success', $result['message']);
        }

        return response()->json(['message' => $result['message']], $result['status']);
    }

    private function canManageCards($user, Request $request, UserAccessService $userAccess): bool
    {
        return $user
            && ! $userAccess->isRealAdmin($user, $request)
            && $userAccess->realRole($user) === 'user';
    }

    private function lockedOwnedCard(Membership $membership, int $userId): ?Membership
    {
        return Membership::query()
            ->whereKey($membership->id)
            ->where('user_id', $userId)
            ->whereHas('plan', fn ($query) => $query->where('type', 'card'))
            ->lockForUpdate()
            ->first();
    }

    private function isExpired(Membership $membership, string $today): bool
    {
        return $membership->status === 'expired' || $membership->expiry_date->toDateString() < $today;
    }

    private function logCardAction(User $actor, Membership $membership, string $action): void
    {
        [$event, $actionLabel] = match ($action) {
            'deactivate' => ['membership.card_deactivated', 'deactivated'],
            'activate' => ['membership.card_activated', 'activated'],
            'neglect' => ['membership.card_neglected', 'neglected'],
        };

        ActivityLogger::logStrict(
            $event,
            "Customer {$actionLabel} membership #{$membership->id} for plan #{$membership->membership_plan_id}.",
            actor: $actor,
            subject: $membership,
            properties: [
                'membership_id' => $membership->id,
                'membership_plan_id' => $membership->membership_plan_id,
                'action' => $action,
            ],
        );
    }

    private function isRemovedStatusConstraintViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'memberships_status_check')
            || str_contains($message, 'check constraint failed: status')
            || str_contains($message, 'check constraint failed: memberships.status');
    }
}
