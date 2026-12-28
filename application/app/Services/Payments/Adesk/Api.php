<?php

namespace App\Services\Payments\Adesk;

use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Plan;
use App\Services\Payments\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class Api
{
    private const BASE = 'https://api.adesk.ru/';

    public function __construct(#[\SensitiveParameter] private readonly string $token) {}

    public static function for(Setting $setting): self
    {
        return new self($setting->api_token);
    }

    private function send(string $path, array $data = [], bool $post = false): array
    {
        $client = Http::baseUrl(self::BASE)->acceptJson()->connectTimeout(4)->timeout(15)->withoutRedirecting();
        try {
            // v1 only documents api_token. Never propagate URLs or response bodies into failed jobs.
            $response = match (true) {
                str_starts_with($path, 'v2/') => $client->withHeader('X-API-Token', $this->token)->asJson()->post($path, $data),
                $post => $client->asForm()->post($path.'?'.http_build_query(['api_token' => $this->token]), $data),
                default => $client->get($path, ['api_token' => $this->token] + $data),
            };
        } catch (ConnectionException) {
            throw new AdeskException('Adesk не ответил вовремя.');
        }

        $body = $response->json();
        if (! $response->successful() || ($body['success'] ?? false) !== true) {
            $code = (int) ($body['code'] ?? $response->status());
            throw new AdeskException(
                match ($code) {
                    401, 403 => 'Проверьте API-токен Adesk.',
                    21 => 'Проверьте подписку Adesk.',
                    429 => 'Превышен лимит запросов Adesk.',
                    default => "Ошибка Adesk ($code). Проверьте операцию и настройки.",
                }, $code === 429 || $code >= 500 || $code === 408 || ! is_array($body), $code
            );
        }

        return $body;
    }

    private function rows(string $path, string $key, array $params, bool $paged = true): array
    {
        $all = [];
        do {
            $page = $this->send("v1/$path", $params + ($paged ? ['length' => 250, 'start' => count($all)] : []));
            $rows = $page[$key] ?? null;
            if (! is_array($rows) || ($rows === [] && count($all) < ($page['recordsFiltered'] ?? 0))) {
                throw new AdeskException('Adesk вернул неполный список.');
            }
            $before = count($all);
            foreach ($rows as $row) {
                if (empty($row['id'])) {
                    throw new AdeskException('Adesk вернул запись без ID.');
                }
                $all[$row['id']] = $row;
            }
            if ($rows && count($all) === $before) {
                throw new AdeskException('Не удалось получить следующую страницу Adesk.');
            }
        } while ($paged && count($all) < ($page['recordsFiltered'] ?? 0));

        return array_values($all);
    }

    public function catalog(): array
    {
        $banks = $this->rows('bank-accounts', 'bankAccounts', ['bank_account_type' => 'Bank', 'status' => 'open']);
        $categories = $this->rows('transactions/categories', 'categories', ['type' => 'income'], false);

        return [
            'banks' => collect($banks)->filter(fn ($r) => in_array($r['currency'] ?? null, ['RUB', 'RUR'], true))
                ->pluck('name', 'id')->all(),
            'categories' => collect($categories)->reject(fn ($r) => ($r['isArchived'] ?? false)
                || ! in_array($r['type'] ?? 1, [1, '1', 'income'], true))->pluck('name', 'id')->all(),
        ];
    }

    public function projects(): array
    {
        return array_column($this->rows('projects', 'projects', ['status' => 'active', 'reduced' => 'true']), 'name', 'id');
    }

    public function contractors(string $inn): array
    {
        $rows = $this->rows('contractors', 'contractors', ['inn' => $inn], false);

        return collect($rows)->filter(fn ($r) => empty($r['requisites'])
            || collect($r['requisites'])->contains(fn ($item) => (string) ($item['inn'] ?? '') === $inn))
            ->pluck('name', 'id')->all();
    }

    public function createContractor(string $name): int
    {
        $contractor = (int) data_get($this->send('v1/contractor', ['name' => $name], true), 'contractor.id');
        if (! $contractor) {
            throw new AdeskException('Adesk не вернул ID контрагента.', false);
        }

        return $contractor;
    }

    public function addRequisites(int $contractor, string $name, string $inn): void
    {
        $this->send('v1/requisites', compact('contractor', 'name', 'inn'), true);
    }

    public function transactions(int $contractor): array
    {
        return $this->rows('transactions', 'transactions', ['contractor' => $contractor, 'type' => 'income', 'status' => 'all']);
    }

    public function transaction(int $id): array
    {
        $row = $this->send("v1/transaction/$id")['transaction'] ?? null;
        if ((int) ($row['id'] ?? 0) !== $id) {
            throw new AdeskException('Adesk не вернул запрошенную операцию.');
        }

        return $row;
    }

    public function create(Plan $plan): array
    {
        $deal = $plan->deal;

        return $this->write('create', array_filter([
            'type' => 'income', 'isPlanned' => true, 'amount' => $plan->amount / 100, 'date' => $plan->due_date,
            'bankAccountId' => (int) $plan->bank_id, 'categoryId' => (int) $plan->category_id,
            'contractorId' => (int) $deal->contractor_id, 'projectId' => $deal->project_id,
            'importedId' => $plan->importedId(),
            'description' => "amoCRM #{$deal->lead_id} [{$plan->importedId()}]",
        ], fn ($v) => $v !== null));
    }

    public function update(Plan $plan, int $id, int $amount, string $date): array
    {
        return $this->write('update', [
            'id' => $id, 'date' => $date, 'amount' => $amount / 100,
            'importedId' => $plan->importedId(), 'isPlanned' => true,
        ]);
    }

    private function write(string $verb, array $transaction): array
    {
        $response = $this->send("v2/transactions/$verb", ['transactions' => [$transaction]]);
        $row = $response['transactions'][0] ?? [];
        if (count($response['transactions'] ?? []) !== 1 || empty($row['id'])
            || ($row['importedId'] ?? null) !== $transaction['importedId']
            || ($row['isPlanned'] ?? null) !== true
            || Money::minor($row['amount'] ?? 0) !== Money::minor($transaction['amount'])) {
            throw new AdeskException('Не удалось подтвердить ID, сумму или плановый статус операции Adesk.');
        }

        return $row;
    }

    public function remove(int $id): void
    {
        $this->send('v2/transactions/remove', ['transactionsIds' => [$id], 'periodicRemoveType' => 'this']);
    }
}
