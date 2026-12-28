<?php

namespace App\Services\ContactMerge;

use App\Jobs\ContactMerge\ProcessOperation;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Api\UnsupportedMergeField;
use App\Services\ContactMerge\Rules\ContactMergeRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class Operations
{
    public function __construct(private Access $access) {}

    /** Return a new operation or the pending operation discovery must wait for. */
    public function candidate(Setting $setting, array $a, array $b, string $mode, string $source, ?int $runId = null): ?Operation
    {
        $accountId = (int) $setting->account->amo_account_id;
        if (! $accountId || ($a['account_id'] ?? $accountId) != $accountId || ($b['account_id'] ?? $accountId) != $accountId) {
            return null;
        }
        $rules = new ContactMergeRules($setting->options());
        if (! $rules->matchReasons($a, $b) || ! in_array($mode, ['analyze', 'merge'], true)) {
            return null;
        }
        if ($mode === 'analyze') {
            return DB::table('contact_merge_exclusions')->where($this->pair($accountId, $a['id'], $b['id']))->exists()
                ? null : $this->record($setting, $rules->plan($a, $b), $mode, $source, $runId);
        }

        return DB::transaction(function () use ($setting, $source, $runId, $rules, $a, $b) {
            Setting::whereKey($setting->id)->lockForUpdate()->firstOrFail(['id']);
            if ($this->excludedPair($setting, $a['id'], $b['id'])) {
                return null;
            }
            $ids = [$a['id'], $b['id']];
            $pending = Operation::forSetting($setting)->whereIn('status', Operation::IN_PROGRESS)
                ->where(fn ($q) => $q->whereIn('primary_id', $ids)->orWhereIn('secondary_id', $ids))
                ->orderBy('id')->first(['id', 'primary_id', 'secondary_id']);
            if ($pending) {
                return $pending;
            }
            // Claims retained after verification keep an unresolved pair out of new merges.
            if (DB::table('contact_merge_claims')->where('amo_account_id', $setting->account->amo_account_id)->whereIn('contact_id', $ids)->exists()) {
                return null;
            }
            $cards = [$a['id'] => $a, $b['id'] => $b];
            foreach (Operation::forSetting($setting)->confirmedMerge()->whereIn('secondary_id', $ids)
                ->get(['secondary_id', 'submitted_at']) as $merge) {
                if ($merge->submitted_at && ($cards[$merge->secondary_id]['updated_at'] ?? 0) <= $merge->submitted_at->timestamp) {
                    return null;
                }
            }

            return $this->record($setting, $rules->plan($a, $b), 'merge', $source, $runId);
        }, 3);
    }

    private function record(Setting $setting, array $plan, string $mode, string $source, ?int $runId): ?Operation
    {
        $accountId = (int) $setting->account->amo_account_id;
        $pair = $this->pair($accountId, $plan['primary_id'], $plan['secondary_id']);
        $dedup = hash('sha256', json_encode([$setting->id, $pair, $mode, $mode === 'analyze' ? $runId : null]));
        $operation = Operation::firstOrCreate(['dedup_key' => $dedup], [
            'setting_id' => $setting->id, 'account_id' => $setting->account_id, 'amo_account_id' => $accountId,
            'primary_id' => $plan['primary_id'], 'secondary_id' => $plan['secondary_id'], 'run_id' => $runId,
            'source' => $source, 'reasons' => $plan['reasons'], 'status' => $mode === 'analyze' ? 'analyzed' : 'queued',
            'due_at' => $mode === 'analyze' ? null : now()->addSeconds((int) $setting->options()['delay_seconds']),
        ]);
        if (! $operation->wasRecentlyCreated) {
            return null;
        }
        if ($operation->due_at !== null) {
            ProcessOperation::dispatchAfterCommit($operation->id, $operation->due_at);
        }

        return $operation;
    }

    private function excludedPair(Setting $setting, int $a, int $b): bool
    {
        $accountId = $setting->account->amo_account_id;
        if (! DB::table('contact_merge_exclusions')->where('amo_account_id', $accountId)->exists()) {
            return false;
        }
        // A third contact may now contain one side of a previously undone pair.
        $merges = Operation::forSetting($setting)->confirmedMerge()->select('primary_id', 'secondary_id')->toBase();

        return DB::selectOne("
            WITH RECURSIVE members(side, contact_id) AS (
                VALUES (1, CAST(? AS BIGINT)), (2, CAST(? AS BIGINT))
                UNION
                SELECT m.side, merges.secondary_id
                FROM members m JOIN ({$merges->toSql()}) merges ON merges.primary_id = m.contact_id
            )
            SELECT 1 FROM contact_merge_exclusions e
            JOIN members a ON a.contact_id = e.first_id
            JOIN members b ON b.contact_id = e.second_id AND b.side <> a.side
            WHERE e.amo_account_id = ? LIMIT 1
        ", [$a, $b, ...$merges->getBindings(), $accountId]) !== null;
    }

    public function queueUndo(Setting $setting, array $ids): int
    {
        return DB::transaction(function () use ($setting, $ids): int {
            $eligible = Operation::forSetting($setting)->whereKey($ids)->whereIn('status', ['merged', 'review'])
                ->whereNull('undo_submitted_at')->whereNotNull('unmerge_hash')
                ->orderBy('id')->lockForUpdate()->pluck('id');
            if ($eligible->isEmpty()) {
                return 0;
            }
            Operation::whereKey($eligible->all())->update([
                'status' => 'undo_queued', 'due_at' => now(), 'detail' => null, 'archived_at' => null,
            ]);
            foreach ($eligible as $id) {
                ProcessOperation::dispatchAfterCommit($id);
            }

            return $eligible->count();
        }, 3);
    }

    /** Called under a per-operation worker lock. Persistent claims survive an asynchronous POST and worker restarts. */
    public function process(Operation $op): void
    {
        if (! $op->due_at || $op->due_at->isFuture()) {
            return;
        }
        $setting = $op->setting;
        $verifying = in_array($op->status, ['verifying', 'undo_verifying'], true);
        if (! $setting || $setting->account_id != $op->account_id || $setting->account?->amo_account_id != $op->amo_account_id
            || ! $this->access->canRun($setting)) {
            if ($verifying) {
                // Keep the pair reserved for read-only reconciliation when the same installation resumes.
                $op->update(['due_at' => now()->addMinutes(10)]);
            } elseif ($op->status === 'undo_queued') {
                $this->stopUndo($op, 'Отмена остановлена. Доступ выключен.');
            } else {
                $this->finish($op, 'skipped', 'Обработка отключена.');
            }

            return;
        }
        try {
            if ($op->status === 'queued' && TrialLimit::remaining($setting) === 0) {
                $this->finish($op, 'skipped', TrialLimit::EXHAUSTED);

                return;
            }
            $api = app()->makeWith(AmoContactMergeService::class, ['account' => $setting->account]);
            if ($verifying) {
                $this->verify($api, $op);

                return;
            }
            if (! in_array($op->status, ['queued', 'undo_queued'], true)) {
                return;
            }
            if (! $this->claim($op)) {
                $op->update(['due_at' => now()->addSeconds(5)]);

                return;
            }
            if ($op->status === 'undo_queued') {
                $this->submitUndo($api, $op);
            } else {
                $this->submitMerge($api, $op, $setting);
            }
            if (in_array($op->status, ['verifying', 'undo_verifying'], true)) {
                $this->verify($api, $op);
            }
        } catch (Throwable $e) {
            $op->refresh();
            // Response bodies may contain tokens, hashes or contact data.
            Log::warning('contact-merge.operation', ['operation_id' => $op->id, 'status' => $op->status, 'exception' => $e::class]);
            if (in_array($op->status, ['verifying', 'undo_verifying'], true)) {
                $this->awaitVerification($op);
            } elseif (in_array($op->status, ['queued', 'undo_queued'], true)) {
                $message = 'Не удалось подготовить операцию. Проверьте доступ и формат полей amoCRM.';
                if ($op->status === 'undo_queued') {
                    $this->stopUndo($op, $message);
                } else {
                    $this->finish($op, 'failed', $e instanceof UnsupportedMergeField ? $e->getMessage() : $message);
                }
            }
        }
    }

    private function submitMerge(AmoContactMergeService $api, Operation $op, Setting $setting): void
    {
        $a = $api->contact($op->primary_id);
        $b = $api->contact($op->secondary_id);
        $setting->refresh();
        $rules = new ContactMergeRules($setting->options());
        $reason = $this->skipReason($op, $setting, $rules, $a, $b);
        if ($reason !== null) {
            $this->finish($op, 'skipped', $reason);

            return;
        }
        $plan = $rules->plan($a, $b);
        $main = $plan['primary_id'];
        $other = $plan['secondary_id'];
        $comparison = $api->compare($main, $other);
        $result = $api->resultElement($comparison, $plan);
        $snapshot = [
            $a['id'] => $a, $b['id'] => $b, 'expected' => CardSnapshot::expected($plan['contact'], $a['id'] == $other ? $a : $b),
        ];
        if (! $this->reserveMerge($op, $setting->options(), $plan, $snapshot)) {
            return;
        }
        $receipt = $api->save($main, $other, $result);
        $op->update(['job_id' => $receipt['job_id']]);
    }

    private function skipReason(Operation $op, Setting $setting, ContactMergeRules $rules, ?array $a, ?array $b): ?string
    {
        if (! $this->available($op, $setting)) {
            return 'Обработка отключена.';
        }
        foreach ([$op->primary_id => $a, $op->secondary_id => $b] as $id => $card) {
            if (! $card || ($card['is_deleted'] ?? false)) {
                $target = Operation::forSetting($setting)->confirmedMerge()->where('secondary_id', $id)->latest('id')->value('primary_id');

                return $target ? "Контакт №{$id} уже объединён с №{$target}." : "Контакт №{$id} отсутствует в amoCRM.";
            }
            if ($rules->excluded($card)) {
                return "Контакт №{$id} подпадает под исключения из правил склейки.";
            }
        }
        if ($this->excludedPair($setting, $op->primary_id, $op->secondary_id)) {
            return 'Ранее отменённая склейка защищает эти контакты от повторного объединения.';
        }

        return $rules->matchReasons($a, $b) ? null : 'У контактов больше нет совпадения по полям поиска.';
    }

    private function reserveMerge(Operation $op, array $options, array $plan, array $snapshot): bool
    {
        // All workers for this installation must see the previous reservation before
        // checking the last slot. Never hold the lock during a request to amoCRM.
        return DB::transaction(function () use ($op, $options, $plan, $snapshot) {
            $setting = Setting::whereKey($op->setting_id)->lockForUpdate()->firstOrFail();
            if (! Operation::whereKey($op->id)->where('status', 'queued')->exists()) {
                return false;
            }
            if (! $this->available($op, $setting)) {
                $this->finish($op, 'skipped', 'Обработка отключена.');

                return false;
            }
            if ($setting->options() !== $options) {
                $this->finish($op, 'skipped', 'Во время сравнения настройки изменились.');

                return false;
            }
            if (TrialLimit::remaining($setting) === 0) {
                $this->finish($op, 'skipped', TrialLimit::EXHAUSTED);

                return false;
            }

            return $op->update(['primary_id' => $plan['primary_id'], 'secondary_id' => $plan['secondary_id'],
                'before' => $snapshot, 'reasons' => $plan['reasons'], 'status' => 'verifying',
                'submitted_at' => now(), 'due_at' => now()]);
        });
    }

    private function available(Operation $op, Setting $setting): bool
    {
        return $setting->account_id == $op->account_id && $setting->account?->amo_account_id == $op->amo_account_id
            && $this->access->canRun($setting) && ($op->source !== 'webhook' || $setting->options()['auto_enabled']);
    }

    private function submitUndo(AmoContactMergeService $api, Operation $op): void
    {
        $main = $api->contact($op->primary_id);
        $other = $api->contact($op->secondary_id);
        $event = $api->mergeEvent($op->primary_id, $op->secondary_id, $op->submitted_at->timestamp, $op->event_id);
        if (! $main || $other || ! is_string($event['unmerge_hash'] ?? null) || ! hash_equals($op->unmerge_hash, $event['unmerge_hash'])
            || CardSnapshot::values($main) !== CardSnapshot::values($op->after)) {
            $this->stopUndo($op, 'Отмена остановлена. Снимок карточки или событие изменились.');

            return;
        }
        $setting = $op->setting()->first();
        if (! $setting || $setting->account_id != $op->account_id || $setting->account?->amo_account_id != $op->amo_account_id
            || ! $this->access->canRun($setting)) {
            $this->stopUndo($op, 'Отмена остановлена. Доступ выключен.');

            return;
        }
        $op->update(['status' => 'undo_verifying', 'undo_submitted_at' => now(), 'due_at' => now()]);
        $receipt = $api->unmerge($op->unmerge_hash);
        $op->update(['job_id' => $receipt['job_id']]);
    }

    private function stopUndo(Operation $op, string $detail): void
    {
        $status = CardSnapshot::values($op->after) === $op->before['expected'] ? 'merged' : 'review';
        $this->finish($op, $status, $detail);
    }

    private function verify(AmoContactMergeService $api, Operation $op): void
    {
        $main = $api->contact($op->primary_id);
        $other = $api->contact($op->secondary_id);
        if ($op->status === 'verifying' && $main && ! $other) {
            $event = $api->mergeEvent($op->primary_id, $op->secondary_id, $op->submitted_at->timestamp);
            if ($event) {
                DB::transaction(function () use ($op, $main, $event) {
                    Setting::whereKey($op->setting_id)->lockForUpdate()->firstOrFail(['id']);
                    $op->update(['after' => $main, 'event_id' => $event['event_id'], 'unmerge_hash' => $event['unmerge_hash']]);
                    $same = CardSnapshot::values($main) === $op->before['expected'];
                    $this->finish($op, $same ? 'merged' : 'review', $same ? null : 'Данные после склейки разошлись с ожидаемыми.', [$main]);
                });

                return;
            }
        } elseif ($op->status === 'undo_verifying' && $main && $other) {
            DB::transaction(function () use ($op, $main, $other) {
                Setting::whereKey($op->setting_id)->lockForUpdate()->firstOrFail(['id']);
                DB::table('contact_merge_exclusions')->insertOrIgnore($this->pair($op->amo_account_id, $main['id'], $other['id']));
                $op->update(['restored' => [$main, $other]]);
                $same = CardSnapshot::values($main) === CardSnapshot::values($op->before[$main['id']])
                    && CardSnapshot::values($other) === CardSnapshot::values($op->before[$other['id']]);
                $this->finish($op, $same ? 'undone' : 'review', $same ? null : 'После отмены карточки отличаются от исходных снимков.', [$main, $other]);
            });

            return;
        }
        $this->awaitVerification($op);
    }

    private function awaitVerification(Operation $op): void
    {
        $submittedAt = $op->undo_submitted_at ?? $op->submitted_at;
        if ($submittedAt->lt(now()->subMinutes(30))) {
            $this->finish($op, 'review', 'amoCRM не подтвердил результат. Контакты зарезервированы для сверки.');
        } else {
            $delay = match (true) {
                $submittedAt->gt(now()->subSeconds(15)) => 2,
                $submittedAt->gt(now()->subMinute()) => 5,
                default => 30,
            };
            $op->update(['due_at' => now()->addSeconds($delay)]);
        }
    }

    private function claim(Operation $op): bool
    {
        return DB::transaction(function () use ($op) {
            // The setting row serializes only the short claim transaction, never API requests.
            Setting::whereKey($op->setting_id)->lockForUpdate()->firstOrFail();
            $ids = [$op->primary_id, $op->secondary_id];
            $claims = DB::table('contact_merge_claims')->where('amo_account_id', $op->amo_account_id)->whereIn('contact_id', $ids);
            if ((clone $claims)->where('operation_id', '<>', $op->id)->exists()) {
                return false;
            }
            foreach ($ids as $id) {
                DB::table('contact_merge_claims')->insertOrIgnore(['amo_account_id' => $op->amo_account_id,
                    'contact_id' => $id, 'operation_id' => $op->id]);
            }

            return (clone $claims)->where('operation_id', $op->id)->count() === 2;
        });
    }

    private function finish(Operation $op, string $status, ?string $detail = null, array $cards = []): void
    {
        DB::transaction(function () use ($op, $status, $detail, $cards) {
            $setting = Setting::whereKey($op->setting_id)->lockForUpdate()->firstOrFail();
            $changes = ['status' => $status, 'due_at' => null, 'detail' => $detail];
            if (in_array($status, ['skipped', 'failed'], true)) {
                $changes['dedup_key'] = null;
            }
            $op->update($changes);
            if ($status !== 'review') {
                DB::table('contact_merge_claims')->where('operation_id', $op->id)->delete();
            }
            app(Discovery::class)->resumeAfterOperation($setting, $op, $cards);
        });
    }

    private function pair(int $account, int $a, int $b): array
    {
        return ['amo_account_id' => $account, 'first_id' => min($a, $b), 'second_id' => max($a, $b)];
    }
}
