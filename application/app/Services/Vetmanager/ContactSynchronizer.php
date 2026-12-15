<?php

namespace App\Services\Vetmanager;

use App\Models\Core\Account;
use App\Models\Integrations\Vetmanager\Client as ClientMapping;
use App\Models\Integrations\Vetmanager\Setting;
use App\Models\Integrations\Vetmanager\Visit;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class ContactSynchronizer
{
    public function __construct(private readonly AmoCrmGateway $amo) {}

    public function synchronize(Setting $setting, Account $account, ClientData $data, ?int $contactId = null): int
    {
        return Cache::lock(
            sprintf('vetmanager:setting:%d:client:%s', $setting->id, $data->id),
            60,
        )->block(15, function () use ($contactId, $setting, $account, $data): int {
            $mapping = ClientMapping::query()->firstOrNew([
                'setting_id' => $setting->id,
                'external_id' => $data->id,
            ]);

            if ($mapping->exists && (int) $mapping->account_id !== (int) $account->id) {
                $mapping->contact_id = null;
            }

            $mapping->fill([
                'user_id' => $setting->user_id,
                'account_id' => $account->id,
                'name' => $data->name(),
                'phone' => $data->phones()[0] ?? null,
                'email' => $data->email(),
                'payload' => [
                    'id' => $data->id,
                    'name' => $data->name(),
                    'phones' => $data->phones(),
                    'email' => $data->email(),
                ],
            ]);
            $mapping->save();

            $contactId = $this->resolveContact($contactId, $mapping, $setting, $account, $data);

            $mapping->forceFill([
                'contact_id' => $contactId,
                'synced_at' => now(),
            ])->save();

            return $contactId;
        });
    }

    private function resolveContact(
        ?int $contactId,
        ClientMapping $mapping,
        Setting $setting,
        Account $account,
        ClientData $data,
    ): int {
        $candidateIds = collect([
            $mapping->contact_id,
            $contactId,
            Visit::query()
                ->where('setting_id', $setting->id)
                ->where('account_id', $account->id)
                ->where('client_id', $data->id)
                ->whereNotNull('contact_id')
                ->latest('id')
                ->value('contact_id'),
        ])->filter()->map(fn (mixed $id): int => (int) $id)->unique();

        foreach ($candidateIds as $candidateId) {
            $contact = $this->amo->entityById($account, 'contacts', $candidateId);

            if ($contact && $this->contactCanBelongToClient($contact, $setting, $data)) {
                $this->updateContact($account, $contact, $setting, $data);

                return $candidateId;
            }
        }

        $contact = $this->findContact($account, $setting, $data);

        if ($contact) {
            $this->updateContact($account, $contact, $setting, $data);

            return (int) $contact['id'];
        }

        return $this->createContact($account, $setting, $data);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findContact(Account $account, Setting $setting, ClientData $data): ?array
    {
        $queries = collect([
            $setting->contact_external_id_field_id ? $data->id : null,
            ...$data->phones(),
            $data->email(),
        ])->filter()->unique()->values();
        $candidates = [];

        foreach ($queries as $query) {
            $response = $this->amo->request($account, 'GET', '/api/v4/contacts', query: [
                'query' => (string) $query,
                'limit' => 50,
            ]);

            foreach ((array) data_get($response, '_embedded.contacts', []) as $contact) {
                if (! is_array($contact) || empty($contact['id']) || ! $this->contactCanBelongToClient($contact, $setting, $data)) {
                    continue;
                }

                $score = $this->contactMatchScore($contact, $setting, $data);

                if ($score > 0) {
                    $id = (int) $contact['id'];
                    $candidates[$id] = [
                        'score' => max($score, (int) ($candidates[$id]['score'] ?? 0)),
                        'contact' => $contact,
                    ];
                }
            }
        }

        if ($candidates === []) {
            return null;
        }

        uasort($candidates, fn (array $left, array $right): int => $right['score'] <=> $left['score']);
        $topScore = (int) reset($candidates)['score'];
        $best = array_filter($candidates, fn (array $candidate): bool => (int) $candidate['score'] === $topScore);

        if (count($best) !== 1) {
            throw new RuntimeException('В amoCRM найдено несколько одинаково подходящих контактов. Синхронизация остановлена.');
        }

        return (array) reset($best)['contact'];
    }

    private function createContact(Account $account, Setting $setting, ClientData $data): int
    {
        $payload = [
            'name' => $data->name(),
            'custom_fields_values' => $this->contactFieldsForCreate($setting, $data),
        ];

        if ($setting->responsible_user_id) {
            $payload['responsible_user_id'] = (int) $setting->responsible_user_id;
        }

        if ($payload['custom_fields_values'] === []) {
            unset($payload['custom_fields_values']);
        }

        $response = $this->amo->request($account, 'POST', '/api/v4/contacts', [$payload]);

        return $this->amo->embeddedEntityId($response, 'contacts');
    }

    /**
     * @param  array<string, mixed>  $contact
     */
    private function updateContact(Account $account, array $contact, Setting $setting, ClientData $data): void
    {
        $fields = [];
        $existingPhones = $this->fieldValuesByCode($contact, 'PHONE');
        $existingPhoneKeys = collect($existingPhones)
            ->map(fn (array $value): ?string => ClientData::comparablePhone((string) ($value['value'] ?? '')))
            ->filter()
            ->all();

        foreach ($data->phones() as $phone) {
            $key = ClientData::comparablePhone($phone);

            if ($key && ! in_array($key, $existingPhoneKeys, true)) {
                $existingPhones[] = ['value' => $phone, 'enum_code' => 'WORK'];
                $existingPhoneKeys[] = $key;
            }
        }

        if ($existingPhones !== $this->fieldValuesByCode($contact, 'PHONE') && $existingPhones !== []) {
            $fields[] = ['field_code' => 'PHONE', 'values' => array_values($existingPhones)];
        }

        $existingEmails = $this->fieldValuesByCode($contact, 'EMAIL');
        $emailKeys = collect($existingEmails)
            ->pluck('value')
            ->map(fn (mixed $value): string => mb_strtolower(trim((string) $value)))
            ->filter()
            ->all();

        if ($data->email() && ! in_array($data->email(), $emailKeys, true)) {
            $existingEmails[] = ['value' => $data->email(), 'enum_code' => 'WORK'];
            $fields[] = ['field_code' => 'EMAIL', 'values' => array_values($existingEmails)];
        }

        if ($setting->contact_external_id_field_id) {
            $externalId = $this->amo->fieldValueById($contact, (int) $setting->contact_external_id_field_id);

            if (blank($externalId)) {
                $fields[] = $this->amo->customField(
                    $setting,
                    'contacts',
                    (int) $setting->contact_external_id_field_id,
                    $data->id,
                );
            }
        }

        if ($fields !== []) {
            $this->amo->request(
                $account,
                'PATCH',
                '/api/v4/contacts/'.(int) $contact['id'],
                ['custom_fields_values' => array_values($fields)],
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function contactFieldsForCreate(Setting $setting, ClientData $data): array
    {
        $fields = [];

        if ($data->phones() !== []) {
            $fields[] = [
                'field_code' => 'PHONE',
                'values' => array_map(
                    fn (string $phone): array => ['value' => $phone, 'enum_code' => 'WORK'],
                    $data->phones(),
                ),
            ];
        }

        if ($data->email()) {
            $fields[] = [
                'field_code' => 'EMAIL',
                'values' => [['value' => $data->email(), 'enum_code' => 'WORK']],
            ];
        }

        if ($setting->contact_external_id_field_id) {
            $fields[] = $this->amo->customField(
                $setting,
                'contacts',
                (int) $setting->contact_external_id_field_id,
                $data->id,
            );
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $contact
     */
    private function contactMatchScore(array $contact, Setting $setting, ClientData $data): int
    {
        $score = 0;

        if (
            $setting->contact_external_id_field_id
            && (string) $this->amo->fieldValueById($contact, (int) $setting->contact_external_id_field_id) === $data->id
        ) {
            $score += 8;
        }

        $contactPhones = collect($this->fieldValuesByCode($contact, 'PHONE'))
            ->pluck('value')
            ->map(fn (mixed $phone): ?string => ClientData::comparablePhone((string) $phone))
            ->filter();
        $sourcePhones = collect($data->phones())
            ->map(fn (string $phone): ?string => ClientData::comparablePhone($phone))
            ->filter();

        if ($contactPhones->intersect($sourcePhones)->isNotEmpty()) {
            $score += 4;
        }

        $contactEmails = collect($this->fieldValuesByCode($contact, 'EMAIL'))
            ->pluck('value')
            ->map(fn (mixed $email): string => mb_strtolower(trim((string) $email)));

        if ($data->email() && $contactEmails->contains($data->email())) {
            $score += 2;
        }

        return $score;
    }

    /**
     * @param  array<string, mixed>  $contact
     */
    private function contactCanBelongToClient(array $contact, Setting $setting, ClientData $data): bool
    {
        if (! $setting->contact_external_id_field_id) {
            return true;
        }

        $value = $this->amo->fieldValueById($contact, (int) $setting->contact_external_id_field_id);

        return blank($value) || (string) $value === $data->id;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<int, array<string, mixed>>
     */
    private function fieldValuesByCode(array $entity, string $code): array
    {
        foreach ((array) ($entity['custom_fields_values'] ?? []) as $field) {
            if (is_array($field) && (string) ($field['field_code'] ?? '') === $code) {
                return array_values(array_filter((array) ($field['values'] ?? []), 'is_array'));
            }
        }

        return [];
    }
}
