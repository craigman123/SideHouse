<?php

/*
 * Manual PostgreSQL equivalent, approved for documentation only; do not run
 * against Supabase unless separately authorized:
 *
 * CREATE TABLE passkeys (
 *     id BIGSERIAL PRIMARY KEY,
 *     authenticatable_id BIGINT NOT NULL,
 *     name TEXT NOT NULL,
 *     credential_id TEXT NOT NULL UNIQUE,
 *     data JSON NOT NULL,
 *     last_used_at TIMESTAMP NULL,
 *     created_at TIMESTAMP NULL,
 *     updated_at TIMESTAMP NULL,
 *     CONSTRAINT passkeys_authenticatable_fk
 *         FOREIGN KEY (authenticatable_id)
 *         REFERENCES users (user_id)
 *         ON DELETE CASCADE
 * );
 * CREATE INDEX passkeys_authenticatable_id_index
 *     ON passkeys (authenticatable_id);
 * ALTER TABLE passkeys ENABLE ROW LEVEL SECURITY;
 *
 * If this SQL is run by hand, reconcile Laravel's migration tracking before
 * running `php artisan migrate` so Laravel does not try to create the table again.
 */

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table
                ->foreignIdFor(User::class, 'authenticatable_id')
                ->constrained(table: 'users', indexName: 'passkeys_authenticatable_fk')
                ->cascadeOnDelete();
            $table->index('authenticatable_id', 'passkeys_authenticatable_id_index');
            $table->text('name');
            $table->text('credential_id')->unique('passkeys_credential_id_unique');
            $table->json('data');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE passkeys ENABLE ROW LEVEL SECURITY;');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
