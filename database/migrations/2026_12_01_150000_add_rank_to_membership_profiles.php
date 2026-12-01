<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_profiles', function (Blueprint $table) {
            $table->string('rank', 32)->default('member');
        });
    }

    public function down(): void
    {
        Schema::table('membership_profiles', function (Blueprint $table) {
            $table->dropColumn('rank');
        });
    }
};
