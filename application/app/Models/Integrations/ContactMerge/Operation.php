<?php

namespace App\Models\Integrations\ContactMerge;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Operation extends Model
{
    protected $table = 'contact_merge_operations';

    protected $guarded = [];

    protected $hidden = ['unmerge_hash', 'dedup_key', 'before', 'after', 'restored'];

    protected $casts = [
        'before' => 'encrypted:array', 'after' => 'encrypted:array', 'restored' => 'encrypted:array',
        'reasons' => 'array', 'unmerge_hash' => 'encrypted', 'submitted_at' => 'datetime', 'undo_submitted_at' => 'datetime', 'due_at' => 'datetime',
    ];

    public function setting(): BelongsTo
    {
        return $this->belongsTo(Setting::class);
    }

    public static function forSetting(Setting $setting): Builder
    {
        return static::query()->where('setting_id', $setting->id)->where('account_id', $setting->account_id)
            ->where('amo_account_id', $setting->account?->amo_account_id);
    }

    /** Keep archived operations available to the merge engine, deduplication and rollback. */
    public static function historyRows(Setting $setting, bool $archived = false): Builder
    {
        $query = static::forSetting($setting);

        return $archived ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
    }

    public static function historyFor(Setting $setting, bool $archived = false): Builder
    {
        return static::historyRows($setting, $archived)
            ->select(['id', 'primary_id', 'secondary_id', 'status', 'source', 'reasons', 'detail', 'created_at', 'run_id'])
            ->selectRaw("case when status in ('merged', 'review') and unmerge_hash is not null and undo_submitted_at is null then 1 else 0 end as can_undo")
            ->withCasts(['can_undo' => 'boolean']);
    }
}
