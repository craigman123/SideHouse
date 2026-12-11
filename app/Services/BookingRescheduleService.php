<?php

namespace App\Services;

use App\Models\Booking;
use App\Support\BookingHours;
use Carbon\Carbon;

class BookingRescheduleService
{
    public function __construct(private readonly CourtConflictService $conflicts)
    {
    }

    public function isSlotAvailable(Booking $booking, Carbon $start, bool $lockRows = false): array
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

        for ($day = $from->copy()->startOfDay(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            $openMinute = BookingHours::openHour() * 60;
            $closeMinute = BookingHours::closeHourForDate($day->toDateString()) * 60;
            $ranges = $closeMinute > $openMinute
                ? [[$openMinute, min($closeMinute, 1440)]]
                : [[$openMinute, 1440]];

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
                    $result = $this->isSlotAvailable($booking, $start);
                    if ($result['ok']) {
                        $slots[] = ['date' => $date, 'start_time' => $startTime];
                    }
                }
            }
        }

        return $slots;
    }
}
