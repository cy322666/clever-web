<?php

namespace App\Models\Core;

use App\Models\amoCRM\Staff;
use App\Models\amoCRM\Status;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Support\Colors\Color;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Account extends Model
{
    use HasFactory;

    public const DEFAULT_WIDGET = 'default';

    public const CONNECTOR_SHARED = 'shared';
    public const CONNECTOR_WIDGET = 'widget';

    private const DEDICATED_CONNECTOR_WIDGETS = [
        'adesk',
        'contact-merge',
        'import-excel',
        'workflows',
        'sqns',
    ];

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'code',
        'zone',
        'state',
        'client_id',
        'work',
        'client_secret',
        'referer',
        'expires_in',
        'created_at',
        'token_type',
        'redirect_uri',
        'endpoint',
        'expires_tariff',
        'widget',
    ];

    protected $guarded = [];

    protected $casts = [
        'amo_account_id' => 'integer',
        'active' => 'boolean',
    ];

    public function save(array $options = [])
    {
        $bindingChanged = !$this->exists || $this->isDirty(['subdomain', 'zone', 'user_id', 'amo_account_id'])
            || ($this->isDirty('active') && $this->active);
        if ($bindingChanged && $this->user_id && filled($this->subdomain)) {
            return app(\App\Services\Integrations\AmoCrmOwnershipGuard::class)->save($this, fn () => parent::save($options));
        }

        return parent::save($options);
    }

    protected static function booted(): void
    {
        static::saving(function (Account $account): void {
            // Check new bindings, not routine token refreshes of legacy connections.
            if (!filled($account->subdomain) || !$account->user_id
                || ($account->exists && !$account->isDirty(['subdomain', 'zone', 'user_id'])
                    && !($account->isDirty('active') && $account->active))) return;

            if (static::allowsDifferentAmoDomain($account->widget, $account->subdomain)) {
                return;
            }

            $other = static::query()->where('user_id', $account->user_id)
                ->when($account->exists, fn ($query) => $query->whereKeyNot($account->getKey()))
                ->whereNotNull('subdomain')->where('subdomain', '<>', '')
                ->get()->first(fn (Account $connected): bool =>
                    ($connected->active || filled($connected->access_token) || filled($connected->refresh_token))
                    && !static::allowsDifferentAmoDomain($connected->widget, $connected->subdomain)
                    && (strtolower(trim($connected->subdomain)) !== strtolower(trim($account->subdomain))
                        || strtolower($connected->zone ?: 'ru') !== strtolower($account->zone ?: 'ru'))
                );
            if ($other) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'subdomain' => 'Все виджеты аккаунта платформы должны подключаться к одному amoCRM: '.$other->subdomain.'.',
                ]);
            }
        });
    }

    public static function allowsDifferentAmoDomain(?string $widget, ?string $subdomain): bool
    {
        if (static::normalizeWidget($widget) !== 'import-excel') {
            return false;
        }

        $subdomain = mb_strtolower(trim((string) $subdomain));

        return $subdomain !== '' && in_array(
            $subdomain,
            config('services.amocrm.widgets.import-excel.multi_domain_subdomains', []),
            true,
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function staffs(): HasMany
    {
        return $this->hasMany(Staff::class);
    }

    public function statuses(): HasMany
    {
        return $this->hasMany(Status::class);
    }

    public function usesSharedConnectorForWidget(string $widget): bool
    {
        $widget = static::normalizeWidget($widget);

        if ($widget === 'tilda') {
            return true;
        }

        return $widget === 'yclients'
            && $this->oauth_connector !== self::CONNECTOR_WIDGET
            && (bool) config('services.amocrm.widgets.yclients.use_shared_connector', true);
    }

    public static function requiresDedicatedConnectorForWidget(?string $widget): bool
    {
        return in_array(static::normalizeWidget($widget), self::DEDICATED_CONNECTOR_WIDGETS, true);
    }

    /** @return list<string> */
    public static function dedicatedConnectorWidgets(): array
    {
        return self::DEDICATED_CONNECTOR_WIDGETS;
    }

    public static function normalizeWidget(?string $widget): string
    {
        $normalized = mb_strtolower(trim((string)$widget));

        return $normalized !== '' ? $normalized : self::DEFAULT_WIDGET;
    }
}
