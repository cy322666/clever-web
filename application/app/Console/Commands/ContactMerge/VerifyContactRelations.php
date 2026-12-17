<?php

namespace App\Console\Commands\ContactMerge;

use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

class VerifyContactRelations extends Command
{
    protected $signature = 'contact-merge:verify-relations {stage : before, merged или restored}
        {account : ID подключения на платформе} {primary : ID тестовой основной карточки} {duplicate : ID тестового дубля}
        {--types=leads,tasks,notes,chats : Типы связей через запятую}';

    protected $description = 'Проверяет перенос и восстановление связей на тестовых контактах через чтение API';

    public function handle(): int
    {
        $stage = $this->argument('stage');
        $main = filter_var($this->argument('primary'), FILTER_VALIDATE_INT);
        $other = filter_var($this->argument('duplicate'), FILTER_VALIDATE_INT);
        if (! in_array($stage, ['before', 'merged', 'restored'], true) || ! $main || ! $other || min($main, $other) <= 0 || $main === $other) {
            $this->error('Укажите этап проверки и два разных ID тестовых контактов.');

            return self::INVALID;
        }
        $selected = array_map('trim', explode(',', (string) $this->option('types')));
        if (array_diff($selected, AmoContactMergeService::RELATION_TYPES)) {
            $this->error('Допустимые типы связей: '.implode(', ', AmoContactMergeService::RELATION_TYPES));

            return self::INVALID;
        }
        $types = array_values(array_intersect(AmoContactMergeService::RELATION_TYPES, $selected));
        $this->line('Типы для проверки: '.implode(', ', $types));
        $setting = Setting::where('account_id', $this->argument('account'))->firstOrFail();
        $account = $setting->account;
        if (! $account?->active || (int) $setting->user_id !== (int) $account->user_id) {
            $this->error('Нет активного подключения этого виджета для указанного аккаунта.');

            return self::FAILURE;
        }
        $key = hash('sha256', implode('|', [$account->id, $account->user_id, $account->amo_account_id, $account->subdomain, $main, $other]));
        $subset = $types === AmoContactMergeService::RELATION_TYPES ? '' : '.'.implode('-', $types);
        $path = 'private/contact-merge/verification/'.$key.$subset.'.enc';
        $disk = Storage::disk('local');
        if ($stage !== 'before' && ! $disk->exists($path)) {
            $this->error('Для этой пары нужен исходный снимок с теми же типами связей.');

            return self::FAILURE;
        }
        $api = app()->makeWith(AmoContactMergeService::class, ['account' => $account]);
        $a = $api->relatedIds($main, $types);
        $b = $api->relatedIds($other, $types);
        if ($a === null || ($stage === 'merged' ? $b !== null : $b === null)) {
            $this->error('Состояние карточек не соответствует этапу проверки.');

            return self::FAILURE;
        }

        if ($stage === 'before') {
            foreach ($b as $type => $ids) {
                if (! array_diff($ids, $a[$type])) {
                    $this->error('Для проверки нужны собственные связи дубля типа '.$type.'.');

                    return self::FAILURE;
                }
            }
            if (! $disk->put($path, Crypt::encryptString(json_encode([$a, $b], JSON_THROW_ON_ERROR)))) {
                $this->error('Не удалось записать исходный снимок.');

                return self::FAILURE;
            }
            $this->info('Исходные ID выбранных связей сохранены.');

            return self::SUCCESS;
        }

        [$beforeA, $beforeB] = json_decode(Crypt::decryptString($disk->get($path)), true, flags: JSON_THROW_ON_ERROR);
        $ok = true;
        foreach ($beforeA as $type => $ids) {
            $expected = $stage === 'merged' ? array_merge($ids, $beforeB[$type]) : $ids;
            $missing = array_diff($expected, $a[$type]);
            $wrongOwner = [];
            if ($stage === 'restored') {
                $missing = array_merge($missing, array_diff($beforeB[$type], $b[$type]));
                $wrongOwner = array_merge(array_intersect(array_diff($beforeB[$type], $ids), $a[$type]),
                    array_intersect(array_diff($ids, $beforeB[$type]), $b[$type]));
            }
            $this->line($type.': отсутствует '.count($missing).', неверная привязка '.count($wrongOwner));
            $ok = $ok && ! $missing && ! $wrongOwner;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
