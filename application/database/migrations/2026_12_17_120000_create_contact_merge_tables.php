<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_merge_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->nullable()->unique()->constrained('accounts')->nullOnDelete();
            $t->boolean('active')->default(false);
            $t->boolean('enabled')->default(true);
            $t->json('settings')->nullable();
            $t->timestamp('connected_at')->nullable();
            $t->timestamps();
        });

        Schema::create('contact_merge_operations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('setting_id')->constrained('contact_merge_settings')->cascadeOnDelete();
            $t->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->unsignedBigInteger('amo_account_id');
            $t->unsignedBigInteger('primary_id');
            $t->unsignedBigInteger('secondary_id');
            $t->unsignedBigInteger('run_id')->nullable();
            $t->string('source', 20);
            $t->string('status', 24);
            $t->json('reasons');
            $t->string('detail')->nullable();
            $t->string('dedup_key', 64)->nullable()->unique();
            $t->longText('before')->nullable();
            $t->longText('after')->nullable();
            $t->longText('restored')->nullable();
            $t->text('unmerge_hash')->nullable();
            $t->string('event_id')->nullable();
            $t->string('job_id')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('undo_submitted_at')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'due_at']);
            $t->index(['setting_id', 'primary_id']);
            $t->index(['setting_id', 'secondary_id']);
        });

        Schema::create('contact_merge_claims', function (Blueprint $t) {
            $t->foreignId('operation_id')->constrained('contact_merge_operations')->cascadeOnDelete();
            $t->unsignedBigInteger('amo_account_id');
            $t->unsignedBigInteger('contact_id');
            $t->primary(['amo_account_id', 'contact_id']);
        });
        Schema::create('contact_merge_exclusions', function (Blueprint $t) {
            $t->unsignedBigInteger('amo_account_id');
            $t->unsignedBigInteger('first_id');
            $t->unsignedBigInteger('second_id');
            $t->primary(['amo_account_id', 'first_id', 'second_id'], 'cm_exclusion_pair');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_merge_exclusions');
        Schema::dropIfExists('contact_merge_claims');
        Schema::dropIfExists('contact_merge_operations');
        Schema::dropIfExists('contact_merge_settings');
    }
};
