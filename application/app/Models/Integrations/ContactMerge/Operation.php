<?php

namespace App\Models\Integrations\ContactMerge;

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

    public static function forSetting(Setting $setting)
    {
        return static::query()->where('setting_id', $setting->id)->where('account_id', $setting->account_id)
            ->where('amo_account_id', $setting->account?->amo_account_id);
    }
}
