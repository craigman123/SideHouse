<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_play_result_players', function (Blueprint $table) {
            $table->string('guest_email', 255)->nullable();
            $table->string('guest_phone', 20)->nullable();
        });

        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::statement(
                'ALTER TABLE open_play_result_players ADD CONSTRAINT open_play_result_players_guest_contact_check '
                ."CHECK (player_type = 'guest' OR (guest_email IS NULL AND guest_phone IS NULL))"
            );
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER open_play_result_players_guest_contact_insert_check
                BEFORE INSERT ON open_play_result_players
                FOR EACH ROW
                WHEN NOT (NEW.player_type = 'guest' OR (NEW.guest_email IS NULL AND NEW.guest_phone IS NULL))
                BEGIN
                    SELECT RAISE(ABORT, 'open_play_result_players guest contact fields are invalid');
                END
            SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER open_play_result_players_guest_contact_update_check
                BEFORE UPDATE OF player_type, guest_email, guest_phone ON open_play_result_players
                FOR EACH ROW
                WHEN NOT (NEW.player_type = 'guest' OR (NEW.guest_email IS NULL AND NEW.guest_phone IS NULL))
                BEGIN
                    SELECT RAISE(ABORT, 'open_play_result_players guest contact fields are invalid');
                END
            SQL);
        } else {
            throw new \LogicException('Guest contact constraints are supported only on PostgreSQL and SQLite.');
        }

        DB::statement(
            'CREATE UNIQUE INDEX open_play_result_players_result_guest_email_unique '
            .'ON open_play_result_players (open_play_result_id, lower(guest_email)) '
            .'WHERE guest_email IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX open_play_result_players_result_guest_email_unique');

        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::statement(
                'ALTER TABLE open_play_result_players DROP CONSTRAINT open_play_result_players_guest_contact_check'
            );
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS open_play_result_players_guest_contact_update_check');
            DB::unprepared('DROP TRIGGER IF EXISTS open_play_result_players_guest_contact_insert_check');
        }

        Schema::table('open_play_result_players', function (Blueprint $table) {
            $table->dropColumn(['guest_email', 'guest_phone']);
        });
    }
};
