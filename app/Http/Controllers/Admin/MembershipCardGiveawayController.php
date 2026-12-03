<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MembershipPlan;
use App\Services\MembershipCardGiveawayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MembershipCardGiveawayController extends Controller
{
    public function preview(Request $request, MembershipPlan $membershipPlan, MembershipCardGiveawayService $giveaways): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'in:selected,all'],
            'emails' => ['nullable', 'string', 'max:26000'],
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json($giveaways->preview(
            $request->user(),
            $membershipPlan,
            $validated['mode'],
            $validated['emails'] ?? null,
            $validated['expires_at'] ?? null,
        ));
    }

    public function give(Request $request, MembershipPlan $membershipPlan, MembershipCardGiveawayService $giveaways): JsonResponse
    {
        $validated = $request->validate([
            'confirmation_token' => ['required', 'string', 'max:20000'],
        ]);

        return response()->json($giveaways->give(
            $request->user(),
            $membershipPlan,
            $validated['confirmation_token'],
        ));
    }
}
