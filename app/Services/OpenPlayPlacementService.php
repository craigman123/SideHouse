<?php

namespace App\Services;

use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use Illuminate\Support\Collection;

class OpenPlayPlacementService
{
    /**
     * @return array{
     *   players: array<int, array{player_id:int,effective_tokens:int,placement:?int}>,
     *   unresolved_ties: array<int, array{player_ids:array<int,int>,places:array<int,int>}>
     * }
     */
    public function calculate(OpenPlayResult $result): array
    {
        $players = $result->players()
            ->where('is_active', true)
            ->with('tokenAdjustments')
            ->get();

        $scored = $players->map(fn (OpenPlayResultPlayer $player) => [
            'player' => $player,
            'effective_tokens' => ((int) $player->wins * (int) $result->tokens_per_win)
                + (int) $player->tokenAdjustments->sum('delta'),
        ]);

        $eligible = $scored->filter(fn (array $row) => $row['effective_tokens'] > 0
            && $row['effective_tokens'] >= (int) $result->minimum_tokens_for_placement)
            ->values()
            ->all();

        usort($eligible, function (array $left, array $right): int {
            $byTokens = $right['effective_tokens'] <=> $left['effective_tokens'];
            if ($byTokens !== 0) {
                return $byTokens;
            }

            $byWins = (int) $right['player']->wins <=> (int) $left['player']->wins;
            if ($byWins !== 0) {
                return $byWins;
            }

            return (int) $left['player']->losses <=> (int) $right['player']->losses;
        });

        $placements = [];
        $unresolvedTies = [];
        $position = 1;
        $offset = 0;

        while ($offset < count($eligible)) {
            $first = $eligible[$offset];
            $group = [];
            while (
                isset($eligible[$offset + count($group)])
                && $this->sameScore($first, $eligible[$offset + count($group)])
            ) {
                $group[] = $eligible[$offset + count($group)];
            }

            $groupCount = count($group);
            $resolved = $groupCount === 1 || $this->hasCompleteTieDecision($group);

            if ($groupCount > 1 && ! $resolved && $position <= 3) {
                $unresolvedTies[] = [
                    'player_ids' => array_map(fn (array $row) => (int) $row['player']->id, $group),
                    'places' => range($position, $position + $groupCount - 1),
                ];
            }

            if ($resolved && $groupCount > 1) {
                usort($group, fn (array $left, array $right) => (int) $left['player']->manual_tie_order <=> (int) $right['player']->manual_tie_order
                );
                foreach ($group as $index => $row) {
                    $placements[(int) $row['player']->id] = $position + $index;
                }
            } else {
                foreach ($group as $row) {
                    $placements[(int) $row['player']->id] = $position;
                }
            }

            $position += $groupCount;
            $offset += $groupCount;
        }

        $rows = [];
        foreach ($scored as $row) {
            $playerId = (int) $row['player']->id;
            $rows[$playerId] = [
                'player_id' => $playerId,
                'effective_tokens' => (int) $row['effective_tokens'],
                'placement' => $placements[$playerId] ?? null,
            ];
        }

        return [
            'players' => $rows,
            'unresolved_ties' => $unresolvedTies,
        ];
    }

    public function findTieGroup(OpenPlayResult $result, array $orderedPlayerIds): ?Collection
    {
        $requested = array_values(array_unique(array_map('intval', $orderedPlayerIds)));
        if (count($requested) < 2 || count($requested) !== count($orderedPlayerIds)) {
            return null;
        }

        $players = $result->players()
            ->where('is_active', true)
            ->with('tokenAdjustments')
            ->get();
        $byId = $players->keyBy('id');
        if (count(array_diff($requested, $byId->keys()->map(fn ($id) => (int) $id)->all())) > 0) {
            return null;
        }

        $first = $byId->get($requested[0]);
        $score = $this->score($result, $first);
        if (
            $score['effective_tokens'] <= 0
            || $score['effective_tokens'] < (int) $result->minimum_tokens_for_placement
        ) {
            return null;
        }
        $group = $players->filter(fn (OpenPlayResultPlayer $player) => $this->sameScore($score, $this->score($result, $player))
        )->values();

        $groupIds = $group->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($groupIds);
        $requestedIds = $requested;
        sort($requestedIds);

        return count($group) > 1 && $groupIds === $requestedIds
            ? collect($requested)->map(fn (int $id) => $byId->get($id))
            : null;
    }

    private function score(OpenPlayResult $result, OpenPlayResultPlayer $player): array
    {
        return [
            'effective_tokens' => ((int) $player->wins * (int) $result->tokens_per_win)
                + (int) $player->tokenAdjustments->sum('delta'),
            'player' => $player,
        ];
    }

    private function sameScore(array $left, array $right): bool
    {
        return $left['effective_tokens'] === $right['effective_tokens']
            && (int) $left['player']->wins === (int) $right['player']->wins
            && (int) $left['player']->losses === (int) $right['player']->losses;
    }

    private function hasCompleteTieDecision(array $group): bool
    {
        $orders = [];
        foreach ($group as $row) {
            $player = $row['player'];
            if (
                $player->manual_tie_order === null
                || trim((string) $player->tie_decision_reason) === ''
            ) {
                return false;
            }
            $orders[] = (int) $player->manual_tie_order;
        }

        return count(array_unique($orders)) === count($group);
    }
}
