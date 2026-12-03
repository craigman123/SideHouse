<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_giveaway_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('given_by_user_id')->constrained('users', 'user_id');
            $table->foreignId('membership_plan_id')->constrained('membership_plans');
            $table->string('recipient_mode')->default('selected');
            $table->unsignedInteger('requested_count')->default(0);
            $table->unsignedInteger('given_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->timestamps();
        });

        Schema::create('membership_giveaways', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('membership_giveaway_batches');
            $table->foreignId('recipient_user_id')->constrained('users', 'user_id');
            $table->foreignId('membership_plan_id')->constrained('membership_plans');
            $table->foreignId('membership_id')->nullable()->constrained('memberships');
            $table->date('expires_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();

            $table->unique(['batch_id', 'recipient_user_id']);
            $table->index('recipient_user_id');
        });
    }

    public function down(): void
    {
    }
};
