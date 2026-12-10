<?php

namespace App\Services\Workflows;

use App\Models\Core\Account;
use App\Services\amoCRM\Client;
use Exception;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WorkflowAmoCrmActorAccess
{
    private const COLLECTIONS = ['lead' => 'leads', 'contact' => 'contacts', 'company' => 'companies'];

    public function assertCanConfigureDigitalPipeline(Account $account, int $crmUserId): void
    {
        $denied = 'Настраивать Digital Pipeline может активный администратор amoCRM.';
        if ($crmUserId <= 0) {
            throw new HttpException(403, $denied);
        }
        try {
            $rights = $this->activeActorRights(new Client($account), $crmUserId, $denied);
            if (($rights['is_admin'] ?? null) !== true) {
                throw new HttpException(403, $denied);
            }
        } catch (HttpException $error) {
            throw $error;
        } catch (Exception $error) {
            throw $this->accessError($error, $denied);
        }
    }

    /** @param list<array{type: string, id: int}> $entities */
    public function assertCanAccessEntities(Account $account, int $crmUserId, array $entities): void
    {
        $denied = 'Проверьте права доступа к выбранным записям amoCRM.';
        if ($crmUserId <= 0 || $entities === []) {
            throw new HttpException(403, $denied);
        }
        $idsByCollection = [];
        foreach ($entities as $entity) {
            $collection = self::COLLECTIONS[$entity['type']] ?? null;
            if ($collection === null || $entity['id'] <= 0) {
                throw new HttpException(403, $denied);
            }
            $idsByCollection[$collection][$entity['id']] = $entity['id'];
        }

        try {
            $client = new Client($account);
            // This admin-only API also confirms that the grant supports X-Context-User-ID.
            $this->activeActorRights($client, $crmUserId, $denied);
            foreach ($idsByCollection as $collection => $ids) {
                foreach (array_chunk(array_values($ids), 100) as $batch) {
                    $visible = count($batch) > 1 ? $this->visibleIds($client, $crmUserId, $collection, $batch) : [];
                    foreach (array_diff($batch, $visible) as $id) {
                        $item = $client->requestV4('GET', '/api/v4/'.$collection.'/'.$id, contextUserId: $crmUserId);
                        if ($this->recordId($item['id'] ?? null) !== $id) {
                            throw new HttpException(403, $denied);
                        }
                    }
                }
            }
        } catch (HttpException $error) {
            throw $error;
        } catch (Exception $error) {
            throw $this->accessError($error, $denied);
        }
    }

    private function activeActorRights(Client $client, int $crmUserId, string $denied): array
    {
        $user = $client->requestV4('GET', '/api/v4/users/'.$crmUserId);
        $rights = $user['rights'] ?? [];
        if ($this->recordId($user['id'] ?? null) !== $crmUserId || ($rights['is_active'] ?? null) !== true) {
            throw new HttpException(403, $denied);
        }

        return $rights;
    }

    /**
     * @param list<int> $ids
     * @return array<int, int>
     */
    private function visibleIds(Client $client, int $crmUserId, string $collection, array $ids): array
    {
        try {
            $body = $client->requestV4('GET', '/api/v4/'.$collection, query: [
                'filter' => ['id' => $ids],
                'limit' => count($ids),
            ], contextUserId: $crmUserId);
        } catch (Exception $error) {
            // Accounts without list filtering can still read individual records.
            if (in_array($error->getCode(), [400, 402, 422], true)) {
                return [];
            }
            throw $error;
        }

        $items = $body['_embedded'][$collection] ?? [];

        return is_array($items) ? array_filter(array_map($this->recordId(...), array_column($items, 'id'))) : [];
    }

    private function recordId(mixed $value): int
    {
        return is_int($value) || is_string($value) ? (int) filter_var($value, FILTER_VALIDATE_INT) : 0;
    }

    private function accessError(Exception $error, string $denied): HttpException
    {
        return in_array($error->getCode(), [401, 403, 404], true)
            ? new HttpException(403, $denied)
            : new HttpException(503, 'Не удалось проверить права в amoCRM. Повторите попытку позже.');
    }
}
