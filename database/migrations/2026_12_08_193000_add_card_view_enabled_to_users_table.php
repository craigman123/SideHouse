<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'card_view_enabled')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('card_view_enabled')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'card_view_enabled')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('card_view_enabled');
        });
    }
};
