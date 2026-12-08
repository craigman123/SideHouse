<?php

namespace App\Services;

use App\Models\BusinessSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AlgorithmReportsData
{
    private const TIMEZONE = 'Asia/Manila';
    private const PLAYER_BOOKING_LIMIT = 100000;

    /**
     * Paid bookings use bookings.date; booked hours, peaks, and occupancy use
     * active booking_slots and each slot's own date/time. Credits stay separate
     * from cash, and finalized open-play sessions are reported independently.
     */
    public function forReport(string $range, string $month, string $playerRange): array
    {
        [$from, $to] = $this->rangeBounds($range);
        $calendarFrom = CarbonImmutable::createFromFormat('!Y-m', $month, self::TIMEZONE);
        if ($calendarFrom === false) {
            throw new \InvalidArgumentException('Invalid calendar month.');
        }
        $calendarTo = $calendarFrom->endOfMonth();
        [$playerFrom, $playerTo] = $this->playerBounds($playerRange);
        $previousFrom = $from->subDays($from->diffInDays($to) + 1);
        $previousTo = $from->subDay();

        $cacheKey = implode(':', [
            'algorithm-reports-v1',
            $from->toDateString(),
            $to->toDateString(),
            $calendarFrom->format('Y-m'),
            $playerRange,
            $playerFrom?->toDateString() ?? 'all',
        ]);

        return Cache::remember($cacheKey, 60, function () use (
            $from,
            $to,
            $calendarFrom,
            $calendarTo,
            $playerFrom,
            $playerTo,
            $playerRange,
            $previousFrom,
            $previousTo,
        ): array {
            $calendar = $this->calendar($calendarFrom, $calendarTo);
            $currentSummary = $this->summary($from, $to);
            $previousSummary = $this->summary($previousFrom, $previousTo);
            $daysInPeriod = $from->diffInDays($to) + 1;
            $weekdayAverage = $this->weekdayAverage($from, $to);

            return [
                'period' => [
                    'range' => $this->rangeLabel($from, $to),
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'previous_from' => $previousFrom->toDateString(),
                    'previous_to' => $previousTo->toDateString(),
                ],
                'calendar' => $calendar,
                'summary' => [
                    'current' => $currentSummary,
                    'previous' => $previousSummary,
                ],
                'weekday_average' => [
                    'available' => $daysInPeriod >= 28,
                    'days_in_period' => $daysInPeriod,
                    'days' => $weekdayAverage,
                    'busiest' => $daysInPeriod >= 28 ? $this->busiestWeekday($weekdayAverage) : null,
                ],
                'peak_hours' => $this->peakHours($from, $to),
                'players' => [
                    'range' => $playerRange,
                    'row_limit' => $playerRange === 'all' ? self::PLAYER_BOOKING_LIMIT : null,
                    'capped' => $playerRange === 'all',
                    'items' => $this->mostActivePlayers($playerFrom, $playerTo, $playerRange === 'all'),
                ],
                'cancellations' => $this->cancellations($from, $to),
            ];
        });
    }

    private function rangeBounds(string $range): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        return match ($range) {
            'last_month' => [
                $today->subMonthNoOverflow()->startOfMonth(),
                $today->subMonthNoOverflow()->endOfMonth(),
            ],
            'last_3_months' => [$today->subMonthsNoOverflow(2)->startOfMonth(), $today],
            default => [$today->startOfMonth(), $today],
        };
    }

    private function playerBounds(string $range): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        return match ($range) {
            '7d' => [$today->subDays(6), $today],
            '3m' => [$today->subMonthsNoOverflow(2)->startOfMonth(), $today],
            'all' => [null, null],
            default => [$today->subDays(29), $today],
        };
    }

    private function rangeLabel(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $from->toDateString().' to '.$to->toDateString();
    }

    private function calendar(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dateFrom = $from->toDateString();
        $dateTo = $to->toDateString();
        $daily = DB::table('bookings')
            ->select('date')
            ->selectRaw('COUNT(*) AS booking_count')
            ->where('status', 'paid')
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy(fn ($row) => (string) $row->date);

        $hours = DB::table('booking_slots')
            ->select('date')
            ->selectRaw('SUM('.$this->durationHoursSql('start_time', 'end_time').') AS booked_hours')
            ->where('is_active', true)
            ->whereBetween('date', [$dateFrom, $dateTo])
            ->groupBy('date')
            ->get()
            ->keyBy(fn ($row) => (string) $row->date);

        $levels = $this->calendarQuartiles($dateFrom, $dateTo);
        $days = [];

        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $date = $day->toDateString();
            $count = (int) ($daily->get($date)->booking_count ?? 0);
            $days[] = [
                'date' => $date,
                'bookings' => $count,
                'booked_hours' => round((float) ($hours->get($date)->booked_hours ?? 0), 2),
                'level' => $this->level($count, $levels),
            ];
        }

        return [
            'month' => $from->format('Y-m'),
            'quartiles' => $levels,
            'days' => $days,
        ];
    }

    private function calendarQuartiles(string $from, string $to): array
    {
        $sql = <<<'SQL'
            WITH daily AS (
                SELECT COUNT(*) AS booking_count
                FROM bookings
                WHERE status = 'paid' AND date BETWEEN ? AND ?
                GROUP BY date
            ),
            ranked AS (
                SELECT booking_count, NTILE(4) OVER (ORDER BY booking_count) AS quartile
                FROM daily
                WHERE booking_count > 0
            )
            SELECT
                MAX(CASE WHEN quartile = 1 THEN booking_count END) AS q1,
                MAX(CASE WHEN quartile = 2 THEN booking_count END) AS q2,
                MAX(CASE WHEN quartile = 3 THEN booking_count END) AS q3,
                MAX(CASE WHEN quartile = 4 THEN booking_count END) AS q4
            FROM ranked
        SQL;
        $row = DB::selectOne($sql, [$from, $to]);

        return [
            'q1' => (int) ($row->q1 ?? 0),
            'q2' => (int) ($row->q2 ?? $row->q1 ?? 0),
            'q3' => (int) ($row->q3 ?? $row->q2 ?? $row->q1 ?? 0),
            'q4' => (int) ($row->q4 ?? $row->q3 ?? $row->q2 ?? $row->q1 ?? 0),
        ];
    }

    private function level(int $count, array $quartiles): int
    {
        if ($count <= 0) {
            return 0;
        }

        foreach (['q1', 'q2', 'q3'] as $index => $key) {
            if ($count <= $quartiles[$key]) {
                return $index + 1;
            }
        }

        return 4;
    }

    private function weekdayAverage(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $driver = DB::connection()->getDriverName();
        $dateExpression = $driver === 'pgsql' ? 'CAST(? AS DATE)' : 'date(?)';
        $nextDay = $driver === 'pgsql'
            ? '(day + INTERVAL \'1 day\')::date'
            : "date(day, '+1 day')";
        $weekday = $driver === 'pgsql'
            ? 'EXTRACT(DOW FROM calendar.day)::integer'
            : "CAST(strftime('%w', calendar.day) AS INTEGER)";

        $sql = <<<SQL
            WITH RECURSIVE calendar(day) AS (
                SELECT {$dateExpression}
                UNION ALL
                SELECT {$nextDay} FROM calendar WHERE day < {$dateExpression}
            ),
            daily AS (
                SELECT date, COUNT(*) AS booking_count
                FROM bookings
                WHERE status = 'paid' AND date BETWEEN ? AND ?
                GROUP BY date
            )
            SELECT {$weekday} AS weekday,
                   AVG(COALESCE(daily.booking_count, 0)) AS average_bookings,
                   COUNT(*) AS days_count
            FROM calendar
            LEFT JOIN daily ON daily.date = calendar.day
            GROUP BY {$weekday}
            ORDER BY {$weekday}
        SQL;

        return array_map(static fn ($row) => [
            'weekday' => (int) $row->weekday,
            'average_bookings' => round((float) $row->average_bookings, 2),
            'days_count' => (int) $row->days_count,
        ], DB::select($sql, [
            $from->toDateString(),
            $to->toDateString(),
            $from->toDateString(),
            $to->toDateString(),
        ]));
    }

    private function busiestWeekday(array $averages): ?int
    {
        if ($averages === []) {
            return null;
        }

        $busiest = collect($averages)->sortByDesc('average_bookings')->first();

        return (int) $busiest['weekday'];
    }

    private function peakHours(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $driver = DB::connection()->getDriverName();
        $weekday = $this->weekdaySql('date');
        $hour = $driver === 'pgsql'
            ? 'EXTRACT(HOUR FROM start_time)::integer'
            : "CAST(strftime('%H', start_time) AS INTEGER)";
        $duration = $this->durationHoursSql('start_time', 'end_time');
        $sql = <<<SQL
            WITH grid AS (
                SELECT {$weekday} AS weekday, {$hour} AS hour, SUM({$duration}) AS booked_hours
                FROM booking_slots
                WHERE is_active = TRUE AND date BETWEEN ? AND ?
                GROUP BY {$weekday}, {$hour}
            ),
            ranked AS (
                SELECT weekday, hour, booked_hours,
                       NTILE(4) OVER (ORDER BY booked_hours) AS level
                FROM grid
                WHERE booked_hours > 0
            )
            SELECT weekday, hour, booked_hours, level
            FROM ranked
            ORDER BY weekday, hour
        SQL;

        $booked = DB::select($sql, [$from->toDateString(), $to->toDateString()]);
        $available = $this->availableHoursGrid($from, $to);
        $bookedByCell = [];
        foreach ($booked as $row) {
            $bookedByCell[(int) $row->weekday.':'.(int) $row->hour] = $row;
        }

        $grid = $available['grid'];
        $availableKeys = [];
        foreach ($grid as $cell) {
            $availableKeys[$cell['weekday'].':'.$cell['hour']] = true;
        }
        foreach ($booked as $row) {
            $key = (int) $row->weekday.':'.(int) $row->hour;
            if (!isset($availableKeys[$key])) {
                $grid[] = [
                    'weekday' => (int) $row->weekday,
                    'hour' => (int) $row->hour,
                    'available_hours' => 0.0,
                ];
            }
        }
        usort($grid, static fn (array $left, array $right): int => [$left['weekday'], $left['hour']] <=> [$right['weekday'], $right['hour']]);

        return array_map(static function (array $cell) use ($bookedByCell): array {
            $key = $cell['weekday'].':'.$cell['hour'];
            $row = $bookedByCell[$key] ?? null;
            $bookedHours = (float) ($row->booked_hours ?? 0);
            $availableHours = (float) $cell['available_hours'];

            return [
                'weekday' => $cell['weekday'],
                'hour' => $cell['hour'],
                'booked_hours' => round($bookedHours, 2),
                'available_hours' => round($availableHours, 2),
                'fill_rate' => $availableHours > 0
                    ? round(min(1, $bookedHours / $availableHours), 4)
                    : 0,
                'level' => (int) ($row->level ?? 0),
            ];
        }, $available['grid']);
    }

    private function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $statuses = DB::table('bookings')
            ->whereBetween('date', [$fromDate, $toDate])
            ->selectRaw("SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) AS paid")
            ->selectRaw("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending")
            ->selectRaw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled")
            ->selectRaw("SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed")
            ->first();

        $bookedHours = (float) DB::table('booking_slots')
            ->where('is_active', true)
            ->whereBetween('date', [$fromDate, $toDate])
            ->selectRaw('COALESCE(SUM('.$this->durationHoursSql('start_time', 'end_time').'), 0) AS total')
            ->value('total');
        $available = $this->availableHoursGrid($from, $to);
        $occupancy = $available['total_hours'] > 0
            ? round($bookedHours / $available['total_hours'] * 100, 2)
            : 0.0;
        $revenue = $this->revenue($from, $to);

        return [
            'paid_bookings' => (int) ($statuses->paid ?? 0),
            'pending_bookings' => (int) ($statuses->pending ?? 0),
            'cancelled_bookings' => (int) ($statuses->cancelled ?? 0),
            'confirmed_bookings' => (int) ($statuses->confirmed ?? 0),
            'booked_hours' => round($bookedHours, 2),
            'available_hours' => round($available['total_hours'], 2),
            'occupancy_percent' => $occupancy,
            ...$revenue,
        ];
    }

    private function availableHoursGrid(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $settings = BusinessSetting::current();
        $driver = DB::connection()->getDriverName();
        $dateExpression = $driver === 'pgsql' ? 'CAST(? AS DATE)' : 'date(?)';
        $nextDay = $driver === 'pgsql'
            ? '(day + INTERVAL \'1 day\')::date'
            : "date(day, '+1 day')";
        $previousDay = $driver === 'pgsql'
            ? '(d.day - INTERVAL \'1 day\')::date'
            : "date(d.day, '-1 day')";
        $weekday = $driver === 'pgsql'
            ? 'EXTRACT(DOW FROM %s)::integer'
            : "CAST(strftime('%%w', %s) AS INTEGER)";
        $clockMinutes = fn (string $column): string => $driver === 'pgsql'
            ? "(EXTRACT(EPOCH FROM {$column}) / 60)::integer"
            : "(CAST(strftime('%H', {$column}) AS INTEGER) * 60 + CAST(strftime('%M', {$column}) AS INTEGER))";
        $currentWeekday = sprintf($weekday, 'd.day');
        $previousWeekday = sprintf($weekday, $previousDay);
        $closedWeekdays = $settings->closed_weekdays;
        $closedClause = $closedWeekdays === []
            ? ''
            : 'AND '.$currentWeekday.' NOT IN ('.implode(',', array_fill(0, count($closedWeekdays), '?')).')';

        $sql = <<<SQL
            WITH RECURSIVE
            calendar(day) AS (
                SELECT {$dateExpression}
                UNION ALL
                SELECT {$nextDay} FROM calendar WHERE day < {$dateExpression}
            ),
            settings AS (
                SELECT CAST(? AS INTEGER) AS open_hour,
                       CAST(? AS INTEGER) AS close_hour,
                       CAST(? AS INTEGER) AS step_minutes
            ),
            ticks(minute_of_day) AS (
                SELECT 0 FROM settings
                UNION ALL
                SELECT minute_of_day + settings.step_minutes
                FROM ticks CROSS JOIN settings
                WHERE minute_of_day + settings.step_minutes < 1440
            ),
            available AS (
                SELECT d.day,
                       {$currentWeekday} AS weekday,
                       CAST(t.minute_of_day / 60 AS INTEGER) AS hour,
                       s.step_minutes
                FROM calendar d
                CROSS JOIN ticks t
                CROSS JOIN settings s
                JOIN courts c ON c.status = 'active'
                WHERE (
                    (s.open_hour < s.close_hour
                        AND t.minute_of_day >= s.open_hour * 60
                        AND t.minute_of_day + s.step_minutes <= s.close_hour * 60)
                    OR (s.open_hour >= s.close_hour
                        AND (t.minute_of_day >= s.open_hour * 60
                            OR t.minute_of_day + s.step_minutes <= s.close_hour * 60))
                )
                {$closedClause}
                AND NOT EXISTS (
                    SELECT 1 FROM court_closures cc
                    WHERE cc.date = d.day AND (cc.court_id IS NULL OR cc.court_id = c.id)
                )
                AND NOT EXISTS (
                    SELECT 1 FROM specific_date_time_closed sc
                    WHERE sc.date = d.day
                      AND t.minute_of_day + s.step_minutes >
                          CASE WHEN {$clockMinutes('sc.time_closing')} = 0
                              THEN 1440 ELSE {$clockMinutes('sc.time_closing')} END
                )
                AND NOT EXISTS (
                    SELECT 1 FROM weekly_court_closures wc
                    WHERE wc.active = TRUE
                      AND (wc.court_id IS NULL OR wc.court_id = c.id)
                      AND (
                        (wc.weekday = {$currentWeekday}
                          AND t.minute_of_day < CASE
                            WHEN {$clockMinutes('wc.end_time')} <= {$clockMinutes('wc.start_time')}
                            THEN {$clockMinutes('wc.end_time')} + 1440
                            ELSE {$clockMinutes('wc.end_time')} END
                          AND t.minute_of_day + s.step_minutes > {$clockMinutes('wc.start_time')})
                        OR (wc.weekday = {$previousWeekday}
                          AND {$clockMinutes('wc.end_time')} <= {$clockMinutes('wc.start_time')}
                          AND t.minute_of_day + 1440 < {$clockMinutes('wc.end_time')} + 1440
                          AND t.minute_of_day + s.step_minutes + 1440 > {$clockMinutes('wc.start_time')})
                      )
                )
                AND NOT EXISTS (
                    SELECT 1 FROM court_blocks b
                    WHERE (b.court_id IS NULL OR b.court_id = c.id)
                      AND (
                        (b.block_date = d.day
                          AND t.minute_of_day < CASE
                            WHEN {$clockMinutes('b.end_time')} <= {$clockMinutes('b.start_time')}
                            THEN {$clockMinutes('b.end_time')} + 1440
                            ELSE {$clockMinutes('b.end_time')} END
                          AND t.minute_of_day + s.step_minutes > {$clockMinutes('b.start_time')})
                        OR (b.block_date = {$previousDay}
                          AND {$clockMinutes('b.end_time')} <= {$clockMinutes('b.start_time')}
                          AND t.minute_of_day + 1440 < {$clockMinutes('b.end_time')} + 1440
                          AND t.minute_of_day + s.step_minutes + 1440 > {$clockMinutes('b.start_time')})
                      )
                )
            )
            SELECT weekday, hour,
                   SUM(step_minutes) / 60.0 AS available_hours,
                   SUM(SUM(step_minutes)) OVER () / 60.0 AS total_hours
            FROM available
            GROUP BY weekday, hour
            ORDER BY weekday, hour
        SQL;

        $bindings = [
            $from->toDateString(),
            $to->toDateString(),
            (int) $settings->open_hour,
            (int) $settings->close_hour,
            (int) $settings->step_minutes,
            ...array_map('intval', $closedWeekdays),
        ];
        $rows = DB::select($sql, $bindings);
        $grid = array_map(static fn ($row) => [
            'weekday' => (int) $row->weekday,
            'hour' => (int) $row->hour,
            'available_hours' => round((float) $row->available_hours, 2),
        ], $rows);

        return [
            'grid' => $grid,
            'total_hours' => $rows === [] ? 0.0 : (float) $rows[0]->total_hours,
        ];
    }

    private function revenue(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = $from->startOfDay();
        $end = $to->endOfDay();
        $bookingCash = (float) DB::table('payment_reference AS p')
            ->whereNotNull('p.confirmed_at')
            ->whereBetween('p.confirmed_at', [$start, $end])
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('bookings AS b')
                    ->whereColumn('b.payment_reference_id', 'p.id');
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('card_purchases AS cp')
                    ->whereColumn('cp.payment_reference_id', 'p.id');
            })
            ->sum('p.cash_paid');

        $membershipSales = (float) DB::table('card_purchases')
            ->where('status', 'paid')
            ->whereNotNull('paid_at')
            ->whereBetween('paid_at', [$start, $end])
            ->sum('amount_due');

        $creditsUsed = (float) DB::table('bookings')
            ->where('status', 'paid')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('COALESCE(SUM(given_used + reserved_used), 0) AS total')
            ->value('total');

        $cashTotal = $bookingCash + $membershipSales;
        $paidBookingCount = (int) DB::table('bookings')
            ->where('status', 'paid')
            ->whereNotNull('confirmed_at')
            ->whereBetween('confirmed_at', [$start, $end])
            ->count();

        return [
            'booking_cash_collected' => round($bookingCash, 2),
            'membership_card_sales' => round($membershipSales, 2),
            'total_cash_collected' => round($cashTotal, 2),
            'average_booking_cash' => $paidBookingCount > 0
                ? round($bookingCash / $paidBookingCount, 2)
                : 0.0,
            'membership_cash_share_percent' => $cashTotal > 0
                ? round($membershipSales / $cashTotal * 100, 2)
                : 0.0,
            'credits_used_on_bookings' => round($creditsUsed, 2),
        ];
    }

    private function cancellations(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $weekday = $this->weekdaySql('date');
        $rows = DB::table('bookings')
            ->selectRaw($weekday.' AS weekday')
            ->selectRaw('COUNT(*) AS bookings')
            ->selectRaw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled")
            ->selectRaw("CASE WHEN COUNT(*) = 0 THEN 0 ELSE 1.0 * SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) / COUNT(*) END AS cancellation_rate")
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupByRaw($weekday)
            ->orderByRaw($weekday)
            ->get()
            ->map(static fn ($row) => [
                'weekday' => (int) $row->weekday,
                'bookings' => (int) $row->bookings,
                'cancelled' => (int) $row->cancelled,
                'rate' => round((float) $row->cancellation_rate, 4),
            ])
            ->values()
            ->all();

        return [
            'by_weekday' => $rows,
            'current_pending_count' => (int) DB::table('bookings')->where('status', 'pending')->count(),
            'cancelled_label' => 'Cancelled (includes expired unpaid holds)',
        ];
    }

    private function mostActivePlayers(?CarbonImmutable $from, ?CarbonImmutable $to, bool $cap): array
    {
        $bookingRows = DB::table('bookings AS b')
            ->join('users AS u', 'u.user_id', '=', 'b.user_id')
            ->where('u.role', 'user')
            ->where('b.status', 'paid')
            ->when($from && $to, fn ($query) => $query->whereBetween('b.date', [$from->toDateString(), $to->toDateString()]))
            ->select(['b.id', 'b.user_id', 'b.date'])
            ->when($cap, fn ($query) => $query->orderByDesc('b.date')->orderByDesc('b.id')->limit(self::PLAYER_BOOKING_LIMIT));

        $duration = $this->durationHoursSql('s.start_time', 's.end_time');
        $bookingStats = DB::query()
            ->fromSub($bookingRows, 'paid_bookings')
            ->join('users AS u', 'u.user_id', '=', 'paid_bookings.user_id')
            ->leftJoin('booking_slots AS s', function ($join) {
                $join->on('s.booking_id', '=', 'paid_bookings.id')
                    ->where('s.is_active', '=', true);
            })
            ->groupBy('paid_bookings.user_id', 'u.name', 'u.username')
            ->select(['paid_bookings.user_id', 'u.name', 'u.username'])
            ->selectRaw('COUNT(DISTINCT paid_bookings.id) AS paid_bookings')
            ->selectRaw('COALESCE(SUM('.$duration.'), 0) AS booked_hours');

        $playerRows = DB::table('open_play_result_players AS p')
            ->join('open_play_results AS r', 'r.id', '=', 'p.open_play_result_id')
            ->join('users AS u', 'u.user_id', '=', 'p.user_id')
            ->where('u.role', 'user')
            ->where('p.is_active', true)
            ->where('r.status', 'finalized')
            ->whereNotNull('r.finalized_at')
            ->when($from && $to, fn ($query) => $query->whereBetween('r.open_play_date', [$from->toDateString(), $to->toDateString()]))
            ->select(['p.user_id', 'p.open_play_result_id', 'r.open_play_date'])
            ->when($cap, fn ($query) => $query->orderByDesc('r.open_play_date')->orderByDesc('p.id')->limit(self::PLAYER_BOOKING_LIMIT));
        $openPlayStats = DB::query()
            ->fromSub($playerRows, 'finalized_players')
            ->groupBy('finalized_players.user_id')
            ->select('finalized_players.user_id')
            ->selectRaw('COUNT(DISTINCT finalized_players.open_play_result_id) AS open_play_sessions');

        return DB::table('users AS u')
            ->leftJoinSub($bookingStats, 'bs', 'bs.user_id', '=', 'u.user_id')
            ->leftJoinSub($openPlayStats, 'ops', 'ops.user_id', '=', 'u.user_id')
            ->where('u.role', 'user')
            ->where(function ($query) {
                $query->whereNotNull('bs.user_id')->orWhereNotNull('ops.user_id');
            })
            ->orderByDesc('paid_bookings')
            ->orderByDesc('booked_hours')
            ->orderBy('u.username')
            ->limit(10)
            ->get([
                'u.name AS display_name',
                'u.username',
                DB::raw('COALESCE(bs.paid_bookings, 0) AS paid_bookings'),
                DB::raw('ROUND(COALESCE(bs.booked_hours, 0), 2) AS booked_hours'),
                DB::raw('COALESCE(ops.open_play_sessions, 0) AS open_play_sessions'),
            ])
            ->map(static fn ($row) => [
                'display_name' => $row->display_name,
                'username' => $row->username,
                'paid_bookings' => (int) $row->paid_bookings,
                'booked_hours' => round((float) $row->booked_hours, 2),
                'open_play_sessions' => (int) $row->open_play_sessions,
            ])
            ->all();
    }

    private function durationHoursSql(string $startColumn, string $endColumn): string
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $start = "(EXTRACT(EPOCH FROM {$startColumn}) / 60.0)";
            $end = "(EXTRACT(EPOCH FROM {$endColumn}) / 60.0)";
        } else {
            $start = "(CAST(strftime('%H', {$startColumn}) AS INTEGER) * 60 + CAST(strftime('%M', {$startColumn}) AS INTEGER))";
            $end = "(CAST(strftime('%H', {$endColumn}) AS INTEGER) * 60 + CAST(strftime('%M', {$endColumn}) AS INTEGER))";
        }

        return "(CASE WHEN {$end} <= {$start} THEN ({$end} + 1440 - {$start}) ELSE ({$end} - {$start}) END) / 60.0";
    }

    private function weekdaySql(string $dateColumn): string
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? "EXTRACT(DOW FROM {$dateColumn})::integer"
            : "CAST(strftime('%w', {$dateColumn}) AS INTEGER)";
    }
}
