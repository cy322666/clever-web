<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['contact_merge_scans', 'contact_merge_events'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->foreignId('waiting_operation_id')->nullable()->index()->constrained('contact_merge_operations')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['contact_merge_scans', 'contact_merge_events'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropIndex(['waiting_operation_id']);
                $t->dropConstrainedForeignId('waiting_operation_id');
            });
        }
    }
};
