<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipCardGiveawayService;
use App\Services\MembershipGiveawayLeaderboardService;
use App\Services\MembershipMultiPlanGiveawayService;
use App\Services\UserAccessService;
use App\Support\GuardSessionState;
use App\Support\LikePattern;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MembershipCardGiveawayController extends Controller
{
    public function leaderboard(Request $request, MembershipGiveawayLeaderboardService $leaderboard): JsonResponse
    {
        $actor = $request->user();
        if (! $actor) {
            throw new AuthorizationException('Authentication is required to view giveaway customers.');
        }

        $access = app(UserAccessService::class);
        $realRole = $access->realRole($actor);
        $effectiveRole = $access->effectiveRole($actor, $request);

        if (! in_array($realRole, ['admin', 'owner'], true) || $effectiveRole !== $realRole) {
            throw new AuthorizationException('Only admins and owners can view giveaway customers.');
        }

        return response()
            ->json($leaderboard->get())
            ->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, MembershipPlan $membershipPlan, MembershipCardGiveawayService $giveaways): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'in:selected,all'],
            'emails' => ['nullable', 'array', 'max:100'],
            'emails.*' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json($giveaways->preview(
            $request->user(),
            $membershipPlan,
            $validated['mode'],
            $validated['emails'] ?? [],
            $validated['expires_at'] ?? null,
        ));
    }

    public function multiPreview(Request $request, MembershipMultiPlanGiveawayService $giveaways): JsonResponse
    {
        $actor = $this->authorizedGiveawayActor($request);
        $validated = $request->validate([
            'plan_ids' => ['required', 'array', 'min:1', 'max:100'],
            'plan_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'mode' => ['required', 'in:selected,all'],
            'emails' => ['nullable', 'array', 'max:100'],
            'emails.*' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()
            ->json($giveaways->preview(
                $actor,
                $validated['plan_ids'],
                $validated['mode'],
                $validated['emails'] ?? [],
                $validated['expires_at'] ?? null,
            ))
            ->header('Cache-Control', 'private, no-store');
    }

    public function multiGive(Request $request, MembershipMultiPlanGiveawayService $giveaways): JsonResponse
    {
        $actor = $this->authorizedGiveawayActor($request);
        $validated = $request->validate([
            'confirmation_token' => ['required', 'string', 'max:60000'],
        ]);

        return response()
            ->json($giveaways->give(
                $actor,
                $validated['confirmation_token'],
            ))
            ->header('Cache-Control', 'private, no-store');
    }

    private function authorizedGiveawayActor(Request $request): User
    {
        $actor = $request->user();
        if (! $actor) {
            throw new AuthorizationException('Authentication is required to manage membership giveaways.');
        }

        $access = app(UserAccessService::class);
        $realRole = $access->realRole($actor);
        $effectiveRole = $access->effectiveRole($actor, $request);
        if (
            $request->session()->has(GuardSessionState::key('view_as'))
            || ! in_array($realRole, ['admin', 'owner'], true)
            || $effectiveRole !== $realRole
        ) {
            throw new AuthorizationException('Only admins and owners can manage membership giveaways.');
        }

        return $actor;
    }

    public function suggestions(Request $request): JsonResponse
    {
        $term = $request->input('term');
        if (! is_string($term) || mb_strlen(trim($term)) > 100) {
            return response()->json(['suggestions' => []], 422, ['Cache-Control' => 'no-store']);
        }

        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return response()->json(['suggestions' => []], 200, ['Cache-Control' => 'no-store']);
        }

        $pattern = LikePattern::contains($term);
        $suggestions = User::query()
            ->where('role', 'user')
            ->where(function ($query) use ($pattern) {
                $query->whereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern]);
            })
            ->orderBy('name')
            ->orderBy('email')
            ->limit(8)
            ->get(['name', 'email'])
            ->map(static fn (User $user): array => [
                'name' => $user->name,
                'email' => $user->email,
            ])
            ->values();

        return response()->json(['suggestions' => $suggestions], 200, ['Cache-Control' => 'no-store']);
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
