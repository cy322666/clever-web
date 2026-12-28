<?php

namespace App\Models;

use App\Support\Crm\CrmProvider;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class App extends Model
{
    use HasFactory;

    const STATE_CREATED = 0;

    const STATE_INACTIVE = 2;

    const STATE_ACTIVE = 1;

    const STATE_EXPIRES = 3;

    const STATE_CREATED_WORD = '';

    const STATE_INACTIVE_WORD = 'Не активна';

    const STATE_ACTIVE_WORD = 'Активна';

    const STATE_EXPIRES_WORD = 'Закончилась';

    protected $fillable = [
        'resource_name',
        'setting_id',
        'user_id',
        'name',
        'expires_tariff_at',
        'status',
        'installed_at',
    ];

    public function sqnsPaidBranches(): int
    {
        return max(1, (int) $this->sqns_paid_branches);
    }

    public static function noPublicNames(): array
    {
        return self::definitionNames(false);
    }

    public static function inDevelopment(string $name): bool
    {
        return (bool) config("integrations.definitions.{$name}.in_development", false);
    }

    public static function allowsWidget(string $name, User|int|null $user): bool
    {
        if (! self::inDevelopment($name)) {
            return true;
        }

        if ($user instanceof User) {
            return $user->active && $user->is_root;
        }

        return $user && User::query()->whereKey($user)->where('active', true)->where('is_root', true)->exists();
    }

    public static function definitionNames(?bool $public = null): array
    {
        return self::definitions($public)
            ->keys()
            ->values()
            ->all();
    }

    public static function definitionNamesForCrmProvider(?string $provider, ?bool $public = null): array
    {
        return self::definitionsForCrmProvider($provider, $public)
            ->keys()
            ->values()
            ->all();
    }

    public static function definitionsForCrmProvider(?string $provider, ?bool $public = null): Collection
    {
        $provider = CrmProvider::normalize($provider);

        return self::definitions($public)
            ->filter(
                fn (array $definition): bool => in_array(
                    $provider,
                    array_values((array) ($definition['crm_providers'] ?? [])),
                    true,
                )
            );
    }

    public static function crmProviderLabels(string $appName): string
    {
        return collect((array) config("integrations.definitions.{$appName}.crm_providers", []))
            ->map(fn (string $provider): string => CrmProvider::label($provider))
            ->unique()
            ->implode(' + ');
    }

    public static function definitions(?bool $public = null): Collection
    {
        return collect(config('integrations.definitions', []))
            ->filter(
                fn (array $definition, string $name): bool => self::definitionAvailable($name, $definition)
                    && (
                        $public === null
                        || (bool) ($definition['public'] ?? true) === $public
                    )
            );
    }

    private static function definitionAvailable(string $name, array $definition): bool
    {
        $resource = (string) ($definition['resource'] ?? '');

        if ($name === 'workflows' && ! self::classAvailable(\Leek\FilamentWorkflows\WorkflowsPlugin::class)) {
            return false;
        }

        if (! self::classAvailable($resource)) {
            return false;
        }

        return true;
    }

    public static function classAvailable(?string $class): bool
    {
        if (! is_string($class) || $class === '') {
            return false;
        }

        if (class_exists($class, false)) {
            return true;
        }

        if (str_starts_with($class, 'App\\')) {
            $path = app_path(str_replace('\\', '/', substr($class, 4)).'.php');

            if (! is_file($path)) {
                return false;
            }
        }

        try {
            return class_exists($class);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function getTooltipText(string $appName): string
    {
        $description = config("integrations.definitions.{$appName}.description");
        if (is_string($description) && $description !== '') {
            return $description;
        }

        return match ($appName) {
            'distribution' => 'Гибко настройте распределение сделок между менеджерами',
            'tilda' => 'Отправляйте заявки с вашего сайта на Tilda в amoCRM без дублей',
            'yclients' => 'Синхронизируйте клиентов и их посещения между amoCRM и YClients',
            'sqns' => 'Синхронизируйте клиентов и визиты между SQNS и amoCRM',
            'vetmanager' => 'Передавайте посещения из Ветменеджера в контакты и сделки amoCRM',
            'import-excel' => 'Импорт данных из Excel файлов в amoCRM с гибким маппингом полей для сделок, контактов и компаний',
            default => '',
        };
    }

    public static function getTitle(string $appName, ?string $resourceClass = null): string
    {
        $title = config("integrations.definitions.{$appName}.title");
        if (is_string($title) && $title !== '') {
            return $title;
        }

        if (
            is_string($resourceClass)
            && self::classAvailable($resourceClass)
            && method_exists($resourceClass, 'getRecordTitle')
        ) {
            return (string) $resourceClass::getRecordTitle();
        }

        return $appName;
    }

    public function getStatusLabel(): string
    {
        return match ($this->status) {
            App::STATE_CREATED => App::STATE_CREATED_WORD,
            App::STATE_INACTIVE => App::STATE_INACTIVE_WORD,
            App::STATE_ACTIVE => App::STATE_ACTIVE_WORD,
            App::STATE_EXPIRES => App::STATE_EXPIRES_WORD,
        };
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'id', 'user_id');
    }

    public function getSettingModel()
    {
        return $this->resource_name::getModel()::query()->find($this->setting_id);
    }

    public static function isActiveWidget(Model $setting): bool
    {
        return $setting->active;
    }
}
