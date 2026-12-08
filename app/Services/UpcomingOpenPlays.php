<?php

namespace App\Services;

use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\User;
use Carbon\CarbonImmutable;

class UpcomingOpenPlays
{
    private const TIMEZONE = 'Asia/Manila';

    public function forNext30Days(?User $user = null): array
    {
        $now = CarbonImmutable::now(self::TIMEZONE);
        $until = $now->addDays(30);
        $courts = Court::query()
            ->where('status', 'active')
            ->orderBy('id')
            ->get(['id', 'name']);
        $availability = app(OpenPlayAvailability::class);

        $events = CourtBlock::query()
            ->with('court')
            ->where('type', 'open_play')
            ->whereDate('block_date', '>=', $now->toDateString())
            ->whereDate('block_date', '<=', $until->toDateString())
            ->orderBy('block_date')
            ->orderBy('start_time')
            ->get();

        $bookedEventIds = $user
            ? $availability->activeOpenPlayIdsForPlayer($events, (int) $user->user_id, $user->email)
            : [];

        return $events
            ->map(function (CourtBlock $event) use ($availability, $courts, $now, $until, $bookedEventIds): ?array {
                $date = $event->block_date->toDateString();
                $start = CarbonImmutable::parse(
                    $date.' '.substr((string) $event->start_time, 0, 8),
                    self::TIMEZONE,
                );
                if ($start->lessThanOrEqualTo($now) || $start->greaterThan($until)) {
                    return null;
                }

                $end = CarbonImmutable::parse(
                    $date.' '.substr((string) $event->end_time, 0, 8),
                    self::TIMEZONE,
                );
                if ($end->lessThanOrEqualTo($start)) {
                    $end = $end->addDay();
                }

                $maxPlayers = max(0, (int) $event->max_players);
                if ($event->court_id === null) {
                    $bestRemaining = 0;
                    $bookingCourtId = null;
                    foreach ($courts as $court) {
                        $joined = $availability->joined($event, (int) $court->id);
                        $courtRemaining = max(0, $maxPlayers - $joined);
                        if ($bookingCourtId === null || $courtRemaining > $bestRemaining) {
                            $bestRemaining = $courtRemaining;
                            $bookingCourtId = (int) $court->id;
                        }
                    }
                    $courtLabel = 'Any court';
                    $remaining = $bestRemaining;
                } else {
                    $joined = $availability->joined($event, (int) $event->court_id);
                    $courtLabel = $event->court?->name ?? 'Court';
                    $remaining = $maxPlayers - $joined;
                    $bookingCourtId = (int) $event->court_id;
                }

                $remaining = max(0, $remaining);

                return [
                    'title' => $event->title,
                    'date' => $date,
                    'start_time' => $start->format('H:i'),
                    'booking_court_id' => $bookingCourtId,
                    'date_label' => $start->format('D, M j, Y'),
                    'time_label' => $start->format('g:i A').' – '.$end->format('g:i A'),
                    'court_label' => $courtLabel,
                    'price_per_player' => (float) $event->price_per_player,
                    'spots_left' => $remaining,
                    'max_players' => $maxPlayers,
                    'is_full' => $remaining === 0,
                    'already_booked' => in_array((int) $event->id, $bookedEventIds, true),
                ];
            })
            ->filter()
            ->take(20)
            ->values()
            ->all();
    }
}
