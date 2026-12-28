<?php

namespace App\Models\Integrations\Adesk;

use App\Filament\Resources\Integrations\Adesk\AdeskResource;
use App\Helpers\Traits\SettingRelation;
use App\Models\App;
use App\Models\Core\Account;
use App\Models\Payments\Deal;
use App\Models\Payments\Operation;
use App\Models\Payments\Sync;
use App\Services\Billing\WidgetSubscriptionAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Setting extends Model
{
    use SettingRelation;

    protected $table = 'payment_connections';

    protected $attributes = ['provider' => 'adesk'];

    protected $fillable = ['user_id', 'account_id', 'active', 'enabled', 'settings'];

    protected $casts = [
        'active' => 'boolean', 'enabled' => 'boolean', 'api_token' => 'encrypted',
        'catalog' => 'array', 'settings' => 'array', 'amo_account_id' => 'integer',
    ];

    protected $hidden = ['api_token'];

    public static string $resource = AdeskResource::class;

    protected static function booted(): void
    {
        static::addGlobalScope('provider', fn (Builder $query) => $query->where('payment_connections.provider', 'adesk'));
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class, 'connection_id');
    }

    public function operations(): HasMany
    {
        return $this->hasMany(Operation::class, 'connection_id');
    }

    public function syncs(): HasMany
    {
        return $this->hasMany(Sync::class, 'connection_id');
    }

    public function connected(): bool
    {
        $account = $this->account;

        return $account?->active && $account->widget === 'adesk' && $this->amo_account_id > 0
            && $account->amo_account_id === $this->amo_account_id
            && (int) $account->user_id === (int) $this->user_id && filled($account->refresh_token)
            && filled($account->client_id) && $account->client_id === config('services.amocrm.widgets.adesk.client_id');
    }

    public function available(): bool
    {
        return $this->enabled && $this->active && $this->connected() && $this->user?->active
            && filled($this->api_token) && $this->app()->where('status', App::STATE_ACTIVE)->exists()
            && app(WidgetSubscriptionAccessService::class)->canUse((int) $this->user_id, 'adesk');
    }

    public function signature(): string
    {
        return hash_hmac('sha256', "adesk|{$this->id}|{$this->user_id}|{$this->amo_account_id}", config('app.key'));
    }
}
