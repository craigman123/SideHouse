<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['pgsql', 'sqlite'], true)) {
            return;
        }

        $userDups = DB::table('bookings')
            ->selectRaw('court_block_id, user_id, COUNT(*) as aggregate')
            ->whereNotNull('court_block_id')
            ->whereNotNull('user_id')
            ->whereNotIn('status', ['cancelled', 'expired', 'refunded'])
            ->groupBy('court_block_id', 'user_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();
        if ($userDups > 0) {
            throw new \RuntimeException('Duplicate active user open play bookings exist; resolve before applying unique index.');
        }

        $guestEmailDups = DB::table('bookings')
            ->selectRaw('court_block_id, LOWER(TRIM(email)) as normalized_email, COUNT(*) as aggregate')
            ->whereNotNull('court_block_id')
            ->whereNull('user_id')
            ->whereNotNull('email')
            ->whereRaw("TRIM(email) <> ''")
            ->whereNotIn('status', ['cancelled', 'expired', 'refunded'])
            ->groupByRaw('court_block_id, LOWER(TRIM(email))')
            ->havingRaw('COUNT(*) > 1')
            ->count();
        if ($guestEmailDups > 0) {
            throw new \RuntimeException('Duplicate active guest email open play bookings exist; resolve before applying unique index.');
        }

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX bookings_open_play_user_unique
            ON bookings (court_block_id, user_id)
            WHERE court_block_id IS NOT NULL
              AND user_id IS NOT NULL
              AND status NOT IN ('cancelled', 'expired', 'refunded')
        SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX bookings_open_play_guest_email_unique
            ON bookings (court_block_id, LOWER(TRIM(email)))
            WHERE court_block_id IS NOT NULL
              AND user_id IS NULL
              AND email IS NOT NULL
              AND TRIM(email) <> ''
              AND status NOT IN ('cancelled', 'expired', 'refunded')
        SQL);

        if ($driver === 'pgsql') {
            $guestPhoneDups = DB::table('bookings')
                ->selectRaw("court_block_id, regexp_replace(contact_number, '[^0-9]', '', 'g') as normalized_phone, COUNT(*) as aggregate")
                ->whereNotNull('court_block_id')
                ->whereNull('user_id')
                ->whereNotNull('contact_number')
                ->whereRaw("regexp_replace(contact_number, '[^0-9]', '', 'g') <> ''")
                ->whereNotIn('status', ['cancelled', 'expired', 'refunded'])
                ->groupByRaw("court_block_id, regexp_replace(contact_number, '[^0-9]', '', 'g')")
                ->havingRaw('COUNT(*) > 1')
                ->count();
            if ($guestPhoneDups > 0) {
                throw new \RuntimeException('Duplicate active guest contact open play bookings exist; resolve before applying unique index.');
            }

            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX bookings_open_play_guest_contact_unique
                ON bookings (court_block_id, regexp_replace(contact_number, '[^0-9]', '', 'g'))
                WHERE court_block_id IS NOT NULL
                  AND user_id IS NULL
                  AND contact_number IS NOT NULL
                  AND regexp_replace(contact_number, '[^0-9]', '', 'g') <> ''
                  AND status NOT IN ('cancelled', 'expired', 'refunded')
            SQL);
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['pgsql', 'sqlite'], true)) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS bookings_open_play_guest_contact_unique');
        DB::statement('DROP INDEX IF EXISTS bookings_open_play_guest_email_unique');
        DB::statement('DROP INDEX IF EXISTS bookings_open_play_user_unique');
    }
};
