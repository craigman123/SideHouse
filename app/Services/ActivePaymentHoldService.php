<?php

namespace App\Services;

use App\Models\Booking;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class ActivePaymentHoldService
{
    public function isActive(Booking $booking): bool
    {
        return $booking->status === 'pending'
            && $booking->expires_at !== null
            && $booking->expires_at->isFuture();
    }

    public function message(Booking $booking): string
    {
        $expiresAt = $booking->expires_at
            ->copy()
            ->timezone('Asia/Manila')
            ->format('M j, Y g:i A');

        return "Awaiting payment. This booking is locked until it's paid or the hold expires at {$expiresAt}.";
    }

    public function firstOverlapping(
        int $courtId,
        CarbonInterface $start,
        CarbonInterface $end,
        array $ignoreBookingIds = [],
    ): ?Booking {
        $start = CarbonImmutable::instance($start);
        $end = CarbonImmutable::instance($end);
        if ($end->lessThanOrEqualTo($start)) {
            $end = $end->addDay();
        }

        for ($day = $start->startOfDay(); $day->lessThan($end); $day = $day->addDay()) {
            $segmentStart = $day->greaterThan($start) ? $day : $start;
            $nextDay = $day->addDay();
            $segmentEnd = $nextDay->lessThan($end) ? $nextDay : $end;
            $startTime = $segmentStart->format('H:i:s');
            $endTime = $segmentEnd->isSameDay($day) ? $segmentEnd->format('H:i:s') : '24:00:00';
            $date = $day->toDateString();

            $booking = $this->activeBookings()
                ->whereHas('slots', function (Builder $query) use ($courtId, $date, $startTime, $endTime) {
                    $query->where('court_id', $courtId)
                        ->whereDate('date', $date)
                        ->where('is_active', true)
                        ->where('start_time', '<', $endTime)
                        ->where('end_time', '>', $startTime);
                })
                ->when($ignoreBookingIds !== [], fn (Builder $query) => $query->whereNotIn('id', $ignoreBookingIds))
                ->first();

            if ($booking) {
                return $booking;
            }

            $legacyBookings = $this->activeBookings()
                ->where('court_id', $courtId)
                ->whereDoesntHave('slots')
                ->whereDate('date', '>=', $day->subDay()->toDateString())
                ->whereDate('date', '<=', $date)
                ->when($ignoreBookingIds !== [], fn (Builder $query) => $query->whereNotIn('id', $ignoreBookingIds))
                ->get();

            foreach ($legacyBookings as $legacyBooking) {
                $bookingStart = CarbonImmutable::parse(
                    $legacyBooking->date->toDateString().' '.$legacyBooking->start_time,
                    'Asia/Manila',
                );
                $bookingEnd = CarbonImmutable::parse(
                    $legacyBooking->date->toDateString().' '.$legacyBooking->end_time,
                    'Asia/Manila',
                );
                if ($bookingEnd->lessThanOrEqualTo($bookingStart)) {
                    $bookingEnd = $bookingEnd->addDay();
                }

                if ($segmentStart->lessThan($bookingEnd) && $segmentEnd->greaterThan($bookingStart)) {
                    return $legacyBooking;
                }
            }
        }

        return null;
    }

    public function firstOnDate(string $date, ?int $courtId = null): ?Booking
    {
        $start = CarbonImmutable::parse($date, 'Asia/Manila')->startOfDay();

        return $courtId === null
            ? $this->firstForAnyCourt($start, $start->addDay())
            : $this->firstOverlapping($courtId, $start, $start->addDay());
    }

    public function firstAfterCutoff(string $date, string $time, ?int $courtId = null): ?Booking
    {
        $start = CarbonImmutable::parse($date.' '.$time, 'Asia/Manila');
        $end = $start->startOfDay()->addDay();
        $booking = $courtId === null
            ? $this->firstForAnyCourt($start, $end)
            : $this->firstOverlapping($courtId, $start, $end);

        return $booking;
    }

    public function firstForWeeklyWindow(
        array $weekdays,
        string $startTime,
        string $endTime,
        ?int $courtId = null,
    ): ?Booking {
        $startMinute = $this->minutes($startTime);
        $endMinute = $this->minutes($endTime);
        $bookings = $this->activeBookings()
            ->with('slots')
            ->get();
        $closureDuration = ($endMinute <= $startMinute ? $endMinute + 1440 : $endMinute) - $startMinute;

        foreach ($bookings as $booking) {
            foreach ($this->bookingIntervals($booking) as [$bookingStart, $bookingEnd, $intervalCourtId]) {
                if ($courtId !== null && $intervalCourtId !== $courtId) {
                    continue;
                }

                for ($day = $bookingStart->startOfDay()->subDay(); $day->lessThan($bookingEnd); $day = $day->addDay()) {
                    if (! in_array($day->dayOfWeek, $weekdays, true)) {
                        continue;
                    }

                    $closureStart = $day->addMinutes($startMinute);
                    $closureEnd = $closureStart->addMinutes($closureDuration);
                    if ($bookingStart->lessThan($closureEnd) && $bookingEnd->greaterThan($closureStart)) {
                        return $booking;
                    }
                }
            }
        }

        return null;
    }

    private function firstForAnyCourt(CarbonImmutable $start, CarbonImmutable $end): ?Booking
    {
        $bookings = $this->activeBookings()
            ->with('slots')
            ->get();

        foreach ($bookings as $booking) {
            foreach ($this->bookingIntervals($booking) as [$bookingStart, $bookingEnd]) {
                if ($bookingStart->lessThan($end) && $bookingEnd->greaterThan($start)) {
                    return $booking;
                }
            }
        }

        return null;
    }

    private function bookingIntervals(Booking $booking): array
    {
        $activeSlots = $booking->slots->where('is_active', true);
        $intervals = [];

        if ($booking->slots->isNotEmpty()) {
            foreach ($activeSlots as $slot) {
                $start = CarbonImmutable::parse(
                    $slot->date->toDateString().' '.$slot->start_time,
                    'Asia/Manila',
                );
                $end = CarbonImmutable::parse(
                    $slot->date->toDateString().' '.$slot->end_time,
                    'Asia/Manila',
                );
                if ($end->lessThanOrEqualTo($start)) {
                    $end = $end->addDay();
                }
                $intervals[] = [$start, $end, (int) $slot->court_id];
            }

            return $intervals;
        }

        $start = CarbonImmutable::parse(
            $booking->date->toDateString().' '.$booking->start_time,
            'Asia/Manila',
        );
        $end = CarbonImmutable::parse(
            $booking->date->toDateString().' '.$booking->end_time,
            'Asia/Manila',
        );
        if ($end->lessThanOrEqualTo($start)) {
            $end = $end->addDay();
        }

        return [[$start, $end, (int) $booking->court_id]];
    }

    private function activeBookings(): Builder
    {
        return Booking::query()
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')
            ->orderBy('id');
    }

    private function minutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', substr($time, 0, 5)));

        return $hour * 60 + $minute;
    }
}
