<?php

namespace App\Services;

use App\Exceptions\DuplicateOpenPlayBookingException;
use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\CourtBlock;
use App\Models\OpenPlayResult;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;

class OpenPlayAvailability
{
    public const ALREADY_BOOKED_MESSAGE = "You've already booked this open play session.";

    /**
     * Statuses that free a player to book the same open play session again.
     */
    private const INACTIVE_BOOKING_STATUSES = ['cancelled', 'expired', 'refunded'];

    public static function normalizeEmail(?string $email): ?string
    {
        $trimmed = trim((string) $email);

        return $trimmed === '' ? null : mb_strtolower($trimmed);
    }

    public static function normalizeContactNumber(?string $contactNumber): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $contactNumber);

        return $digits === '' ? null : $digits;
    }

    public function forDate(
        int $courtId,
        string $date,
        ?int $playerUserId = null,
        ?string $playerEmail = null,
    ): array {
        $events = CourtBlock::query()->where('type', 'open_play')->whereDate('block_date', $date)
            ->where(fn ($q) => $q->whereNull('court_id')->orWhere('court_id', $courtId))
            ->orderBy('start_time')->get();

        $bookedEventIds = $this->activeOpenPlayIdsForPlayer($events, $playerUserId, $playerEmail);

        return $events->map(function (CourtBlock $event) use ($courtId, $bookedEventIds) {
            $start = substr((string) $event->start_time, 0, 5);
            $end = substr((string) $event->end_time, 0, 5);

            return [
                'id' => $event->id, 'court_id' => $event->court_id,
                'start' => $start, 'end' => $end, 'title' => $event->title,
                'max_players' => (int) $event->max_players, 'price_per_player' => (float) $event->price_per_player,
                'joined' => $this->joined($event, $courtId),
                'already_booked' => in_array((int) $event->id, $bookedEventIds, true),
            ];
        })->all();
    }

    public function eventForSlot(int $courtId, string $date, string $start, string $end): ?CourtBlock
    {
        $slotStart = CarbonImmutable::parse($date.' '.$start, 'Asia/Manila');
        $slotEnd = CarbonImmutable::parse($date.' '.$end, 'Asia/Manila');
        if ($slotEnd->lessThanOrEqualTo($slotStart)) $slotEnd = $slotEnd->addDay();

        $events = CourtBlock::query()->where('type', 'open_play')
            ->where(fn ($q) => $q->whereNull('court_id')->orWhere('court_id', $courtId))
            ->whereDate('block_date', '>=', $slotStart->subDay()->toDateString())
            ->whereDate('block_date', '<=', $slotStart->toDateString())
            ->orderByDesc('block_date')->orderBy('start_time')->get();

        foreach ($events as $event) {
            [$eventStart, $eventEnd] = app(CourtBlockClosureAvailability::class)->blockInterval($event);
            if ($eventStart->lessThanOrEqualTo($slotStart) && $eventEnd->greaterThanOrEqualTo($slotEnd)) {
                return $event;
            }
        }

        return null;
    }

    public function joined(CourtBlock $event, int $courtId): int
    {
        return $this->participantCount($event, $courtId);
    }

    public function participantCount(CourtBlock $event, ?int $courtId = null): int
    {
        return count($this->participants(
            $event,
            $this->participantBookings($event, $courtId),
            $courtId,
        ));
    }

    /**
     * @return array<int, int>
     */
    public function participantCountsForEvents(Collection $events): array
    {
        if ($events->isEmpty()) {
            return [];
        }

        $eventIds = $events->map(fn (CourtBlock $event) => $event->getKey())->all();
        $from = $events->min(fn (CourtBlock $event) => $event->block_date->toDateString());
        $to = $events->map(fn (CourtBlock $event) =>
            app(CourtBlockClosureAvailability::class)->blockInterval($event)[1]->toDateString()
        )->max();
        $fromDate = CarbonImmutable::parse($from, 'Asia/Manila')->subDay()->toDateString();

        $bookingRows = Booking::query()
            ->select([
                'id', 'user_id', 'customer_name', 'court_id', 'court_block_id',
                'payment_reference_id', 'date', 'start_time', 'end_time',
                'status', 'source', 'created_at',
            ])
            ->with(['slots' => fn ($query) => $query->select([
                'id', 'booking_id', 'date', 'start_time', 'end_time', 'is_active',
            ])])
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->where(function ($query) use ($eventIds, $fromDate, $to) {
                $query->whereIn('court_block_id', $eventIds)
                    ->orWhere(function ($legacy) use ($fromDate, $to) {
                        $legacy->whereNull('court_block_id')
                            ->where(fn ($source) => $source
                                ->whereNotNull('payment_reference_id')
                                ->orWhereIn('source', ['online', 'walk_in']))
                            ->where(function ($intervals) use ($fromDate, $to) {
                                $intervals->whereHas('slots', fn ($slots) => $slots
                                    ->where('is_active', true)
                                    ->whereDate('date', '>=', $fromDate)
                                    ->whereDate('date', '<=', $to))
                                    ->orWhere(fn ($envelope) => $envelope
                                        ->whereDoesntHave('slots')
                                        ->whereDate('date', '>=', $fromDate)
                                        ->whereDate('date', '<=', $to));
                            });
                    });
            })
            ->get();

        $results = OpenPlayResult::query()
            ->whereIn('court_block_id', $eventIds)
            ->with([
                'players' => fn ($query) => $query->select([
                    'id', 'open_play_result_id', 'booking_id', 'user_id', 'player_type',
                    'display_name', 'guest_email', 'payment_status', 'is_active', 'created_at',
                ]),
                'players.user' => fn ($query) => $query->select(['user_id', 'email']),
            ])
            ->get()
            ->keyBy('court_block_id');

        $counts = [];
        foreach ($events as $event) {
            $counts[$event->getKey()] = count($this->participantsForResult(
                $event,
                $bookingRows,
                $results->get($event->getKey()),
            ));
        }

        return $counts;
    }

    /**
     * Resolve an exact event selection to its open-play block. Partial
     * overlaps are rejected so a normal court booking cannot reserve
     * time that belongs to an open play.
     *
     * @param  array<array{0: CarbonInterface, 1: CarbonInterface}>  $windows
     */
    public function eventForSelection(
        int $courtId,
        array $windows,
        ?int $courtBlockId = null,
        bool $allowExactUnlinkedSelection = false,
    ): ?CourtBlock
    {
        if ($windows === []) return null;

        usort($windows, fn ($left, $right) => $left[0]->lessThan($right[0]) ? -1 : 1);
        $rangeStart = CarbonImmutable::instance($windows[0][0]);
        $rangeEnd = CarbonImmutable::instance($windows[count($windows) - 1][1]);
        $candidateStart = $rangeStart->subDay()->toDateString();
        $candidateEnd = $rangeEnd->toDateString();
        $events = CourtBlock::query()
            ->where('type', 'open_play')
            ->where(fn ($query) => $query->whereNull('court_id')->orWhere('court_id', $courtId))
            ->whereDate('block_date', '>=', $candidateStart)
            ->whereDate('block_date', '<=', $candidateEnd)
            ->orderBy('block_date')
            ->orderBy('start_time')
            ->get();

        $availability = app(CourtBlockClosureAvailability::class);
        $overlapping = [];
        $matches = [];
        foreach ($events as $event) {
            [$eventStart, $eventEnd] = $availability->blockInterval($event);
            $hasOverlap = collect($windows)->contains(
                fn ($window) => $window[0]->lessThan($eventEnd) && $window[1]->greaterThan($eventStart),
            );
            if (! $hasOverlap) continue;

            $overlapping[] = $event;
            if ($this->selectionMatchesEvent($event, $courtId, $windows)) {
                $matches[] = $event;
            }
        }

        if ($courtBlockId === null) {
            if ($allowExactUnlinkedSelection && count($overlapping) === 1 && count($matches) === 1) {
                return $matches[0];
            }
            if ($overlapping !== []) {
                throw new \RuntimeException('Open play must be joined from its event. Ordinary bookings cannot overlap open play.');
            }
            return null;
        }

        $selectedEvent = $events->firstWhere('id', $courtBlockId);
        if (! $selectedEvent
            || count($overlapping) !== 1
            || (int) $overlapping[0]->id !== $courtBlockId
            || count($matches) !== 1
            || (int) $matches[0]->id !== $courtBlockId) {
            throw new \RuntimeException('Select the full open play event to join.');
        }

        return $selectedEvent;
    }

    /**
     * @param  array<array{0: CarbonInterface, 1: CarbonInterface}>  $windows
     */
    public function selectionMatchesEvent(CourtBlock $event, int $courtId, array $windows): bool
    {
        if ($event->type !== 'open_play'
            || ($event->court_id !== null && (int) $event->court_id !== $courtId)
            || $windows === []) {
            return false;
        }

        usort($windows, fn ($left, $right) => $left[0]->lessThan($right[0]) ? -1 : 1);
        [$eventStart, $eventEnd] = app(CourtBlockClosureAvailability::class)->blockInterval($event);
        if (! $windows[0][0]->equalTo($eventStart)
            || ! $windows[count($windows) - 1][1]->equalTo($eventEnd)) {
            return false;
        }

        for ($index = 1; $index < count($windows); $index++) {
            if (! $windows[$index - 1][1]->equalTo($windows[$index][0])) return false;
        }

        return true;
    }

    public function participantBookings(CourtBlock $event, ?int $courtId = null): Collection
    {
        [$start, $end] = app(CourtBlockClosureAvailability::class)->blockInterval($event);

        $bookings = Booking::query()->with('slots')
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->when($event->court_id !== null, fn ($query) => $query->where('court_id', $event->court_id))
            ->when($event->court_id === null && $courtId !== null, fn ($query) => $query->where('court_id', $courtId))
            ->where(function ($query) use ($event, $start, $end) {
                $query->where('court_block_id', $event->id)
                    ->orWhere(function ($legacy) use ($start, $end) {
                        $legacy->whereNull('court_block_id')
                            ->where(fn ($candidate) => $candidate
                                ->whereNotNull('payment_reference_id')
                                ->orWhereIn('source', ['online', 'walk_in']))
                            ->where(function ($intervals) use ($start, $end) {
                                $intervals->whereHas('slots', function ($slots) use ($start, $end) {
                                    $slots->where('is_active', true)
                                        ->whereDate('date', '>=', $start->subDay()->toDateString())
                                        ->whereDate('date', '<=', $end->toDateString());
                                })->orWhere(function ($envelope) use ($start, $end) {
                                    $envelope->whereDoesntHave('slots')
                                        ->whereDate('date', '>=', $start->subDay()->toDateString())
                                        ->whereDate('date', '<=', $end->toDateString());
                                });
                            });
                });
            })
            ->get();

        return $bookings->filter(function (Booking $booking) use ($event, $start, $end) {
            if ((int) $booking->court_block_id === (int) $event->id) return true;
            if (! $this->isLegacyParticipantCandidate($booking)) return false;

            $intervals = $booking->slots->where('is_active', true)->map(fn (BookingSlot $slot) => [
                $slot->date?->toDateString(), (string) $slot->start_time, (string) $slot->end_time,
            ]);
            if ($intervals->isEmpty()) {
                $intervals = collect([[
                    $booking->date?->toDateString(), (string) $booking->start_time, (string) $booking->end_time,
                ]]);
            }

            return $intervals->contains(function (array $interval) use ($start, $end) {
                [$date, $startTime, $endTime] = $interval;
                if (! $date) return false;
                $intervalStart = CarbonImmutable::parse("{$date} {$startTime}", 'Asia/Manila');
                $intervalEnd = CarbonImmutable::parse("{$date} {$endTime}", 'Asia/Manila');
                if ($intervalEnd->lessThanOrEqualTo($intervalStart)) $intervalEnd = $intervalEnd->addDay();
                return $intervalStart->lessThan($end) && $intervalEnd->greaterThan($start);
            });
        })->values();
    }

    public function participants(CourtBlock $event, Collection $bookings, ?int $courtId = null): array
    {
        $result = OpenPlayResult::query()
            ->where('court_block_id', $event->getKey())
            ->with('players.user')
            ->first();

        return $this->participantsForResult($event, $bookings, $result, $courtId);
    }

    public function calendarParticipants(CourtBlock $event, Collection $bookings): array
    {
        $result = OpenPlayResult::query()
            ->where('court_block_id', $event->getKey())
            ->with('players.user')
            ->first();

        return $this->participantsForResult($event, $bookings, $result, null, true);
    }

    private function participantsForResult(
        CourtBlock $event,
        Collection $bookings,
        ?OpenPlayResult $result,
        ?int $courtId = null,
        bool $includeCustomerIdentity = false,
    ): array {
        $date = $event->block_date->toDateString();
        $start = substr((string) $event->start_time, 0, 8);
        $end = substr((string) $event->end_time, 0, 8);

        $participants = [];
        $seenAliases = [];
        $activeBookingIds = [];
        $addParticipant = function (array $aliases, array $participant) use (&$participants, &$seenAliases): int {
            $aliases = array_values(array_filter(array_unique($aliases)));
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $seenAliases)) {
                    return $seenAliases[$alias];
                }
            }
            $participantIndex = count($participants);
            foreach ($aliases as $alias) {
                $seenAliases[$alias] = $participantIndex;
            }
            $participants[] = $participant;
            return $participantIndex;
        };

        foreach ($bookings as $booking) {
            if (in_array($booking->status, ['cancelled', 'expired'], true)) continue;
            if ($event->court_id !== null && (int) $booking->court_id !== (int) $event->court_id) continue;
            if ($courtId !== null && (int) $booking->court_id !== $courtId) continue;

            $linked = (int) $booking->court_block_id === (int) $event->id;
            if (! $linked && ! $this->bookingOverlapsEvent($booking, $event)) continue;

            $matchedSlot = $linked
                ? $booking->slots->where('is_active', true)->sortBy(fn (BookingSlot $slot) => [
                    $slot->date?->toDateString(), (string) $slot->start_time,
                ])->first()
                : $booking->slots->where('is_active', true)
                    ->first(fn (BookingSlot $slot) => $slot->date?->toDateString() === $date
                        && (string) $slot->start_time < $end
                        && (string) $slot->end_time > $start);

            $paymentState = $booking->status === 'paid' ? 'Paid'
                : ($booking->status === 'pending' ? 'Pending' : ucfirst((string) $booking->status));

            $joinedAt = $matchedSlot?->created_at ?? $booking->created_at;
            $activeBookingIds[] = (int) $booking->getKey();
            $addParticipant(['booking:'.$booking->getKey()], [
                'name' => $booking->customer_name ?: 'Player',
                'joined_time' => $joinedAt?->format('M j, Y g:i A'),
                'status' => $paymentState,
                'payment_reference_id' => $booking->payment_reference_id,
                ...($includeCustomerIdentity ? [
                    '_customer_user_id' => $booking->user_id === null ? null : (int) $booking->user_id,
                    '_customer_booking_id' => (int) $booking->getKey(),
                ] : []),
            ]);
        }

        foreach ($result?->players ?? [] as $player) {
            if ($player->booking_id !== null
                && ! in_array((int) $player->booking_id, $activeBookingIds, true)) {
                continue;
            }

            $normalizedEmail = mb_strtolower(trim((string) (
                $player->player_type === 'guest' ? $player->guest_email : $player->user?->email
            )));
            $aliases = array_filter([
                $player->booking_id === null ? null : 'booking:'.(int) $player->booking_id,
                $player->user_id === null ? null : 'user:'.(int) $player->user_id,
                $normalizedEmail === '' ? null : 'email:'.$normalizedEmail,
            ]);
            $matchedIndex = null;
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $seenAliases)) {
                    $matchedIndex = $seenAliases[$alias];
                    break;
                }
            }
            if ($matchedIndex !== null) {
                $participants[$matchedIndex]['name'] = $player->display_name ?: 'Player';
                continue;
            }
            if (! $player->is_active) continue;

            $paymentStatus = $player->payment_status;
            $addParticipant($aliases, [
                'name' => $player->display_name ?: 'Player',
                'joined_time' => $player->created_at?->format('M j, Y g:i A'),
                'status' => $paymentStatus
                    ? ($paymentStatus === 'paid' ? 'Paid' : ucfirst((string) $paymentStatus))
                    : 'Walk-in',
                'payment_reference_id' => null,
                ...($includeCustomerIdentity ? [
                    '_customer_user_id' => $player->user_id === null ? null : (int) $player->user_id,
                    '_customer_booking_id' => $player->booking_id === null ? null : (int) $player->booking_id,
                ] : []),
            ]);
        }

        return $participants;
    }

    private function isLegacyParticipantCandidate(Booking $booking): bool
    {
        return $booking->court_block_id === null
            && ($booking->payment_reference_id !== null || in_array($booking->source, ['online', 'walk_in'], true));
    }

    private function bookingOverlapsEvent(Booking $booking, CourtBlock $event): bool
    {
        if (! $this->isLegacyParticipantCandidate($booking)) return false;

        [$eventStart, $eventEnd] = app(CourtBlockClosureAvailability::class)->blockInterval($event);
        $intervals = $booking->slots->where('is_active', true)->map(fn (BookingSlot $slot) => [
            $slot->date?->toDateString(), (string) $slot->start_time, (string) $slot->end_time,
        ]);
        if ($intervals->isEmpty()) {
            $intervals = collect([[
                $booking->date?->toDateString(), (string) $booking->start_time, (string) $booking->end_time,
            ]]);
        }

        return $intervals->contains(function (array $interval) use ($eventStart, $eventEnd) {
            [$date, $startTime, $endTime] = $interval;
            if (! $date) return false;
            $intervalStart = CarbonImmutable::parse("{$date} {$startTime}", 'Asia/Manila');
            $intervalEnd = CarbonImmutable::parse("{$date} {$endTime}", 'Asia/Manila');
            if ($intervalEnd->lessThanOrEqualTo($intervalStart)) $intervalEnd = $intervalEnd->addDay();
            return $intervalStart->lessThan($eventEnd) && $intervalEnd->greaterThan($eventStart);
        });
    }

    /**
     * Enforce one active booking per player for an open play session.
     * Callers must run this inside a DB transaction; locking the CourtBlock row
     * serializes concurrent checkouts for the same session.
     */
    public function ensurePlayerCanBook(
        CourtBlock $openPlay,
        ?int $userId = null,
        ?string $email = null,
        ?string $contactNumber = null,
    ): void {
        CourtBlock::query()->whereKey($openPlay->id)->lockForUpdate()->first();

        if ($this->playerHasActiveBooking($openPlay, $userId, $email, $contactNumber, true)) {
            throw new DuplicateOpenPlayBookingException(self::ALREADY_BOOKED_MESSAGE);
        }
    }

    public function isDuplicateConstraintException(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        return in_array($sqlState, ['23505', '23000'], true)
            && str_contains($exception->getMessage(), 'bookings_open_play_');
    }

    public function playerHasActiveBooking(
        CourtBlock $openPlay,
        ?int $userId = null,
        ?string $email = null,
        ?string $contactNumber = null,
        bool $lock = false,
    ): bool {
        $normalizedEmail = self::normalizeEmail($email);
        $normalizedPhone = $userId === null ? self::normalizeContactNumber($contactNumber) : null;

        if ($userId === null && $normalizedEmail === null && $normalizedPhone === null) {
            return false;
        }

        if ($userId !== null || $normalizedEmail !== null) {
            $query = Booking::query()
                ->where('court_block_id', $openPlay->id)
                ->whereNotIn('status', self::INACTIVE_BOOKING_STATUSES)
                ->where(function ($identity) use ($userId, $normalizedEmail) {
                    if ($userId !== null) {
                        $identity->orWhere('user_id', $userId);
                    }
                    if ($normalizedEmail !== null) {
                        $identity->orWhereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail]);
                    }
                });

            if ($lock) {
                $query->lockForUpdate();
            }

            if ($query->exists()) {
                return true;
            }
        }

        if ($normalizedPhone !== null) {
            $phoneQuery = Booking::query()
                ->where('court_block_id', $openPlay->id)
                ->whereNull('user_id')
                ->whereNotIn('status', self::INACTIVE_BOOKING_STATUSES)
                ->whereNotNull('contact_number');

            if ($lock) {
                $phoneQuery->lockForUpdate();
            }

            foreach ($phoneQuery->pluck('contact_number') as $existingContact) {
                if (self::normalizeContactNumber((string) $existingContact) === $normalizedPhone) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, int>
     */
    public function activeOpenPlayIdsForPlayer(
        Collection $events,
        ?int $userId = null,
        ?string $email = null,
    ): array {
        if ($events->isEmpty()) {
            return [];
        }

        $normalizedEmail = self::normalizeEmail($email);
        if ($userId === null && $normalizedEmail === null) {
            return [];
        }

        $eventIds = $events->map(fn (CourtBlock $event) => (int) $event->getKey())->all();

        return Booking::query()
            ->whereIn('court_block_id', $eventIds)
            ->whereNotIn('status', self::INACTIVE_BOOKING_STATUSES)
            ->where(function ($identity) use ($userId, $normalizedEmail) {
                if ($userId !== null) {
                    $identity->orWhere('user_id', $userId);
                }
                if ($normalizedEmail !== null) {
                    $identity->orWhereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail]);
                }
            })
            ->distinct()
            ->pluck('court_block_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
