<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourtBlock;
use App\Models\MembershipProfile;
use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use App\Models\User;
use App\Services\MembershipSkillLevelService;
use App\Services\OpenPlayPlacementService;
use App\Services\OpenPlayAvailability;
use App\Services\OpenPlayResultAuthorization;
use App\Services\OpenPlayResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OpenPlayResultController extends Controller
{
    public function store(
        CourtBlock $courtBlock,
        Request $request,
        OpenPlayResultService $results,
    ): JsonResponse {
        $result = $results->createFromBlock($courtBlock, $request->user());

        return response()->json(['result' => $this->resultPayload($result)], 201);
    }

    public function show(
        CourtBlock $courtBlock,
        Request $request,
        OpenPlayResultAuthorization $authorization,
        OpenPlayResultService $results,
    ): JsonResponse {
        $authorization->assertCanRead($request->user(), $request);
        $isAdminViewAs = $authorization->isAdminUsingSwitchAccess($request->user(), $request);
        $result = OpenPlayResult::query()
            ->where('court_block_id', $courtBlock->getKey())
            ->with(['players.tokenAdjustments', 'players.membershipProfile'])
            ->first();

        if (! $result) {
            return response()->json([
                'result' => $results->previewFromBlock($courtBlock, $request->user()),
                'is_preview' => true,
                'write_disabled' => $isAdminViewAs,
                'read_only_message' => $isAdminViewAs
                    ? 'Admin view-as is read-only. Switch back to your admin view to record results.'
                    : null,
            ]);
        }

        return response()->json([
            'result' => $this->resultPayload($result),
            'is_preview' => false,
            'write_disabled' => $isAdminViewAs,
            'read_only_message' => $isAdminViewAs
                ? 'Admin view-as is read-only. Switch back to your admin view to record results.'
                : null,
        ]);
    }

    public function showResult(
        OpenPlayResult $openPlayResult,
        Request $request,
        OpenPlayResultAuthorization $authorization,
    ): JsonResponse {
        $authorization->assertCanRead($request->user(), $request);
        $result = $openPlayResult->load([
            'players.tokenAdjustments',
            'players.membershipProfile',
        ]);
        $payload = $this->resultPayload($result);
        $payload['leaderboard'] = $this->leaderboardPayload($result, $payload['live_standings']);

        return response()->json([
            'result' => $payload,
        ]);
    }

    public function showGuestContact(
        OpenPlayResult $openPlayResult,
        OpenPlayResultPlayer $player,
        Request $request,
        OpenPlayResultAuthorization $authorization,
    ): JsonResponse {
        $authorization->assertCanRead($request->user(), $request);
        abort_unless(
            (int) $player->open_play_result_id === (int) $openPlayResult->getKey()
                && $player->player_type === 'guest',
            404,
        );

        return response()->json([
            'contact' => [
                'email' => $player->guest_email,
                'phone' => $player->guest_phone,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function searchMembers(
        Request $request,
        OpenPlayResultAuthorization $authorization,
    ): JsonResponse {
        $authorization->assertCanRead($request->user(), $request);
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:80'],
        ]);
        $pattern = '%'.str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            mb_strtolower(trim($validated['q'])),
        ).'%';

        $profiles = MembershipProfile::query()
            ->with('user')
            ->whereHas('user', function ($users) use ($pattern) {
                $users->where('role', 'user')->where(function ($query) use ($pattern) {
                    $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->orderBy('contact_name')
            ->limit(20)
            ->get();

        return response()->json([
            'members' => $profiles->map(fn (MembershipProfile $profile) => [
                'membership_profile_id' => $profile->id,
                'user_id' => $profile->user_id,
                'name' => $profile->contact_name,
                'skill_level' => $profile->skill_level,
            ])->all(),
        ]);
    }

    public function updateDraft(
        OpenPlayResult $openPlayResult,
        Request $request,
        OpenPlayResultService $results,
    ): JsonResponse {
        $validated = $request->validate([
            'players' => ['sometimes', 'array', 'max:200'],
            'players.*.id' => ['required', 'integer'],
            'players.*.wins' => ['required', 'integer', 'min:0', 'max:999'],
            'players.*.losses' => ['required', 'integer', 'min:0', 'max:999'],
            'players.*.display_name' => ['sometimes', 'required', 'string', 'max:100'],
            'players.*.guest_email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'players.*.guest_phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9\s().-]{7,20}$/'],
            'players.*.active' => ['sometimes', 'boolean'],
        ]);

        $result = $results->saveDraft(
            $openPlayResult,
            $this->normalizePlayerEntries($validated['players'] ?? []),
            $request->user(),
        );

        return response()->json(['result' => $this->resultPayload($result)]);
    }

    public function addRegisteredPlayer(
        OpenPlayResult $openPlayResult,
        User $player,
        Request $request,
        OpenPlayResultService $results,
        OpenPlayAvailability $availability,
    ): JsonResponse {
        $resultPlayer = $results->addRegisteredPlayer($openPlayResult, $player, $request->user());

        return response()->json([
            'player' => $this->playerPayload($resultPlayer),
            ...$this->participantSummary($openPlayResult, $availability),
        ], 201);
    }

    public function addGuest(
        OpenPlayResult $openPlayResult,
        Request $request,
        OpenPlayResultService $results,
        OpenPlayAvailability $availability,
    ): JsonResponse {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9\s().-]{7,20}$/'],
        ]);
        $player = $results->addGuest(
            $openPlayResult,
            $validated['name'],
            $validated['email'],
            $validated['phone'] ?? null,
            $request->user(),
        );

        return response()->json([
            'player' => $this->playerPayload($player),
            ...$this->participantSummary($openPlayResult, $availability),
        ], 201);
    }

    private function participantSummary(
        OpenPlayResult $result,
        OpenPlayAvailability $availability,
    ): array {
        $block = $result->courtBlock;
        if (! $block) {
            return ['participants' => [], 'participant_count' => 0];
        }

        $participants = $availability->participants(
            $block,
            $availability->participantBookings($block),
        );

        return [
            'participants' => $participants,
            'participant_count' => count($participants),
        ];
    }

    public function adjustTokens(
        OpenPlayResult $openPlayResult,
        OpenPlayResultPlayer $player,
        Request $request,
        OpenPlayResultService $results,
    ): JsonResponse {
        $validated = $request->validate([
            'delta' => ['required', 'integer', 'min:-999', 'max:999', 'not_in:0'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);
        $adjustment = $results->adjustTokens(
            $openPlayResult,
            $player,
            (int) $validated['delta'],
            $validated['reason'],
            $request->user(),
        );

        return response()->json([
            'adjustment' => [
                'id' => $adjustment->id,
                'delta' => $adjustment->delta,
                'reason' => $adjustment->reason,
                'created_by_user_id' => $adjustment->created_by_user_id,
            ],
        ], 201);
    }

    public function resolveTie(
        OpenPlayResult $openPlayResult,
        Request $request,
        OpenPlayResultService $results,
    ): JsonResponse {
        $validated = $request->validate([
            'player_ids' => ['required', 'array', 'min:2', 'max:200'],
            'player_ids.*' => ['required', 'integer', 'distinct'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);
        $placements = $results->resolveTie(
            $openPlayResult,
            $validated['player_ids'],
            $validated['reason'],
            $request->user(),
        );

        return response()->json(['placements' => $placements]);
    }

    public function finalize(
        OpenPlayResult $openPlayResult,
        Request $request,
        OpenPlayResultService $results,
    ): JsonResponse {
        $result = $results->finalize($openPlayResult, $request->user());

        return response()->json(['result' => $this->resultPayload($result)]);
    }

    public function correct(
        OpenPlayResult $openPlayResult,
        Request $request,
        OpenPlayResultService $results,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:1', 'max:500'],
            'players' => ['required', 'array', 'max:200'],
            'players.*.id' => ['required', 'integer'],
            'players.*.wins' => ['required', 'integer', 'min:0', 'max:999'],
            'players.*.losses' => ['required', 'integer', 'min:0', 'max:999'],
            'players.*.display_name' => ['sometimes', 'required', 'string', 'max:100'],
            'players.*.guest_email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'players.*.guest_phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9\s().-]{7,20}$/'],
            'players.*.active' => ['sometimes', 'boolean'],
            'players.*.tie_order' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'adjustments' => ['sometimes', 'array', 'max:200'],
            'adjustments.*.player_id' => ['required_with:adjustments', 'integer'],
            'adjustments.*.delta' => ['required_with:adjustments', 'integer', 'min:-999', 'max:999', 'not_in:0'],
            'adjustments.*.reason' => ['required_with:adjustments', 'string', 'min:1', 'max:500'],
        ]);
        $revision = $results->correct(
            $openPlayResult,
            $this->normalizePlayerEntries($validated['players']),
            $validated['reason'],
            $request->user(),
            array_map(fn (array $adjustment) => [
                'player_id' => (int) $adjustment['player_id'],
                'delta' => (int) $adjustment['delta'],
                'reason' => $adjustment['reason'],
            ], $validated['adjustments'] ?? []),
        );

        return response()->json([
            'revision' => [
                'id' => $revision->id,
                'revision_number' => $revision->revision_number,
                'reason' => $revision->reason,
                'needs_manual_review' => $revision->needs_manual_review,
                'after_snapshot' => $revision->after_snapshot,
            ],
        ]);
    }

    public function changeSkillLevel(
        MembershipProfile $membershipProfile,
        Request $request,
        MembershipSkillLevelService $levels,
    ): JsonResponse {
        $validated = $request->validate([
            'skill_level' => ['required', 'string', 'max:32'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);
        $profile = $levels->changeLevel(
            $membershipProfile,
            $validated['skill_level'],
            $validated['reason'],
            $request->user(),
        );

        return response()->json([
            'profile' => [
                'id' => $profile->id,
                'user_id' => $profile->user_id,
                'skill_level' => $profile->skill_level,
                'podium_progress' => $profile->podium_progress,
            ],
        ]);
    }

    private function resultPayload(OpenPlayResult $result): array
    {
        $players = $result->load([
            'players.tokenAdjustments',
            'players.membershipProfile',
        ])->players;

        return [
            'id' => $result->id,
            'court_block_id' => $result->court_block_id,
            'open_play_title' => $result->open_play_title,
            'open_play_date' => $result->open_play_date?->toDateString(),
            'start_time' => $result->start_time,
            'end_time' => $result->end_time,
            'court_label' => $result->court_label,
            'tokens_per_win' => $result->tokens_per_win,
            'podiums_per_level' => $result->podiums_per_level,
            'minimum_tokens_for_placement' => $result->minimum_tokens_for_placement,
            'status' => $result->status,
            'finalized_at' => $result->finalized_at?->toIso8601String(),
            'server_now' => now('Asia/Manila')->toIso8601String(),
            'level_order' => array_keys(config('membership.skill_levels', [])),
            'live_standings' => app(OpenPlayPlacementService::class)->calculate($result),
            'needs_manual_review' => $players->contains(fn (OpenPlayResultPlayer $player) => $player->needs_manual_review),
            'players' => $players->map(fn (OpenPlayResultPlayer $player) => $this->playerPayload($player))->all(),
        ];
    }

    private function playerPayload(OpenPlayResultPlayer $player): array
    {
        return [
            'id' => $player->id,
            'booking_id' => $player->booking_id,
            'user_id' => $player->user_id,
            'membership_profile_id' => $player->membership_profile_id,
            'player_type' => $player->player_type,
            'display_name' => $player->display_name,
            'payment_status' => $player->payment_status,
            'is_active' => $player->is_active,
            'is_member_at_entry' => $player->is_member_at_entry,
            'wins' => $player->wins,
            'losses' => $player->losses,
            'effective_tokens' => $player->effective_tokens,
            'placement' => $player->placement,
            'level_before' => $player->level_before,
            'level_after' => $player->level_after,
            'manual_tie_order' => $player->manual_tie_order,
            'tie_decision_reason' => $player->tie_decision_reason,
            'skill_level' => $player->membershipProfile?->skill_level,
            'podium_progress' => $player->membershipProfile?->podium_progress,
            'needs_manual_review' => $player->needs_manual_review,
            'adjustments' => $player->tokenAdjustments->map(fn ($adjustment) => [
                'id' => $adjustment->id,
                'delta' => $adjustment->delta,
                'reason' => $adjustment->reason,
                'created_by_user_id' => $adjustment->created_by_user_id,
            ])->all(),
        ];
    }

    private function leaderboardPayload(OpenPlayResult $result, array $liveStandings): array
    {
        $standings = $liveStandings['players'] ?? [];
        $players = $result->players->map(function (OpenPlayResultPlayer $player) use ($standings): array {
            $standing = $standings[$player->id] ?? [];
            $payload = $this->playerPayload($player);
            $payload['effective_tokens'] = (int) ($standing['effective_tokens'] ?? $player->effective_tokens ?? 0);
            $payload['placement'] = $standing['placement'] ?? null;

            return $payload;
        });

        $ranked = $players
            ->filter(fn (array $player) => $player['is_active'] && $player['placement'] !== null)
            ->sort(function (array $left, array $right): int {
                return ((int) $left['placement'] <=> (int) $right['placement'])
                    ?: ((int) $right['effective_tokens'] <=> (int) $left['effective_tokens'])
                    ?: ((int) $right['wins'] <=> (int) $left['wins'])
                    ?: ((int) $left['losses'] <=> (int) $right['losses'])
                    ?: ((int) $left['id'] <=> (int) $right['id']);
            })
            ->values()
            ->all();

        $alsoPlayed = $players
            ->reject(fn (array $player) => $player['is_active'] && $player['placement'] !== null)
            ->sort(function (array $left, array $right): int {
                return strcmp(mb_strtolower($left['display_name']), mb_strtolower($right['display_name']))
                    ?: ((int) $left['id'] <=> (int) $right['id']);
            })
            ->values()
            ->all();

        return [
            'ranked' => $ranked,
            'also_played' => $alsoPlayed,
        ];
    }

    private function normalizePlayerEntries(array $entries): array
    {
        return array_map(function (array $entry) {
            $entry['id'] = (int) $entry['id'];
            $entry['wins'] = (int) $entry['wins'];
            $entry['losses'] = (int) $entry['losses'];
            if (array_key_exists('tie_order', $entry)) {
                $entry['tie_order'] = (int) $entry['tie_order'];
            }

            return $entry;
        }, $entries);
    }
}
