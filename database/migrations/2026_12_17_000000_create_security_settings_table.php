<?php

/*
 * Manual PostgreSQL equivalent; do not run against Supabase unless separately
 * authorized:
 *
 * CREATE TABLE security_settings (
 *     id BIGSERIAL PRIMARY KEY,
 *     "key" TEXT NOT NULL,
 *     value TEXT NOT NULL,
 *     updated_by BIGINT NULL,
 *     created_at TIMESTAMP NULL,
 *     updated_at TIMESTAMP NULL,
 *     CONSTRAINT security_settings_key_unique UNIQUE ("key"),
 *     CONSTRAINT security_settings_updated_by_foreign
 *         FOREIGN KEY (updated_by)
 *         REFERENCES users (user_id)
 *         ON DELETE SET NULL
 * );
 * ALTER TABLE security_settings ENABLE ROW LEVEL SECURITY;
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_settings', function (Blueprint $table) {
            $table->id();
            $table->text('key')->unique('security_settings_key_unique');
            $table->text('value');
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users', 'user_id')
                ->nullOnDelete();
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE security_settings ENABLE ROW LEVEL SECURITY;');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('security_settings');
    }
};
