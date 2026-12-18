<?php

namespace App\Models\Integrations\ContactMerge;

use App\Filament\Resources\Integrations\ContactMergeResource;
use App\Helpers\Traits\SettingRelation;
use App\Models\Core\Account;
use App\Services\ContactMerge\Rules\ContactMergeRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Setting extends Model
{
    use SettingRelation;

    protected $table = 'contact_merge_settings';

    protected $fillable = ['user_id', 'account_id', 'active', 'enabled', 'settings'];

    protected $casts = ['active' => 'boolean', 'enabled' => 'boolean', 'settings' => 'array', 'connected_at' => 'datetime'];

    public static string $resource = ContactMergeResource::class;

    public static array $cost = [
        '6_month' => '6 000 руб.',
        '12_month' => '10 000 руб.',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function options(): array
    {
        return array_replace(ContactMergeRules::defaults(), ['auto_enabled' => false, 'delay_seconds' => 0], $this->settings ?? []);
    }
}
