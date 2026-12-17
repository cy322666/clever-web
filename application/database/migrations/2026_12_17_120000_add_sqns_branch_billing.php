<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('apps', function (Blueprint $table): void {
            $table->unsignedSmallInteger('sqns_paid_branches')->default(1);
        });

        Schema::table('subscription_invoice_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('quantity')->nullable();
            $table->unsignedSmallInteger('period_months')->nullable();
            $table->unsignedBigInteger('amount_rub')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_invoice_requests', function (Blueprint $table): void {
            $table->dropColumn(['quantity', 'period_months', 'amount_rub']);
        });

        Schema::table('apps', function (Blueprint $table): void {
            $table->dropColumn('sqns_paid_branches');
        });
    }
};
