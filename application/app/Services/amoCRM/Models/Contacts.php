<?php

namespace App\Services\amoCRM\Models;

use App\Services\amoCRM\AmoCrmHttpTransport;
use App\Services\amoCRM\Client;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Ufee\Amo\Models\Contact;
use Ufee\Amo\Models\Lead;

abstract class Contacts extends Client
{
    public static function searchCom($arrayFields, Client $amoApi)
    {
        $resp = null;

        if(key_exists('Телефоны', $arrayFields)) {

            foreach ($arrayFields['Телефоны'] as $phone) {

                if ($phone) {

                    $resp = app(AmoCrmHttpTransport::class)->send($amoApi->account, fn () => Http::withHeaders([
                        'Content-Type' => 'application/json',
                        'Authorization' => 'Bearer ' . $amoApi->account->access_token,
                    ])->get('https://' . $amoApi->account->subdomain . '.amocrm.com/api/v4/contacts?query=' . $phone));
                }
            }
        }

        $emailCandidates = [];

        if (key_exists('Почта', $arrayFields)) {
            $email = is_array($arrayFields['Почта']) ? ($arrayFields['Почта'][0] ?? null) : $arrayFields['Почта'];
            if ($email) {
                $emailCandidates[] = $email;
            }
        }

        if (key_exists('Email', $arrayFields) && $arrayFields['Email']) {
            $emailCandidates[] = $arrayFields['Email'];
        }

        if (key_exists('Emails', $arrayFields) && is_array($arrayFields['Emails'])) {
            foreach ($arrayFields['Emails'] as $email) {
                if ($email) {
                    $emailCandidates[] = $email;
                }
            }
        }

        $emailCandidates = array_values(array_unique($emailCandidates));

        if ((empty(data_get($resp?->object(), '_embedded.contacts.0.id'))) && $emailCandidates) {
            foreach ($emailCandidates as $email) {
                $resp = app(AmoCrmHttpTransport::class)->send($amoApi->account, fn () => Http::withHeaders([
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $amoApi->account->access_token,
                ])->get('https://' . $amoApi->account->subdomain . '.amocrm.com/api/v4/contacts?query=' . $email));

                if (!empty(data_get($resp->object(), '_embedded.contacts.0.id'))) {
                    break;
                }
            }
        }

        if (!empty(data_get($resp?->object(), '_embedded.contacts.0.id')))

            return $amoApi->service->contacts()->find($resp->object()->_embedded->contacts[0]->id);
        else
            return null;
    }

    /**
     * @throws \Exception
     */
    public static function search($arrayFields, Client $amoApi, $zone = 'ru')
    {
        $contacts = null;

        if ($zone == 'ru') {

            if(key_exists('Телефоны', $arrayFields)) {

                foreach ($arrayFields['Телефоны'] as $phone) {

                    if ($phone && strlen($phone) > 9) {

                        $contacts = $amoApi->service
                            ->contacts()
                            ->searchByPhone(substr($phone, -10));
                    }
                }
            }

            if (($contacts == null || !$contacts->first()) &&
                key_exists('Телефон', $arrayFields)) {
                $phone = $arrayFields['Телефон'];

                if ($phone && strlen($phone) > 9) {
                    $contacts = $amoApi->service
                        ->contacts()
                        ->searchByPhone(substr($phone, -10));
                }
            }

            $emailCandidates = [];

            if (key_exists('Почта', $arrayFields)) {
                $email = is_array($arrayFields['Почта']) ? ($arrayFields['Почта'][0] ?? null) : $arrayFields['Почта'];
                if ($email) {
                    $emailCandidates[] = $email;
                }
            }

            if (key_exists('Email', $arrayFields) && $arrayFields['Email']) {
                $emailCandidates[] = $arrayFields['Email'];
            }

            if (key_exists('Emails', $arrayFields) && is_array($arrayFields['Emails'])) {
                foreach ($arrayFields['Emails'] as $email) {
                    if ($email) {
                        $emailCandidates[] = $email;
                    }
                }
            }

            $emailCandidates = array_values(array_unique($emailCandidates));

            if (($contacts === null || !$contacts->first()) && $emailCandidates) {
                foreach ($emailCandidates as $email) {
                    $contacts = $amoApi->service
                        ->contacts()
                        ->searchByEmail($email);

                    if ($contacts && $contacts->first()) {
                        break;
                    }
                }
            }

            if ($contacts !== null && $contacts->first()) {
                return $contacts->first();
            } else {
                return null;
            }

        } else
            return self::searchCom($arrayFields, $amoApi);
    }

    public static function setField(Contact $contact, string $fieldName, $value): Contact
    {
        try {
            $contact->cf($fieldName)->setValue($value);

        } catch (\Throwable $e) {}

        return $contact;
    }

    public static function update(Contact $contact, $arrayFields = [], $zone = 'ru')
    {
        if(key_exists('Телефоны', $arrayFields)) {

            foreach ($arrayFields['Телефоны'] as $phone) {
                if ($zone == 'ru') {
                    $contact->cf('Телефон')->setValue($phone);
                } else {
                    $contact->cf('Phone')->setValue($phone);
                }
            }
        }

        if (key_exists('Почта', $arrayFields)) {
            $emails = $arrayFields['Почта'];
            $emails = is_array($emails) ? $emails : [$emails];
            foreach ($emails as $email) {
                if ($email !== null && $email !== '') {
                    $contact->cf('Email')->setValue($email);
                }
            }
        }

        if (key_exists('Emails', $arrayFields) && is_array($arrayFields['Emails'])) {
            foreach ($arrayFields['Emails'] as $email) {
                if ($email !== null && $email !== '') {
                    $contact->cf('Email')->setValue($email);
                }
            }
        }

        if (key_exists('Ответственный', $arrayFields)) {
            $contact->responsible_user_id = $arrayFields['Ответственный'];
        }

        if (isset($arrayFields['Имя']) && $arrayFields['Имя'] !== '') {
            $contact->name = $arrayFields['Имя'];
        }

        if (key_exists('cf', $arrayFields)) {
            foreach ($arrayFields['cf'] as $field => $fieldValue) {
                if (is_int($field)) {
                    CustomFields::setById($contact, $field, $fieldValue);
                } else {
                    CustomFields::set($contact, $field, $fieldValue);
                }
            }
        }
        if (!$contact->save()) {
            throw new \RuntimeException('amoCRM не подтвердила сохранение контакта.');
        }

        return $contact;
    }

    public static function clearPhone(?string $phone, bool $preserveLeadingPlus = false): ?string
    {
        if ($phone) {
            $normalized = trim(str_replace([',', '(', ')', '-', ' '], '', $phone));

            if ($preserveLeadingPlus && str_starts_with($normalized, '+')) {
                return '+' . preg_replace('/\D+/', '', substr($normalized, 1));
            }

            return preg_replace('/\D+/', '', $normalized);
        } else
            return null;
    }

    public static function create(Client $amoapi, $name = 'Неизвестно')
    {
        $contact = $amoapi->service
            ->contacts()
            ->create();

        $contact->name = !$name ? 'Неизвестно' : $name;

        if (!$contact->save() || !$contact->id) {
            throw new \RuntimeException('amoCRM не подтвердила создание контакта.');
        }

        return $contact;
    }

    public static function get($amoapi, $id)
    {
        return $amoapi->service->contacts()->find($id);
    }

    public static function buildLink($amoApi, int $contactId) : string
    {
        return 'https://'.$amoApi->storage->model->subdomain.'.amocrm.'.$amoApi->storage->model->zone.'/contacts/detail/'.$contactId;
    }

    public static function getField(Contact $contact, string $fieldName)
    {
        try {
            return $contact->cf($fieldName)->getValue();

        } catch (\Throwable $e) {

            return null;
        }
    }
}
