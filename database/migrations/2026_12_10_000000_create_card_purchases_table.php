<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_purchases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->foreignId('membership_plan_id')
                ->constrained('membership_plans')
                ->restrictOnDelete();
            $table->string('plan_name');
            $table->decimal('plan_price', 10, 2);
            $table->string('discount_type', 20);
            $table->decimal('discount_value', 10, 2);
            $table->date('expiry_date')->nullable();
            $table->unsignedInteger('duration_days')->default(0);
            $table->unsignedInteger('credits_applied')->default(0);
            $table->decimal('amount_due', 10, 2);
            $table->string('status', 20)->default('pending');
            $table->foreignId('payment_reference_id')
                ->nullable()
                ->unique()
                ->constrained('payment_reference')
                ->nullOnDelete();
            $table->foreignId('credit_hold_id')
                ->nullable()
                ->unique()
                ->constrained('credit_payment_holds')
                ->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('membership_id')
                ->nullable()
                ->unique()
                ->constrained('memberships')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'membership_plan_id', 'status'], 'card_purchases_user_plan_status_index');
        });

        DB::statement(
            "CREATE UNIQUE INDEX card_purchases_one_pending_user_plan "
            ."ON card_purchases (user_id, membership_plan_id) WHERE status = 'pending'"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX card_purchases_one_pending_user_plan');
        Schema::dropIfExists('card_purchases');
    }
};
