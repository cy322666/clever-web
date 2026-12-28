<?php

namespace App\Services\Payments\Adesk;

use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Sync;
use App\Services\Payments\Ledger;
use Illuminate\Support\Facades\DB;

final class Publish
{
    public function __construct(private Import $import, private Ledger $ledger) {}

    public function run(Setting $setting, Sync $sync): void
    {
        $deal = $setting->deals()->findOrFail($sync->deal_id);
        $plan = $deal->plans()->where('uuid', $sync->payload['uuid'])->firstOrFail();
        $adjust = $sync->kind === 'adjust';
        if ($plan->cancelled || (! $adjust && ($plan->pending !== $sync->kind || $plan->paid()))) {
            return;
        }
        $api = Api::for($setting);
        $op = $plan->operations->firstWhere('imported_id', $plan->importedId());
        if ($adjust) {
            $receipt = $plan->operations->find($sync->payload['receipt']);
            if (! $op?->planned || $op->removed || $plan->pending || ! $receipt || $receipt->planned || $receipt->removed
                || $plan->paid() !== $sync->payload['paid']) {
                return;
            }
            $current = $this->import->accept($setting, $api->transaction($receipt->external_id));
            if (! $current?->is($receipt) || $current->planned || $plan->refresh()->paid() !== $sync->payload['paid']) {
                throw new AdeskException('Поступление изменилось. Проверьте остаток плана в Adesk.', false);
            }
        }
        if ($sync->kind === 'create' && ! $op && empty($sync->payload['submitted'])) {
            if ($plan->due_date <= today()->toDateString()) {
                throw new AdeskException('Дата нового поступления должна быть в будущем. Задайте новую дату.', false);
            }
            // Commit the intent before the POST. An ambiguous response may have reached Adesk.
            $sync->checkpoint(['submitted' => true]);
            try {
                $response = $api->create($plan);
            } catch (AdeskException $e) {
                if ($e->getCode() === 429 || ($e->getCode() > 0 && ! $e->retryable)) {
                    $sync->checkpoint(['submitted' => false]);
                }
                throw $e;
            }
            $this->import->accept($setting, $response, written: $plan);

            return;
        }

        // Re-read even on first edit: a webhook may still be in transit. On retry
        // look up the UUID in a current snapshot before considering another write.
        $rows = $api->transactions($deal->contractor_id);
        $matches = collect($rows)->filter(fn ($r) => Transaction::reference($r) === $plan->importedId()
            || ($op && (int) $r['id'] === $op->external_id));
        if ($matches->isEmpty() && ! empty($sync->payload['removing']) && $op) {
            $this->import->remove($op);

            return;
        }
        if ($matches->count() !== 1) {
            throw new AdeskException('Не удалось однозначно найти план в Adesk. Проверьте ID и описание.');
        }
        $row = $matches->first();
        $ref = Transaction::reference($row);
        if ($ref && $ref !== $plan->importedId()) {
            throw new AdeskException('Ссылка на план в Adesk изменилась. Запись остановлена.', false);
        }
        $op = $this->import->accept($setting, $row, array_column($rows, 'id'));
        if (! $op || $op->plan_id !== $plan->id || $op->removed) {
            throw new AdeskException('Не удалось проверить план в Adesk.', false);
        }
        if ($sync->kind === 'create' || ! $op->planned || (! $adjust && $plan->refresh()->paid())) {
            return;
        }

        $remaining = max(0, $plan->amount - $plan->paid());
        if ($sync->kind === 'cancel' || ($adjust && $remaining === 0)) {
            $sync->checkpoint(['removing' => true]);
            $api->remove($op->external_id);
            $this->import->remove($op);

            return;
        }
        $amount = $adjust ? $remaining : $sync->payload['amount'];
        $date = $adjust ? $op->date : $sync->payload['date'];
        if ($adjust && $amount > $op->amount) {
            throw new AdeskException('План уже уменьшен в Adesk. Сверьте сумму вручную.', false);
        }
        if ($op->date !== $date || $op->amount !== $amount) {
            $updated = $api->update($plan, $op->external_id, $amount, $date);
            $op = $this->import->accept($setting, $updated, written: $plan);
        }
        if (! $op?->planned || $op->date !== $date || $op->amount !== $amount) {
            throw new AdeskException('Adesk не подтвердил новые параметры плана.');
        }
        if ($adjust) {
            // Only the remaining forecast changes. Keep the agreed installment amount.
            return;
        }
        DB::transaction(function () use ($plan, $amount, $date, $deal) {
            $plan->update(['amount' => $amount, 'due_date' => $date, 'pending' => null]);
            $this->ledger->recalculate($deal, changed: true);
        });
    }
}
