<?php

namespace App\Services\Payments\Adesk;

use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Sync;
use App\Services\amoCRM\Client;
use App\Services\Payments\Ledger;
use App\Services\Payments\Money;
use Throwable;

class Crm
{
    protected function client(Setting $setting): Client
    {
        return new Client($setting->account);
    }

    public function lead(Setting $setting, int $id): array
    {
        $lead = $this->client($setting)->requestV4('GET', "/api/v4/leads/$id", [], ['with' => 'contacts']);
        if ((int) ($lead['id'] ?? 0) !== $id) {
            throw new AdeskException('Не удалось получить сделку из amoCRM.', false);
        }
        if (! in_array((int) $lead['pipeline_id'], array_map('intval', $setting->settings['pipelines']), true)) {
            throw new AdeskException('Виджет отключён для этой воронки.', false, 403);
        }

        return $lead;
    }

    public function identity(Setting $setting, array $lead): array
    {
        [$entity, $field] = explode(':', $setting->settings['inn']);
        $owner = $lead;
        if ($entity !== 'leads') {
            $links = collect(data_get($lead, '_embedded.'.$entity, []));
            $link = $links->firstWhere('is_main', true) ?? ($links->count() === 1 ? $links->first() : null);
            if (empty($link['id'])) {
                throw new AdeskException('Укажите основного контакта или компанию с ИНН в сделке.', false);
            }
            $owner = $this->client($setting)->requestV4('GET', "/api/v4/$entity/".(int) $link['id']);
        }
        $value = collect($owner['custom_fields_values'] ?? [])->firstWhere('field_id', (int) $field);
        $inn = preg_replace('/\s+/u', '', (string) data_get($value, 'values.0.value'));
        if (! preg_match('/^\d{10}(\d{2})?$/D', $inn)) {
            throw new AdeskException('Заполните выбранное поле ИНН в amoCRM. Нужны 10 или 12 цифр.', false);
        }

        return ['inn' => $inn, 'name' => mb_substr($owner['name'] ?: "ИНН $inn", 0, 255)];
    }

    public function deliver(Setting $setting, Sync $sync): void
    {
        $deal = $setting->deals()->findOrFail($sync->deal_id);
        $lead = $this->lead($setting, $deal->lead_id);
        $budget = Money::minor($lead['price'] ?? 0);
        if ($budget !== $deal->budget) {
            $deal->update(['budget' => $budget]);
        }
        $totals = app(Ledger::class)->totals($budget, $deal->paid, $deal->overdue);
        $client = $this->client($setting);
        $options = $setting->settings;
        $p = $sync->payload;
        $path = '/api/v4/leads/'.$deal->lead_id;
        $values = [];
        foreach ($options['fields'] ?? [] as $metric => $field) {
            if ($field && isset($totals[$metric])) {
                $values[(int) $field] = $metric === 'percent' ? (string) $totals[$metric] : Money::format($totals[$metric]);
            }
        }
        $patch = [];
        $tasks = [];
        foreach ($p['events'] as $event) {
            if (($event === 'overdue' && ! $deal->overdue)
                || ($event === 'partial' && $deal->paid >= $budget)
                || ($event === 'full' && $deal->paid < $budget)) {
                continue;
            }
            $rule = $options['actions'][$event] ?? [];
            if (! empty($rule['stage'])) {
                [$pipeline, $status] = array_map('intval', explode('.', $rule['stage']));
                $patch = ['pipeline_id' => $pipeline, 'status_id' => $status];
            }
            if (! empty($rule['field'])) {
                $values[(int) $rule['field']] = $rule['value'];
            }
            if (filled($rule['task'] ?? null)) {
                $tasks[$event] = $rule;
            }
        }
        if ($values) {
            foreach ($values as $field => $value) {
                $patch['custom_fields_values'][] = ['field_id' => $field, 'values' => [['value' => $value]]];
            }
        }
        if ($patch && empty($p['patched'])) {
            $client->requestV4('PATCH', $path, $patch);
            $sync->checkpoint(['patched' => true]);
        }
        if ($p['delta'] !== 0) {
            $label = $p['delta'] > 0 ? 'Поступление' : 'Корректировка';
            $amount = ($p['delta'] < 0 ? '-' : '').Money::format(abs($p['delta']));
            $text = "Adesk. $label $amount руб. от {$p['date']}. Операция №{$p['operation']}. "
                .'Оплачено '.Money::format($p['totals']['paid']).' руб. Остаток '.Money::format($p['totals']['balance']).' руб.';
            $this->postOnce($client, $sync, 'note', "$path/notes", [
                'note_type' => 'common', 'params' => ['text' => $text],
            ]);
        }
        foreach ($tasks as $event => $rule) {
            $this->postOnce($client, $sync, "task-$event", '/api/v4/tasks', [
                'entity_id' => $deal->lead_id, 'entity_type' => 'leads', 'responsible_user_id' => (int) $lead['responsible_user_id'],
                'task_type_id' => 1, 'text' => $rule['task'],
                'complete_till' => now()->addMinutes((int) ($rule['minutes'] ?? 60))->timestamp,
            ]);
        }
    }

    private function postOnce(Client $client, Sync $sync, string $key, string $path, array $body): void
    {
        if (($sync->payload[$key] ?? null) === 'sent') {
            return;
        }
        $marker = "[Adesk #{$sync->id}/$key]";
        $task = $key !== 'note';
        if (($sync->payload[$key] ?? null) === 'sending') {
            $query = $task ? ['filter' => ['entity_type' => 'leads', 'entity_id' => [$body['entity_id']]]] : [];
            $response = $client->requestV4('GET', $path, [], $query + ['limit' => 250, 'order' => ['id' => 'desc']]);
            foreach (data_get($response, $task ? '_embedded.tasks' : '_embedded.notes', []) as $item) {
                if (str_contains(data_get($item, $task ? 'text' : 'params.text', ''), $marker)) {
                    $sync->checkpoint([$key => 'sent']);

                    return;
                }
            }
            throw new AdeskException('amoCRM не подтвердила запись. Проверьте '.$marker.' в карточке сделки.');
        }
        if ($task) {
            $body['text'] .= ' '.$marker;
        } else {
            $body['params']['text'] .= ' '.$marker;
        }
        $sync->checkpoint([$key => 'sending']);
        try {
            $response = $client->requestV4('POST', $path, [$body + ['request_id' => "adesk-{$sync->id}-$key"]]);
        } catch (Throwable $e) {
            if (in_array($e->getCode(), [400, 401, 403, 422, 429], true)) {
                $sync->checkpoint([$key => null]);
            }
            throw $e;
        }
        if (! data_get($response, $task ? '_embedded.tasks.0.id' : '_embedded.notes.0.id')) {
            throw new AdeskException('amoCRM не вернула ID записи.');
        }
        $sync->checkpoint([$key => 'sent']);
    }
}
