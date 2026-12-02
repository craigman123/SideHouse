<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('court_block_id')
                ->nullable()
                ->after('court_id')
                ->index()
                ->constrained('court_blocks')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropForeign(['court_block_id']);
            $table->dropIndex(['court_block_id']);
            $table->dropColumn('court_block_id');
        });
    }
};
