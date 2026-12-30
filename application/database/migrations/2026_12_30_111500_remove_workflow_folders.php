<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL runs this migration in a transaction. Freeze edits until the snapshot and DDL commit.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE workflows, workflow_folders IN ACCESS EXCLUSIVE MODE');
        }

        $this->backupFolders();

        Schema::table('workflows', function (Blueprint $table): void {
            if (Schema::hasIndex('workflows', 'workflows_tenant_group')) {
                $table->dropIndex('workflows_tenant_group');
            }
            $table->dropIndex('workflows_group_name_index');
            $table->dropColumn('group_name');
        });
        Schema::drop('workflow_folders');
    }

    private function backupFolders(): void
    {
        $tenant = config('filament-workflows.tenancy.column', 'user_id');
        $columns = Schema::hasColumn('workflows', $tenant) ? ['id', $tenant, 'group_name'] : ['id', 'group_name'];
        $folders = DB::table('workflow_folders')->orderBy('id')->get();
        $memberships = DB::table('workflows')->whereNotNull('group_name')->orderBy('id')->get($columns);
        if ($folders->isEmpty() && $memberships->isEmpty()) {
            return;
        }

        $json = json_encode(compact('folders', 'memberships'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $disk = Storage::disk('local');
        $path = 'private/backups/workflow-folders/'.hash('sha256', $json).'.json';
        if (! $disk->put($path, $json, 'private') || $disk->get($path) !== $json) {
            throw new RuntimeException('Failed to verify workflow folder backup.');
        }
    }

    public function down(): void
    {
        // Restore data separately from the verified snapshot for this database.
        Schema::table('workflows', function (Blueprint $table): void {
            $table->string('group_name')->nullable()->after('description');
            $table->index('group_name', 'workflows_group_name_index');
            $tenant = config('filament-workflows.tenancy.column', 'user_id');
            if (Schema::hasColumn('workflows', $tenant)) {
                $table->index([$tenant, 'group_name'], 'workflows_tenant_group');
            }
        });

        Schema::create('workflow_folders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });
    }
};
