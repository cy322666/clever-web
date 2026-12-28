<?php

namespace App\Services\ContactMerge;

use App\Jobs\ContactMerge\RefreshContact;
use App\Jobs\ContactMerge\ScanContacts;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Rules\ContactMergeRules;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class Discovery
{
    private const SCANS = 'contact_merge_scans';

    private const CARDS = 'contact_merge_index';

    private const KEYS = 'contact_merge_index_keys';

    private const EVENTS = 'contact_merge_events';

    private const RUNNING = ['indexing', 'matching'];

    private const PAIRS_PER_BATCH = 100;

    // Older workers ignore this mode instead of running a limited merge over the whole database.
    private const LIMITED_MERGE = 'limited';

    public function __construct(private Access $access, private Operations $operations) {}

    public function start(Setting $setting, string $mode, ?int $mergeLimit = null): int
    {
        if (! in_array($mode, ['analyze', 'merge'], true)) {
            throw new InvalidArgumentException('Неизвестный режим обработки базы.');
        }

        if ($mergeLimit !== null && ($mode !== 'merge' || $mergeLimit < 1)) {
            throw ValidationException::withMessages(['limit' => 'Количество можно указать только для склейки. Введите целое число от 1.']);
        }

        return $this->begin($setting, $mode, $mergeLimit);
    }

    public function reindex(Setting $setting): int
    {
        return $this->begin($setting, 'index');
    }

    private function begin(Setting $setting, string $mode, ?int $mergeLimit = null): int
    {
        return DB::transaction(function () use ($setting, $mode, $mergeLimit): int {
            $setting = Setting::query()->lockForUpdate()->findOrFail($setting->getKey());
            if (! $this->access->canRun($setting)) {
                throw ValidationException::withMessages(['mode' => 'Для запуска требуется активный виджет и подписка.']);
            }
            $scope = $this->scope($setting);
            $scanMode = $mergeLimit === null ? $mode : self::LIMITED_MERGE;
            $runs = DB::table(self::SCANS)->where('setting_id', $setting->id)->whereIn('status', self::RUNNING);
            (clone $runs)->where('scope', '<>', $scope)->update(['status' => 'stopped', 'updated_at' => now()]);
            $current = $runs->where('scope', $scope)->latest('id')->lockForUpdate()->first();
            if ($current && ($mode === 'index' || $current->mode !== 'index')) {
                $currentLimit = $current->merge_limit === null ? null : (int) $current->merge_limit;
                if ($mode !== 'index' && ($current->mode !== $scanMode || $currentLimit !== $mergeLimit)) {
                    throw ValidationException::withMessages(['mode' => 'Дождитесь завершения текущей обработки базы.']);
                }

                return (int) $current->id;
            }

            $remaining = $mode === 'merge' ? TrialLimit::remaining($setting) : null;
            if ($remaining === 0) {
                throw ValidationException::withMessages(['mode' => TrialLimit::EXHAUSTED]);
            }
            if ($mergeLimit !== null && $remaining !== null && $mergeLimit > $remaining) {
                throw ValidationException::withMessages(['limit' => "По тестовому тарифу доступно склеек: {$remaining}."]);
            }
            if ($current) {
                DB::table(self::SCANS)->where('id', $current->id)->update(['mode' => $scanMode, 'merge_limit' => $mergeLimit]);

                return (int) $current->id;
            }
            $id = DB::table(self::SCANS)->insertGetId([
                'setting_id' => $setting->id, 'scope' => $scope, 'mode' => $scanMode, 'merge_limit' => $mergeLimit,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            ScanContacts::dispatch($id)->afterCommit();

            return $id;
        }, 3);
    }

    public function stats(Setting $setting): array
    {
        $scope = $this->scope($setting);
        $lastRun = $this->scoped(self::SCANS, $setting->id, $scope)->latest('id')
            ->first(['id', 'mode', 'status', 'processed', 'merge_limit', 'selected_pairs', 'created_at', 'updated_at']);
        if ($lastRun?->mode === self::LIMITED_MERGE) {
            $lastRun->mode = 'merge';
        }

        return [
            'last_run' => $lastRun ? (array) $lastRun : null,
            'indexed_contacts' => $this->scoped(self::CARDS, $setting->id, $scope)->count(),
        ];
    }

    private function scope(Setting $setting): string
    {
        $rules = array_intersect_key($setting->options(), ContactMergeRules::defaults());

        return hash('sha256', json_encode([
            $setting->id, $setting->user_id, $setting->account_id, $setting->account?->amo_account_id,
            strtolower((string) $setting->account?->subdomain), $rules,
        ], JSON_THROW_ON_ERROR));
    }

    private function scoped(string $table, int $settingId, string $scope): Builder
    {
        return DB::table($table)->where('setting_id', $settingId)->where('scope', $scope);
    }

    private function activeSetting(int $settingId, string $scope, bool $lock = false): ?Setting
    {
        $setting = Setting::query()->with('account')->when($lock, fn ($query) => $query->lockForUpdate())->find($settingId);

        return $setting && $this->access->canRun($setting) && hash_equals($scope, $this->scope($setting))
            ? $setting : null;
    }

    public function scanBatch(int $runId): bool
    {
        $run = DB::table(self::SCANS)->where('id', $runId)->whereIn('status', self::RUNNING)->whereNull('waiting_operation_id')->first();
        if (! $run) {
            return false;
        }
        $setting = $this->activeSetting($run->setting_id, $run->scope);
        if (! $setting || (in_array($run->mode, ['merge', self::LIMITED_MERGE], true) && TrialLimit::remaining($setting) === 0
            && ($run->merge_limit === null || $run->selected_pairs < $run->merge_limit))) {
            DB::table(self::SCANS)->where('id', $runId)->whereIn('status', self::RUNNING)->update(['status' => 'stopped', 'updated_at' => now()]);

            return false;
        }
        if ($run->status === 'matching') {
            // Commit the pairs, count and cursor together, even on job redelivery.
            return DB::transaction(function () use ($run, $runId): bool {
                $setting = $this->activeSetting($run->setting_id, $run->scope, lock: true);
                $locked = DB::table(self::SCANS)->where('id', $runId)->where('status', 'matching')
                    ->whereNull('waiting_operation_id')->lockForUpdate()->first();
                if ($locked && ! $setting) {
                    DB::table(self::SCANS)->where('id', $runId)->update(['status' => 'stopped', 'updated_at' => now()]);

                    return false;
                }

                return $locked && $this->matchBatch($setting, $locked);
            }, 3);
        }
        $page = $this->api($setting)->contacts((int) $run->page, 100);
        if ($page['next_page'] !== null && (int) $page['next_page'] !== (int) $run->page + 1) {
            throw new RuntimeException('amoCRM вернула неожиданный номер следующей страницы.');
        }

        return DB::transaction(function () use ($run, $page): bool {
            $setting = $this->activeSetting($run->setting_id, $run->scope, lock: true);
            $locked = DB::table(self::SCANS)->where('id', $run->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'indexing' || $locked->page != $run->page) {
                return false;
            }
            if (! $setting) {
                DB::table(self::SCANS)->where('id', $run->id)->update(['status' => 'stopped', 'updated_at' => now()]);

                return false;
            }
            foreach ($page['contacts'] as $card) {
                $this->writeCard($setting, $run->scope, $card, $run->id);
            }
            $changes = ['processed' => $locked->processed + count($page['contacts']), 'updated_at' => now()];
            $status = 'indexing';
            if ($page['next_page'] !== null) {
                $changes['page'] = $page['next_page'];
            } else {
                $this->scoped(self::CARDS, $setting->id, $run->scope)
                    ->where(fn ($q) => $q->whereNull('seen_run')->orWhere('seen_run', '<>', $run->id))->delete();
                $status = $locked->mode === 'index' ? 'completed' : 'matching';
                $changes['status'] = $status;
            }
            DB::table(self::SCANS)->where('id', $run->id)->update($changes);

            return $status !== 'completed';
        });
    }

    /** Analyze all pairs, but wait for a merge to settle before planning another one. */
    private function matchBatch(Setting $setting, object $run): bool
    {
        $cards = $this->scoped(self::CARDS, $setting->id, $run->scope);
        $budget = self::PAIRS_PER_BATCH;
        $cursor = (int) $run->cursor;
        $candidateCursor = (int) $run->candidate_cursor;
        $selected = (int) $run->selected_pairs;
        $mode = $run->mode === self::LIMITED_MERGE ? 'merge' : $run->mode;
        $complete = $run->mode === self::LIMITED_MERGE && $selected >= (int) $run->merge_limit;
        while ($budget > 0 && ! $complete) {
            $row = (clone $cards)->where('id', $candidateCursor ? '>=' : '>', $cursor)->orderBy('id')->first();
            if (! $row) {
                $complete = true;
                break;
            }
            if ((int) $row->id !== $cursor) {
                $candidateCursor = 0;
            }
            $cursor = (int) $row->id;
            $limit = $budget;
            $candidates = $this->candidates($row)->where('id', '<', $row->id)->where('id', '>', $candidateCursor)
                ->orderBy('id')->limit($limit)->get();
            $card = $this->readCard($row);
            foreach ($candidates as $candidate) {
                $operation = $this->offer($setting, $card, $candidate, $mode, 'scan', $run->id);
                if ($operation && $mode === 'merge') {
                    $checkpoint = ['waiting_operation_id' => $operation->id, 'updated_at' => now()];
                    if ($operation->isPair($card['id'], $candidate->contact_id)) {
                        $checkpoint += ['cursor' => $cursor, 'candidate_cursor' => $candidate->id];
                    }
                    if ($operation->wasRecentlyCreated) {
                        $checkpoint['selected_pairs'] = $selected + 1;
                    }
                    DB::table(self::SCANS)->where('id', $run->id)->update($checkpoint);

                    return false;
                }
                $candidateCursor = $candidate->id;
            }
            $budget -= max(1, $candidates->count());
            if (! $complete && $candidates->count() < $limit) {
                $candidateCursor = 0;
            }
        }
        DB::table(self::SCANS)->where('id', $run->id)->where('status', 'matching')
            ->update(['cursor' => $cursor, 'candidate_cursor' => $candidateCursor, 'selected_pairs' => $selected,
                'status' => $complete ? 'completed' : 'matching', 'updated_at' => now()]);

        return ! $complete;
    }

    private function writeCard(Setting $setting, string $scope, array $card, ?int $runId): int
    {
        if ((int) ($card['id'] ?? 0) <= 0 || (int) ($card['account_id'] ?? 0) <= 0
            || (int) $card['account_id'] !== (int) $setting->account->amo_account_id) {
            throw new RuntimeException('amoCRM вернула контакт другого аккаунта или контакт без идентификатора.');
        }
        $keys = (new ContactMergeRules($setting->options()))->indexKeys($card);

        return DB::transaction(function () use ($setting, $scope, $card, $runId, $keys): int {
            $identity = ['setting_id' => $setting->id, 'scope' => $scope, 'contact_id' => $card['id']];
            $values = [
                'remote_updated_at' => (int) ($card['updated_at'] ?? 0),
                'snapshot' => Crypt::encryptString(json_encode($card, JSON_THROW_ON_ERROR)),
            ];
            DB::table(self::CARDS)->insertOrIgnore($identity + $values + ['seen_run' => $runId]);
            $query = DB::table(self::CARDS)->where($identity);
            $row = (clone $query)->lockForUpdate()->first();
            if ($runId) {
                $query->update(['seen_run' => $runId]);
            }
            if ($row->remote_updated_at <= $values['remote_updated_at']) {
                $query->update($values);
                DB::table(self::KEYS)->where('index_id', $row->id)->delete();
                foreach (array_chunk($keys, 200) as $chunk) {
                    DB::table(self::KEYS)->insert(array_map(fn ($key) => [
                        'index_id' => $row->id, 'fingerprint' => hash_hmac('sha256', $scope.$key, config('app.key')),
                    ], $chunk));
                }
            }

            return $row->id;
        }, 3);
    }

    private function candidates(object $row): Builder
    {
        $keys = DB::table(self::KEYS)->where('index_id', $row->id)->select('fingerprint');

        return $this->scoped(self::CARDS, $row->setting_id, $row->scope)
            ->where('id', '<>', $row->id)->whereIn('id',
                DB::table(self::KEYS)->whereIn('fingerprint', $keys)->select('index_id'));
    }

    private function readCard(object $row): array
    {
        return json_decode(Crypt::decryptString($row->snapshot), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Only read the requested contacts from the current installation and rules. */
    public function indexedContacts(Setting $setting, array $ids): array
    {
        $rows = $this->scoped(self::CARDS, $setting->id, $this->scope($setting))
            ->whereIn('contact_id', $ids)->get(['contact_id', 'snapshot']);
        $cards = [];
        foreach ($rows as $row) {
            $cards[$row->contact_id] = $this->readCard($row);
        }

        return $cards;
    }

    private function offer(Setting $setting, array $card, object $candidate, string $mode, string $source, ?int $runId): ?Operation
    {
        return $this->operations->candidate($setting, $card, $this->readCard($candidate), $mode, $source, $runId);
    }

    /** Called while holding the setting lock, in the transaction that settles the operation. */
    public function resumeAfterOperation(Setting $setting, Operation $operation, array $cards): void
    {
        $merged = count($cards) === 1;
        $ids = [$operation->primary_id, $operation->secondary_id];
        if ($cards && $setting->account_id == $operation->account_id && $setting->account?->amo_account_id == $operation->amo_account_id) {
            $scope = $this->scope($setting);
            $index = $this->scoped(self::CARDS, $setting->id, $scope)->whereIn('contact_id', $ids);
            $rows = (clone $index)->orderBy('id')->lockForUpdate()->get()->keyBy('contact_id');
            // Revisit confirmed cards at the end of a scan, including values inherited or restored by amoCRM.
            $index->delete();
            foreach ($cards as $card) {
                $row = $rows->get($card['id']);
                if ($merged && $row && $row->remote_updated_at > ($card['updated_at'] ?? 0)) {
                    $card = $this->readCard($row);
                }
                $this->writeCard($setting, $scope, $card, $rows->max('seen_run'));
            }
        }
        $scans = DB::table(self::SCANS)->where('setting_id', $setting->id)->where('waiting_operation_id', $operation->id);
        $events = DB::table(self::EVENTS)->where('setting_id', $setting->id)->where('waiting_operation_id', $operation->id);
        $scanIds = (clone $scans)->where('status', 'matching')->pluck('id');
        $eventIds = (clone $events)->whereNull('completed_at')->whereNull('failed_at')->pluck('id');
        if ($merged) {
            (clone $events)->whereIn('contact_id', $ids)->update(['contact_id' => $operation->primary_id, 'cursor' => 0]);
        }
        $changes = ['waiting_operation_id' => null, 'updated_at' => now()];
        $scans->update($changes);
        $events->update($changes);
        foreach ($scanIds as $id) {
            ScanContacts::dispatch($id)->afterCommit();
        }
        foreach ($eventIds as $id) {
            RefreshContact::dispatch($id)->afterCommit();
        }
    }

    protected function api(Setting $setting): AmoContactMergeService
    {
        return app()->makeWith(AmoContactMergeService::class, ['account' => $setting->account]);
    }

    public function failRun(int $id): void
    {
        DB::table(self::SCANS)->where('id', $id)->whereIn('status', self::RUNNING)
            ->update(['status' => 'failed', 'updated_at' => now()]);
    }

    public function failEvent(int $id): void
    {
        DB::table(self::EVENTS)->where('id', $id)->whereNull('completed_at')
            ->update(['failed_at' => now(), 'updated_at' => now()]);
    }

    /** Recover lost Redis deliveries from the durable checkpoints without retrying terminal failures. */
    public function recoverLostJobs(): void
    {
        $cutoff = now()->subMinutes(10);
        $scans = DB::table(self::SCANS)->whereIn('status', self::RUNNING)->where('updated_at', '<=', $cutoff);
        $events = DB::table(self::EVENTS)->whereNull('completed_at')->whereNull('failed_at')->where('updated_at', '<=', $cutoff);
        // A worker from an older release may have finished without notifying the new checkpoints.
        $waits = (clone $scans)->whereNotNull('waiting_operation_id')->select('waiting_operation_id')
            ->union((clone $events)->whereNotNull('waiting_operation_id')->select('waiting_operation_id'));
        $finished = Operation::whereIn('id', $waits)->whereNotIn('status', Operation::IN_PROGRESS)->limit(100)->get(['id', 'setting_id']);
        foreach ($finished as $operation) {
            DB::transaction(function () use ($operation, $scans, $events) {
                $setting = Setting::whereKey($operation->setting_id)->lockForUpdate()->firstOrFail();
                if (! (clone $scans)->where('waiting_operation_id', $operation->id)->exists()
                    && ! (clone $events)->where('waiting_operation_id', $operation->id)->exists()) {
                    return;
                }
                $operation->refresh();
                if (! in_array($operation->status, Operation::IN_PROGRESS, true)) {
                    $cards = $operation->restored ?? ($operation->event_id && $operation->after ? [$operation->after] : []);
                    $this->resumeAfterOperation($setting, $operation, $cards);
                }
            }, 3);
        }
        $scans->whereNull('waiting_operation_id');
        foreach ((clone $scans)->orderBy('updated_at')->limit(100)->pluck('id') as $id) {
            if ((clone $scans)->where('id', $id)->update(['updated_at' => now()])) {
                ScanContacts::dispatch($id);
            }
        }
        $events->whereNull('waiting_operation_id');
        foreach ((clone $events)->orderBy('updated_at')->limit(100)->pluck('id') as $id) {
            if ((clone $events)->where('id', $id)->update(['updated_at' => now()])) {
                RefreshContact::dispatch($id);
            }
        }
    }

    public function receive(Setting $setting, array $contacts): int
    {
        if (! $contacts || ! $this->access->canRun($setting) || empty($setting->options()['auto_enabled'])) {
            return 0;
        }
        $scope = $this->scope($setting);
        $accepted = 0;
        foreach (['add', 'update'] as $type) {
            foreach ($contacts[$type] ?? [] as $contact) {
                // Some deliveries have no modification timestamp. Keep late updates eligible.
                $clock = $contact['updated_at'] ?? $contact['last_modified'] ?? intdiv(time(), 60);
                $key = hash('sha256', json_encode([$type, $clock, $contact], JSON_THROW_ON_ERROR));
                $accepted += $this->queueContact($setting->id, $scope, (int) $contact['id'], $key);
            }
        }

        return $accepted;
    }

    private function queueContact(int $settingId, string $scope, int $contactId, string $key): int
    {
        $identity = ['setting_id' => $settingId, 'scope' => $scope, 'fingerprint' => $key];
        $inserted = DB::table(self::EVENTS)->insertOrIgnore($identity + [
            'contact_id' => $contactId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($inserted) {
            $id = DB::table(self::EVENTS)->where($identity)->value('id');
            RefreshContact::dispatch($id)->afterCommit();
        }

        return (int) $inserted;
    }

    /** False asks the job to resume after initial indexing or with the next candidate batch. */
    public function refresh(int $eventId): bool
    {
        $pending = DB::table(self::EVENTS)->where('id', $eventId)->whereNull('completed_at')->whereNull('failed_at')->whereNull('waiting_operation_id');
        $event = (clone $pending)->first();
        if (! $event) {
            return true;
        }
        $pending->update(['updated_at' => now()]);
        $setting = $this->activeSetting($event->setting_id, $event->scope);
        if ($setting && ! empty($setting->options()['auto_enabled'])) {
            $run = $this->scoped(self::SCANS, $setting->id, $event->scope)->latest('id')->first();
            if (! $run || $run->status === 'stopped') {
                $this->reindex($setting);

                return false;
            }
            if ($run->status === 'indexing') {
                return false;
            }
            if (! in_array($run->status, ['matching', 'completed'], true)) {
                throw new RuntimeException('Индекс контактов недоступен.');
            }
            $card = $this->api($setting)->contact($event->contact_id);

            return DB::transaction(function () use ($run, $event, $card, $pending): bool {
                $setting = $this->activeSetting($event->setting_id, $event->scope, lock: true);
                $current = (clone $pending)->lockForUpdate()->first();
                if (! $current || $current->contact_id != $event->contact_id || $current->cursor != $event->cursor) {
                    return true;
                }
                if (! $setting || ! $setting->options()['auto_enabled']) {
                    $pending->update(['completed_at' => now()]);

                    return true;
                }
                if ($card === null) {
                    $this->scoped(self::CARDS, $setting->id, $event->scope)->where('contact_id', $event->contact_id)->delete();
                } elseif ((int) ($card['id'] ?? 0) !== (int) $event->contact_id) {
                    throw new RuntimeException('amoCRM вернула другой контакт.');
                } else {
                    $id = $this->writeCard($setting, $event->scope, $card, $run->id);
                    if (TrialLimit::remaining($setting) !== 0) {
                        return $this->matchEvent($setting, $id, $pending, (int) $event->cursor);
                    }
                }
                $pending->update(['completed_at' => now()]);

                return true;
            }, 3);
        }
        $pending->update(['completed_at' => now()]);

        return true;
    }

    private function matchEvent(Setting $setting, int $indexId, Builder $pending, int $cursor): bool
    {
        $row = DB::table(self::CARDS)->where('id', $indexId)->first();
        $card = $this->readCard($row);
        $batch = $this->candidates($row)->where('id', '>', $cursor)->orderBy('id')->limit(self::PAIRS_PER_BATCH)->get();
        foreach ($batch as $other) {
            $operation = $this->offer($setting, $card, $other, 'merge', 'webhook', null);
            if ($operation) {
                $pending->update(['waiting_operation_id' => $operation->id, 'updated_at' => now(),
                    'cursor' => $operation->isPair($card['id'], $other->contact_id) ? $other->id : $cursor]);

                return true;
            }
            $cursor = $other->id;
        }
        if ($batch->count() === self::PAIRS_PER_BATCH) {
            $pending->update(['cursor' => $cursor]);

            return false;
        }
        $pending->update(['completed_at' => now()]);

        return true;
    }
}
