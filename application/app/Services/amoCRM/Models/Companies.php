<?php

namespace App\Services\amoCRM\Models;

use App\Services\amoCRM\AmoCrmHttpTransport;
use App\Services\amoCRM\Client;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Ufee\Amo\Models\Contact;
use Ufee\Amo\Models\Lead;

abstract class Companies extends Client
{
    /**
     * @throws \Exception
     */
    public static function search($arrayFields, Client $amoApi, $zone = 'ru')
    {
        if ($zone !== 'ru') {
            return self::searchCom($arrayFields, $amoApi);
        }

        /* =======================
         * СОБИРАЕМ ТЕЛЕФОНЫ
         * ======================= */
        $phones = [];

        if (!empty($arrayFields['Телефоны']) && is_array($arrayFields['Телефоны'])) {
            foreach ($arrayFields['Телефоны'] as $phone) {
                if ($phone && strlen($phone) > 9) {
                    $phones[] = $phone;
                }
            }
        }

        if (!empty($arrayFields['Телефон']) && strlen($arrayFields['Телефон']) > 9) {
            $phones[] = $arrayFields['Телефон'];
        }

        // нормализуем + убираем дубли
        $phones = array_values(
            array_unique(
                array_map(
                    fn($p) => substr(preg_replace('/\D+/', '', $p), -10),
                    $phones
                )
            )
        );

        /* =======================
         * ИЩЕМ ПО ТЕЛЕФОНАМ
         * ======================= */
        foreach ($phones as $phone) {
            if (strlen($phone) === 10) {
                $companies = $amoApi->service
                    ->companies()
                    ->searchByPhone($phone);

                if ($companies && $companies->first()) {
                    return $companies->first();
                }
            }
        }

        /* =======================
         * СОБИРАЕМ EMAIL
         * ======================= */
        $emails = [];

        if (!empty($arrayFields['Emails']) && is_array($arrayFields['Emails'])) {
            foreach ($arrayFields['Emails'] as $email) {
                if (!empty($email)) {
                    $emails[] = $email;
                }
            }
        }

        if (!empty($arrayFields['Email'])) {
            $emails[] = $arrayFields['Email'];
        }

        if (!empty($arrayFields['Почта'])) {
            $emails[] = $arrayFields['Почта'];
        }

        $emails = array_values(array_unique($emails));

        /* =======================
         * ИЩЕМ ПО EMAIL
         * ======================= */
        foreach ($emails as $email) {
            if ($email) {
                $companies = $amoApi->service
                    ->companies()
                    ->searchByEmail($email);

                if ($companies && $companies->first()) {
                    return $companies->first();
                }
            }
        }

        return null;
    }

    public static function searchCom($arrayFields, Client $amoApi)
    {
        if (key_exists('Телефоны', $arrayFields)) {
            foreach ($arrayFields['Телефоны'] as $phone) {
                if ($phone) {
                    $resp = app(AmoCrmHttpTransport::class)->send($amoApi->account, fn () => Http::withHeaders([
                        'Content-Type' => 'application/json',
                        'Authorization' => 'Bearer ' . $amoApi->account->access_token,
                    ])->get('https://' . $amoApi->account->subdomain . '.amocrm.com/api/v4/companies?query=' . $phone));
                }
            }
        }

        if (empty($resp->object()->_embedded->contacts[0]->id) && key_exists('Почта', $arrayFields)) {
            if ($arrayFields['Почта']) {
                $resp = app(AmoCrmHttpTransport::class)->send($amoApi->account, fn () => Http::withHeaders([
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $amoApi->account->access_token,
                ])->get(
                    'https://' . $amoApi->account->subdomain . '.amocrm.com/api/v4/companies?query=' . $arrayFields['Почта']
                ));
            }
        }

        if (!empty($resp->object()->_embedded->companies[0]->id)) {
            return $amoApi->service->companies()->find($resp->object()->_embedded->companies[0]->id);
        } else {
            return null;
        }
    }

    public static function get($amoapi, $id)
    {
        return $amoapi->service->companies()->find($id);
    }

    public static function setField($company, string $fieldName, $value)
    {
        try {
            $company->cf($fieldName)->setValue($value);
        } catch (\Throwable $e) {
        }

        return $company;
    }

    private static function setMultiCf($entity, string $fieldName, array $values, ?string $enum = null): void
    {
        $cf = $entity->cf($fieldName);
        foreach ($values as $value) {
            $cf->setValue($value, $enum ?? 'WORK');
        }
    }

    public static function update($company, $arrayFields = [], $zone = 'ru')
    {
        /* =======================
         * ТЕЛЕФОНЫ
         * ======================= */
        $phones = [];

        if (!empty($arrayFields['Телефоны']) && is_array($arrayFields['Телефоны'])) {
            foreach ($arrayFields['Телефоны'] as $phone) {
                if (!empty($phone)) {
                    $phones[] = $phone;
                }
            }
        }

        if (!empty($arrayFields['Телефон'])) {
            $phones[] = $arrayFields['Телефон'];
        }

        $phones = array_values(array_unique($phones));

        if (!empty($phones)) {
            $phoneField = ($zone === 'ru') ? 'Телефон' : 'Phone';
            self::setMultiCf($company, $phoneField, $phones, 'WORK');
        }

        /* =======================
         * EMAIL
         * ======================= */
        $emails = [];

        if (!empty($arrayFields['Emails']) && is_array($arrayFields['Emails'])) {
            foreach ($arrayFields['Emails'] as $email) {
                if (!empty($email)) $emails[] = $email;
            }
        }

        if (!empty($arrayFields['Email'])) {
            $emails[] = $arrayFields['Email'];
        }

        if (!empty($arrayFields['Почта'])) {
            $emails[] = $arrayFields['Почта'];
        }

        $emails = array_values(array_unique($emails));

        if (!empty($emails)) {
            self::setMultiCf($company, 'Email', $emails, 'WORK');
        }

        /* =======================
         * ОСТАЛЬНОЕ
         * ======================= */
        if (!empty($arrayFields['Ответственный'])) {
            $company->responsible_user_id = $arrayFields['Ответственный'];
        }

        if (!empty($arrayFields['Имя'])) {
            $company->name = $arrayFields['Имя'];
        }

        foreach ($arrayFields['cf'] ?? [] as $fieldId => $value) {
            CustomFields::setById($company, $fieldId, $value);
        }

        if (!$company->save()) {
            throw new \RuntimeException('amoCRM не подтвердила сохранение компании.');
        }

        return $company;
    }

    public static function clearPhone(?string $phone): ?string
    {
        if ($phone) {
            return trim(str_replace([',', '(', ')', '-', '+', ' '], '', $phone));
        } else {
            return null;
        }
    }

    public static function create(Client $amoapi, $name = 'Неизвестно')
    {
        $company = $amoapi->service
            ->companies()
            ->create();

        $company->name = $name ?: 'Неизвестно';

        if (!$company->save() || !$company->id) {
            throw new \RuntimeException('amoCRM не подтвердила создание компании.');
        }

        return $company;
    }

    public static function buildLink($amoApi, int $companyId): string
    {
        return 'https://' . $amoApi->storage->model->subdomain . '.amocrm.' . $amoApi->storage->model->zone . '/companies/detail/' . $companyId;
    }

    public static function getField($company, string $fieldName)
    {
        try {
            return $company->cf($fieldName)->getValue();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
