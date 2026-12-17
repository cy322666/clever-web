<?php

namespace App\Services\Vetmanager;

use App\Models\Core\Account;
use App\Models\Integrations\Vetmanager\DailyInvoiceDeal;
use App\Models\Integrations\Vetmanager\Setting;
use App\Models\Integrations\Vetmanager\Visit;
use App\Models\Integrations\YClients\Record as YClientsRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class InvoiceSynchronizer
{
    public function __construct(private readonly AmoCrmGateway $amo, private readonly ContactSynchronizer $contacts) {}

    public function synchronize(Setting $setting, string $invoiceId, string $event, ?string $eventClientId, ?string $eventDate): void
    {
        $api = new VetmanagerApiClient($setting);
        $invoice = $api->invoice($invoiceId);
        if ($invoice === null && ! in_array($event, ['invoiceRollback', 'invoiceDelete'], true)) {
            throw new RuntimeException('Ветменеджер не вернул счет для синхронизации.');
        }

        // Keep both days in scope when a bill is corrected, transferred to another owner, or voided.
        $groups = $this->dailyDeals($setting)->whereJsonContains('invoice_ids', $invoiceId)
            ->get(['client_id', 'invoice_date'])->map(fn (DailyInvoiceDeal $deal): array => [
                'client_id' => $deal->client_id,
                'invoice_date' => $deal->invoice_date,
            ])->all();
        $previous = $this->group($setting, $eventClientId, $eventDate);
        $current = $this->group($setting, $invoice['client_id'] ?? null, $invoice['invoice_date'] ?? null);
        $executed = ($invoice['status'] ?? null) === 'exec';
        if ($executed && $current === null && ! in_array((string) ($invoice['client_id'] ?? ''), ['', '0'], true)) {
            throw new RuntimeException('В проведённом счёте Ветменеджера отсутствует дата.');
        }

        foreach (array_filter([$previous, $current]) as $group) {
            $groups[] = $group;
        }

        foreach (array_unique($groups, SORT_REGULAR) as $group) {
            Cache::lock('vetmanager:invoice-day:'.implode(':', [$setting->id, $setting->account_id, ...array_values($group)]), 150)
                ->block(15, fn () => $this->synchronizeDay(
                    $api, $setting, $group, $executed && $group === $current ? $invoiceId : null,
                ));
        }
    }

    /** @return array{client_id: string, invoice_date: string}|null */
    private function group(Setting $setting, mixed $clientId, mixed $date): ?array
    {
        $clientId = trim((string) $clientId);
        if ($clientId === '' || $clientId === '0') {
            return null;
        }

        if (! is_string($date) || preg_match('/^[1-9]\d{3}-\d{2}-\d{2}(?:[T ]|$)/', $date) !== 1) {
            return null;
        }

        $timezone = $setting->timezone ?: 'Europe/Moscow';

        return [
            'client_id' => $clientId,
            'invoice_date' => CarbonImmutable::parse($date, $timezone)->setTimezone($timezone)->toDateString(),
        ];
    }

    private function dailyDeals(Setting $setting): Builder
    {
        return DailyInvoiceDeal::query()->where('setting_id', $setting->id)->where('account_id', $setting->account_id);
    }

    /** @param array{client_id: string, invoice_date: string} $group */
    private function synchronizeDay(VetmanagerApiClient $api, Setting $setting, array $group, ?string $triggerInvoice): void
    {
        $account = $setting->account;
        $day = CarbonImmutable::parse($group['invoice_date'], $setting->timezone ?: 'Europe/Moscow');
        $clientId = $group['client_id'];
        $dailyDeal = $this->dailyDeals($setting)->where($group)->first();

        if (! $dailyDeal && $triggerInvoice === null) {
            return;
        }

        $executed = [];
        foreach ($api->invoicesForDay($clientId, $day) as $invoice) {
            if (($invoice['status'] ?? null) === 'exec') {
                $executed[(string) $invoice['id']] = $invoice;
            }
        }

        if ($triggerInvoice !== null && ! isset($executed[$triggerInvoice])) {
            throw new RuntimeException('Проведённый счёт пока отсутствует в списке счетов за день.');
        }

        if ($executed === [] && ! $dailyDeal?->lead_id && ! $dailyDeal?->creating_lead) {
            return;
        }

        $dailyDeal ??= DailyInvoiceDeal::query()->create([
            ...$group, 'setting_id' => $setting->id, 'account_id' => $account->id,
        ]);

        $amounts = array_map(fn (array $invoice): int => $this->amountInKopecks($invoice['amount'] ?? null), $executed);
        $price = (int) round(array_sum($amounts) / 100);
        $invoiceIds = array_map('strval', array_keys($executed));
        $lead = $this->resolveLead($setting, $account, $dailyDeal, $day);
        if (! $lead && $dailyDeal->creating_lead) {
            throw new RuntimeException('Создание сделки ещё не подтверждено в amoCRM. Проверьте сделку по владельцу и дате.');
        }

        if (! $lead && $executed === []) {
            return;
        }

        // Preserve the old and new memberships until the CRM updates have succeeded.
        $dailyDeal->forceFill(['invoice_ids' => array_values(array_unique([
            ...($dailyDeal->invoice_ids ?? []), ...$invoiceIds,
        ]))])->save();

        $client = null;
        $contactId = null;
        if ($executed !== []) {
            $clientPayload = reset($executed)['client'] ?? [];
            if ((string) ($clientPayload['id'] ?? '') !== $clientId) {
                $clientPayload = $api->client($clientId);
            }

            $client = new ClientData($clientId, $clientPayload);
            $contactId = $this->contacts->synchronize($setting, $account, $client);
            $lead ??= $this->findActiveLead($setting, $account, $contactId, $day);
        }

        if (! $lead) {
            $leadId = $this->createLead($setting, $account, $dailyDeal, $client, $contactId, $price);
        } else {
            $leadId = (int) $lead['id'];
            $linked = array_map('intval', array_column(data_get($lead, '_embedded.contacts', []), 'id'));

            if ($contactId && $linked !== [] && ! in_array($contactId, $linked, true)) {
                throw new RuntimeException('Найденная сделка привязана к другому контакту amoCRM.');
            }

            $dailyDeal->forceFill(['lead_id' => $leadId, 'creating_lead' => false])->save();

            if ($contactId && $linked === []) {
                $this->amo->request($account, 'POST', '/api/v4/leads/'.$leadId.'/link', [[
                    'to_entity_id' => $contactId,
                    'to_entity_type' => 'contacts',
                ]]);
            }

            $changes = (int) ($lead['price'] ?? 0) !== $price ? ['price' => $price] : [];
            if ($triggerInvoice !== null) {
                $target = $this->invoiceStage($setting);
                if ((int) $lead['pipeline_id'] !== $target['pipeline_id'] || (int) $lead['status_id'] !== $target['status_id']) {
                    $changes += $target;
                }
            }

            if ($changes !== []) {
                $this->amo->request($account, 'PATCH', '/api/v4/leads/'.$leadId, $changes);
            }
        }

        $this->synchronizeNote($account, $dailyDeal, $day, $amounts);
        $dailyDeal->forceFill(['invoice_ids' => $invoiceIds])->save();
    }

    private function amountInKopecks(mixed $amount): int
    {
        $value = str_replace(',', '.', preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) $amount));

        if (! is_numeric($value)) {
            throw new RuntimeException('В проведённом счёте Ветменеджера отсутствует корректная сумма.');
        }

        return (int) round((float) $value * 100);
    }

    /** @return array<string, mixed>|null */
    private function resolveLead(Setting $setting, Account $account, DailyInvoiceDeal $dailyDeal, CarbonImmutable $day): ?array
    {
        if ($dailyDeal->lead_id) {
            $lead = $this->amo->entityById($account, 'leads', (int) $dailyDeal->lead_id, ['with' => 'contacts']);
            if (! $lead) {
                throw new RuntimeException('Привязанная к счетам сделка отсутствует в amoCRM.');
            }

            return $this->checkLead($setting, $lead);
        }

        $marker = $this->leadMarker($dailyDeal);
        $response = $this->amo->request($account, 'GET', '/api/v4/leads', query: [
            'query' => $marker, 'limit' => 50, 'with' => 'contacts',
        ]);
        if (isset($response['_links']['next'])) {
            throw new RuntimeException('Не удалось однозначно проверить сделки по счетам за день.');
        }

        $marked = array_filter(
            (array) data_get($response, '_embedded.leads', []),
            fn (array $lead): bool => str_starts_with((string) ($lead['name'] ?? ''), $marker),
        );
        if (count($marked) > 1) {
            throw new RuntimeException('В amoCRM найдено несколько сделок по счетам владельца за день.');
        }
        if ($marked !== []) {
            return $this->checkLead($setting, reset($marked));
        }
        if ($dailyDeal->creating_lead) {
            return null;
        }

        $legacy = Visit::query()->where('setting_id', $setting->id)->where('account_id', $account->id)
            ->where('client_id', $dailyDeal->client_id)
            ->where('admission_date', '>=', $day->startOfDay()->toDateTimeString())
            ->where('admission_date', '<', $day->addDay()->startOfDay()->toDateTimeString())
            ->whereNotNull('lead_id')->distinct()->pluck('lead_id');
        if ($legacy->count() > 1) {
            throw new RuntimeException('В amoCRM есть несколько сделок по приёмам владельца за этот день. Требуется выбрать основную сделку.');
        }
        if ($legacy->isEmpty()) {
            return null;
        }

        $leadId = (int) $legacy->first();
        if (DailyInvoiceDeal::query()->where('account_id', $account->id)->where('lead_id', $leadId)->exists()) {
            throw new RuntimeException('Сделка уже связана со счетами другого дня или владельца.');
        }

        $lead = $this->amo->entityById($account, 'leads', $leadId, ['with' => 'contacts']);

        return $lead ? $this->checkLead($setting, $lead) : null;
    }

    /** @return array<string, mixed>|null */
    private function findActiveLead(Setting $setting, Account $account, int $contactId, CarbonImmutable $day): ?array
    {
        $contact = $this->amo->entityById($account, 'contacts', $contactId, ['with' => 'leads']);
        $links = $contact['_embedded']['leads'] ?? [];
        $crmAccountId = (int) ($contact['account_id'] ?? 0);
        if ((int) ($contact['id'] ?? 0) !== $contactId || $crmAccountId <= 0 || ! is_array($links)) {
            throw new RuntimeException('Не удалось проверить сделки контакта amoCRM.');
        }

        $ids = array_values(array_unique(array_map('intval', array_column($links, 'id'))));
        if (count(array_column($links, 'id')) !== count($links) || in_array(0, $ids, true)) {
            throw new RuntimeException('amoCRM вернула неполные связи контакта со сделками.');
        }

        $candidates = [];
        $pipelineIds = $setting->pipelineIds();
        foreach (array_chunk($ids, 100) as $chunk) {
            $response = $this->amo->request($account, 'GET', '/api/v4/leads', query: [
                'filter' => ['id' => $chunk], 'with' => 'contacts', 'limit' => 250,
            ]);
            $leads = (array) data_get($response, '_embedded.leads', []);
            if (isset($response['_links']['next']) || count($leads) !== count($chunk)
                || array_diff($chunk, array_column($leads, 'id')) !== []) {
                throw new RuntimeException('Не удалось получить все сделки контакта amoCRM.');
            }

            foreach ($leads as $lead) {
                $status = (int) ($lead['status_id'] ?? 0);
                $linkedContacts = array_map('intval', array_column(data_get($lead, '_embedded.contacts', []), 'id'));
                if ((int) ($lead['account_id'] ?? 0) !== $crmAccountId || $status <= 0
                    || ! in_array($contactId, $linkedContacts, true)) {
                    throw new RuntimeException('Связи контакта со сделками изменились. Повторите синхронизацию.');
                }

                if (empty($lead['is_deleted']) && ! in_array($status, [142, 143], true)
                    && in_array((int) ($lead['pipeline_id'] ?? 0), $pipelineIds, true)) {
                    $candidates[] = $lead;
                }
            }
        }

        if (count($candidates) > 1) {
            $attended = YClientsRecord::query()->where('account_id', $account->id)
                ->whereIn('lead_id', array_column($candidates, 'id'))
                ->where('attendance', 1)
                ->where('datetime', '>=', $day->startOfDay()->toDateTimeString())
                ->where('datetime', '<', $day->addDay()->startOfDay()->toDateTimeString())
                ->distinct()->pluck('lead_id')->map(fn ($id): int => (int) $id)->all();

            if (count($attended) !== 1) {
                throw new RuntimeException('У контакта несколько открытых сделок в воронках Ветменеджера. Требуется выбрать сделку для счетов.');
            }

            $candidates = array_values(array_filter($candidates, fn (array $lead): bool => (int) $lead['id'] === $attended[0]));
        }

        $lead = $candidates[0] ?? null;
        if ($lead && DailyInvoiceDeal::query()->where('account_id', $account->id)->where('lead_id', $lead['id'])->exists()) {
            throw new RuntimeException('Открытая сделка контакта уже связана со счетами другого дня или владельца.');
        }

        return $lead;
    }

    /** @param array<string, mixed> $lead */
    private function checkLead(Setting $setting, array $lead): array
    {
        if (empty($lead['id']) || ! empty($lead['is_deleted'])
            || ! in_array((int) ($lead['pipeline_id'] ?? 0), $setting->pipelineIds(), true)) {
            throw new RuntimeException('Сделка по счетам находится вне выбранных воронок Ветменеджера.');
        }

        return $lead;
    }

    private function leadMarker(DailyInvoiceDeal $dailyDeal): string
    {
        return '[VM-DAY#'.$dailyDeal->setting_id.':'.$dailyDeal->client_id.':'.$dailyDeal->invoice_date.']';
    }

    /** @return array{pipeline_id: int, status_id: int} */
    private function invoiceStage(Setting $setting): array
    {
        $target = $setting->statusIdsFor('came');
        if (! $target || ! in_array($target['pipeline_id'], $setting->pipelineIds(), true)) {
            throw new RuntimeException('Настройте этап amoCRM для сделок по счетам Ветменеджера.');
        }

        return $target;
    }

    private function createLead(Setting $setting, Account $account, DailyInvoiceDeal $dailyDeal, ClientData $client, int $contactId, int $price): int
    {
        $payload = [
            ...$this->invoiceStage($setting),
            'name' => mb_substr($this->leadMarker($dailyDeal).' '.$client->name(), 0, 250),
            'price' => $price,
            '_embedded' => ['contacts' => [['id' => $contactId]]],
        ];
        if ($setting->responsible_user_id) {
            $payload['responsible_user_id'] = (int) $setting->responsible_user_id;
        }

        $dailyDeal->forceFill(['creating_lead' => true])->save();

        try {
            $response = $this->amo->request($account, 'POST', '/api/v4/leads', [$payload]);
        } catch (Throwable $exception) {
            if (in_array($exception->getCode(), [400, 401, 403, 422, 429], true)) {
                $dailyDeal->forceFill(['creating_lead' => false])->save();
            }

            throw $exception;
        }

        $leadId = $this->amo->embeddedEntityId($response, 'leads');
        $dailyDeal->forceFill(['lead_id' => $leadId, 'creating_lead' => false])->save();

        return $leadId;
    }

    /** @param array<int|string, int> $amounts */
    private function synchronizeNote(Account $account, DailyInvoiceDeal $dailyDeal, CarbonImmutable $day, array $amounts): void
    {
        $path = '/api/v4/leads/'.$dailyDeal->lead_id.'/notes';
        $heading = 'Счета Ветменеджера за '.$day->format('d.m.Y');
        $lines = [];
        foreach ($amounts as $id => $amount) {
            $lines[] = '№'.$id.' · '.number_format($amount / 100, 2, ',', ' ').' руб.';
        }
        $text = $heading."\n".($lines ? implode("\n", $lines) : 'Проведённых счетов нет.');
        $payload = ['note_type' => 'common', 'params' => ['text' => $text]];

        if ($dailyDeal->note_id) {
            try {
                $this->amo->request($account, 'PATCH', $path.'/'.$dailyDeal->note_id, $payload);

                return;
            } catch (Throwable $exception) {
                if ($exception->getCode() !== 404) {
                    throw $exception;
                }
            }
        }

        // Recover a note whose POST succeeded before its ID could be stored locally.
        $page = 1;
        do {
            $response = $this->amo->request($account, 'GET', $path, query: ['page' => $page++, 'limit' => 100]);
            foreach ((array) data_get($response, '_embedded.notes', []) as $note) {
                if (($note['note_type'] ?? '') === 'common'
                    && str_starts_with((string) data_get($note, 'params.text'), $heading."\n")
                    && ! empty($note['id'])) {
                    $dailyDeal->forceFill(['note_id' => (int) $note['id']])->save();
                    $this->amo->request($account, 'PATCH', $path.'/'.$dailyDeal->note_id, $payload);

                    return;
                }
            }
        } while (isset($response['_links']['next']));

        $response = $this->amo->request($account, 'POST', $path, [$payload]);
        $dailyDeal->forceFill(['note_id' => $this->amo->embeddedEntityId($response, 'notes')])->save();
    }
}
