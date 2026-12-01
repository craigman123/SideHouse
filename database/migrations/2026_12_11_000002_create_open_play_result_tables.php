<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_play_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('court_block_id')->nullable()->unique()
                ->constrained('court_blocks')->nullOnDelete();
            $table->string('open_play_title');
            $table->date('open_play_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->string('court_label');
            $table->unsignedSmallInteger('tokens_per_win');
            $table->unsignedSmallInteger('podiums_per_level');
            $table->unsignedInteger('minimum_tokens_for_placement')->default(0);
            $table->string('status', 16)->default('draft')->index();
            $table->timestampTz('finalized_at')->nullable();
            $table->foreignId('finalized_by_user_id')->nullable()
                ->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('open_play_result_players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('open_play_result_id')
                ->constrained('open_play_results')->cascadeOnDelete();
            $table->foreignId('booking_id')->nullable()
                ->constrained('bookings')->nullOnDelete();
            $table->foreignId('user_id')->nullable()
                ->constrained('users', 'user_id')->nullOnDelete();
            $table->foreignId('membership_profile_id')->nullable()
                ->constrained('membership_profiles')->nullOnDelete();
            $table->string('player_type', 16)->default('account');
            $table->string('display_name');
            $table->string('payment_status', 16)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('wins')->default(0);
            $table->unsignedInteger('losses')->default(0);
            $table->integer('effective_tokens')->nullable();
            $table->unsignedInteger('placement')->nullable();
            $table->unsignedInteger('manual_tie_order')->nullable();
            $table->text('tie_decision_reason')->nullable();
            $table->foreignId('tie_decided_by_user_id')->nullable()
                ->constrained('users', 'user_id')->nullOnDelete();
            $table->timestampTz('tie_decided_at')->nullable();
            $table->string('level_before', 32)->nullable();
            $table->string('level_after', 32)->nullable();
            $table->unsignedInteger('podium_progress_before')->nullable();
            $table->unsignedInteger('podium_progress_after')->nullable();
            $table->unsignedBigInteger('history_cursor_after')->nullable();
            $table->boolean('needs_manual_review')->default(false);
            $table->timestamps();

            $table->unique(['open_play_result_id', 'booking_id']);
            $table->index(['open_play_result_id', 'is_active']);
            $table->index(['user_id', 'open_play_result_id']);
        });
        DB::statement(
            'CREATE UNIQUE INDEX open_play_result_players_result_user_unique '
            .'ON open_play_result_players (open_play_result_id, user_id) WHERE user_id IS NOT NULL'
        );

        Schema::create('open_play_result_token_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('open_play_result_player_id')
                ->constrained('open_play_result_players')->cascadeOnDelete();
            $table->integer('delta');
            $table->text('reason');
            $table->foreignId('created_by_user_id')->nullable()
                ->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('open_play_result_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('open_play_result_id')
                ->constrained('open_play_results')->cascadeOnDelete();
            $table->unsignedInteger('revision_number');
            $table->text('reason');
            $table->json('before_snapshot');
            $table->json('after_snapshot');
            $table->boolean('needs_manual_review')->default(false);
            $table->foreignId('revised_by_user_id')->nullable()
                ->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamps();

            $table->unique(['open_play_result_id', 'revision_number']);
        });

        Schema::create('membership_skill_level_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membership_profile_id')->nullable()
                ->constrained('membership_profiles')->nullOnDelete();
            $table->foreignId('user_id')->nullable()
                ->constrained('users', 'user_id')->nullOnDelete();
            $table->foreignId('open_play_result_id')->nullable()
                ->constrained('open_play_results')->nullOnDelete();
            $table->string('effect_key')->unique();
            $table->string('change_type', 16);
            $table->string('level_before', 32);
            $table->string('level_after', 32);
            $table->text('reason');
            $table->foreignId('changed_by_user_id')->nullable()
                ->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamps();

            $table->index(['membership_profile_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_skill_level_history');
        Schema::dropIfExists('open_play_result_revisions');
        Schema::dropIfExists('open_play_result_token_adjustments');
        Schema::dropIfExists('open_play_result_players');
        Schema::dropIfExists('open_play_results');
    }
};
