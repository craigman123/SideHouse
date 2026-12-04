<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Court;
use App\Models\CourtBlock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class OverviewMetricsService
{
    private const TIMEZONE = 'Asia/Manila';

    public function forDashboard(): array
    {
        $now = CarbonImmutable::now(self::TIMEZONE);
        $cacheKey = 'overview.metrics.v1.'.$now->format('YmdHi');

        return Cache::remember($cacheKey, $now->addSeconds(60), fn () => $this->build($now));
    }

    private function build(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $tomorrow = $today->addDay();
        $weekStart = $today->startOfWeek(CarbonImmutable::MONDAY);
        $weekEnd = $weekStart->addWeek();
        $monthStart = $today->startOfMonth();
        $monthEnd = $monthStart->addMonth();

        $periods = [
            'today' => [$today, $tomorrow],
            'week' => [$weekStart, $weekEnd],
            'month' => [$monthStart, $monthEnd],
            'total' => [null, null],
        ];

        $bookingCounts = [];
        $cancelledCounts = [];
        $moveCounts = [];
        $openPlayCounts = [];
        foreach ($periods as $name => [$from, $to]) {
            $bookingCounts[$name] = $this->bookingCounts($from, $to, $now);
            $cancelledCounts[$name] = $this->activityCount('booking.cancelled', $from, $to);
            $moveCounts[$name] = $this->moveCount($from, $to);
            $openPlayCounts[$name] = $this->openPlayCount($from, $to);
        }

        $dailyBookings = $this->dailyBookingCounts($monthStart, $monthEnd, $now);
        $busiestDay = collect($dailyBookings)
            ->filter(fn (array $day) => $day['bookings'] > 0)
            ->sortByDesc('bookings')
            ->first();

        $busiestHour = $this->busiestStartHour($monthStart, $monthEnd);
        $openPlaySessions = $this->upcomingOpenPlaySessions($now);
        $sessionCounts = app(OpenPlayAvailability::class)
            ->participantCountsForEvents($openPlaySessions->pluck('block'));

        return [
            'as_of' => $now->toIso8601String(),
            'timezone' => self::TIMEZONE,
            'periods' => $bookingCounts,
            'cancelled' => $cancelledCounts,
            'moves_recorded' => $moveCounts,
            'open_play_counts' => $openPlayCounts,
            'bookings_per_day' => $dailyBookings,
            'busiest_day' => $busiestDay ? [
                'date' => $busiestDay['date'],
                'bookings' => $busiestDay['bookings'],
            ] : null,
            'busiest_hour' => $busiestHour,
            'courts_now' => $this->courtCountsNow($now, $openPlaySessions, $sessionCounts),
            'open_play_sessions' => $openPlaySessions->map(fn (array $session) => [
                'id' => $session['block']->getKey(),
                'court_id' => $session['block']->court_id,
                'title' => $session['block']->title ?: 'Open play',
                'date' => $session['start']->toDateString(),
                'date_label' => $session['start']->format('l, F j, Y'),
                'time' => $session['start']->format('g:i A').' – '.$session['end']->format('g:i A'),
                'starts_at' => $session['start']->toIso8601String(),
                'court' => $session['block']->court?->name
                    ?? ($session['block']->court_id === null ? 'All courts' : 'Court '.$session['block']->court_id),
                'status' => $session['active'] ? 'active' : ($session['start']->isToday() ? 'upcoming' : 'soon'),
                'is_today' => $session['start']->isToday(),
                'joining_count' => (int) ($sessionCounts[$session['block']->getKey()] ?? 0),
                'max_players' => $session['block']->max_players === null
                    ? null
                    : (int) $session['block']->max_players,
            ])->values()->all(),
        ];
    }

    private function bookingCounts(?CarbonImmutable $from, ?CarbonImmutable $to, CarbonImmutable $now): array
    {
        $query = DB::table('bookings')
            ->select('status')
            ->selectRaw('COUNT(DISTINCT bookings.id) AS booking_count')
            ->whereIn('status', ['paid', 'confirmed', 'pending'])
            ->where(function ($schedule) use ($from, $to) {
                $schedule->whereExists(function ($slots) use ($from, $to) {
                    $slots->selectRaw('1')
                        ->from('booking_slots')
                        ->whereColumn('booking_slots.booking_id', 'bookings.id')
                        ->where('booking_slots.is_active', true)
                        ->when($from, fn ($query) => $query->whereDate('booking_slots.date', '>=', $from->toDateString()))
                        ->when($to, fn ($query) => $query->whereDate('booking_slots.date', '<', $to->toDateString()));
                })->orWhere(function ($legacy) use ($from, $to) {
                    $legacy->whereNotExists(fn ($slots) => $slots->selectRaw('1')
                        ->from('booking_slots')
                        ->whereColumn('booking_slots.booking_id', 'bookings.id'))
                        ->when($from, fn ($query) => $query->whereDate('bookings.date', '>=', $from->toDateString()))
                        ->when($to, fn ($query) => $query->whereDate('bookings.date', '<', $to->toDateString()));
                });
            })
            ->where(fn ($pending) => $pending
                ->where('status', '!=', 'pending')
                ->orWhereNull('expires_at')
                ->orWhere('expires_at', '>', $now->toDateTimeString()))
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn (object $row) => [$row->status => (int) $row->booking_count]);

        return [
            'bookings' => (int) ($query['paid'] ?? 0) + (int) ($query['confirmed'] ?? 0),
            'pending' => (int) ($query['pending'] ?? 0),
        ];
    }

    private function dailyBookingCounts(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $counts = [];
        $slotCounts = DB::table('booking_slots as slots')
            ->join('bookings', 'bookings.id', '=', 'slots.booking_id')
            ->where('slots.is_active', true)
            ->whereDate('slots.date', '>=', $from->toDateString())
            ->whereDate('slots.date', '<', $to->toDateString())
            ->whereIn('bookings.status', ['paid', 'confirmed', 'pending'])
            ->where(fn ($pending) => $pending
                ->where('bookings.status', '!=', 'pending')
                ->orWhereNull('bookings.expires_at')
                ->orWhere('bookings.expires_at', '>', $now->toDateTimeString()))
            ->select('slots.date as schedule_date', 'bookings.status')
            ->selectRaw('COUNT(DISTINCT bookings.id) AS booking_count')
            ->groupBy('slots.date', 'bookings.status')
            ->get();

        $legacyCounts = DB::table('bookings')
            ->whereNotExists(fn ($slots) => $slots->selectRaw('1')
                ->from('booking_slots')
                ->whereColumn('booking_slots.booking_id', 'bookings.id'))
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<', $to->toDateString())
            ->whereIn('status', ['paid', 'confirmed', 'pending'])
            ->where(fn ($pending) => $pending
                ->where('status', '!=', 'pending')
                ->orWhereNull('expires_at')
                ->orWhere('expires_at', '>', $now->toDateTimeString()))
            ->select('date as schedule_date', 'status')
            ->selectRaw('COUNT(*) AS booking_count')
            ->groupBy('date', 'status')
            ->get();

        foreach ($slotCounts->concat($legacyCounts) as $row) {
            $date = CarbonImmutable::parse($row->schedule_date, self::TIMEZONE)->toDateString();
            $counts[$date] ??= ['bookings' => 0, 'pending' => 0];
            $counts[$date][$row->status === 'pending' ? 'pending' : 'bookings'] += (int) $row->booking_count;
        }

        $days = [];
        for ($date = $from; $date->lessThan($to); $date = $date->addDay()) {
            $key = $date->toDateString();
            $days[] = [
                'date' => $key,
                'bookings' => (int) ($counts[$key]['bookings'] ?? 0),
                'pending' => (int) ($counts[$key]['pending'] ?? 0),
            ];
        }

        return $days;
    }

    private function busiestStartHour(CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $slotStarts = DB::table('booking_slots as slots')
            ->join('bookings', 'bookings.id', '=', 'slots.booking_id')
            ->where('slots.is_active', true)
            ->whereDate('slots.date', '>=', $from->toDateString())
            ->whereDate('slots.date', '<', $to->toDateString())
            ->whereIn('bookings.status', ['paid', 'confirmed'])
            ->select('slots.date')
            ->selectRaw('MIN(slots.start_time) AS start_time')
            ->selectRaw('bookings.id AS booking_id')
            ->groupBy('slots.date', 'bookings.id')
            ->get();

        $legacyStarts = DB::table('bookings')
            ->whereNotExists(fn ($slots) => $slots->selectRaw('1')
                ->from('booking_slots')
                ->whereColumn('booking_slots.booking_id', 'bookings.id'))
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<', $to->toDateString())
            ->whereIn('status', ['paid', 'confirmed'])
            ->select('start_time')
            ->get();

        $hours = [];
        foreach ($slotStarts->pluck('start_time')->concat($legacyStarts->pluck('start_time')) as $startTime) {
            $hour = substr((string) $startTime, 0, 2);
            $hours[$hour] = ($hours[$hour] ?? 0) + 1;
        }

        if ($hours === []) {
            return null;
        }

        arsort($hours);
        $hour = (string) array_key_first($hours);

        return ['hour' => $hour.':00', 'bookings' => (int) $hours[$hour]];
    }

    private function activityCount(string $action, ?CarbonImmutable $from, ?CarbonImmutable $to): int
    {
        return ActivityLog::query()
            ->where('action', $action)
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from->toDateTimeString()))
            ->when($to, fn ($query) => $query->where('created_at', '<', $to->toDateTimeString()))
            ->count();
    }

    private function moveCount(?CarbonImmutable $from, ?CarbonImmutable $to): int
    {
        return ActivityLog::query()
            ->where(function ($query) {
                $query->where(function ($bookingMoves) {
                    $bookingMoves->where('action', 'booking.admin_updated')
                        ->where('subject_type', 'Booking')
                        ->where(function ($changes) {
                            $changes->whereNotNull('properties->changes->date')
                                ->orWhereNotNull('properties->changes->start_time')
                                ->orWhereNotNull('properties->changes->end_time')
                                ->orWhereNotNull('properties->changes->court_id');
                        });
                })->orWhere(function ($blockMoves) {
                    $blockMoves->where('action', 'calendar.admin_override')
                        ->where('subject_type', 'CourtBlock')
                        ->whereJsonLength('properties->moved_booking_ids', '>', 0);
                });
            })
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from->toDateTimeString()))
            ->when($to, fn ($query) => $query->where('created_at', '<', $to->toDateTimeString()))
            ->count();
    }

    private function openPlayCount(?CarbonImmutable $from, ?CarbonImmutable $to): int
    {
        return CourtBlock::query()
            ->where('type', 'open_play')
            ->when($from, fn ($query) => $query->whereDate('block_date', '>=', $from->toDateString()))
            ->when($to, fn ($query) => $query->whereDate('block_date', '<', $to->toDateString()))
            ->count();
    }

    private function upcomingOpenPlaySessions(CarbonImmutable $now): Collection
    {
        return CourtBlock::query()
            ->select(['id', 'court_id', 'type', 'title', 'block_date', 'start_time', 'end_time', 'max_players'])
            ->with('court:id,name')
            ->where('type', 'open_play')
            ->whereDate('block_date', '>=', $now->subDay()->toDateString())
            ->orderBy('block_date')
            ->orderBy('start_time')
            ->get()
            ->map(function (CourtBlock $block) use ($now): array {
                $date = $block->block_date->toDateString();
                $start = CarbonImmutable::parse($date.' '.substr((string) $block->start_time, 0, 8), self::TIMEZONE);
                $end = CarbonImmutable::parse($date.' '.substr((string) $block->end_time, 0, 8), self::TIMEZONE);
                if ($end->lessThanOrEqualTo($start)) {
                    $end = $end->addDay();
                }

                return [
                    'block' => $block,
                    'start' => $start,
                    'end' => $end,
                    'active' => $start->lessThanOrEqualTo($now) && $end->greaterThan($now),
                ];
            })
            ->filter(fn (array $session) => $session['end']->greaterThan($now))
            ->values();
    }

    private function courtCountsNow(
        CarbonImmutable $now,
        Collection $openPlaySessions,
        array $sessionCounts,
    ): array {
        $today = $now->toDateString();
        $yesterday = $now->subDay()->toDateString();
        $rows = DB::table('booking_slots as slots')
            ->join('bookings', 'bookings.id', '=', 'slots.booking_id')
            ->where('slots.is_active', true)
            ->whereIn('slots.date', [$yesterday, $today])
            ->whereIn('bookings.status', ['paid', 'confirmed', 'pending'])
            ->where(fn ($pending) => $pending
                ->where('bookings.status', '!=', 'pending')
                ->orWhereNull('bookings.expires_at')
                ->orWhere('bookings.expires_at', '>', $now->toDateTimeString()))
            ->select([
                'bookings.id as booking_id', 'bookings.status',
                'slots.court_id', 'slots.date', 'slots.start_time', 'slots.end_time',
            ])
            ->get();

        $legacyRows = DB::table('bookings')
            ->whereNotExists(fn ($slots) => $slots->selectRaw('1')
                ->from('booking_slots')
                ->whereColumn('booking_slots.booking_id', 'bookings.id'))
            ->whereIn('date', [$yesterday, $today])
            ->whereIn('status', ['paid', 'confirmed', 'pending'])
            ->where(fn ($pending) => $pending
                ->where('status', '!=', 'pending')
                ->orWhereNull('expires_at')
                ->orWhere('expires_at', '>', $now->toDateTimeString()))
            ->select([
                'id as booking_id', 'status', 'court_id', 'date', 'start_time', 'end_time',
            ])
            ->get();

        $counts = [];
        foreach ($rows->concat($legacyRows) as $row) {
            $start = CarbonImmutable::parse(
                $row->date.' '.substr((string) $row->start_time, 0, 8),
                self::TIMEZONE,
            );
            $end = CarbonImmutable::parse(
                $row->date.' '.substr((string) $row->end_time, 0, 8),
                self::TIMEZONE,
            );
            if ($end->lessThanOrEqualTo($start)) {
                $end = $end->addDay();
            }
            if (! $start->lessThanOrEqualTo($now) || ! $end->greaterThan($now)) {
                continue;
            }

            $counts[$row->court_id][$row->status][$row->booking_id] = true;
        }

        $courts = Court::query()->orderBy('name')->get(['id', 'name']);
        return $courts->map(function (Court $court) use ($counts, $openPlaySessions, $sessionCounts): array {
            $activeSession = $openPlaySessions->first(fn (array $session) =>
                $session['active']
                && ($session['block']->court_id === null || (int) $session['block']->court_id === (int) $court->id)
            );
            $courtSpecificSession = $activeSession !== null
                && $activeSession['block']->court_id !== null
                && (int) $activeSession['block']->court_id === (int) $court->id;

            return [
                'court_id' => (int) $court->id,
                'name' => $court->name,
                'booking_count' => count($counts[$court->id]['paid'] ?? [])
                    + count($counts[$court->id]['confirmed'] ?? []),
                'pending_count' => count($counts[$court->id]['pending'] ?? []),
                'open_play_active' => $activeSession !== null,
                'open_play_player_count' => $courtSpecificSession
                    ? (int) ($sessionCounts[$activeSession['block']->getKey()] ?? 0)
                    : null,
            ];
        })->values()->all();
    }
}
