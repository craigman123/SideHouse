<?php

namespace App\Services;

use App\Models\CourtBlock;
use App\Models\MembershipProfile;
use App\Models\MembershipSkillLevelHistory;
use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use App\Models\OpenPlayResultRevision;
use App\Models\OpenPlayResultTokenAdjustment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OpenPlayResultService
{
    private const MAX_RESULT_STAT = 999;

    private const MAX_TOKEN_ADJUSTMENT = 999;

    private const TIMEZONE = 'Asia/Manila';

    public function __construct(
        private readonly OpenPlayResultAuthorization $authorization,
        private readonly OpenPlayPlacementService $placementService,
        private readonly MembershipSkillLevelService $skillLevelService,
    ) {}

    public function createFromBlock(CourtBlock $block, User $actor): OpenPlayResult
    {
        $this->authorization->assertCanWrite($actor);

        return DB::transaction(function () use ($block) {
            $lockedBlock = CourtBlock::query()->with('court')->lockForUpdate()->findOrFail($block->getKey());
            if ($lockedBlock->type !== 'open_play') {
                throw ValidationException::withMessages(['open_play' => 'Results can only be created for an open play.']);
            }

            $existing = OpenPlayResult::query()
                ->where('court_block_id', $lockedBlock->getKey())
                ->first();
            if ($existing) {
                return $existing->load(['players.tokenAdjustments']);
            }

            $settings = $this->settingsSnapshot();
            $result = OpenPlayResult::query()->create([
                'court_block_id' => $lockedBlock->getKey(),
                'open_play_title' => $lockedBlock->title,
                'open_play_date' => $lockedBlock->block_date->toDateString(),
                'start_time' => $lockedBlock->start_time,
                'end_time' => $lockedBlock->end_time,
                'court_label' => $lockedBlock->court_id === null
                    ? 'Any court'
                    : ($lockedBlock->court?->name ?? 'Any court'),
                'tokens_per_win' => $settings['tokens_per_win'],
                'podiums_per_level' => $settings['podiums_per_level'],
                'minimum_tokens_for_placement' => $settings['minimum_tokens_for_placement'],
                'status' => 'draft',
            ]);

            $bookings = app(OpenPlayAvailability::class)->participantBookings($lockedBlock);
            $seenUsers = [];

            foreach ($bookings as $booking) {
                if ($booking->user_id !== null) {
                    $userId = (int) $booking->user_id;
                    if (isset($seenUsers[$userId])) {
                        continue;
                    }
                    $seenUsers[$userId] = true;
                }

                $profile = $booking->user_id === null
                    ? null
                    : MembershipProfile::query()->where('user_id', $booking->user_id)->first();

                $result->players()->create([
                    'booking_id' => $booking->getKey(),
                    'user_id' => $booking->user_id,
                    'membership_profile_id' => $profile?->getKey(),
                    'player_type' => $booking->user_id === null ? 'guest' : 'account',
                    'display_name' => $booking->customer_name ?: 'Player',
                    'payment_status' => (string) $booking->status,
                    'is_active' => true,
                    'is_member_at_entry' => $profile !== null,
                ]);
            }

            return $result->load(['players.tokenAdjustments']);
        });
    }

    public function previewFromBlock(CourtBlock $block, User $actor): array
    {
        $this->authorization->assertCanRead($actor);
        $block = CourtBlock::query()->with('court')->findOrFail($block->getKey());
        if ($block->type !== 'open_play') {
            throw ValidationException::withMessages(['open_play' => 'Results are only available for open plays.']);
        }

        $bookings = app(OpenPlayAvailability::class)->participantBookings($block);
        $userIds = $bookings->pluck('user_id')->filter()->unique()->values();
        $profiles = MembershipProfile::query()
            ->whereIn('user_id', $userIds)
            ->get()
            ->keyBy(fn (MembershipProfile $profile) => (int) $profile->user_id);
        $players = [];
        $seenUsers = [];

        foreach ($bookings as $booking) {
            $userId = $booking->user_id === null ? null : (int) $booking->user_id;
            if ($userId !== null) {
                if (isset($seenUsers[$userId])) {
                    continue;
                }
                $seenUsers[$userId] = true;
            }

            $profile = $userId === null ? null : $profiles->get($userId);
            $players[] = [
                'preview_key' => $userId === null ? 'booking:'.$booking->getKey() : 'user:'.$userId,
                'booking_id' => (int) $booking->getKey(),
                'user_id' => $userId,
                'membership_profile_id' => $profile?->getKey(),
                'player_type' => $userId === null ? 'guest' : 'account',
                'display_name' => (string) ($booking->customer_name ?: 'Player'),
                'payment_status' => (string) $booking->status,
                'is_active' => true,
                'is_member_at_entry' => $profile !== null,
                'wins' => 0,
                'losses' => 0,
                'effective_tokens' => 0,
                'placement' => null,
                'manual_tie_order' => null,
                'tie_decision_reason' => null,
                'adjustments' => [],
                'skill_level' => $profile?->skill_level,
                'podium_progress' => $profile?->podium_progress,
            ];
        }

        return [
            'id' => null,
            'court_block_id' => $block->getKey(),
            'open_play_title' => (string) $block->title,
            'open_play_date' => $block->block_date->toDateString(),
            'start_time' => substr((string) $block->start_time, 0, 5),
            'end_time' => substr((string) $block->end_time, 0, 5),
            'court_label' => $block->court_id === null ? 'Any court' : ($block->court?->name ?? 'Any court'),
            ...$this->settingsSnapshot(),
            'status' => 'draft',
            'finalized_at' => null,
            'needs_manual_review' => false,
            'server_now' => now(self::TIMEZONE)->toIso8601String(),
            'level_order' => array_keys(config('membership.skill_levels', [])),
            'live_standings' => ['players' => [], 'unresolved_ties' => []],
            'players' => $players,
        ];
    }

    public function addRegisteredPlayer(
        OpenPlayResult $result,
        User $player,
        User $actor,
    ): OpenPlayResultPlayer {
        $effectiveRole = $this->authorization->assertCanWrite($actor);
        if ($player->role !== 'user') {
            throw ValidationException::withMessages(['player' => 'Only registered members can be added from search.']);
        }

        return DB::transaction(function () use ($result, $player, $effectiveRole) {
            $locked = $this->lockDraft($result);
            $this->assertStaffCanAddPlayer($locked, $effectiveRole);
            $this->clearTieDecisions($locked);
            $profileId = $player->membershipProfile()->value('id');
            if ($profileId === null) {
                throw ValidationException::withMessages(['player' => 'Only registered members can be added from search.']);
            }
            $playerEmail = $this->normalizeEmail($player->email);
            $alreadyInRoster = $locked->players()
                ->where(function ($query) use ($player, $playerEmail) {
                    $query->where('user_id', $player->user_id);
                    if ($playerEmail !== null) {
                        $query->orWhereRaw('LOWER(TRIM(guest_email)) = ?', [$playerEmail])
                            ->orWhereHas('user', fn ($users) => $users
                                    ->whereRaw('LOWER(TRIM(email)) = ?', [$playerEmail]))
                                ->orWhereHas('booking', fn ($bookings) => $bookings
                                    ->whereRaw('LOWER(TRIM(email)) = ?', [$playerEmail]));
                    }
                })
                ->exists();
            if ($alreadyInRoster) {
                throw ValidationException::withMessages([
                    'player' => 'This member is already in this open play.',
                ]);
            }

            return $locked->players()->create([
                'user_id' => $player->user_id,
                'membership_profile_id' => $profileId,
                'player_type' => 'account',
                'display_name' => $player->name,
                'is_active' => true,
                'is_member_at_entry' => $profileId !== null,
            ]);
        });
    }

    public function addGuest(
        OpenPlayResult $result,
        string $name,
        string $email,
        ?string $phone,
        User $actor,
    ): OpenPlayResultPlayer
    {
        $effectiveRole = $this->authorization->assertCanWrite($actor);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['name' => 'A guest name of 1 to 100 characters is required.']);
        }
        if ($this->nameLooksLikeEmail($name)) {
            throw ValidationException::withMessages(['name' => 'Enter the guest name, not an email address.']);
        }
        $email = trim($email);
        $phone = $phone === null ? null : trim($phone);
        $phone = $phone === '' ? null : $phone;

        return $this->translateGuestEmailUniqueViolation(fn () => DB::transaction(function () use (
            $result,
            $name,
            $email,
            $phone,
            $effectiveRole,
        ) {
            $locked = $this->lockDraft($result);
            $this->assertStaffCanAddPlayer($locked, $effectiveRole);
            $this->assertGuestEmailCanBeAdded($locked, $email);
            $this->clearTieDecisions($locked);

            return $locked->players()->create([
                'player_type' => 'guest',
                'display_name' => $name,
                'guest_email' => $email,
                'guest_phone' => $phone,
                'is_active' => true,
            ]);
        }));
    }

    public function saveDraft(OpenPlayResult $result, array $players, User $actor): OpenPlayResult
    {
        $effectiveRole = $this->authorization->assertCanWrite($actor);

        return $this->translateGuestEmailUniqueViolation(fn () => DB::transaction(function () use ($result, $players, $effectiveRole) {
            $locked = $this->lockDraft($result);
            $existingIds = $locked->players()->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $containsNewPlayer = collect($players)->contains(fn ($entry) => is_array($entry)
                && isset($entry['id'])
                && is_numeric($entry['id'])
                && ! in_array((int) $entry['id'], $existingIds, true));
            if ($containsNewPlayer) {
                $this->assertStaffCanAddPlayer($locked, $effectiveRole);
            }
            $changed = $this->applyPlayerEntries($locked, $players, false, null, null);

            if ($changed) {
                $this->clearTieDecisions($locked);
            }

            return $locked->refresh()->load(['players.tokenAdjustments']);
        }));
    }

    public function adjustTokens(
        OpenPlayResult $result,
        OpenPlayResultPlayer $player,
        int $delta,
        string $reason,
        User $actor,
    ): OpenPlayResultTokenAdjustment {
        $this->authorization->assertCanWrite($actor);
        $reason = $this->skillLevelService->validateReason($reason);
        $this->validateAdjustment($delta);

        return DB::transaction(function () use ($result, $player, $delta, $reason, $actor) {
            $locked = $this->lockDraft($result);
            $lockedPlayer = $locked->players()->lockForUpdate()->find($player->getKey());
            if (! $lockedPlayer) {
                throw new ModelNotFoundException('The player does not belong to this open-play result.');
            }

            $adjustment = $lockedPlayer->tokenAdjustments()->create([
                'delta' => $delta,
                'reason' => $reason,
                'created_by_user_id' => $actor->user_id,
            ]);
            $this->clearTieDecisions($locked);

            return $adjustment;
        });
    }

    public function resolveTie(
        OpenPlayResult $result,
        array $orderedPlayerIds,
        string $reason,
        User $actor,
    ): array {
        $this->authorization->assertCanWrite($actor);
        $reason = $this->skillLevelService->validateReason($reason);

        return DB::transaction(function () use ($result, $orderedPlayerIds, $reason, $actor) {
            $locked = $this->lockDraft($result);
            $group = $this->placementService->findTieGroup($locked, $orderedPlayerIds);
            if (! $group) {
                throw ValidationException::withMessages([
                    'player_ids' => 'Choose every player in one tied score group, with no duplicates.',
                ]);
            }

            foreach ($group->values() as $index => $player) {
                $player->update([
                    'manual_tie_order' => $index + 1,
                    'tie_decision_reason' => $reason,
                    'tie_decided_by_user_id' => $actor->user_id,
                    'tie_decided_at' => now(),
                ]);
            }

            return $this->placementService->calculate($locked->refresh());
        });
    }

    public function finalize(OpenPlayResult $result, User $actor): OpenPlayResult
    {
        $this->authorization->assertCanWrite($actor);

        return DB::transaction(function () use ($result, $actor) {
            $locked = OpenPlayResult::query()->lockForUpdate()->findOrFail($result->getKey());
            if ($locked->status === 'finalized') {
                return $locked->load(['players.tokenAdjustments']);
            }
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['result' => 'This result cannot be finalized.']);
            }

            $this->assertPlayEnded($locked);
            $calculation = $this->placementService->calculate($locked);
            $this->assertTiesResolved($calculation);

            $this->persistPlacements($locked, $calculation);
            foreach ($locked->players()
                ->where('is_active', true)
                ->where('is_member_at_entry', true)
                ->whereNotNull('membership_profile_id')
                ->with('membershipProfile')
                ->get() as $player) {
                $this->applyPromotion($locked, $player, $actor, 'finalize');
            }

            $locked->update([
                'status' => 'finalized',
                'finalized_at' => CarbonImmutable::now(self::TIMEZONE),
                'finalized_by_user_id' => $actor->user_id,
            ]);

            return $locked->refresh()->load(['players.tokenAdjustments']);
        });
    }

    public function correct(
        OpenPlayResult $result,
        array $players,
        string $reason,
        User $actor,
        array $adjustments = [],
    ): OpenPlayResultRevision {
        $this->authorization->assertCanWrite($actor, true);
        $reason = $this->skillLevelService->validateReason($reason);

        return $this->translateGuestEmailUniqueViolation(fn () => DB::transaction(function () use ($result, $players, $reason, $actor, $adjustments) {
            $locked = OpenPlayResult::query()->lockForUpdate()->findOrFail($result->getKey());
            if ($locked->status !== 'finalized') {
                throw ValidationException::withMessages(['result' => 'Only finalized results can be corrected.']);
            }

            $before = $this->snapshot($locked);
            $revisionNumber = (int) $locked->revisions()->max('revision_number') + 1;
            $changed = $this->applyPlayerEntries($locked, $players, true, $reason, $actor);

            foreach ($adjustments as $adjustment) {
                $player = $locked->players()->find((int) ($adjustment['player_id'] ?? 0));
                if (! $player) {
                    throw ValidationException::withMessages(['adjustments' => 'An adjustment player is not in this result.']);
                }
                $delta = $adjustment['delta'] ?? null;
                if (! is_int($delta)) {
                    throw ValidationException::withMessages(['adjustments' => 'Token adjustments must be integers.']);
                }
                $this->validateAdjustment($delta);
                $adjustmentReason = $this->skillLevelService->validateReason((string) ($adjustment['reason'] ?? ''));
                $player->tokenAdjustments()->create([
                    'delta' => $delta,
                    'reason' => $adjustmentReason,
                    'created_by_user_id' => $actor->user_id,
                ]);
            }

            if ($changed || $adjustments !== []) {
                $this->clearTieDecisions($locked);
                $this->applyCorrectionTieOrders($locked, $players, $reason, $actor);
            }

            $calculation = $this->placementService->calculate($locked);
            $this->assertTiesResolved($calculation);

            $reviewProfiles = $this->reversePriorPromotions($locked, $actor, $revisionNumber);
            $this->persistPlacements($locked, $calculation);

            foreach ($locked->players()
                ->where('is_active', true)
                ->where('is_member_at_entry', true)
                ->whereNotNull('membership_profile_id')
                ->with('membershipProfile')
                ->get() as $player) {
                if (isset($reviewProfiles[(int) $player->membership_profile_id])) {
                    continue;
                }
                $this->applyPromotion($locked, $player, $actor, 'revision-'.$revisionNumber);
            }

            $after = $this->snapshot($locked->refresh());
            $hasManualReview = $locked->players()->where('needs_manual_review', true)->exists();

            return $locked->revisions()->create([
                'revision_number' => $revisionNumber,
                'reason' => $reason,
                'before_snapshot' => $before,
                'after_snapshot' => $after,
                'needs_manual_review' => $hasManualReview,
                'revised_by_user_id' => $actor->user_id,
            ]);
        }));
    }

    private function settingsSnapshot(): array
    {
        $tokensPerWin = config('open_play_ranks.tokens_per_win');
        $podiumsPerLevel = config('open_play_ranks.podiums_per_level');
        $minimumTokens = config('open_play_ranks.minimum_tokens_for_placement');

        if (! is_int($tokensPerWin) || $tokensPerWin < 1 || $tokensPerWin > 100) {
            throw new \LogicException('open_play_ranks.tokens_per_win must be an integer between 1 and 100.');
        }
        if (! is_int($podiumsPerLevel) || $podiumsPerLevel < 1 || $podiumsPerLevel > 100) {
            throw new \LogicException('open_play_ranks.podiums_per_level must be an integer between 1 and 100.');
        }
        if (! is_int($minimumTokens) || $minimumTokens < 0 || $minimumTokens > 100000) {
            throw new \LogicException('open_play_ranks.minimum_tokens_for_placement must be a non-negative integer.');
        }

        return [
            'tokens_per_win' => $tokensPerWin,
            'podiums_per_level' => $podiumsPerLevel,
            'minimum_tokens_for_placement' => $minimumTokens,
        ];
    }

    private function lockDraft(OpenPlayResult $result): OpenPlayResult
    {
        $locked = OpenPlayResult::query()->lockForUpdate()->findOrFail($result->getKey());
        if ($locked->status !== 'draft') {
            throw ValidationException::withMessages(['result' => 'This result is no longer a draft.']);
        }

        return $locked;
    }

    private function assertStaffCanAddPlayer(OpenPlayResult $result, string $effectiveRole): void
    {
        if ($effectiveRole !== 'staff') {
            return;
        }

        $cutoffMinutes = config('open_play_ranks.staff_add_cutoff_minutes');
        if (! is_int($cutoffMinutes) || $cutoffMinutes < 0 || $cutoffMinutes > 1440) {
            throw new \LogicException('open_play_ranks.staff_add_cutoff_minutes must be an integer from 0 to 1440.');
        }

        $start = CarbonImmutable::parse(
            $result->open_play_date->toDateString().' '.substr((string) $result->start_time, 0, 8),
            self::TIMEZONE,
        );
        if (CarbonImmutable::now(self::TIMEZONE)->greaterThanOrEqualTo($start->subMinutes($cutoffMinutes))) {
            throw new AuthorizationException(
                'Adding players is closed to staff starting '.$cutoffMinutes
                .' minutes before the open play start ('.$start->format('g:i A').').',
            );
        }
    }

    private function applyPlayerEntries(
        OpenPlayResult $result,
        array $entries,
        bool $allowTieOrders,
        ?string $tieReason,
        ?User $actor,
    ): bool {
        if (count($entries) > 200) {
            throw ValidationException::withMessages(['players' => 'An open play can include at most 200 players.']);
        }

        $entriesById = [];
        $entryIndexesById = [];
        foreach ($entries as $entryIndex => $entry) {
            if (! is_array($entry) || ! isset($entry['id']) || ! is_numeric($entry['id'])) {
                throw ValidationException::withMessages(['players' => 'Each player entry must include a valid id.']);
            }
            $id = (int) $entry['id'];
            if (isset($entriesById[$id])) {
                throw ValidationException::withMessages(['players' => 'A player may only appear once.']);
            }
            foreach (['wins', 'losses'] as $field) {
                if (! isset($entry[$field]) || ! is_int($entry[$field]) || $entry[$field] < 0 || $entry[$field] > self::MAX_RESULT_STAT) {
                    throw ValidationException::withMessages([
                        "players.{$field}" => ucfirst($field).' must be an integer from 0 to '.self::MAX_RESULT_STAT.'.',
                    ]);
                }
            }
            if (array_key_exists('display_name', $entry)) {
                $name = trim((string) $entry['display_name']);
                if ($name === '' || mb_strlen($name) > 100) {
                    throw ValidationException::withMessages([
                        "players.{$entryIndex}.display_name" => 'Name is required and must be 100 characters or fewer.',
                    ]);
                }
                $entry['display_name'] = $name;
            }
            foreach (['guest_email', 'guest_phone'] as $contactField) {
                if (array_key_exists($contactField, $entry)) {
                    $value = $entry[$contactField] === null ? null : trim((string) $entry[$contactField]);
                    $entry[$contactField] = $value === '' ? null : $value;
                }
            }
            $entriesById[$id] = $entry;
            $entryIndexesById[$id] = $entryIndex;
        }

        $existing = $result->players()->with(['user', 'booking'])->lockForUpdate()->get()->keyBy('id');
        if (count(array_diff(array_keys($entriesById), $existing->keys()->map(fn ($id) => (int) $id)->all())) > 0) {
            throw ValidationException::withMessages(['players' => 'A player does not belong to this result.']);
        }

        $contactErrors = [];
        $contactLockClosed = $this->guestContactWindowClosed($result);
        foreach ($entriesById as $playerId => $entry) {
            $entryIndex = $entryIndexesById[$playerId];
            $player = $existing->get((int) $playerId);
            foreach (['guest_email', 'guest_phone'] as $contactField) {
                if (! array_key_exists($contactField, $entry)) {
                    continue;
                }
                if ($player->player_type !== 'guest') {
                    $contactErrors["players.{$entryIndex}.{$contactField}"] =
                        'Contact details are only available for guest entries.';
                    continue;
                }
                if ($contactLockClosed
                    && $entry[$contactField] !== $player->{$contactField}) {
                    $label = $contactField === 'guest_email' ? 'email' : 'phone';
                    $contactErrors["players.{$entryIndex}.{$contactField}"] =
                        'Guest '.$label.' is locked '.$this->guestContactCutoffLabel()
                        .' before the start ('.$this->guestContactStartTime($result).').';
                }
            }
        }
        if ($contactErrors !== []) {
            throw ValidationException::withMessages($contactErrors);
        }

        $this->assertRosterIdentitiesAreUnique($existing, $entriesById, $entryIndexesById);

        $changed = false;
        foreach ($existing as $id => $player) {
            $entry = $entriesById[(int) $id] ?? null;
            $active = $entry === null
                ? (bool) $player->is_active
                : (bool) ($entry['active'] ?? $player->is_active);
            $wins = $entry === null ? (int) $player->wins : (int) $entry['wins'];
            $losses = $entry === null ? (int) $player->losses : (int) $entry['losses'];
            $displayName = $entry !== null && array_key_exists('display_name', $entry)
                ? $entry['display_name']
                : $player->display_name;
            $guestEmail = $entry !== null && array_key_exists('guest_email', $entry)
                ? $entry['guest_email']
                : $player->guest_email;
            $guestPhone = $entry !== null && array_key_exists('guest_phone', $entry)
                ? $entry['guest_phone']
                : $player->guest_phone;
            $changed = $changed
                || (bool) $player->is_active !== $active
                || (int) $player->wins !== $wins
                || (int) $player->losses !== $losses
                || $player->display_name !== $displayName
                || $player->guest_email !== $guestEmail
                || $player->guest_phone !== $guestPhone;

            $player->update([
                'is_active' => $active,
                'wins' => $wins,
                'losses' => $losses,
                'display_name' => $displayName,
                'guest_email' => $guestEmail,
                'guest_phone' => $guestPhone,
            ]);

            if ($allowTieOrders && $entry !== null && array_key_exists('tie_order', $entry)) {
                $tieOrder = $entry['tie_order'];
                if (! is_int($tieOrder) || $tieOrder < 1 || $tieOrder > 200 || ! $actor || ! $tieReason) {
                    throw ValidationException::withMessages(['players.tie_order' => 'A valid tie order is required.']);
                }
                $player->update([
                    'manual_tie_order' => $tieOrder,
                    'tie_decision_reason' => $tieReason,
                    'tie_decided_by_user_id' => $actor->user_id,
                    'tie_decided_at' => now(),
                ]);
            }
        }

        return $changed;
    }

    private function guestContactWindowClosed(OpenPlayResult $result): bool
    {
        $cutoffMinutes = config('open_play_ranks.guest_contact_cutoff_minutes');
        if (! is_int($cutoffMinutes) || $cutoffMinutes < 0 || $cutoffMinutes > 1440) {
            throw new \LogicException('open_play_ranks.guest_contact_cutoff_minutes must be an integer from 0 to 1440.');
        }

        $start = CarbonImmutable::parse(
            $result->open_play_date->toDateString().' '.substr((string) $result->start_time, 0, 8),
            self::TIMEZONE,
        );

        return CarbonImmutable::now(self::TIMEZONE)->greaterThanOrEqualTo($start->subMinutes($cutoffMinutes));
    }

    private function translateGuestEmailUniqueViolation(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (QueryException $exception) {
            if (! str_contains(
                $exception->getMessage(),
                'open_play_result_players_result_guest_email_unique',
            )) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'email' => 'This email is already in this open play.',
            ]);
        }
    }

    private function assertGuestEmailCanBeAdded(OpenPlayResult $result, string $email): void
    {
        $normalizedEmail = $this->normalizeEmail($email);
        $matchesRoster = $result->players()
            ->where(function ($query) use ($normalizedEmail) {
                $query->whereRaw('LOWER(TRIM(guest_email)) = ?', [$normalizedEmail])
                    ->orWhereHas('user', fn ($users) => $users
                        ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail]))
                    ->orWhereHas('booking', fn ($bookings) => $bookings
                        ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail]));
            })
            ->exists();

        if ($matchesRoster) {
            throw ValidationException::withMessages([
                'email' => 'This email is already in this open play.',
            ]);
        }

        if (User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])->exists()) {
            throw ValidationException::withMessages([
                'email' => 'This email belongs to a registered account. Add them as a member.',
            ]);
        }
    }

    private function assertRosterIdentitiesAreUnique($players, array $entriesById, array $entryIndexesById): void
    {
        $accountEmails = [];
        $guestEmails = [];
        $userIds = [];
        $guestEntries = [];

        foreach ($players as $id => $player) {
            $entry = $entriesById[(int) $id] ?? [];
            $displayName = array_key_exists('display_name', $entry)
                ? (string) $entry['display_name']
                : (string) $player->display_name;
            $email = $player->player_type === 'guest'
                ? (array_key_exists('guest_email', $entry)
                    ? $entry['guest_email'] ?? $this->normalizeEmail($player->booking?->email)
                    : ($player->guest_email ?? $this->normalizeEmail($player->booking?->email)))
                : $this->normalizeEmail($player->user?->email);

            if ($player->player_type === 'guest') {
                if ($this->nameLooksLikeEmail($displayName)) {
                    throw ValidationException::withMessages([
                        $this->playerErrorKey((int) $id, $entryIndexesById, 'display_name')
                            => 'Enter the guest name, not an email address.',
                    ]);
                }
                if ($email !== null) {
                    $normalizedEmail = $this->normalizeEmail((string) $email);
                    if (isset($guestEmails[$normalizedEmail])) {
                        throw ValidationException::withMessages([
                            $this->playerErrorKey((int) $id, $entryIndexesById, 'guest_email')
                                => 'This email is already in this open play.',
                        ]);
                    }
                    $guestEmails[$normalizedEmail] = (int) $id;
                    $guestEntries[(int) $id] = $normalizedEmail;
                }
                continue;
            }

            if ($player->user_id !== null) {
                $userId = (int) $player->user_id;
                if (isset($userIds[$userId])) {
                    throw ValidationException::withMessages([
                        'players' => 'This member is already in this open play.',
                    ]);
                }
                $userIds[$userId] = (int) $id;
            }
            if ($email !== null) {
                if (isset($accountEmails[$email])) {
                    throw ValidationException::withMessages([
                        'players' => 'This email is already in this open play.',
                    ]);
                }
                $accountEmails[$email] = (int) $id;
            }
        }

        foreach ($guestEntries as $id => $email) {
            if (isset($accountEmails[$email])) {
                throw ValidationException::withMessages([
                    $this->playerErrorKey($id, $entryIndexesById, 'guest_email')
                        => 'This email is already in this open play.',
                ]);
            }

            if (User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists()) {
                throw ValidationException::withMessages([
                    $this->playerErrorKey($id, $entryIndexesById, 'guest_email')
                        => 'This email belongs to a registered account. Add them as a member.',
                ]);
            }
        }

    }

    private function playerErrorKey(int $playerId, array $entryIndexesById, string $field): string
    {
        return isset($entryIndexesById[$playerId])
            ? 'players.'.$entryIndexesById[$playerId].'.'.$field
            : 'players';
    }

    private function normalizeEmail(?string $email): ?string
    {
        $normalized = mb_strtolower(trim((string) $email));
        return $normalized === '' ? null : $normalized;
    }

    private function nameLooksLikeEmail(string $name): bool
    {
        return filter_var(trim($name), FILTER_VALIDATE_EMAIL) !== false;
    }

    private function guestContactCutoffLabel(): string
    {
        $minutes = (int) config('open_play_ranks.guest_contact_cutoff_minutes');
        return $minutes % 60 === 0
            ? ($minutes / 60).' hour'.($minutes === 60 ? '' : 's')
            : $minutes.' minutes';
    }

    private function guestContactStartTime(OpenPlayResult $result): string
    {
        return CarbonImmutable::parse(
            $result->open_play_date->toDateString().' '.substr((string) $result->start_time, 0, 8),
            self::TIMEZONE,
        )->format('g:i A');
    }

    private function clearTieDecisions(OpenPlayResult $result): void
    {
        $result->players()->update([
            'manual_tie_order' => null,
            'tie_decision_reason' => null,
            'tie_decided_by_user_id' => null,
            'tie_decided_at' => null,
        ]);
    }

    private function applyCorrectionTieOrders(
        OpenPlayResult $result,
        array $entries,
        string $reason,
        User $actor,
    ): void {
        foreach ($entries as $entry) {
            if (! array_key_exists('tie_order', $entry)) {
                continue;
            }
            $player = $result->players()->find((int) $entry['id']);
            $tieOrder = $entry['tie_order'];
            if (! $player || ! is_int($tieOrder) || $tieOrder < 1 || $tieOrder > 200) {
                throw ValidationException::withMessages(['players.tie_order' => 'A valid tie order is required.']);
            }
            $player->update([
                'manual_tie_order' => $tieOrder,
                'tie_decision_reason' => $reason,
                'tie_decided_by_user_id' => $actor->user_id,
                'tie_decided_at' => now(),
            ]);
        }
    }

    private function validateAdjustment(int $delta): void
    {
        if ($delta === 0 || abs($delta) > self::MAX_TOKEN_ADJUSTMENT) {
            throw ValidationException::withMessages([
                'delta' => 'A token adjustment must be from -'.self::MAX_TOKEN_ADJUSTMENT.' to '.self::MAX_TOKEN_ADJUSTMENT.', excluding 0.',
            ]);
        }
    }

    private function assertTiesResolved(array $calculation): void
    {
        if ($calculation['unresolved_ties'] !== []) {
            throw ValidationException::withMessages([
                'ties' => 'Resolve every tie that affects a podium place before finalizing.',
            ]);
        }
    }

    private function assertPlayEnded(OpenPlayResult $result): void
    {
        $date = $result->open_play_date->toDateString();
        $start = CarbonImmutable::parse($date.' '.substr((string) $result->start_time, 0, 8), self::TIMEZONE);
        $end = CarbonImmutable::parse($date.' '.substr((string) $result->end_time, 0, 8), self::TIMEZONE);
        if ($end->lessThanOrEqualTo($start)) {
            $end = $end->addDay();
        }

        if (CarbonImmutable::now(self::TIMEZONE)->lessThanOrEqualTo($end)) {
            throw ValidationException::withMessages(['result' => 'An open play can only be finalized after its end time.']);
        }
    }

    private function persistPlacements(OpenPlayResult $result, array $calculation): void
    {
        foreach ($result->players()->get() as $player) {
            $score = $calculation['players'][(int) $player->id] ?? null;
            $player->update([
                'effective_tokens' => $player->is_active ? ($score['effective_tokens'] ?? 0) : null,
                'placement' => $player->is_active ? ($score['placement'] ?? null) : null,
            ]);
        }
    }

    private function applyPromotion(
        OpenPlayResult $result,
        OpenPlayResultPlayer $player,
        User $actor,
        string $effectSuffix,
    ): void {
        $profile = MembershipProfile::query()
            ->lockForUpdate()
            ->find($player->membership_profile_id);
        if (! $profile) {
            $player->update([
                'level_before' => null,
                'level_after' => null,
                'podium_progress_before' => null,
                'podium_progress_after' => null,
                'history_cursor_after' => null,
            ]);

            return;
        }

        $fromLevel = (string) $profile->skill_level;
        $fromProgress = (int) $profile->podium_progress;
        $toLevel = $fromLevel;
        $toProgress = $fromProgress;
        $place = (int) $player->placement;
        $levels = array_keys(config('membership.skill_levels', []));
        $levelIndex = array_search($fromLevel, $levels, true);

        if ($place >= 1 && $place <= 3) {
            if ($levelIndex === false) {
                $player->update(['needs_manual_review' => true]);
            } elseif ($fromLevel !== 'competitive') {
                $toProgress++;
                if ($toProgress >= (int) $result->podiums_per_level) {
                    $toLevel = $levels[$levelIndex + 1] ?? $fromLevel;
                    $toProgress = 0;
                }
            } else {
                $toProgress = 0;
            }
        }

        if ($toLevel !== $fromLevel || $toProgress !== $fromProgress) {
            $profile->update([
                'skill_level' => $toLevel,
                'podium_progress' => $toProgress,
            ]);
        }

        if ($toLevel !== $fromLevel) {
            $this->skillLevelService->recordTransition(
                $profile,
                $result,
                $actor,
                $fromLevel,
                $toLevel,
                "Open play podium {$place}: {$result->open_play_title} ({$result->open_play_date->toDateString()}).",
                'promotion',
                "open-play:{$result->id}:{$effectSuffix}:profile:{$profile->id}",
            );
        }

        $player->update([
            'level_before' => $fromLevel,
            'level_after' => $toLevel,
            'podium_progress_before' => $fromProgress,
            'podium_progress_after' => $toProgress,
            'history_cursor_after' => (int) ($profile->skillLevelHistory()->max('id') ?? 0),
        ]);
    }

    private function reversePriorPromotions(OpenPlayResult $result, User $actor, int $revisionNumber): array
    {
        $needsReview = [];
        $historyService = MembershipSkillLevelHistory::query();

        foreach ($result->players()->whereNotNull('membership_profile_id')->get() as $player) {
            if ($player->level_after === null || $player->podium_progress_after === null) {
                continue;
            }

            $profile = MembershipProfile::query()->lockForUpdate()->find($player->membership_profile_id);
            if (! $profile) {
                continue;
            }

            $historyCursor = (int) ($player->history_cursor_after ?? 0);
            $hasLaterHistory = (clone $historyService)
                ->where('membership_profile_id', $profile->id)
                ->where('id', '>', $historyCursor)
                ->exists();
            $canRestore = (string) $profile->skill_level === (string) $player->level_after
                && (int) $profile->podium_progress === (int) $player->podium_progress_after
                && ! $hasLaterHistory;

            if (! $canRestore) {
                $player->update(['needs_manual_review' => true]);
                $needsReview[(int) $profile->id] = true;

                continue;
            }

            $fromLevel = (string) $profile->skill_level;
            $toLevel = (string) $player->level_before;
            $fromProgress = (int) $profile->podium_progress;
            $toProgress = (int) $player->podium_progress_before;
            $profile->update([
                'skill_level' => $toLevel,
                'podium_progress' => $toProgress,
            ]);

            if ($fromLevel !== $toLevel) {
                $this->skillLevelService->recordTransition(
                    $profile,
                    $result,
                    $actor,
                    $fromLevel,
                    $toLevel,
                    "Correction #{$revisionNumber} reversed an earlier open-play result effect.",
                    'correction',
                    "open-play:{$result->id}:revision:{$revisionNumber}:reversal:profile:{$profile->id}",
                );
            }

            $player->update([
                'level_before' => $toLevel,
                'level_after' => $toLevel,
                'podium_progress_before' => $toProgress,
                'podium_progress_after' => $toProgress,
                'history_cursor_after' => (int) ($profile->skillLevelHistory()->max('id') ?? 0),
            ]);
        }

        return $needsReview;
    }

    private function snapshot(OpenPlayResult $result): array
    {
        return [
            'players' => $result->players()
                ->with('tokenAdjustments')
                ->orderBy('id')
                ->get()
                ->map(fn (OpenPlayResultPlayer $player) => [
                    'id' => (int) $player->id,
                    'user_id' => $player->user_id === null ? null : (int) $player->user_id,
                    'display_name' => $player->display_name,
                    'player_type' => $player->player_type,
                    'is_active' => (bool) $player->is_active,
                    'is_member_at_entry' => (bool) $player->is_member_at_entry,
                    'wins' => (int) $player->wins,
                    'losses' => (int) $player->losses,
                    'effective_tokens' => $player->effective_tokens === null ? null : (int) $player->effective_tokens,
                    'placement' => $player->placement === null ? null : (int) $player->placement,
                    'manual_tie_order' => $player->manual_tie_order === null
                        ? null
                        : (int) $player->manual_tie_order,
                    'tie_decision_reason' => $player->tie_decision_reason,
                    'tie_decided_by_user_id' => $player->tie_decided_by_user_id === null
                        ? null
                        : (int) $player->tie_decided_by_user_id,
                    'level_before' => $player->level_before,
                    'level_after' => $player->level_after,
                    'podium_progress_before' => $player->podium_progress_before,
                    'podium_progress_after' => $player->podium_progress_after,
                    'needs_manual_review' => (bool) $player->needs_manual_review,
                    'adjustments' => $player->tokenAdjustments->map(fn (OpenPlayResultTokenAdjustment $adjustment) => [
                        'delta' => (int) $adjustment->delta,
                        'reason' => $adjustment->reason,
                        'created_by_user_id' => $adjustment->created_by_user_id === null
                            ? null
                            : (int) $adjustment->created_by_user_id,
                    ])->all(),
                ])->all(),
        ];
    }
}
