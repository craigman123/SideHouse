<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::transaction(function (): void {
                DB::statement('ALTER TABLE memberships DROP CONSTRAINT memberships_status_check');
                DB::statement(
                    'ALTER TABLE memberships ADD CONSTRAINT memberships_status_check '
                    ."CHECK (status IN ('active', 'expired', 'cancelled', 'removed'))"
                );
            });

            return;
        }

        if ($driver === 'sqlite') {
            Schema::table('memberships', function (Blueprint $table): void {
                $table->enum('status', ['active', 'expired', 'cancelled', 'removed'])
                    ->default('active')
                    ->change();
            });

            return;
        }

        throw new \LogicException("Membership status migration does not support the [{$driver}] database driver.");
    }

    public function down(): void
    {
        throw new \LogicException('The removed membership status migration is forward-only.');
    }
};
