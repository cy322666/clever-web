<?php

namespace App\Models\Integrations\Distribution;

use App\Filament\Resources\Integrations\DistributionResource;
use App\Helpers\Traits\SettingRelation;
use App\Models\Core\Account;
use App\Services\Integrations\AmoCrmDigitalPipelineToken;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Setting extends Model
{
    use HasFactory, SettingRelation;

    protected $table = 'distribution_settings';

    public static string $resource = DistributionResource::class;

    public static string $description = "Распределение сделок по графику или по очереди...";

    public static array $instruction = [
        'Создайте очередь, выберите сотрудников и тип распределения. При необходимости настройте график.',
        'Сохраните настройки и включите распределение.',
        'На нужном этапе воронки amoCRM добавьте действие «Распределение Clever», выберите очередь и сохраните воронку.',
        'Менеджер может включить или приостановить приём новых заявок в пункте «Распределение» левого меню amoCRM.',
    ];

    public const STRATEGY_SCHEDULE = 'schedule';
    public const STRATEGY_ROTATION = 'rotation';
    public const STRATEGY_RANDOM = 'random';
    public const STRATEGY_PERCENTAGE = 'percentage';

    /** @return array<string, array{index: int, template: array}> */
    public function pipelineQueues(): array
    {
        $queues = [];
        $templates = json_decode($this->settings ?? '', true);
        if (!is_array($templates)) {
            return [];
        }
        foreach ($templates as $index => $template) {
            $key = $template['queue_uuid'] ?? null;
            if (is_string($key) && $key !== '' && in_array($template['strategy'] ?? null, [
                self::STRATEGY_ROTATION, self::STRATEGY_RANDOM, self::STRATEGY_SCHEDULE, self::STRATEGY_PERCENTAGE,
            ], true)) {
                $queues[$key] = ['index' => (int) $index, 'template' => $template];
            }
        }

        return $queues;
    }

    public function pipelineToken(Account $account, string $key): string
    {
        return AmoCrmDigitalPipelineToken::forTarget($account, 'distribution.digital-pipeline.v1', $this->id.':'.$key);
    }

    public static array $cost = [
        '1_month' => '2 990 ₽',
        '6_month' => '14 900 ₽',
        '12_month' => '24 900 ₽',
    ];

    protected $fillable = [
        'settings',
        'cursors',
        'active',
        'user_id',
    ];
}
