<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\CourtBlock;
use App\Models\CourtClosure;
use App\Models\SpecificDateTimeClosure;
use App\Models\WeeklyCourtClosure;
use App\Support\BookingHours;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

class BookingRescheduleService
{
    private array $contextCache = [];
    private array $rangesCache = [];

    public function __construct(private readonly CourtConflictService $conflicts)
    {
    }

    public function isSlotAvailable(Booking $booking, Carbon $start, bool $lockRows = false, ?array $context = null): array
    {
        if ($start->lessThanOrEqualTo(Carbon::now('Asia/Manila'))) {
            return ['ok' => false, 'code' => 'past_slot'];
        }

        $oldDate = $booking->date->toDateString();
        $oldStart = Carbon::parse($oldDate.' '.$booking->start_time, 'Asia/Manila');
        $oldEnd = Carbon::parse($oldDate.' '.$booking->end_time, 'Asia/Manila');
        if ($oldEnd->lessThanOrEqualTo($oldStart)) {
            $oldEnd->addDay();
        }

        $durationSeconds = $oldEnd->getTimestamp() - $oldStart->getTimestamp();
        if ($durationSeconds <= 0) {
            return ['ok' => false, 'code' => 'invalid_booking_duration'];
        }
        $end = $start->copy()->addSeconds($durationSeconds);

        if ($context !== null) {
            $availability = $this->contextSlotAvailability($context, $start, $end, (int) $booking->id);
            return $availability;
        }

        $conflict = $this->conflicts->findConflict(
            (int) $booking->court_id,
            $start->toDateString(),
            $start->format('H:i:s'),
            $end->format('H:i:s'),
            (int) $booking->id,
            null,
            true,
            [],
            false,
            $lockRows,
        );

        return $conflict === null
            ? ['ok' => true, 'code' => null]
            : ['ok' => false, 'code' => $conflict['type'] === 'booking' ? 'conflict' : 'closed'];
    }

    public function allowedSlots(Booking $booking, Carbon $from, Carbon $to): array
    {
        $step = max(1, BookingHours::stepMinutes());
        $slots = [];
        $oldDate = $booking->date->toDateString();
        $oldStartTime = substr((string) $booking->start_time, 0, 5);
        $context = $this->availabilityContext((int) $booking->court_id, $from, $to);

        for ($day = $from->copy()->startOfDay(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            $rangeKey = $day->toDateString();
            if (! isset($this->rangesCache[$rangeKey])) {
                $openMinute = BookingHours::openHour() * 60;
                $closeMinute = BookingHours::closeHourForDate($rangeKey) * 60;
                $this->rangesCache[$rangeKey] = $closeMinute > $openMinute
                    ? [[$openMinute, min($closeMinute, 1440)]]
                    : [[$openMinute, 1440]];
            }
            $ranges = $this->rangesCache[$rangeKey];

            foreach ($ranges as [$rangeStart, $rangeEnd]) {
                for ($minute = $rangeStart; $minute < $rangeEnd; $minute += $step) {
                    if ($minute % $step !== 0) {
                        continue;
                    }
                    $start = $day->copy()->startOfDay()->addMinutes($minute);
                    $date = $start->toDateString();
                    $startTime = $start->format('H:i');
                    if ($date === $oldDate && $startTime === $oldStartTime) {
                        continue;
                    }
                    $result = $this->isSlotAvailable($booking, $start, false, $context);
                    if ($result['ok']) {
                        $slots[] = ['date' => $date, 'start_time' => $startTime];
                    }
                }
            }
        }

        return $slots;
    }

    private function availabilityContext(int $courtId, Carbon $from, Carbon $to): array
    {
        $key = $courtId.'|'.$from->toDateString().'|'.$to->toDateString();
        if (isset($this->contextCache[$key])) {
            return $this->contextCache[$key];
        }

        $timezone = 'Asia/Manila';
        $closed = [];
        $blocks = CourtBlock::query()
            ->where(fn ($query) => $query->whereNull('court_id')->orWhere('court_id', $courtId))
            ->whereDate('block_date', '>=', $from->copy()->subDay()->toDateString())
            ->whereDate('block_date', '<=', $to->toDateString())
            ->get();
        $blockAvailability = app(CourtBlockClosureAvailability::class);
        foreach ($blocks as $block) {
            [$start, $end] = $blockAvailability->blockInterval($block);
            $closed[] = [Carbon::instance($start), Carbon::instance($end)];
        }

        for ($day = $from->copy()->startOfDay(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            if (in_array($day->dayOfWeek, BookingHours::closedWeekdays(), true)) {
                $closed[] = [$day->copy()->startOfDay(), $day->copy()->addDay()->startOfDay()];
            }
        }

        $weeklyClosures = WeeklyCourtClosure::query()
            ->where('active', true)
            ->where(fn ($query) => $query->whereNull('court_id')->orWhere('court_id', $courtId))
            ->get();
        for ($day = $from->copy()->startOfDay(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            foreach ($weeklyClosures->where('weekday', $day->dayOfWeek) as $rule) {
                $start = Carbon::parse($day->toDateString().' '.$rule->start_time, $timezone);
                $end = Carbon::parse($day->toDateString().' '.$rule->end_time, $timezone);
                if ($end->lessThanOrEqualTo($start)) $end->addDay();
                $closed[] = [$start, $end];
            }
        }

        $courtClosures = CourtClosure::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($query) => $query->whereNull('court_id')->orWhere('court_id', $courtId))
            ->get();
        foreach ($courtClosures as $closure) {
            $start = Carbon::parse($closure->date->toDateString(), $timezone)->startOfDay();
            $closed[] = [$start, $start->copy()->addDay()];
        }

        $specificClosures = SpecificDateTimeClosure::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get();
        foreach ($specificClosures as $closure) {
            $start = Carbon::parse($closure->date->toDateString().' '.substr((string) $closure->time_closing, 0, 5), $timezone);
            $closed[] = [$start, $start->copy()->addDay()->startOfDay()];
        }

        $bookings = [];
        $slots = BookingSlot::query()
            ->where('court_id', $courtId)
            ->where('is_active', true)
            ->whereDate('date', '>=', $from->copy()->subDay()->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->whereHas('booking', fn ($query) => $query
                ->whereNotIn('status', ['cancelled', 'expired'])
                ->whereNull('court_block_id'))
            ->get(['booking_id', 'date', 'start_time', 'end_time']);
        foreach ($slots as $slot) {
            $date = $slot->date->toDateString();
            $start = Carbon::parse($date.' '.$slot->start_time, $timezone);
            $end = Carbon::parse($date.' '.$slot->end_time, $timezone);
            if ($end->lessThanOrEqualTo($start)) $end->addDay();
            $bookings[] = [(int) $slot->booking_id, $start, $end];
        }

        $legacy = Booking::query()
            ->where('court_id', $courtId)
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->whereNull('court_block_id')
            ->whereDoesntHave('slots')
            ->whereDate('date', '>=', $from->copy()->subDay()->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->get(['id', 'date', 'start_time', 'end_time']);
        foreach ($legacy as $booking) {
            $date = $booking->date->toDateString();
            $start = Carbon::parse($date.' '.$booking->start_time, $timezone);
            $end = Carbon::parse($date.' '.$booking->end_time, $timezone);
            if ($end->lessThanOrEqualTo($start)) $end->addDay();
            $bookings[] = [(int) $booking->id, $start, $end];
        }

        return $this->contextCache[$key] = [
            'closed' => $closed,
            'bookings' => $bookings,
        ];
    }

    private function contextSlotAvailability(array $context, Carbon $start, Carbon $end, int $ignoreBookingId): array
    {
        foreach ($context['closed'] as [$closedStart, $closedEnd]) {
            if ($start->lessThan($closedEnd) && $end->greaterThan($closedStart)) {
                return ['ok' => false, 'code' => 'closed'];
            }
        }
        foreach ($context['bookings'] as [$bookingId, $bookingStart, $bookingEnd]) {
            if ($bookingId !== $ignoreBookingId
                && $start->lessThan($bookingEnd)
                && $end->greaterThan($bookingStart)) {
                return ['ok' => false, 'code' => 'conflict'];
            }
        }
        return ['ok' => true, 'code' => null];
    }
}
