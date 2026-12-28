<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_connections', function (Blueprint $t) {
            $t->id();
            $t->string('provider', 32);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $t->unsignedBigInteger('amo_account_id')->nullable();
            $t->boolean('active')->default(false);
            $t->boolean('enabled')->default(false);
            $t->text('api_token')->nullable();
            $t->json('catalog')->nullable();
            $t->json('settings')->nullable();
            $t->timestamps();
            $t->unique(['provider', 'user_id']);
            $t->unique(['provider', 'amo_account_id']);
        });

        Schema::create('payment_deals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('connection_id')->constrained('payment_connections')->cascadeOnDelete();
            $t->unsignedBigInteger('lead_id');
            $t->unsignedBigInteger('contractor_id');
            $t->string('contractor_name');
            $t->unsignedBigInteger('project_id')->nullable();
            $t->string('project_name')->nullable();
            $t->unsignedBigInteger('budget');
            $t->unsignedBigInteger('paid')->default(0);
            $t->unsignedBigInteger('overdue')->default(0);
            $t->unsignedInteger('revision')->default(0);
            $t->timestamps();
            $t->unique(['connection_id', 'lead_id']);
            $t->index(['connection_id', 'contractor_id']);
        });

        Schema::create('payment_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deal_id')->constrained('payment_deals')->cascadeOnDelete();
            $t->uuid('uuid')->unique();
            $t->unsignedBigInteger('amount');
            $t->date('due_date');
            $t->unsignedBigInteger('bank_id');
            $t->unsignedBigInteger('category_id');
            $t->string('pending', 16)->nullable();
            $t->boolean('cancelled')->default(false);
            $t->boolean('overdue')->default(false);
            $t->timestamps();
            $t->index(['cancelled', 'due_date']);
        });

        Schema::create('payment_operations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('connection_id')->constrained('payment_connections')->cascadeOnDelete();
            $t->foreignId('plan_id')->nullable()->constrained('payment_plans')->cascadeOnDelete();
            $t->unsignedBigInteger('external_id');
            $t->string('imported_id')->nullable();
            $t->unsignedBigInteger('bank_id');
            $t->unsignedBigInteger('contractor_id')->nullable();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->boolean('planned');
            $t->boolean('removed')->default(false);
            $t->unsignedBigInteger('amount');
            $t->date('date');
            $t->timestamps();
            $t->unique(['connection_id', 'external_id']);
            $t->unique(['connection_id', 'imported_id']);
            $t->index(['connection_id', 'contractor_id', 'plan_id']);
            $t->index('plan_id');
        });

        // Durable inbox, outbox and sync history. Queue messages only carry the row ID.
        Schema::create('payment_syncs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('connection_id')->constrained('payment_connections')->cascadeOnDelete();
            $t->foreignId('deal_id')->nullable()->constrained('payment_deals')->cascadeOnDelete();
            $t->string('key', 160);
            $t->string('kind', 32);
            $t->json('payload');
            $t->string('status', 20)->default('pending');
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('available_at')->nullable();
            $t->string('detail')->nullable();
            $t->timestamps();
            $t->unique(['connection_id', 'key']);
            $t->index(['status', 'available_at']);
            $t->index(['deal_id', 'kind', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['syncs', 'operations', 'plans', 'deals', 'connections'] as $table) {
            Schema::dropIfExists('payment_'.$table);
        }
    }
};
