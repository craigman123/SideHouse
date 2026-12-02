<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourtBlock;
use App\Models\MembershipProfile;
use App\Models\MembershipSkillLevelHistory;
use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use App\Models\User;
use App\Services\OpenPlayAvailability;
use App\Services\UserAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OpenPlayUserRanksController extends Controller
{
    private const PER_PAGE = 20;

    private const OPEN_PLAY_CARD_PER_PAGE = 12;

    public function index(Request $request): View
    {
        $role = $this->assertCanView($request);
        $layout = match ($role) {
            'owner' => 'owner.layouts.app',
            'staff' => 'staff.layouts.app',
            default => 'layouts.app',
        };

        return view('admin.user-ranks.index', [
            'layout' => $layout,
            'levels' => config('membership.skill_levels', []),
            'effectiveRole' => $role,
            'writeDisabled' => app(\App\Services\OpenPlayResultAuthorization::class)
                ->isAdminUsingSwitchAccess($request->user(), $request),
            'leaderboardUrl' => role_route('admin.user-ranks.data'),
            'openPlayCardsUrl' => role_route('admin.user-ranks.open-play-cards'),
            'standingsUrlTemplate' => role_route(
                'admin.user-ranks.standings',
                ['openPlayResult' => '__RESULT__'],
            ),
            'playerUrlTemplate' => role_route(
                'admin.user-ranks.player',
                ['user' => '__USER__'],
            ),
            'changeLevelUrlTemplate' => role_route(
                'admin.membership-profiles.skill-level.update',
                ['membershipProfile' => '__PROFILE__'],
            ),
        ]);
    }

    public function openPlayCards(Request $request, OpenPlayAvailability $availability): JsonResponse
    {
        $this->assertCanView($request);
        $validated = $request->validate([
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $playerCounts = DB::table('open_play_result_players')
            ->where('is_active', true)
            ->select('open_play_result_id')
            ->selectRaw('COUNT(*) AS player_count')
            ->groupBy('open_play_result_id');
        $winner = DB::table('open_play_result_players as winner')
            ->select('winner.display_name')
            ->whereColumn('winner.open_play_result_id', 'results.id')
            ->where('winner.is_active', true)
            ->where('winner.placement', 1)
            ->orderBy('winner.id')
            ->limit(1);

        $blocks = DB::table('court_blocks as blocks')
            ->leftJoin('open_play_results as results', 'results.court_block_id', '=', 'blocks.id')
            ->leftJoin('courts', 'courts.id', '=', 'blocks.court_id')
            ->leftJoinSub($playerCounts, 'result_counts', function ($join): void {
                $join->on('result_counts.open_play_result_id', '=', 'results.id');
            })
            ->where('blocks.type', 'open_play')
            ->select('results.id as result_id', 'blocks.id as court_block_id')
            ->selectRaw('COALESCE(results.open_play_title, blocks.title) AS title')
            ->selectRaw('COALESCE(results.open_play_date, blocks.block_date) AS play_date')
            ->selectRaw('COALESCE(results.start_time, blocks.start_time) AS start_time')
            ->selectRaw('COALESCE(results.end_time, blocks.end_time) AS end_time')
            ->selectRaw("COALESCE(NULLIF(results.court_label, ''), courts.name, 'Any court') AS court_label")
            ->selectRaw('COALESCE(result_counts.player_count, 0) AS players_count')
            ->addSelect('results.status as result_status')
            ->addSelect('results.finalized_at')
            ->selectSub($winner, 'winner_name');

        $detachedResults = DB::table('open_play_results as results')
            ->leftJoinSub($playerCounts, 'result_counts', function ($join): void {
                $join->on('result_counts.open_play_result_id', '=', 'results.id');
            })
            ->whereNull('results.court_block_id')
            ->select('results.id as result_id')
            ->addSelect(DB::raw('NULL AS court_block_id'))
            ->addSelect('results.open_play_title as title')
            ->addSelect('results.open_play_date as play_date')
            ->addSelect('results.start_time')
            ->addSelect('results.end_time')
            ->selectRaw("COALESCE(NULLIF(results.court_label, ''), 'Any court') AS court_label")
            ->selectRaw('COALESCE(result_counts.player_count, 0) AS players_count')
            ->addSelect('results.status as result_status')
            ->addSelect('results.finalized_at')
            ->selectSub($winner, 'winner_name');

        if (isset($validated['date']) && $validated['date'] !== '') {
            $blocks->whereRaw('COALESCE(results.open_play_date, blocks.block_date) = ?', [$validated['date']]);
            $detachedResults->where('results.open_play_date', $validated['date']);
        }

        $combined = $blocks->unionAll($detachedResults);
        $plays = DB::query()
            ->fromSub($combined, 'open_play_cards')
            ->orderByDesc('play_date')
            ->orderByDesc('start_time')
            ->orderByDesc('result_id')
            ->orderByDesc('court_block_id')
            ->paginate(
                self::OPEN_PLAY_CARD_PER_PAGE,
                ['*'],
                'page',
                (int) ($validated['page'] ?? 1),
            );

        $items = $plays->getCollection();
        $unresultedBlockIds = $items
            ->whereNull('result_id')
            ->pluck('court_block_id')
            ->filter()
            ->unique()
            ->values();
        $unresultedBlocks = $unresultedBlockIds->isEmpty()
            ? collect()
            : CourtBlock::query()
                ->with('court')
                ->whereIn('id', $unresultedBlockIds)
                ->get()
                ->keyBy('id');
        $now = CarbonImmutable::now('Asia/Manila');

        $data = $items->map(function (object $play) use ($availability, $now, $unresultedBlocks): array {
            $playDate = (string) $play->play_date;
            $start = CarbonImmutable::parse(
                $playDate.' '.substr((string) $play->start_time, 0, 8),
                'Asia/Manila',
            );
            $end = CarbonImmutable::parse(
                $playDate.' '.substr((string) $play->end_time, 0, 8),
                'Asia/Manila',
            );
            if ($end->lessThanOrEqualTo($start)) {
                $end = $end->addDay();
            }

            if ($play->result_status === 'finalized') {
                $state = 'finalized';
            } elseif ($now->lessThan($start)) {
                $state = 'upcoming';
            } elseif ($now->lessThan($end)) {
                $state = 'in_progress';
            } else {
                $state = 'ended_not_finalized';
            }

            $playersCount = (int) $play->players_count;
            if ($play->result_id === null && $play->court_block_id !== null) {
                $block = $unresultedBlocks->get((int) $play->court_block_id);
                if ($block) {
                    $playersCount = $availability->participantBookings($block)->count();
                }
            }

            return [
                'id' => $play->result_id === null ? null : (int) $play->result_id,
                'court_block_id' => $play->court_block_id === null ? null : (int) $play->court_block_id,
                'title' => (string) $play->title,
                'date' => $start->toDateString(),
                'formatted_date' => $start->format('D, M j, Y'),
                'start_time' => $start->format('g:i A'),
                'end_time' => $end->format('g:i A'),
                'start_at' => $start->toIso8601String(),
                'court_label' => (string) $play->court_label,
                'players_count' => $playersCount,
                'state' => $state,
                'winner_name' => $state === 'finalized' && $play->winner_name !== null
                    ? (string) $play->winner_name
                    : null,
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'server_now' => $now->toIso8601String(),
            'pagination' => [
                'current_page' => $plays->currentPage(),
                'last_page' => $plays->lastPage(),
                'total' => $plays->total(),
            ],
        ]);
    }

    public function leaderboard(Request $request): JsonResponse
    {
        $this->assertCanView($request);
        $levels = array_keys(config('membership.skill_levels', []));
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'level' => ['nullable', 'string', Rule::in($levels)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $totals = DB::table('open_play_result_players as players')
            ->join('open_play_results as results', 'results.id', '=', 'players.open_play_result_id')
            ->join('membership_profiles as profiles', 'profiles.id', '=', 'players.membership_profile_id')
            ->join('users', 'users.user_id', '=', 'players.user_id')
            ->where('results.status', 'finalized')
            ->where('players.is_active', true)
            ->where('players.is_member_at_entry', true)
            ->whereColumn('profiles.user_id', 'players.user_id')
            ->select(
                'users.user_id',
                'profiles.contact_name as name',
                'users.name as account_name',
                'users.email',
                'profiles.skill_level',
            )
            ->selectRaw('COUNT(DISTINCT players.open_play_result_id) AS open_plays_played')
            ->selectRaw('SUM(players.wins) AS wins')
            ->selectRaw('SUM(players.losses) AS losses')
            ->selectRaw('SUM(CASE WHEN players.placement BETWEEN 1 AND 3 THEN 1 ELSE 0 END) AS podiums')
            ->selectRaw('SUM(COALESCE(players.effective_tokens, 0)) AS total_tokens')
            ->groupBy(
                'users.user_id',
                'profiles.contact_name',
                'users.name',
                'users.email',
                'profiles.skill_level',
            );

        $rankedMembers = DB::query()
            ->fromSub($totals, 'member_totals')
            ->select('member_totals.*')
            ->selectRaw(
                'RANK() OVER (ORDER BY member_totals.total_tokens DESC, member_totals.wins DESC) AS position'
            );
        $query = DB::query()->fromSub($rankedMembers, 'ranked_members');

        if (! empty($validated['level'])) {
            $query->where('ranked_members.skill_level', $validated['level']);
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $pattern = $this->likePattern($validated['q']);
            $query->where(function ($search) use ($pattern): void {
                $search->whereRaw("LOWER(ranked_members.name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(ranked_members.account_name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(ranked_members.email) LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        $members = $query
            ->orderBy('ranked_members.position')
            ->orderBy('ranked_members.name')
            ->paginate(self::PER_PAGE, ['*'], 'page', (int) ($validated['page'] ?? 1));

        return response()->json([
            'data' => $members->getCollection()->map(fn (object $member): array => [
                'user_id' => (int) $member->user_id,
                'position' => (int) $member->position,
                'name' => (string) $member->name,
                'skill_level' => (string) $member->skill_level,
                'open_plays_played' => (int) $member->open_plays_played,
                'wins' => (int) $member->wins,
                'losses' => (int) $member->losses,
                'podiums' => (int) $member->podiums,
                'total_tokens' => (int) $member->total_tokens,
            ])->values(),
            'pagination' => [
                'current_page' => $members->currentPage(),
                'last_page' => $members->lastPage(),
                'total' => $members->total(),
            ],
        ]);
    }

    public function openPlays(Request $request): JsonResponse
    {
        $this->assertCanView($request);
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = OpenPlayResult::query()
            ->where('status', 'finalized')
            ->orderByDesc('open_play_date')
            ->orderByDesc('id');

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $pattern = $this->likePattern($validated['q']);
            $query->where(function ($search) use ($pattern): void {
                $search->whereRaw("LOWER(open_play_title) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(court_label) LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        $results = $query->paginate(self::PER_PAGE, ['*'], 'page', (int) ($validated['page'] ?? 1));

        return response()->json([
            'data' => $results->getCollection()->map(fn (OpenPlayResult $result): array => [
                'id' => (int) $result->id,
                'title' => (string) $result->open_play_title,
                'date' => $result->open_play_date->toDateString(),
                'start_time' => substr((string) $result->start_time, 0, 5),
                'end_time' => substr((string) $result->end_time, 0, 5),
                'court_label' => (string) $result->court_label,
            ])->values(),
            'pagination' => [
                'current_page' => $results->currentPage(),
                'last_page' => $results->lastPage(),
                'total' => $results->total(),
            ],
        ]);
    }

    public function standings(
        OpenPlayResult $openPlayResult,
        Request $request,
    ): JsonResponse {
        $this->assertCanView($request);
        abort_unless($openPlayResult->status === 'finalized', 404);
        $openPlayResult->load(['players.user', 'players.membershipProfile', 'players.tokenAdjustments']);

        $players = $openPlayResult->players
            ->where('is_active', true)
            ->sort(function (OpenPlayResultPlayer $left, OpenPlayResultPlayer $right): int {
                $leftPlace = $left->placement ?? PHP_INT_MAX;
                $rightPlace = $right->placement ?? PHP_INT_MAX;
                if ($leftPlace !== $rightPlace) {
                    return $leftPlace <=> $rightPlace;
                }

                return (int) $right->effective_tokens <=> (int) $left->effective_tokens;
            })
            ->values()
            ->map(fn (OpenPlayResultPlayer $player): array => [
                'id' => (int) $player->id,
                'user_id' => $player->user && $player->membershipProfile
                    ? (int) $player->user_id
                    : null,
                'name' => (string) $player->display_name,
                'type' => $this->playerLabel($player),
                'is_member_at_entry' => (bool) $player->is_member_at_entry,
                'placement' => $player->placement === null ? null : (int) $player->placement,
                'wins' => (int) $player->wins,
                'losses' => (int) $player->losses,
                'tokens' => $player->effective_tokens === null ? null : (int) $player->effective_tokens,
                'adjustments' => $player->tokenAdjustments->map(fn ($adjustment): array => [
                    'delta' => (int) $adjustment->delta,
                    'reason' => (string) $adjustment->reason,
                ])->all(),
            ]);

        return response()->json([
            'open_play' => [
                'id' => (int) $openPlayResult->id,
                'title' => (string) $openPlayResult->open_play_title,
                'date' => $openPlayResult->open_play_date->toDateString(),
                'start_time' => substr((string) $openPlayResult->start_time, 0, 5),
                'end_time' => substr((string) $openPlayResult->end_time, 0, 5),
                'court_label' => (string) $openPlayResult->court_label,
            ],
            'players' => $players,
        ]);
    }

    public function playerHistory(User $user, Request $request): JsonResponse
    {
        $this->assertCanView($request);
        $validated = $request->validate([
            'open_plays_page' => ['sometimes', 'integer', 'min:1'],
            'history_page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $profile = MembershipProfile::query()->where('user_id', $user->user_id)->firstOrFail();

        $openPlays = OpenPlayResultPlayer::query()
            ->with(['result', 'tokenAdjustments'])
            ->where('user_id', $user->user_id)
            ->whereHas('result', fn ($query) => $query->where('status', 'finalized'))
            ->orderByDesc('open_play_result_id')
            ->paginate(
                self::PER_PAGE,
                ['*'],
                'open_plays_page',
                (int) ($validated['open_plays_page'] ?? 1),
            );
        $history = MembershipSkillLevelHistory::query()
            ->with('result')
            ->where('membership_profile_id', $profile->id)
            ->orderByDesc('id')
            ->paginate(
                self::PER_PAGE,
                ['*'],
                'history_page',
                (int) ($validated['history_page'] ?? 1),
            );

        return response()->json([
            'player' => [
                'user_id' => (int) $user->user_id,
                'membership_profile_id' => (int) $profile->id,
                'name' => (string) $profile->contact_name,
                'skill_level' => (string) $profile->skill_level,
            ],
            'level_history' => [
                'data' => $history->getCollection()->map(fn (MembershipSkillLevelHistory $entry): array => [
                    'date' => $entry->created_at?->toIso8601String(),
                    'level_before' => (string) $entry->level_before,
                    'level_after' => (string) $entry->level_after,
                    'change_type' => (string) $entry->change_type,
                    'reason' => (string) $entry->reason,
                    'open_play_title' => $entry->result?->open_play_title,
                ])->values(),
                'pagination' => [
                    'current_page' => $history->currentPage(),
                    'last_page' => $history->lastPage(),
                    'total' => $history->total(),
                ],
            ],
            'open_plays' => [
                'data' => $openPlays->getCollection()->map(fn (OpenPlayResultPlayer $player): array => [
                    'title' => (string) $player->result->open_play_title,
                    'date' => $player->result->open_play_date->toDateString(),
                    'court_label' => (string) $player->result->court_label,
                    'placement' => $player->placement === null ? null : (int) $player->placement,
                    'wins' => (int) $player->wins,
                    'losses' => (int) $player->losses,
                    'tokens' => $player->effective_tokens === null ? null : (int) $player->effective_tokens,
                    'is_member_at_entry' => (bool) $player->is_member_at_entry,
                    'adjustments' => $player->tokenAdjustments->map(fn ($adjustment): array => [
                        'delta' => (int) $adjustment->delta,
                        'reason' => (string) $adjustment->reason,
                    ])->all(),
                ])->values(),
                'pagination' => [
                    'current_page' => $openPlays->currentPage(),
                    'last_page' => $openPlays->lastPage(),
                    'total' => $openPlays->total(),
                ],
            ],
        ]);
    }

    private function assertCanView(Request $request): string
    {
        $actor = $request->user();
        if (! $actor) {
            throw new AuthorizationException('Authentication is required to view User Ranks.');
        }

        $access = app(UserAccessService::class);
        $realRole = $access->realRole($actor);
        $effectiveRole = $access->effectiveRole($actor, $request);

        if ($realRole === 'admin' && $effectiveRole !== 'admin') {
            throw new AuthorizationException('Admins using Switch access cannot view User Ranks.');
        }
        if (! in_array($effectiveRole, ['admin', 'owner', 'staff'], true)
            || ! $access->allows($actor, 'calendar_events.open_play', $request)) {
            throw new AuthorizationException('Only authorized staff, owners and admins can view User Ranks.');
        }

        return $effectiveRole;
    }

    private function playerLabel(OpenPlayResultPlayer $player): string
    {
        if ($player->player_type === 'guest') {
            return 'Guest';
        }
        if (! $player->user) {
            return 'Deleted account';
        }
        if ($player->is_member_at_entry && $player->membershipProfile) {
            return 'Member';
        }
        if ($player->is_member_at_entry) {
            return 'Former member';
        }

        return 'Account (not a member at entry)';
    }

    private function likePattern(string $value): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($value))).'%';
    }
}
