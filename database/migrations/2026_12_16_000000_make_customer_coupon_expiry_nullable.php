<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_coupons', function (Blueprint $table): void {
            $table->date('expires_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The coupon expiry migration is forward-only.');
    }
};
