<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'user_id')->restrictOnDelete();
            $table->foreignId('membership_plan_id')->constrained('membership_plans')->restrictOnDelete();
            $table->foreignId('membership_giveaway_id')
                ->nullable()
                ->unique()
                ->constrained('membership_giveaways')
                ->restrictOnDelete();
            $table->string('discount_type', 20);
            $table->decimal('discount_value', 10, 2);
            $table->date('expires_at');
            $table->string('status', 16)->default('available');
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at'], 'customer_coupons_user_status_expiry_index');
            $table->index(['membership_plan_id', 'status'], 'customer_coupons_plan_status_index');
        });

        DB::statement(
            "CREATE UNIQUE INDEX customer_coupons_one_held_per_plan "
            ."ON customer_coupons (user_id, membership_plan_id) "
            ."WHERE status IN ('available', 'reserved')"
        );

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_coupon_id')->constrained('customer_coupons')->restrictOnDelete();
            $table->foreignId('payment_reference_id')
                ->unique()
                ->constrained('payment_reference')
                ->restrictOnDelete();
            $table->string('status', 16)->default('reserved');
            $table->decimal('eligible_subtotal', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['customer_coupon_id', 'payment_reference_id'],
                'coupon_redemptions_coupon_reference_unique',
            );
            $table->index(['customer_coupon_id', 'status'], 'coupon_redemptions_coupon_status_index');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The coupon storage migration is forward-only.');
    }
};
