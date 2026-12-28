<?php

namespace App\Services\Payments\Adesk;

use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Deal;
use App\Models\Payments\Operation;
use App\Models\Payments\Plan;
use App\Models\Payments\Sync;
use App\Services\Payments\Ledger;
use App\Services\Payments\Money;
use Illuminate\Support\Facades\DB;

final class Import
{
    public function __construct(private Ledger $ledger, private Crm $crm) {}

    /** A webhook is only a notification. Always read the current transaction from the account. */
    public function webhook(Setting $setting, array $payload): void
    {
        $id = (int) $payload['id'];
        $existing = $setting->operations()->where('external_id', $id)->first();
        if ($payload['type'] === 'transaction.deleted') {
            if (! $existing || $existing->removed) {
                return;
            }
            // A change may be reported as deletion of the old ID followed by creation.
            if ($existing->contractor_id) {
                $ids = $this->scan($setting, $existing->contractor_id);
                $existing->refresh();
                if ($existing->external_id !== $id || in_array($id, $ids)) {
                    return;
                }
            } else {
                try {
                    $current = Api::for($setting)->transaction($id);
                    $this->accept($setting, $current);

                    return;
                } catch (AdeskException $e) {
                    if ($e->getCode() !== 404) {
                        throw $e;
                    }
                }
            }
            $this->remove($existing);

            return;
        }

        try {
            $row = Api::for($setting)->transaction($id);
        } catch (AdeskException $error) {
            if ($error->getCode() !== 404 || ! $existing?->contractor_id) {
                throw $error;
            }
            $this->scan($setting, $existing->contractor_id);

            return;
        }

        $this->accept($setting, $row);
    }

    public function scan(Setting $setting, int $contractor): array
    {
        if (! $setting->deals()->where('contractor_id', $contractor)->exists()) {
            return [];
        }
        $rows = Api::for($setting)->transactions($contractor);
        $byRef = collect($rows)->groupBy(fn ($r) => Transaction::reference($r) ?? '');
        $ids = array_column($rows, 'id');
        $known = $setting->operations()->where('contractor_id', $contractor)->get()->keyBy('external_id');
        $ambiguous = false;
        foreach ($rows as $row) {
            $ref = Transaction::reference($row);
            if ($ref && $byRef[$ref]->count() > 1) {
                $ambiguous = true;

                continue;
            }
            if (! isset($known[$row['id']]) && ! str_starts_with((string) $ref, 'clever:')
                && (($row['isPlanned'] ?? true) || ! $this->bankMatches($setting, $row))) {
                continue;
            }
            $this->accept($setting, $row, $ids);
        }
        if ($ambiguous) {
            throw new AdeskException('В Adesk несколько операций с одинаковой ссылкой. Проверьте их вручную.', false);
        }

        return $ids;
    }

    private function bankMatches(Setting $setting, array $row): bool
    {
        return (int) (data_get($row, 'bankAccount.id') ?? $row['bankAccountId'] ?? 0) === (int) $setting->settings['bank_id'];
    }

    /**
     * Link only by a known transaction or a unique provider reference. An unrelated
     * receipt stays unassigned even if there is exactly one deal for its contractor.
     */
    public function accept(Setting $setting, array $row, ?array $snapshotIds = null, ?Plan $written = null): ?Operation
    {
        $data = Transaction::income($row);
        if (! $data) {
            return null;
        }
        $ref = $data['imported_id'];
        $byId = $setting->operations()->where('external_id', $data['external_id'])->first();
        $byRef = $ref ? $setting->operations()->where('imported_id', $ref)->first() : null;
        if ($byId && $byRef && ! $byId->is($byRef)) {
            throw new AdeskException('ID и importedId относятся к разным операциям.', false);
        }

        $op = $byId ?? $byRef ?? $setting->operations()->make();
        $plan = $op->plan ?? $written;
        if (! $plan && str_starts_with((string) $ref, 'clever:') && \Illuminate\Support\Str::isUuid(substr($ref, 7))) {
            $plan = Plan::where('uuid', substr($ref, 7))->whereHas('deal',
                fn ($q) => $q->where('connection_id', $setting->id))->first();
        }
        if ($written && (! $written->is($plan) || $ref !== $written->importedId())) {
            throw new AdeskException('Ссылка операции не соответствует плану.', false);
        }
        if (! $plan && str_starts_with((string) $ref, 'clever:')) {
            // A shared Adesk subscription can also contain plans from another amoCRM account.
            return null;
        }

        if ($plan) {
            if ($plan->deal->connection_id !== $setting->id || $plan->cancelled
                || $data['bank_id'] !== $plan->bank_id
                || ($data['contractor_id'] && (int) $data['contractor_id'] !== $plan->deal->contractor_id)
                || ($data['project_id'] && $plan->deal->project_id && (int) $data['project_id'] !== $plan->deal->project_id)) {
                throw new AdeskException('Связь со сделкой требует проверки.', false);
            }
            if (! $written && $byRef && ! $byId) {
                // Protect against copied descriptions, stale notifications and duplicated importedIds.
                if ($snapshotIds === null) {
                    $this->scan($setting, $plan->deal->contractor_id);

                    if ($byRef->refresh()->external_id !== $data['external_id']) {
                        throw new AdeskException('Новый ID ещё не появился в списке операций Adesk.');
                    }

                    return $byRef;
                }
                if (in_array($byRef->external_id, $snapshotIds)) {
                    throw new AdeskException('Старый и новый ID одновременно присутствуют в Adesk.', false);
                }
            }
            if ($ref && $op->imported_id && $ref !== $op->imported_id && str_starts_with($ref, 'clever:')) {
                throw new AdeskException('Операция уже привязана к другому платежу.', false);
            }
            $data['imported_id'] = $op->imported_id ?: $ref;
        } elseif ($data['planned'] || ! $this->bankMatches($setting, $row)
            || ($data['contractor_id'] && ! $setting->deals()->where('contractor_id', $data['contractor_id'])->exists())) {
            return null;
        }

        $old = $op->exists && ! $op->planned && ! $op->removed && $op->plan_id ? $op->amount : 0;
        $op->fill($data + ['plan_id' => $plan?->id]);
        if (! $op->isDirty()) {
            return $op;
        }
        $delta = ($op->planned ? 0 : $op->amount) - $old;
        // A manager may have changed the deal price since the card was last opened.
        if ($plan && $delta > 0) {
            $lead = $this->crm->lead($setting, $plan->deal->lead_id);
            $plan->deal->budget = Money::minor($lead['price'] ?? 0);
        }

        return DB::transaction(function () use ($op, $plan, $delta) {
            $op->save();
            if ($plan) {
                if ($plan->deal->isDirty('budget')) {
                    $plan->deal->save();
                }
                if ($op->planned && ! $plan->paid() && $plan->pending !== 'edit') {
                    $plan->update(['amount' => $op->amount, 'due_date' => $op->date]);
                }
                if (! $op->planned || $plan->pending === 'create') {
                    $plan->update(['pending' => null]);
                }
                $this->ledger->recalculate($plan->deal, $op, $delta, true);
            }

            return $op;
        });
    }

    public function match(Setting $setting, Deal $deal, Plan $plan, int $id, bool $adjust): void
    {
        $op = $this->accept($setting, Api::for($setting)->transaction($id));
        if ($op?->plan_id === $plan->id && ! $op->planned && ! $op->removed) {
            return;
        }
        if (! $op || $op->planned || $op->removed || $op->plan_id || $plan->pending || $plan->cancelled
            || $plan->deal_id !== $deal->id || $deal->connection_id !== $setting->id
            || $op->bank_id !== $plan->bank_id || $plan->paid() >= $plan->amount
            || ($op->contractor_id && $op->contractor_id !== $deal->contractor_id)
            || ($op->project_id && $deal->project_id && $op->project_id !== $deal->project_id)) {
            throw new AdeskException('Операция уже распределена или не подходит к этому платежу.', false);
        }

        DB::transaction(function () use ($op, $plan, $deal, $adjust) {
            $locked = Operation::lockForUpdate()->findOrFail($op->id);
            if ($locked->plan_id || $locked->removed || $locked->planned) {
                throw new AdeskException('Поступление уже распределено.', false);
            }
            $locked->update(['plan_id' => $plan->id]);
            $this->ledger->recalculate($deal, $locked, $locked->amount, true);
            if ($adjust) {
                Sync::enqueue($deal->connection_id, 'adjust', [
                    'uuid' => $plan->uuid, 'paid' => $plan->refresh()->paid(), 'receipt' => $locked->id,
                ], $deal, 'adjust:'.$locked->id);
            }
        });
    }

    public function remove(Operation $op): void
    {
        DB::transaction(function () use ($op) {
            $op->update(['removed' => true]);
            if ($plan = $op->plan) {
                if ($op->planned && ! $plan->paid()) {
                    $plan->update(['cancelled' => true, 'pending' => null, 'overdue' => false]);
                }
                $this->ledger->recalculate($plan->deal, $op, $op->planned ? 0 : -$op->amount, true);
            }
        });
    }
}
