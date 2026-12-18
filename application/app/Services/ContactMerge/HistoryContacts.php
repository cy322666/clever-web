<?php

namespace App\Services\ContactMerge;

use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

final class HistoryContacts
{
    public function __construct(private Discovery $discovery, private Access $access) {}

    /** Load a single pair on demand. Contact identifiers always come from the scoped operation. */
    public function pair(Setting $setting, int $operationId): array
    {
        $account = $setting->account;
        abort_unless(auth()->user()?->active && (int) auth()->id() === (int) $setting->user_id
            && $account && (int) $account->user_id === (int) $setting->user_id, 403);
        $operation = Operation::forSetting($setting)
            ->findOrFail($operationId, ['id', 'primary_id', 'secondary_id', 'before']);
        $ids = [(int) $operation->primary_id, (int) $operation->secondary_id];
        $before = [];
        try {
            $before = $operation->before ?? [];
            $missing = array_diff($ids, array_keys($before));
            $indexed = $missing ? $this->discovery->indexedContacts($setting, $missing) : [];
        } catch (DecryptException|\JsonException) {
            $indexed = [];
        }

        $contacts = [];
        foreach ($ids as $id) {
            if (isset($before[$id])) {
                $card = $before[$id];
                $source = 'Перед склейкой';
            } elseif (isset($indexed[$id])) {
                $card = $indexed[$id];
                $source = null;
            } elseif ($card = $this->mergedCard($setting, $id)) {
                $source = 'Снимок из другой склейки';
            } else {
                $card = $this->currentCard($setting, $id);
                $source = 'Текущие данные amoCRM';
            }
            if ((string) ($card['id'] ?? '') !== (string) $id
                || (string) ($card['account_id'] ?? '') !== (string) $account->amo_account_id) {
                $card = null;
            }
            $contacts[] = ['id' => $id, 'card' => $card, 'source' => $card ? $source : null];
        }

        return $contacts;
    }

    /** Both contacts can end up in a third card through separate merges, even for a skipped pair. */
    public function resultUrl(Setting $setting, Operation $pair): ?string
    {
        $baseUrl = $setting->account ? AmoContactMergeService::baseUrlFor($setting->account) : null;
        $ids = [(int) $pair->primary_id, (int) $pair->secondary_id];
        if (! $baseUrl || $ids[0] === $ids[1]) {
            return null;
        }

        $seen = [];
        while (min($ids) > 0) {
            $key = implode(':', $ids);
            if (isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;

            $merges = Operation::forSetting($setting)->whereIn('secondary_id', $ids)
                ->whereNull('undo_submitted_at')->whereNull('restored')
                ->where(fn (Builder $query) => $query->whereIn('status', ['merged', 'undo_queued'])
                    ->orWhere(fn (Builder $review) => $review->where('status', 'review')->whereNotNull('event_id')))
                ->distinct()->get(['secondary_id', 'primary_id']);
            if ($merges->isEmpty()) {
                return count($ids) === 1 ? $baseUrl.'/contacts/detail/'.$ids[0] : null;
            }

            $parents = $merges->pluck('primary_id', 'secondary_id');
            if ($parents->count() !== $merges->count()) {
                return null;
            }
            $ids = array_unique(array_map(fn (int $id): int => (int) ($parents[$id] ?? $id), $ids));
        }

        return null;
    }

    /** Reindexing removes a merged secondary card even from earlier analysis and skipped pairs. */
    private function mergedCard(Setting $setting, int $id): ?array
    {
        $merge = Operation::forSetting($setting)->where('secondary_id', $id)
            ->where('status', 'merged')->whereNotNull('before')->latest('id')->first(['before']);
        try {
            return $merge?->before[$id] ?? null;
        } catch (DecryptException) {
            return null;
        }
    }

    private function currentCard(Setting $setting, int $id): ?array
    {
        if (! $this->access->canRun($setting)) {
            return null;
        }

        try {
            return app()->makeWith(AmoContactMergeService::class, ['account' => $setting->account])->contact($id);
        } catch (Throwable) {
            // A deleted card or a failed CRM request must not hide the other half of the pair.
            return null;
        }
    }
}
