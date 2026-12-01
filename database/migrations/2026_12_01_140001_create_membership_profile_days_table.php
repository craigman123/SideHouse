<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_profile_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')
                ->constrained('membership_profiles')
                ->cascadeOnDelete();

            // ISO-8601 weekdays: 1 = Monday through 7 = Sunday.
            $table->unsignedTinyInteger('weekday');
            $table->unique(['profile_id', 'weekday']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_profile_days');
    }
};
