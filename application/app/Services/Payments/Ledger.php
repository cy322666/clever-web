<?php

namespace App\Services\Payments;

use App\Models\Payments\Deal;
use App\Models\Payments\Operation;
use App\Models\Payments\Plan;
use App\Models\Payments\Sync;
use Illuminate\Support\Facades\DB;

final class Ledger
{
    public const TRIGGERS = ['partial' => 'Частичная оплата', 'full' => 'Полная оплата', 'overdue' => 'Просрочка'];

    public function totals(int $budget, int $paid, int $overdue): array
    {
        return [
            'budget' => $budget, 'paid' => $paid, 'balance' => max(0, $budget - $paid),
            'overdue' => $overdue, 'percent' => $budget ? round($paid * 100 / $budget, 2) : 0,
        ];
    }

    public function schedule(Deal $deal): array
    {
        return $deal->loadMissing('plans.operations')->plans->map(function (Plan $plan) {
            $paid = $plan->paid();
            $receipts = $plan->operations->where('planned', false)->where('removed', false);
            $status = match (true) {
                $plan->cancelled => 'cancelled',
                $paid >= $plan->amount => 'paid',
                $plan->overdue => 'overdue',
                $paid > 0 => 'partial',
                default => 'waiting',
            };

            return [
                'uuid' => $plan->uuid, 'date' => $plan->due_date, 'amount' => $plan->amount,
                'paid' => $paid, 'paid_date' => $receipts->max('date'), 'status' => $status,
                'pending' => $plan->pending,
                'open_plan' => $plan->operations->where('planned', true)->where('removed', false)
                    ->contains('imported_id', $plan->importedId()),
                'receipts' => $receipts->map(fn ($op) => $op->only('external_id', 'amount', 'date'))->values()->all(),
            ];
        })->all();
    }

    // The revision, financial state and outgoing CRM event must commit together.
    public function recalculate(Deal $deal, ?Operation $receipt = null, int $delta = 0, bool $changed = false): void
    {
        DB::transaction(function () use ($deal, $receipt, $delta, $changed) {
            $deal = Deal::lockForUpdate()->findOrFail($deal->id)->load('plans.operations');
            $paid = $overdue = 0;
            $newlyLate = [];
            foreach ($deal->plans as $plan) {
                if ($plan->cancelled) {
                    continue;
                }
                $paid += $sum = $plan->paid();
                $late = $plan->pending !== 'create' && $plan->due_date < today()->toDateString() && $sum < $plan->amount;
                if ($late) {
                    $overdue += $plan->amount - $sum;
                    if (! $plan->overdue) {
                        $newlyLate[] = $plan->uuid;
                    }
                }
                if ($late !== $plan->overdue) {
                    $plan->update(['overdue' => $late]);
                }
            }

            if (! $changed && $paid === $deal->paid && $overdue === $deal->overdue && ! $newlyLate) {
                return;
            }
            $events = [];
            if ($delta > 0 && $deal->budget > 0 && $deal->paid < $deal->budget) {
                $events[] = $paid >= $deal->budget ? 'full' : 'partial';
            }
            if ($newlyLate) {
                $events[] = 'overdue';
            }
            $deal->update(['paid' => $paid, 'overdue' => $overdue, 'revision' => $deal->revision + 1]);

            Sync::enqueue($deal->connection_id, 'crm', [
                'revision' => $deal->revision, 'events' => $events, 'delta' => $delta,
                'operation' => $receipt?->external_id, 'date' => $receipt?->date,
                'totals' => $this->totals($deal->budget, $paid, $overdue),
            ], $deal, "crm:{$deal->id}:{$deal->revision}");
        });
    }
}
