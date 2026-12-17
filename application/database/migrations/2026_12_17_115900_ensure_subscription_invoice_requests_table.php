<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_invoice_requests')) {
            return;
        }

        $hasPlans = Schema::hasTable('subscription_plans');

        Schema::create('subscription_invoice_requests', function (Blueprint $table) use ($hasPlans): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $plan = $table->foreignId('subscription_plan_id')->nullable();
            if ($hasPlans) {
                $plan->constrained('subscription_plans')->nullOnDelete();
            }
            $table->string('widget')->nullable()->index();
            $table->string('status', 32)->default('new')->index();
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone')->nullable();
            $table->text('comment')->nullable();
            $table->text('manager_note')->nullable();
            $table->timestamp('resolved_at')->nullable()->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        // The table may predate this migration and contain invoice history.
    }
};
