<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->timestamp('started_at', precision: 6)->nullable()->change();
            $table->timestamp('completed_at', precision: 6)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->timestamp('started_at', precision: 0)->nullable()->change();
            $table->timestamp('completed_at', precision: 0)->nullable()->change();
        });
    }
};
