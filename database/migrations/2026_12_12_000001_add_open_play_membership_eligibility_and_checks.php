<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            Schema::table('open_play_result_players', function (Blueprint $table) {
                $table->boolean('is_member_at_entry')->default(false);
            });

            DB::table('open_play_result_players')
                ->whereNotNull('membership_profile_id')
                ->whereIn('open_play_result_id', function ($query) {
                    $query->select('id')
                        ->from('open_play_results')
                        ->where('status', 'draft');
                })
                ->update(['is_member_at_entry' => true]);

            $this->assertExistingRowsAreValid();

            $driver = DB::connection()->getDriverName();
            if ($driver === 'pgsql') {
                DB::statement(
                    'ALTER TABLE open_play_results ADD CONSTRAINT open_play_results_status_check '
                    ."CHECK (status IN ('draft', 'finalized'))"
                );
                DB::statement(
                    'ALTER TABLE open_play_result_players ADD CONSTRAINT open_play_result_players_type_check '
                    ."CHECK (player_type IN ('account', 'guest'))"
                );
                DB::statement(
                    'ALTER TABLE open_play_result_players ADD CONSTRAINT open_play_result_players_score_check '
                    .'CHECK (wins >= 0 AND losses >= 0)'
                );
            } elseif ($driver === 'sqlite') {
                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER open_play_results_status_insert_check
                    BEFORE INSERT ON open_play_results
                    FOR EACH ROW
                    WHEN NEW.status NOT IN ('draft', 'finalized')
                    BEGIN
                        SELECT RAISE(ABORT, 'open_play_results.status is invalid');
                    END
                SQL);
                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER open_play_results_status_update_check
                    BEFORE UPDATE OF status ON open_play_results
                    FOR EACH ROW
                    WHEN NEW.status NOT IN ('draft', 'finalized')
                    BEGIN
                        SELECT RAISE(ABORT, 'open_play_results.status is invalid');
                    END
                SQL);
                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER open_play_result_players_insert_check
                    BEFORE INSERT ON open_play_result_players
                    FOR EACH ROW
                    WHEN NEW.player_type NOT IN ('account', 'guest')
                      OR NEW.wins < 0
                      OR NEW.losses < 0
                    BEGIN
                        SELECT RAISE(ABORT, 'open_play_result_players values are invalid');
                    END
                SQL);
                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER open_play_result_players_update_check
                    BEFORE UPDATE OF player_type, wins, losses ON open_play_result_players
                    FOR EACH ROW
                    WHEN NEW.player_type NOT IN ('account', 'guest')
                      OR NEW.wins < 0
                      OR NEW.losses < 0
                    BEGIN
                        SELECT RAISE(ABORT, 'open_play_result_players values are invalid');
                    END
                SQL);
            } else {
                throw new RuntimeException("Open-play integrity checks do not support the [{$driver}] database driver.");
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'pgsql') {
                DB::statement('ALTER TABLE open_play_result_players DROP CONSTRAINT open_play_result_players_score_check');
                DB::statement('ALTER TABLE open_play_result_players DROP CONSTRAINT open_play_result_players_type_check');
                DB::statement('ALTER TABLE open_play_results DROP CONSTRAINT open_play_results_status_check');
            } elseif ($driver === 'sqlite') {
                DB::unprepared('DROP TRIGGER IF EXISTS open_play_result_players_update_check');
                DB::unprepared('DROP TRIGGER IF EXISTS open_play_result_players_insert_check');
                DB::unprepared('DROP TRIGGER IF EXISTS open_play_results_status_update_check');
                DB::unprepared('DROP TRIGGER IF EXISTS open_play_results_status_insert_check');
            } else {
                throw new RuntimeException("Open-play integrity checks do not support the [{$driver}] database driver.");
            }

            Schema::table('open_play_result_players', function (Blueprint $table) {
                $table->dropColumn('is_member_at_entry');
            });
        });
    }

    private function assertExistingRowsAreValid(): void
    {
        $invalidResult = DB::table('open_play_results')
            ->whereNotIn('status', ['draft', 'finalized'])
            ->exists();
        $invalidPlayer = DB::table('open_play_result_players')
            ->whereNotIn('player_type', ['account', 'guest'])
            ->orWhere('wins', '<', 0)
            ->orWhere('losses', '<', 0)
            ->exists();

        if ($invalidResult || $invalidPlayer) {
            throw new RuntimeException('Existing open-play result rows violate the new integrity checks.');
        }
    }
};
