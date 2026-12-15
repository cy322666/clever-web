<?php

namespace App\Services\Vetmanager;

use App\Models\amoCRM\Field;
use App\Models\Core\Account;
use App\Models\Integrations\Vetmanager\Setting;
use App\Services\amoCRM\Client;
use Carbon\CarbonInterface;
use RuntimeException;
use Throwable;

class AmoCrmGateway
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function request(
        Account $account,
        string $method,
        string $path,
        array $payload = [],
        array $query = [],
    ): array {
        return (new Client($account))->requestV4($method, $path, $payload, $query);
    }

    /**
     * @return array<string, mixed>
     */
    public function customField(Setting $setting, string $entity, int $fieldId, mixed $value): array
    {
        $type = Field::query()
            ->where('user_id', $setting->user_id)
            ->where('entity_type', $entity)
            ->where('field_id', $fieldId)
            ->value('type');

        if ($value instanceof CarbonInterface) {
            $value = $value->timestamp;
        } elseif (in_array($type, ['numeric', 'price'], true)) {
            $value = is_numeric($value) ? (float) $value : 0;
        } elseif ($type === 'checkbox') {
            $value = (bool) $value;
        } else {
            $value = (string) $value;
        }

        return [
            'field_id' => $fieldId,
            'values' => [['value' => $value]],
        ];
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    public function fieldValueById(array $entity, int $fieldId): mixed
    {
        foreach ((array) ($entity['custom_fields_values'] ?? []) as $field) {
            if (is_array($field) && (int) ($field['field_id'] ?? 0) === $fieldId) {
                return data_get($field, 'values.0.value');
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    public function entityById(Account $account, string $entity, int $id, array $query = []): ?array
    {
        try {
            return $this->request($account, 'GET', '/api/v4/'.$entity.'/'.$id, query: $query);
        } catch (Throwable $exception) {
            if ($exception->getCode() === 404 || str_contains($exception->getMessage(), 'returned 404')) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function embeddedEntityId(array $response, string $entity): int
    {
        $id = (int) data_get($response, '_embedded.'.$entity.'.0.id', 0);

        if ($id <= 0) {
            throw new RuntimeException('amoCRM не вернула ID созданной сущности: '.$entity.'.');
        }

        return $id;
    }
}
