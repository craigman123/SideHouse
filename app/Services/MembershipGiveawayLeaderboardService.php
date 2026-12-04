<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;

class MembershipGiveawayLeaderboardService
{
    private const CACHE_KEY = 'membership-giveaway-leaderboard:v1';

    public function get(): array
    {
        return Cache::remember(
            self::CACHE_KEY,
            now()->addMinutes(5),
            fn (): array => $this->build(),
        );
    }

    private function build(): array
    {
        $now = CarbonImmutable::now('Asia/Manila');
        $completedBookings = $this->completedBookings($now);

        return [
            'as_of' => $now->toIso8601String(),
            'categories' => [
                [
                    'key' => 'purchase',
                    'label' => 'Highest purchase',
                    'rows' => $this->topPurchases(),
                ],
                [
                    'key' => 'bookings',
                    'label' => 'Highest bookings',
                    'rows' => $this->formatRows(
                        $completedBookings->clone()->orderByDesc('booking_count')->orderBy('users.name')->limit(20)->get(),
                        static fn (object $row): string => (int) $row->booking_count.' '.((int) $row->booking_count === 1 ? 'booking' : 'bookings'),
                    ),
                ],
                [
                    'key' => 'wins',
                    'label' => 'Highest wins',
                    'rows' => $this->topWins(),
                ],
                [
                    'key' => 'court_time',
                    'label' => 'Booked court time',
                    'rows' => $this->formatRows(
                        $completedBookings->clone()->orderByDesc('booked_hours')->orderBy('users.name')->limit(20)->get(),
                        static fn (object $row): string => rtrim(rtrim(number_format((float) $row->booked_hours, 1, '.', ''), '0'), '.').' hours',
                    ),
                ],
            ],
        ];
    }

    private function topPurchases(): array
    {
        $rows = DB::table('card_purchases')
            ->join('users', 'users.user_id', '=', 'card_purchases.user_id')
            ->where('users.role', 'user')
            ->where('card_purchases.status', 'paid')
            ->groupBy('users.user_id', 'users.name', 'users.email')
            ->select('users.user_id', 'users.name', 'users.email')
            ->selectRaw('SUM(card_purchases.plan_price) AS purchase_total')
            ->orderByDesc('purchase_total')
            ->orderBy('users.name')
            ->limit(20)
            ->get();

        return $this->formatRows(
            $rows,
            static fn (object $row): string => '₱'.number_format((float) $row->purchase_total, 2).' purchased',
        );
    }

    private function topWins(): array
    {
        $rows = DB::table('open_play_result_players as players')
            ->join('open_play_results as results', 'results.id', '=', 'players.open_play_result_id')
            ->join('users', 'users.user_id', '=', 'players.user_id')
            ->where('results.status', 'finalized')
            ->where('players.is_active', true)
            ->where('players.wins', '>', 0)
            ->where('users.role', 'user')
            ->groupBy('users.user_id', 'users.name', 'users.email')
            ->select('users.user_id', 'users.name', 'users.email')
            ->selectRaw('SUM(players.wins) AS win_total')
            ->orderByDesc('win_total')
            ->orderBy('users.name')
            ->limit(20)
            ->get();

        return $this->formatRows(
            $rows,
            static fn (object $row): string => (int) $row->win_total.' '.((int) $row->win_total === 1 ? 'win' : 'wins'),
        );
    }

    private function completedBookings(CarbonImmutable $now): Builder
    {
        $driver = DB::connection()->getDriverName();
        [$slotEnd, $slotHours, $bookingEnd, $bookingHours] = $this->bookingExpressions($driver);
        $slotStats = DB::table('booking_slots')
            ->select('booking_id')
            ->selectRaw("MAX({$slotEnd}) AS scheduled_end_at")
            ->selectRaw("SUM({$slotHours}) AS scheduled_hours")
            ->groupBy('booking_id');
        $scheduledEnd = "COALESCE(slot_stats.scheduled_end_at, {$bookingEnd})";
        $scheduledHours = "COALESCE(slot_stats.scheduled_hours, {$bookingHours})";
        $asOf = $driver === 'pgsql' ? '?::timestamp' : '?';

        return DB::table('bookings')
            ->join('users', 'users.user_id', '=', 'bookings.user_id')
            ->leftJoinSub($slotStats, 'slot_stats', 'slot_stats.booking_id', '=', 'bookings.id')
            ->where('users.role', 'user')
            ->where('bookings.status', 'paid')
            ->whereRaw("{$scheduledEnd} <= {$asOf}", [$now->format('Y-m-d H:i:s')])
            ->groupBy('users.user_id', 'users.name', 'users.email')
            ->select('users.user_id', 'users.name', 'users.email')
            ->selectRaw('COUNT(bookings.id) AS booking_count')
            ->selectRaw("SUM({$scheduledHours}) AS booked_hours");
    }

    /**
     * @return array{string, string, string, string}
     */
    private function bookingExpressions(string $driver): array
    {
        if ($driver === 'sqlite') {
            $slotEnd = "datetime(booking_slots.date || ' ' || booking_slots.end_time, CASE WHEN booking_slots.end_time <= booking_slots.start_time THEN '+1 day' ELSE '+0 day' END)";
            $slotHours = "(CAST(strftime('%s', '1970-01-01 ' || booking_slots.end_time) AS INTEGER) - CAST(strftime('%s', '1970-01-01 ' || booking_slots.start_time) AS INTEGER) + CASE WHEN booking_slots.end_time <= booking_slots.start_time THEN 86400 ELSE 0 END) / 3600.0";
            $bookingEnd = "datetime(bookings.date || ' ' || bookings.end_time, CASE WHEN bookings.end_time <= bookings.start_time THEN '+1 day' ELSE '+0 day' END)";
            $bookingHours = "(CAST(strftime('%s', '1970-01-01 ' || bookings.end_time) AS INTEGER) - CAST(strftime('%s', '1970-01-01 ' || bookings.start_time) AS INTEGER) + CASE WHEN bookings.end_time <= bookings.start_time THEN 86400 ELSE 0 END) / 3600.0";

            return [$slotEnd, $slotHours, $bookingEnd, $bookingHours];
        }

        if ($driver === 'pgsql') {
            $slotEnd = "(booking_slots.date + booking_slots.end_time + CASE WHEN booking_slots.end_time <= booking_slots.start_time THEN INTERVAL '1 day' ELSE INTERVAL '0 day' END)";
            $slotHours = "(EXTRACT(EPOCH FROM (booking_slots.end_time - booking_slots.start_time)) + CASE WHEN booking_slots.end_time <= booking_slots.start_time THEN 86400 ELSE 0 END) / 3600.0";
            $bookingEnd = "(bookings.date + bookings.end_time + CASE WHEN bookings.end_time <= bookings.start_time THEN INTERVAL '1 day' ELSE INTERVAL '0 day' END)";
            $bookingHours = "(EXTRACT(EPOCH FROM (bookings.end_time - bookings.start_time)) + CASE WHEN bookings.end_time <= bookings.start_time THEN 86400 ELSE 0 END) / 3600.0";

            return [$slotEnd, $slotHours, $bookingEnd, $bookingHours];
        }

        throw new LogicException("Unsupported database driver [{$driver}] for giveaway rankings.");
    }

    private function formatRows(iterable $rows, callable $label): array
    {
        $formatted = [];
        foreach ($rows as $row) {
            $formatted[] = [
                'id' => (int) $row->user_id,
                'name' => (string) $row->name,
                'email' => (string) $row->email,
                'value' => $label($row),
            ];
        }

        return $formatted;
    }
}
