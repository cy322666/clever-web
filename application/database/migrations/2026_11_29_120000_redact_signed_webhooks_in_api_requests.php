<?php

use App\Support\ApiRequestPath;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::table('api_requests')
            ->where(function ($query): void {
                $query->whereIn('route_name', array_keys(ApiRequestPath::SIGNED_WEBHOOKS));

                foreach (ApiRequestPath::SIGNED_WEBHOOKS as $prefix) {
                    $query->orWhere('path', 'like', $prefix.'%');
                }
            })
            ->where('path', 'not like', '%/[redacted]')
            ->select(['id', 'path'])
            ->chunkById(500, function ($rows): void {
                $updates = [];
                foreach ($rows as $row) {
                    $path = ApiRequestPath::redact($row->path);
                    if ($path !== $row->path) {
                        $updates[$path][] = $row->id;
                    }
                }

                foreach ($updates as $path => $ids) {
                    DB::table('api_requests')->whereIn('id', $ids)->update(['path' => $path]);
                }
            });
    }

    public function down(): void
    {
        // Redacted credentials cannot be restored.
    }
};
