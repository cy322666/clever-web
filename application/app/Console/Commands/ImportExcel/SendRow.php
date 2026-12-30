<?php

namespace App\Console\Commands\ImportExcel;

use App\Models\amoCRM\Field;
use App\Models\amoCRM\Staff;
use App\Models\amoCRM\Status;
use App\Models\Integrations\ImportExcel\ImportRecord;
use App\Models\Integrations\ImportExcel\ImportSetting;
use App\Services\amoCRM\Client;
use App\Services\amoCRM\Models\Companies;
use App\Services\amoCRM\Models\Contacts;
use App\Services\amoCRM\Models\Leads;
use App\Services\amoCRM\Models\Notes;
use App\Services\amoCRM\Models\Tags;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SendRow extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:import-excel {setting_id} {record_id}';

    /**
     * Данные текущей строки Excel (из import_records.row_data).
     *
     * @var array
     */
    protected array $row = [];

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     * @throws \Exception
     */
    public function handle()
    {
        $importRecord = ImportRecord::query()->find($this->argument('record_id'));
        $setting = ImportSetting::query()->find($this->argument('setting_id'));

        if (!$importRecord || !$setting || $importRecord->status === ImportRecord::STATUS_COMPLETED
            || $importRecord->import_id !== $setting->id || $importRecord->user_id !== $setting->user_id) {
            return;
        }

        $lock = Cache::lock("import-excel:record:{$importRecord->id}", 120);

        if (!$lock->get()) {
            return;
        }

        try {
            $this->row = $importRecord->row_data ?? [];

            $amoAccount = $setting->amoAccount(false, 'import-excel');

            if (!$amoAccount || !$amoAccount->active) {
                throw new \RuntimeException('amoCRM аккаунт для import-excel не подключен или не активен.');
            }

            $amoApi = app(Client::class, ['account' => $amoAccount]);

            $contactName = $this->normalizeTextValue($importRecord->getValueForDefaultKey($setting->contact_name));
            $companyName = $this->normalizeTextValue($importRecord->getValueForDefaultKey($setting->company_name));

            $rowDataLeads = $this->prepareRowData($setting->fields_leads, $setting->user_id, 'leads');
            $rowDataContacts = $this->prepareRowData($setting->fields_contacts, $setting->user_id, 'contacts');
            $rowDataCompanies = $this->prepareRowData($setting->fields_companies, $setting->user_id, 'companies');

            $rawSale = $this->normalizeTextValue($importRecord->getValueForDefaultKey($setting->default_sale));
            $leadSale = $this->normalizeNumericValue($rawSale);
            if ($rawSale !== null && $leadSale === null) {
                throw new \RuntimeException('Бюджет сделки должен быть числом.');
            }
            $leadName = $this->normalizeTextValue($importRecord->getValueForDefaultKey($setting->lead_name));
            $responsibleUserId = $this->resolveResponsibleUserId($setting, $importRecord);
            $entityTags = $this->normalizeTagValues($setting->tag);
            $leadTags = $this->normalizeTagValues(
                $importRecord->getValueForDefaultKey($setting->lead_tag_column)
            );
            $leadNote = $this->normalizeTextValue($importRecord->getValueForDefaultKey($setting->lead_note_column));

            $objectStatus = $setting->default_status_id ? Status::getObject($setting->default_status_id) : null;

            $retry = $importRecord->status === ImportRecord::STATUS_FAILED;
            $contact = null;
            if ($rowDataContacts || $contactName || $importRecord->contact_id) {
                $contact = $importRecord->contact_id
                    ? Contacts::get($amoApi, $importRecord->contact_id)
                    : ($rowDataContacts ? Contacts::search($rowDataContacts, $amoApi) : null);
                if (!$contact && $importRecord->contact_id) {
                    throw new \RuntimeException('Ранее созданный контакт не найден в amoCRM.');
                }
                if (!$contact) {
                    $contact = Contacts::create($amoApi, $contactName);
                } elseif (!$importRecord->contact_id) {
                    $importRecord->searched_contact = true;
                }

                $importRecord->contact_id = $contact->id;
                $importRecord->save();
                if (!$importRecord->searched_contact || $setting->update_existing_contacts !== false) {
                    $contact = Contacts::update(
                        $contact,
                        ['cf' => $rowDataContacts['cf'] ?? []]
                        + ['Имя' => $contactName]
                        + ($responsibleUserId !== null ? ['Ответственный' => $responsibleUserId] : [])
                    );
                    $contact = Tags::add($contact, $entityTags);
                }
            }

            if ($importRecord->lead_id) {
                $lead = Leads::get($amoApi, $importRecord->lead_id);
                if (!$lead) {
                    throw new \RuntimeException('Ранее созданная сделка не найдена в amoCRM.');
                }
            } else {
                $lead = Leads::create($contact, [
                    'responsible_user_id' => $responsibleUserId,
                    'pipeline_id' => $objectStatus?->pipeline_id,
                    'status_id' => $objectStatus?->status_id,
                    'sale' => $leadSale,
                ], $leadName, $amoApi);
                $importRecord->lead_id = $lead->id;
                $importRecord->save();
            }

            if ($rowDataLeads) {
                $lead = Leads::update($lead, [], $rowDataLeads['cf']);
            }
            $lead = Tags::add($lead, array_values(array_unique([...$entityTags, ...$leadTags])));

            if ($rowDataCompanies || $companyName || $importRecord->company_id) {
                $company = $importRecord->company_id
                    ? Companies::get($amoApi, $importRecord->company_id)
                    : ($rowDataCompanies ? Companies::search($rowDataCompanies, $amoApi) : null);
                if (!$company && $importRecord->company_id) {
                    throw new \RuntimeException('Ранее созданная компания не найдена в amoCRM.');
                }
                if (!$company) {
                    $company = Companies::create($amoApi, $companyName);
                } elseif (!$importRecord->company_id) {
                    $importRecord->searched_company = true;
                }

                $importRecord->company_id = $company->id;
                $importRecord->save();
                $company = Companies::update(
                    $company,
                    ['cf' => $rowDataCompanies['cf'] ?? []]
                    + ['Имя' => $companyName]
                    + ($responsibleUserId !== null ? ['Ответственный' => $responsibleUserId] : [])
                );
                Tags::add($company, $entityTags);

                if (!$lead->hasCompany($company->id)) {
                    $lead->attachCompany($company->id);
                    if (!$lead->save()) {
                        throw new \RuntimeException('amoCRM не подтвердила привязку компании к сделке.');
                    }
                }
            }

            if ($leadNote !== null && (!$retry || !$this->hasNote($amoApi, $lead->id, $leadNote))) {
                Notes::addOne($lead, $leadNote);
            }

            $importRecord->error_message = null;
            $importRecord->status = ImportRecord::STATUS_COMPLETED;
            $importRecord->save();
        } catch (\Throwable $e) {
            $importRecord->error_message = $e->getMessage();
            $importRecord->status = ImportRecord::STATUS_FAILED;
            $importRecord->save();
        } finally {
            optional($lock)->release();
        }
    }

    private function hasNote(Client $api, int $leadId, string $text): bool
    {
        $page = 1;
        do {
            $response = $api->requestV4('GET', "/api/v4/leads/{$leadId}/notes", query: [
                'filter' => ['note_type' => 'common'],
                'page' => $page++,
                'limit' => 100,
            ]);
            foreach ($response['_embedded']['notes'] ?? [] as $note) {
                if (($note['params']['text'] ?? null) === $text) {
                    return true;
                }
            }
        } while (isset($response['_links']['next']));

        return false;
    }

    protected function resolveResponsibleUserId(ImportSetting $setting, ImportRecord $importRecord): ?int
    {
        $defaultResponsibleId = $setting->default_responsible_user_id
            ? (int)$setting->default_responsible_user_id
            : null;

        $responsibleValue = $importRecord->getValueForDefaultKey($setting->responsible_user_column);

        if ($responsibleValue === null || trim((string)$responsibleValue) === '') {
            return $defaultResponsibleId;
        }

        $responsibleValue = trim((string)$responsibleValue);

        if (ctype_digit($responsibleValue)) {
            $staff = Staff::query()
                ->where('user_id', $setting->user_id)
                ->where('active', true)
                ->where('staff_id', (int)$responsibleValue)
                ->first();

            if ($staff) {
                return (int)$staff->staff_id;
            }
        }

        $normalizedResponsible = $this->normalizeResponsibleName($responsibleValue);

        $staff = Staff::query()
            ->where('user_id', $setting->user_id)
            ->where('active', true)
            ->get()
            ->first(function (Staff $staff) use ($normalizedResponsible): bool {
                return $this->normalizeResponsibleName($staff->name) === $normalizedResponsible
                    || $this->normalizeResponsibleName($staff->login) === $normalizedResponsible;
            });

        return $staff ? (int)$staff->staff_id : $defaultResponsibleId;
    }

    /**
     * One Excel cell can contain several lead tags separated by comma.
     *
     * @return array<int, string>
     */
    protected function normalizeTagValues(mixed $value): array
    {
        $value = $this->normalizeTextValue($value);

        if ($value === null) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn(string $tag): string => trim($tag), explode(',', $value)),
            static fn(string $tag): bool => $tag !== ''
        )));
    }

    protected function normalizeTextValue(mixed $value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }

        $value = trim((string)$value);

        return $value !== '' ? $value : null;
    }

    protected function normalizeResponsibleName(?string $name): string
    {
        $name = mb_strtolower(trim((string)$name));
        $name = str_replace('ё', 'е', $name);

        return preg_replace('/\s+/u', ' ', $name) ?? $name;
    }

    protected function prepareRowData(?array $mapping, int $userId, string $entityType): bool|array
    {
        $data = [];
        $multiPhoneNames = ['Телефон', 'Phone'];
        $multiEmailNames = ['Почта', 'Email', 'E-mail'];

        if (!$mapping) {
            return false;
        }

        foreach ($mapping as $map) {
            $column = $map['excel_column'] ?? null;
            $fieldId = (int) ($map['field_id'] ?? 0);
            if ($column === null || $column === '' || !$fieldId) {
                throw new \RuntimeException('Проверьте сопоставление столбцов Excel с полями amoCRM.');
            }
            if (!array_key_exists($column, $this->row)) {
                throw new \RuntimeException("Столбец «{$column}» не найден в файле. Проверьте настройки импорта.");
            }

            $value = $this->normalizeTextValue($this->row[$column]);
            if ($value === null) {
                continue;
            }

            $field = Field::query()
                ->where('user_id', $userId)
                ->where('entity_type', $entityType)
                ->where('active', true)
                ->where('field_id', $fieldId)
                ->first();

            if (!$field) {
                throw new \RuntimeException("Поле amoCRM №{$fieldId} для столбца «{$column}» не найдено. Проверьте настройки импорта.");
            }

            $name = $field->name;
            $value = $this->normalizeMappedFieldValue($field, $value);

            if ($value === null || $value === '' || $value === []) {
                throw new \RuntimeException("Не удалось распознать значение поля «{$name}» (№{$fieldId}) из столбца «{$column}».");
            }

            if ($field->type === 'multitext') {
                $key = match (true) {
                    $entityType === 'leads' => throw new \RuntimeException("Тип поля «{$name}» не поддерживается при импорте."),
                    $field->code === 'PHONE', !$field->code && in_array($name, $multiPhoneNames, true) => 'Телефоны',
                    $field->code === 'EMAIL', !$field->code && in_array($name, $multiEmailNames, true) => 'Emails',
                    default => throw new \RuntimeException("Тип поля «{$name}» не поддерживается при импорте."),
                };
                $data[$key][] = $value;
                $data['cf'][$fieldId][] = $value;
                continue;
            }

            if (isset($data['cf'][$fieldId]) && $data['cf'][$fieldId] !== $value) {
                throw new \RuntimeException("Полю «{$name}» (№{$fieldId}) назначено несколько разных значений.");
            }
            $data['cf'][$fieldId] = $value;
        }

        return $data ?: false;
    }

    protected function normalizeMappedFieldValue(Field $field, mixed $value): mixed
    {
        return match ($field->type) {
            'numeric', 'monetary' => $this->normalizeNumericValue($value),
            'date', 'birthday' => $this->normalizeDateValue($value, false),
            'date_time' => $this->normalizeDateValue($value, true),
            'checkbox' => $this->normalizeCheckboxValue($value),
            'select', 'multiselect', 'radiobutton', 'category' => $this->normalizeEnumFieldValue($field, $value),
            'text', 'textarea', 'streetaddress', 'tracking_data', 'url', 'multitext' => $this->normalizeTextValue($value),
            default => throw new \RuntimeException("Тип «{$field->type}» поля «{$field->name}» не поддерживается при импорте."),
        };
    }

    protected function normalizeEnumFieldValue(Field $field, mixed $value): mixed
    {
        if ($field->type === 'multiselect') {
            $values = $this->normalizeTagValues($value);

            $resolvedValues = [];

            foreach ($values as $item) {
                $resolvedValue = $this->resolveEnumValue($field, $item);

                if ($resolvedValue === null) {
                    return null;
                }
                $resolvedValues[] = $resolvedValue;
            }

            return array_values(array_unique($resolvedValues));
        }

        $value = $this->normalizeTextValue($value);

        return $value !== null ? $this->resolveEnumValue($field, $value) : null;
    }

    protected function normalizeNumericValue(mixed $value): int|float|null
    {
        $value = $this->normalizeTextValue($value);

        if ($value === null) {
            return null;
        }

        $value = str_replace(["\xc2\xa0", ' '], '', $value);
        $value = str_replace(',', '.', $value);
        $value = preg_replace('/(?:руб\.?|₽)$/iu', '', $value) ?? '';

        if ($value === '' || !is_numeric($value) || !is_finite((float) $value)) {
            return null;
        }

        $number = (float)$value;

        return floor($number) === $number ? (int)$number : $number;
    }

    protected function normalizeDateValue(mixed $value, bool $withTime): ?string
    {
        $value = $this->normalizeTextValue($value);

        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            if ((float) $value < 1 || (float) $value > 2958465) {
                return null;
            }
            $timestamp = (int) round(((float) $value - 25569) * 86400);
            return gmdate($withTime ? 'Y-m-d H:i:s' : 'Y-m-d', $timestamp);
        }

        $formats = [
            'd.m.Y H:i:s',
            'd.m.Y H:i',
            'd.m.Y',
            'Y-m-d H:i:s',
            'Y-m-d H:i',
            'Y-m-d',
            'd/m/Y H:i:s',
            'd/m/Y H:i',
            'd/m/Y',
        ];

        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);

            if ($date instanceof \DateTimeImmutable && \DateTimeImmutable::getLastErrors() === false) {
                return $date->format($withTime ? 'Y-m-d H:i:s' : 'Y-m-d');
            }
        }

        return null;
    }

    protected function normalizeCheckboxValue(mixed $value): ?int
    {
        $value = $this->normalizeTextValue($value);

        if ($value === null) {
            return null;
        }

        $value = $this->normalizeEnumText($value);

        return match ($value) {
            '1', 'yes', 'y', 'true', 'да', 'д', 'истина' => 1,
            '0', 'no', 'n', 'false', 'нет', 'н', 'ложь' => 0,
            default => null,
        };
    }

    protected function resolveEnumValue(Field $field, string $value): ?string
    {
        $enums = json_decode($field->enums ?: '[]', true) ?: [];
        $normalizedValue = $this->normalizeEnumText($value);

        if ($normalizedValue === '') {
            return null;
        }

        $matches = [];
        foreach ($enums as $enum) {
            $enumValue = trim((string)($enum['value'] ?? $enum['name'] ?? ''));
            if ($enumValue !== '' && $this->normalizeEnumText($enumValue) === $normalizedValue) {
                $matches[] = $enumValue;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    protected function normalizeEnumText(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace(["\xc2\xa0", 'ё'], [' ', 'е'], $value);
        $value = preg_replace('/[^а-яa-z0-9]+/u', ' ', $value) ?? $value;

        return preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
    }
}
