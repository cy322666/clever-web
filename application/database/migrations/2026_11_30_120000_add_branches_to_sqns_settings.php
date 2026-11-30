<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sqns_settings', function (Blueprint $table): void {
            $table->json('branch_settings')->nullable();
        });

        DB::table('sqns_visits')->whereNull('organization_id')->update([
            'organization_id' => DB::raw('COALESCE((SELECT organization_id FROM sqns_settings WHERE sqns_settings.id = sqns_visits.setting_id), 0)'),
        ]);

        Schema::table('sqns_visits', function (Blueprint $table): void {
            $table->unsignedBigInteger('organization_id')->default(0)->change();
            $table->unique(['setting_id', 'organization_id', 'visit_id'], 'sqns_visits_organization_visit_unique');
            $table->index(['setting_id', 'visit_id'], 'sqns_visits_setting_visit_lookup');
            $table->dropUnique(['setting_id', 'visit_id']);
        });

        Schema::table('sqns_clients', function (Blueprint $table): void {
            $table->unsignedBigInteger('organization_id')->default(0);
            $table->unique(['setting_id', 'organization_id', 'client_id'], 'sqns_clients_organization_client_unique');
            $table->dropUnique(['setting_id', 'client_id']);
        });

        // Keep the amoCRM contact in the primary organization when no visit identifies its branch.
        DB::table('sqns_clients')->update([
            'organization_id' => DB::raw('(
                SELECT CASE WHEN COUNT(DISTINCT sqns_visits.organization_id) > 1 THEN 0
                    ELSE COALESCE(MIN(sqns_visits.organization_id), (
                        SELECT organization_id FROM sqns_settings WHERE sqns_settings.id = sqns_clients.setting_id
                    ), 0)
                END
                FROM sqns_visits
                WHERE sqns_visits.setting_id = sqns_clients.setting_id AND sqns_visits.client_id = sqns_clients.client_id
            )'),
        ]);
    }

    public function down(): void
    {
        foreach (['sqns_visits' => 'visit_id', 'sqns_clients' => 'client_id'] as $table => $id) {
            if (DB::table($table)->select('setting_id', $id)->groupBy('setting_id', $id)->havingRaw('COUNT(*) > 1')->exists()) {
                throw new RuntimeException('В нескольких филиалах SQNS есть совпадающие ID. Для отката нужна миграция их данных.');
            }
        }

        Schema::table('sqns_clients', function (Blueprint $table): void {
            $table->unique(['setting_id', 'client_id']);
            $table->dropUnique('sqns_clients_organization_client_unique');
            $table->dropColumn('organization_id');
        });

        Schema::table('sqns_visits', function (Blueprint $table): void {
            $table->unique(['setting_id', 'visit_id']);
            $table->dropUnique('sqns_visits_organization_visit_unique');
            $table->dropIndex('sqns_visits_setting_visit_lookup');
            $table->unsignedBigInteger('organization_id')->nullable()->change();
        });

        DB::table('sqns_visits')->where('organization_id', 0)->update(['organization_id' => null]);
        Schema::table('sqns_settings', fn (Blueprint $table) => $table->dropColumn('branch_settings'));
    }
};
