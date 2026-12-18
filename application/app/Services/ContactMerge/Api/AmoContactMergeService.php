<?php

namespace App\Services\ContactMerge\Api;

use App\Models\Core\Account;
use App\Services\amoCRM\AmoCrmHttpTransport;
use App\Services\amoCRM\Client;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class AmoContactMergeService
{
    public const RELATION_TYPES = ['leads', 'tasks', 'notes', 'chats'];

    private const TIMELINE_TYPES = [1, 10, 11, 12, 13, 14, 15, 16, 18, 2, 20, 21, 22, 23, 24, 25, 26, 27, 3, 4, 5, 6, 7, 8, 9];

    private Client $oauth;

    private string $baseUrl;

    public function __construct(private Account $account, private AmoCrmHttpTransport $transport)
    {
        $this->baseUrl = self::baseUrlFor($account)
            ?? throw new InvalidArgumentException('Для этого подключения требуется поддомен amoCRM.ru.');
        $this->oauth = app()->makeWith(Client::class, ['account' => $account]);
    }

    public static function baseUrlFor(Account $account): ?string
    {
        $subdomain = strtolower(trim((string) $account->subdomain));
        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $subdomain)
            || ! in_array($account->zone ?: 'ru', ['ru', 'amocrm.ru'], true)) {
            return null;
        }

        return 'https://'.$subdomain.'.amocrm.ru';
    }

    public function contact(int $id): ?array
    {
        $this->requireId($id);
        $response = $this->request('GET', "/api/v4/contacts/{$id}", ['query' => ['with' => 'leads']]);
        if (in_array($response->status(), [204, 404], true)) {
            return null;
        }
        $row = $this->json($response);
        $this->validateContact($row);
        if ((int) $row['id'] !== $id) {
            throw new RuntimeException('amoCRM вернула другой контакт.');
        }

        return $row;
    }

    public function leadContactIds(int $id): array
    {
        $this->requireId($id);
        $response = $this->request('GET', "/api/v4/leads/{$id}", ['query' => ['with' => 'contacts']]);
        if (in_array($response->status(), [204, 404], true)) {
            return [];
        }
        $lead = $this->json($response);
        if ((string) ($lead['id'] ?? '') !== (string) $id
            || (string) ($lead['account_id'] ?? '') !== (string) $this->account->amo_account_id) {
            throw new RuntimeException('amoCRM вернула другую сделку или аккаунт.');
        }
        $contacts = $lead['_embedded']['contacts'] ?? [];
        if (! is_array($contacts)) {
            throw new RuntimeException('Неизвестный формат связей сделки.');
        }
        $ids = [];
        foreach ($contacts as $contact) {
            $contactId = filter_var($contact['id'] ?? null, FILTER_VALIDATE_INT);
            $this->requireId((int) $contactId);
            $ids[$contactId] = $contactId;
        }

        return array_values($ids);
    }

    /** Only forward identifiers and modification times. Reject unfiltered or cross-account results. */
    public function changes(string $entity, int $from, int $to): iterable
    {
        if (! in_array($entity, ['contacts', 'leads'], true) || $from < 1 || $from > $to) {
            throw new InvalidArgumentException('Некорректные параметры проверки изменений.');
        }
        $query = ['filter' => ['updated_at' => ['from' => $from, 'to' => $to]], 'limit' => 100, 'order' => ['id' => 'asc']];
        foreach ($this->rows('/api/v4/'.$entity, $entity, $query) as $row) {
            $id = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT);
            $time = filter_var($row['updated_at'] ?? null, FILTER_VALIDATE_INT);
            if ($id < 1 || $time < $from || $time > $to
                || (string) ($row['account_id'] ?? '') !== (string) $this->account->amo_account_id) {
                throw new RuntimeException('amoCRM вернула данные другого аккаунта или периода.');
            }
            if (! empty($row['is_deleted']) || ($entity === 'leads' && (int) ($row['created_at'] ?? 0) === $time)) {
                continue;
            }
            yield ['id' => $id, 'updated_at' => $time];
        }
    }

    public function contacts(int $page, int $limit = 100): array
    {
        if ($page < 1 || $limit < 1 || $limit > 250) {
            throw new InvalidArgumentException('Некорректные параметры страницы контактов.');
        }
        $query = ['with' => 'leads', 'order' => ['id' => 'asc'], 'page' => $page, 'limit' => $limit];
        [$contacts, $next] = $this->collection('/api/v4/contacts', 'contacts', $query);

        foreach ($contacts as $row) {
            $this->validateContact($row);
        }

        return ['contacts' => $contacts, 'next_page' => $next ? $page + 1 : null];
    }

    public function fields(): array
    {
        $fields = [];
        foreach ($this->rows('/api/v4/contacts/custom_fields', 'custom_fields', ['limit' => 250]) as $field) {
            $id = (int) ($field['id'] ?? 0);
            $this->requireId($id);
            if (! is_string($field['name'] ?? null)) {
                throw new RuntimeException('amoCRM вернула неизвестное название поля контакта.');
            }
            $fields[] = [
                'id' => $id, 'name' => $field['name'], 'type' => $field['type'] ?? null, 'code' => $field['code'] ?? null,
                'enums' => collect($field['enums'] ?? [])
                    ->filter(fn ($enum) => isset($enum['id'], $enum['value']) && is_string($enum['value']))
                    ->map(fn ($enum) => ['id' => (int) $enum['id'], 'value' => $enum['value']])->values()->all(),
            ];
        }

        return $fields;
    }

    public function tags(): array
    {
        $tags = [];
        foreach ($this->rows('/api/v4/contacts/tags', 'tags', ['limit' => 250]) as $tag) {
            $id = (int) ($tag['id'] ?? 0);
            $this->requireId($id);
            if (! is_string($tag['name'] ?? null) || trim($tag['name']) === '') {
                throw new RuntimeException('amoCRM вернула тег контакта без названия.');
            }
            $tags[] = ['id' => $id, 'name' => $tag['name']];
        }

        return $tags;
    }

    /** Compare values are checked against this pair before they are used for any write. */
    public function compare(int $mainId, int $otherId): array
    {
        $pairs = $this->pairParameters($mainId, $otherId);
        $response = $this->json($this->form('/ajax/merge/contacts/info/', $pairs));
        $ids = array_map('intval', $response['response']['elements'] ?? []);
        sort($ids);
        $expected = [$mainId, $otherId];
        sort($expected);
        $fields = $response['response']['compare_values'] ?? null;
        if (($response['status'] ?? null) !== 'success' || $expected !== $ids || ! $fields || ! is_array($fields)) {
            throw new RuntimeException('amoCRM не подтвердила сравнение запрошенной пары контактов.');
        }

        foreach ($fields as &$sources) {
            if (! is_array($sources)) {
                throw new RuntimeException('Неизвестная структура сравнения amoCRM.');
            }
            foreach ($sources as $id => &$source) {
                if (! in_array((int) $id, $ids, true) || ! is_array($source['values'] ?? null)) {
                    throw new RuntimeException('Неизвестный источник значения в сравнении amoCRM.');
                }
                foreach ($source['values'] as &$item) {
                    if (! is_array($item) || ! array_key_exists('value', $item)) {
                        throw new RuntimeException('Неизвестное значение в сравнении amoCRM.');
                    }
                    if (is_string($item['value'])) {
                        $item['value'] = html_entity_decode($item['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                }
                unset($item);
            }
            unset($source);
        }
        unset($sources);

        return $fields;
    }

    public function resultElement(array $comparison, array $plan): array
    {
        return (new ComparedContactValues)->resultElement($comparison, $plan);
    }

    /** A receipt acknowledges queueing only. Never retry save on an ambiguous result. */
    public function save(int $mainId, int $otherId, array $resultElement): array
    {
        $pairs = $this->pairParameters($mainId, $otherId);
        if (($resultElement['ID'] ?? null) !== $mainId) {
            throw new InvalidArgumentException('ID основной карточки не совпадает с результатом сравнения.');
        }
        foreach ($resultElement as $key => $value) {
            if ($key === 'cfv') {
                foreach ($value as $fieldId => $customValue) {
                    $this->requireId((int) $fieldId);
                    $this->appendValues($pairs, 'result_element[cfv]['.$fieldId.']', $customValue);
                }
            } else {
                if (! preg_match('/^[A-Z][A-Z_0-9]*$/D', $key)) {
                    throw new InvalidArgumentException('Некорректное имя поля результата склейки.');
                }
                $this->appendValues($pairs, 'result_element['.$key.']', $value);
            }
        }

        return $this->receipt($this->form('/ajax/merge/contacts/save', $pairs));
    }

    public function mergeEvent(int $mainId, int $otherId, int $since, ?string $expectedEventId = null): ?array
    {
        $this->pairParameters($mainId, $otherId);
        $filter = ['entity' => 'contact', 'entity_id' => [$mainId], 'type' => ['entity_merged'], 'created_at' => ['from' => $since]];
        $events = [];
        foreach ($this->rows('/api/v4/events', 'events', ['filter' => $filter]) as $event) {
            $id = (string) ($event['id'] ?? '');
            if ($id !== '' && ($expectedEventId === null || $id === $expectedEventId)
                && ($event['entity_type'] ?? null) === 'contact' && ($event['type'] ?? null) === 'entity_merged'
                && (int) ($event['entity_id'] ?? 0) === $mainId && (int) ($event['created_at'] ?? 0) >= $since) {
                $events[$id] = true;
            }
        }
        if (! $events) {
            return null;
        }

        $query = ['filter' => ['type' => self::TIMELINE_TYPES], 'parent_element_type' => 1, 'parent_element_id' => $mainId];
        $match = null;
        foreach ($this->rows("/ajax/v3/contacts/{$mainId}/events_timeline", 'items', $query) as $item) {
            $id = (string) ($item['id'] ?? '');
            $params = $item['data']['params'] ?? [];
            if (! isset($events[$id]) || (int) ($item['type'] ?? 0) !== 92 || (int) ($item['element_type'] ?? 0) !== 1
                || (int) ($item['element_id'] ?? 0) !== $mainId || (int) ($item['date_create'] ?? 0) < $since
                || (int) ($params['main']['base_fields']['id'] ?? 0) !== $mainId
                || (int) ($params['doubles']['base_fields']['id'] ?? 0) !== $otherId
                || array_map('intval', $params['hidden_entities'][1] ?? []) !== [$otherId]) {
                continue;
            }
            $hash = $params['unmerge_hash'] ?? '';
            if (! is_string($hash) || ! preg_match('/^[a-zA-Z0-9]{40}$/D', $hash)) {
                $hash = null;
            }
            if ($match !== null && $match['event_id'] !== $id) {
                return null;
            }
            $match = ['event_id' => $id, 'unmerge_hash' => $hash];
        }

        return $match;
    }

    public function unmerge(string $hash): array
    {
        if (! preg_match('/^[a-zA-Z0-9]{40}$/D', $hash)) {
            throw new InvalidArgumentException('Некорректный идентификатор отмены склейки.');
        }

        return $this->receipt($this->request('POST', '/ajax/v2/double/unmerge', ['json' => ['hash' => $hash]]));
    }

    /** Read-only acceptance check with known test fixtures. Chat visibility depends on the OAuth channel. */
    public function relatedIds(int $contactId, array $types = self::RELATION_TYPES): ?array
    {
        if ($types === [] || array_diff($types, self::RELATION_TYPES)) {
            throw new InvalidArgumentException('Неизвестный тип связи для проверки.');
        }
        $contact = $this->contact($contactId);
        if ($contact === null) {
            return null;
        }
        $relations = [];
        if (in_array('leads', $types, true)) {
            $relations['leads'] = array_column($contact['_embedded']['leads'] ?? [], 'id');
        }
        $feeds = [
            'tasks' => ['/api/v4/tasks', ['filter' => ['entity_type' => 'contacts', 'entity_id' => $contactId]], 'id', 'entity_id'],
            'notes' => ["/api/v4/contacts/{$contactId}/notes", [], 'id', 'entity_id'],
            'chats' => ['/api/v4/contacts/chats', ['contact_id' => [$contactId]], 'chat_id', 'contact_id'],
        ];
        foreach (array_intersect_key($feeds, array_flip($types)) as $type => [$url, $query, $idKey, $ownerKey]) {
            $relations[$type] = [];
            foreach ($this->rows($url, $type, $query) as $item) {
                if ((int) ($item[$ownerKey] ?? 0) !== $contactId || empty($item[$idKey])
                    || ($type === 'tasks' && ($item['entity_type'] ?? '') !== 'contacts')) {
                    throw new RuntimeException('amoCRM вернула связь с неожиданным типом или владельцем.');
                }
                $relations[$type][] = $item[$idKey];
            }
        }

        return $relations;
    }

    private function requireId(int $id): void
    {
        if ($id <= 0) {
            throw new InvalidArgumentException('Требуется положительный ID.');
        }
    }

    private function validateContact(array $row): void
    {
        $this->requireId((int) ($row['id'] ?? 0));
        if ($this->account->amo_account_id
            && (string) ($row['account_id'] ?? '') !== (string) $this->account->amo_account_id) {
            throw new RuntimeException('Контакт принадлежит другому аккаунту amoCRM.');
        }
    }

    private function pairParameters(int $mainId, int $otherId): array
    {
        $this->requireId($mainId);
        $this->requireId($otherId);
        if ($mainId === $otherId) {
            throw new InvalidArgumentException('Пара должна содержать два разных контакта.');
        }

        return [['id[]', $mainId], ['id[]', $otherId]];
    }

    private function appendValues(array &$pairs, string $key, mixed $values): void
    {
        $isList = is_array($values);
        foreach ($isList ? $values : [$values] as $value) {
            if (! is_scalar($value)) {
                throw new InvalidArgumentException('Неизвестный формат результата склейки.');
            }
            $pairs[] = [$isList ? $key.'[]' : $key, $value];
        }
    }

    private function form(string $path, array $pairs): Response
    {
        $body = implode('&', array_map(fn ($pair) => urlencode($pair[0]).'='.urlencode((string) $pair[1]), $pairs));

        return $this->request('POST', $path, ['headers' => ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'], 'body' => $body]);
    }

    private function receipt(Response $response): array
    {
        $set = $this->json($response, 202)['response']['multiactions']['set'] ?? [];
        $job = $set['data'][0] ?? [];
        if (($set['errors'] ?? null) !== [] || ! is_scalar($job['job_id'] ?? null) || trim((string) $job['job_id']) === '') {
            throw new RuntimeException('amoCRM не подтвердила постановку операции в очередь.');
        }

        return ['job_id' => (string) $job['job_id'], 'request_id' => isset($job['request_id']) ? (string) $job['request_id'] : null];
    }

    private function rows(string $url, string $key, array $query): iterable
    {
        $page = 1;
        $visited = [];
        do {
            $parameters = $page === 1 ? $query : $query + ['page' => $page];
            [$items, $next] = $this->collection($url, $key, $parameters);
            if ($next !== null && isset($visited[$next])) {
                throw new RuntimeException('amoCRM повторила страницу списка.');
            }
            if ($next !== null) {
                $visited[$next] = true;
            }
            yield from $items;
            $page++;
        } while ($next !== null);
    }

    private function collection(string $path, string $key, array $query): array
    {
        $response = $this->request('GET', $path, ['query' => $query]);
        if ($response->status() === 204) {
            return [[], null];
        }
        $body = $this->json($response);
        $rows = $body['_embedded'][$key] ?? null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('amoCRM вернула неизвестный формат списка.');
        }

        $next = $body['_links']['next']['href'] ?? null;
        if ($next !== null && (! is_string($next) || $next === '')) {
            throw new RuntimeException('amoCRM вернула неизвестный формат следующей страницы.');
        }

        return [$rows, $next];
    }

    private function json(Response $response, int $expectedStatus = 200): array
    {
        if ($response->status() !== $expectedStatus || ! is_array($response->json())) {
            throw new RuntimeException('Неожиданный ответ amoCRM (HTTP '.$response->status().').', $response->status());
        }

        return $response->json();
    }

    private function request(string $method, string $path, array $options): Response
    {
        $send = fn () => $this->transport->send($this->account, fn () => Http::withToken((string) $this->account->access_token)
            ->acceptJson()->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->withoutRedirecting()
            ->connectTimeout(5)->timeout(20)->send($method, $this->baseUrl.$path, $options));

        $response = $send();
        if ($response->status() === 401) {
            $this->oauth->refreshAccessToken();
            $response = $send();
        }

        return $response;
    }
}
