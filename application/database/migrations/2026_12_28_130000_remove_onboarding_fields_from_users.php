<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['industry', 'onboarding_completed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('industry', 40)->nullable();
            $table->timestamp('onboarding_completed_at')->nullable();
        });

        // Keep existing accounts out of the setup flow if the old panel is restored.
        DB::table('users')->update(['onboarding_completed_at' => now()]);
    }
};
