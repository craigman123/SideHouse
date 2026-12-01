<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Services\UserAccessService;
use Carbon\CarbonImmutable;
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
        if (
            ! $user
            || $userAccess->isRealAdmin($user, $request)
            || $userAccess->realRole($user) !== 'user'
        ) {
            return response()->json(['message' => 'Switch back to your own account to deactivate a Card.'], 403);
        }

        $userId = auth()->id();
        $result = DB::transaction(function () use ($membership, $userId): array {
            $ownedMembership = Membership::query()
                ->whereKey($membership->id)
                ->where('user_id', $userId)
                ->whereHas('plan', fn ($query) => $query->where('type', 'card'))
                ->lockForUpdate()
                ->first();

            if (! $ownedMembership) {
                return ['status' => 404, 'message' => 'Card not found.'];
            }

            if ($ownedMembership->status === 'cancelled') {
                return ['status' => 200, 'message' => 'Card already deactivated.'];
            }

            if (
                $ownedMembership->status !== 'active'
                || $ownedMembership->expiry_date->lt(CarbonImmutable::now('Asia/Manila')->startOfDay())
            ) {
                return ['status' => 409, 'message' => 'Only an active Card can be deactivated.'];
            }

            $ownedMembership->update(['status' => 'cancelled']);

            return ['status' => 200, 'message' => 'Card deactivated.'];
        });

        if ($result['status'] === 200) {
            $request->session()->flash('success', 'Card deactivated.');
        }

        return response()->json(['message' => $result['message']], $result['status']);
    }
}
