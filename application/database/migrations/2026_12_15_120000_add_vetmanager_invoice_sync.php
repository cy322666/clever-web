<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vetmanager_settings', function (Blueprint $table): void {
            $table->string('sync_source', 20)->default('admissions');
            $table->string('webhook_sync_source', 20)->nullable();
        });

        Schema::create('vetmanager_daily_invoice_deals', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
            $table->foreignId('setting_id')->constrained('vetmanager_settings')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->string('client_id');
            $table->date('invoice_date');
            $table->json('invoice_ids')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('note_id')->nullable();
            $table->boolean('creating_lead')->default(false);

            $table->unique(['setting_id', 'account_id', 'client_id', 'invoice_date'], 'vetmanager_daily_invoice_deals_identity');
            $table->unique(['account_id', 'lead_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vetmanager_daily_invoice_deals');

        Schema::table('vetmanager_settings', function (Blueprint $table): void {
            $table->dropColumn(['sync_source', 'webhook_sync_source']);
        });
    }
};
