<?php

namespace App\Services\Vetmanager;

use App\Models\Core\Account;
use App\Models\Integrations\Vetmanager\Setting;
use App\Models\Integrations\Vetmanager\Visit;
use RuntimeException;

class VisitSynchronizer
{
    public function __construct(private readonly AmoCrmGateway $amo) {}

    public function synchronize(Visit $visit): void
    {
        $visit->loadMissing(['setting', 'account']);
        $setting = $visit->setting;
        $account = $visit->account;

        if (! $setting instanceof Setting || ! $setting->active) {
            throw new RuntimeException('Интеграция с Ветменеджером выключена.');
        }

        if (! $account instanceof Account || ! $account->active) {
            throw new RuntimeException('Аккаунт amoCRM не подключен.');
        }

        if (! $setting->isReadyToSync()) {
            throw new RuntimeException('Настройте все этапы amoCRM для событий Ветменеджера.');
        }

        $eventData = data_get($visit->event_payload, 'data', []);

        try {
            $admission = (new VetmanagerApiClient($setting))->admission((string) $visit->external_id);
        } catch (RuntimeException $exception) {
            if ($exception->getCode() !== 404 || ! is_array($eventData) || $eventData === []) {
                throw $exception;
            }

            $admission = $eventData;
        }

        if (is_array($eventData)) {
            $admission = array_replace($eventData, $admission);
        }

        $data = new AdmissionData($admission, (string) ($setting->timezone ?: 'Europe/Moscow'));

        if ($data->id() !== (string) $visit->external_id) {
            throw new RuntimeException('ID приема в ответе Ветменеджера не совпадает с событием.');
        }

        if ($data->clientId() === '') {
            throw new RuntimeException('В приеме Ветменеджера отсутствует ID клиента.');
        }

        $targetStatus = $setting->statusIdsFor($data->stageKey((string) $visit->event_name));

        if (! $targetStatus) {
            throw new RuntimeException('Не настроен этап amoCRM для текущего статуса приема.');
        }

        if (! in_array($targetStatus['pipeline_id'], $setting->pipelineIds(), true)) {
            throw new RuntimeException('Этап события находится вне выбранных воронок Ветменеджера.');
        }

        $contactId = (new ContactSynchronizer($this->amo))->synchronize(
            $setting,
            $account,
            $data->client(),
            $visit->contact_id,
        );

        $visit->forceFill(['contact_id' => $contactId])->save();
        $leadId = $this->resolveLead($visit, $setting, $account, $data, $contactId, $targetStatus);

        $visit->forceFill([
            'vetmanager_status' => $data->status(),
            'client_id' => $data->clientId(),
            'patient_id' => $data->patientId(),
            'clinic_id' => $data->clinicId(),
            'doctor_id' => $data->doctorId(),
            'client_name' => $data->clientName(),
            'patient_name' => $data->patientName(),
            'doctor_name' => $data->doctorName(),
            'admission_date' => $data->admissionDate(),
            'amount' => $data->amount(),
            'contact_id' => $contactId,
            'lead_id' => $leadId,
            'admission_payload' => $this->admissionSnapshot($data),
        ])->save();
    }

    private function resolveLead(
        Visit $visit,
        Setting $setting,
        Account $account,
        AdmissionData $data,
        int $contactId,
        array $targetStatus,
    ): int {
        $lead = $visit->lead_id
            ? $this->amo->entityById($account, 'leads', (int) $visit->lead_id, ['with' => 'contacts'])
            : null;

        if (! $lead || ! $this->leadCanBelongToVisit($lead, $setting, $data)) {
            $lead = $this->findLead($account, $setting, $data);
        }

        if (! $lead) {
            $payload = $this->leadPayload($setting, $data, $targetStatus);
            $payload['_embedded']['contacts'] = [['id' => $contactId]];
            $response = $this->amo->request($account, 'POST', '/api/v4/leads', [$payload]);
            $leadId = $this->amo->embeddedEntityId($response, 'leads');

            $visit->forceFill(['lead_id' => $leadId])->save();

            return $leadId;
        }

        $leadId = (int) $lead['id'];
        $payload = $this->leadPayload($setting, $data, $targetStatus);
        $this->amo->request($account, 'PATCH', '/api/v4/leads/'.$leadId, $payload);

        $linkedContactIds = collect((array) data_get($lead, '_embedded.contacts', []))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (! in_array($contactId, $linkedContactIds, true)) {
            $this->amo->request($account, 'POST', '/api/v4/leads/'.$leadId.'/link', [[
                'to_entity_id' => $contactId,
                'to_entity_type' => 'contacts',
            ]]);
        }

        return $leadId;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLead(Account $account, Setting $setting, AdmissionData $data): ?array
    {
        $marker = '[VM#'.$data->id().']';
        $queries = collect([
            $marker,
            $setting->lead_external_id_field_id ? $data->id() : null,
        ])->filter()->unique();
        $candidates = [];

        foreach ($queries as $query) {
            $response = $this->amo->request($account, 'GET', '/api/v4/leads', query: [
                'query' => (string) $query,
                'limit' => 50,
                'with' => 'contacts',
            ]);

            foreach ((array) data_get($response, '_embedded.leads', []) as $lead) {
                if (! is_array($lead) || empty($lead['id']) || ! $this->leadCanBelongToVisit($lead, $setting, $data)) {
                    continue;
                }

                $score = str_starts_with((string) ($lead['name'] ?? ''), $marker) ? 4 : 0;

                if (
                    $setting->lead_external_id_field_id
                    && (string) $this->amo->fieldValueById($lead, (int) $setting->lead_external_id_field_id) === $data->id()
                ) {
                    $score += 8;
                }

                if ($score > 0) {
                    $candidates[(int) $lead['id']] = ['score' => $score, 'lead' => $lead];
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
            throw new RuntimeException('В amoCRM найдено несколько сделок для одного приема Ветменеджера.');
        }

        return (array) reset($best)['lead'];
    }

    /**
     * @return array<string, mixed>
     */
    private function leadPayload(Setting $setting, AdmissionData $data, array $targetStatus): array
    {
        $fields = [];

        $this->pushCustomField($fields, $setting, 'leads', $setting->lead_external_id_field_id, $data->id());
        $this->pushCustomField($fields, $setting, 'leads', $setting->lead_admission_date_field_id, $data->admissionDate());
        $this->pushCustomField($fields, $setting, 'leads', $setting->lead_patient_name_field_id, $data->patientName());
        $this->pushCustomField($fields, $setting, 'leads', $setting->lead_doctor_name_field_id, $data->doctorName());
        $this->pushCustomField($fields, $setting, 'leads', $setting->lead_description_field_id, $data->description());

        $payload = [
            'name' => $data->leadName(),
            'pipeline_id' => $targetStatus['pipeline_id'],
            'status_id' => $targetStatus['status_id'],
        ];

        if ($setting->responsible_user_id) {
            $payload['responsible_user_id'] = (int) $setting->responsible_user_id;
        }

        if ($setting->sync_price) {
            $payload['price'] = (int) round($data->amount());
        }

        if ($fields !== []) {
            $payload['custom_fields_values'] = array_values($fields);
        }

        return $payload;
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     */
    private function pushCustomField(
        array &$fields,
        Setting $setting,
        string $entity,
        mixed $fieldId,
        mixed $value,
    ): void {
        if (blank($fieldId) || $value === null || $value === '') {
            return;
        }

        $fields[(int) $fieldId] = $this->amo->customField($setting, $entity, (int) $fieldId, $value);
    }

    /**
     * @param  array<string, mixed>  $lead
     */
    private function leadCanBelongToVisit(array $lead, Setting $setting, AdmissionData $data): bool
    {
        if (! $setting->lead_external_id_field_id) {
            return true;
        }

        $value = $this->amo->fieldValueById($lead, (int) $setting->lead_external_id_field_id);

        return blank($value) || (string) $value === $data->id();
    }

    /**
     * @return array<string, mixed>
     */
    private function admissionSnapshot(AdmissionData $data): array
    {
        return [
            'id' => $data->id(),
            'admission_date' => $data->admissionDate()?->toIso8601String(),
            'description' => $data->description(),
            'status' => $data->status(),
            'client_id' => $data->clientId(),
            'patient_id' => $data->patientId(),
            'clinic_id' => $data->clinicId(),
            'doctor_id' => $data->doctorId(),
            'client_name' => $data->clientName(),
            'patient_name' => $data->patientName(),
            'doctor_name' => $data->doctorName(),
            'phones' => $data->phones(),
            'email' => $data->email(),
            'invoices_sum' => $data->amount(),
        ];
    }
}
