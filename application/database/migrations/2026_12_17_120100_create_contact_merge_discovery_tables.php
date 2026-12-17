<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_merge_scans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('setting_id')->constrained('contact_merge_settings')->cascadeOnDelete();
            $table->char('scope', 64);
            $table->string('mode', 12);
            $table->string('status', 20)->default('indexing');
            $table->unsignedInteger('page')->default(1);
            $table->unsignedBigInteger('cursor')->default(0);
            $table->unsignedBigInteger('candidate_cursor')->default(0);
            $table->unsignedBigInteger('processed')->default(0);
            $table->timestamps();
            $table->index(['setting_id', 'scope', 'status'], 'cm_scan_scope');
            $table->index(['status', 'updated_at'], 'cm_scan_recovery');
        });

        Schema::create('contact_merge_index', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('setting_id')->constrained('contact_merge_settings')->cascadeOnDelete();
            $table->char('scope', 64);
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('seen_run')->nullable();
            $table->unsignedBigInteger('remote_updated_at')->default(0);
            $table->longText('snapshot');
            $table->unique(['setting_id', 'scope', 'contact_id'], 'cm_index_contact');
        });

        Schema::create('contact_merge_index_keys', function (Blueprint $table): void {
            $table->foreignId('index_id')->constrained('contact_merge_index')->cascadeOnDelete();
            $table->char('fingerprint', 64);
            $table->primary(['index_id', 'fingerprint']);
            $table->index(['fingerprint', 'index_id'], 'cm_fingerprint');
        });

        Schema::create('contact_merge_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('setting_id')->constrained('contact_merge_settings')->cascadeOnDelete();
            $table->char('scope', 64);
            $table->unsignedBigInteger('contact_id');
            $table->char('fingerprint', 64);
            $table->timestamps();
            $table->unsignedBigInteger('cursor')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->index(['completed_at', 'failed_at', 'updated_at'], 'cm_event_recovery');
            $table->unique(['setting_id', 'scope', 'fingerprint'], 'cm_event_delivery');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_merge_events');
        Schema::dropIfExists('contact_merge_index_keys');
        Schema::dropIfExists('contact_merge_index');
        Schema::dropIfExists('contact_merge_scans');
    }
};
