<?php

namespace App\Services\Payments\Adesk;

use App\Models\Integrations\Adesk\Setting;
use App\Models\Payments\Deal;
use App\Models\Payments\Sync;
use App\Services\Payments\Ledger;
use App\Services\Payments\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Card
{
    public function __construct(private Crm $crm, private Ledger $ledger, private Import $import) {}

    public function run(Setting $setting, array $input): array
    {
        $lead = $this->crm->lead($setting, (int) $input['lead_id']);
        $budget = Money::minor($lead['price'] ?? 0);
        $deal = $setting->deals()->where('lead_id', $lead['id'])->first();
        $action = $input['action'];
        if ($deal && $deal->budget !== $budget) {
            DB::transaction(function () use ($budget, $deal) {
                $deal->update(['budget' => $budget]);
                $this->ledger->recalculate($deal, changed: true);
            });
            $deal->refresh();
        }

        if ($action === 'options' && ! $deal) {
            $identity = $this->crm->identity($setting, $lead);
            $api = Api::for($setting);
            $contractors = $api->contractors($identity['inn']);
            try {
                $projects = $api->projects();
            } catch (AdeskException) {
                $projects = [];
            }

            return $identity + compact('contractors', 'projects');
        }

        if (! in_array($action, ['show', 'refresh', 'options'], true)
            && (int) ($input['revision'] ?? -1) !== ($deal?->revision ?? 0)) {
            throw new AdeskException('График изменился. Обновите карточку.', false, 409);
        }
        if ($action === 'create') {
            $deal = $this->create($setting, $deal, $input, $lead, $budget);
        } elseif (in_array($action, ['edit', 'cancel', 'match'], true)) {
            $plan = $deal?->plans()->where('uuid', $input['uuid'])->first();
            if ($plan?->pending === 'create' && $action !== 'match') {
                $failed = $setting->syncs()->where('deal_id', $deal->id)->where('key', 'plan:'.$plan->uuid)
                    ->where('status', 'failed')->first();
                if ($failed && empty($failed->payload['submitted']) && ! $plan->operations()->exists()) {
                    if ($action === 'edit') {
                        $this->checkBudget($deal, $budget, $input['amount'] - $plan->amount);
                        if ($input['date'] <= today()->toDateString()) {
                            throw new AdeskException('Для нового платежа укажите будущую дату.', false);
                        }
                    }
                    DB::transaction(function () use ($action, $plan, $failed, $deal, $input) {
                        if ($action === 'cancel') {
                            $plan->update(['pending' => null, 'cancelled' => true]);
                            $failed->update(['status' => 'cancelled']);
                        } else {
                            $plan->update(['amount' => $input['amount'], 'due_date' => $input['date']]);
                            $failed->update(['status' => 'pending', 'attempts' => 0, 'available_at' => now()]);
                            \App\Jobs\Payments\ProcessSync::dispatch($failed->id)->afterCommit();
                        }
                        $deal->increment('revision');
                    });

                    return $this->show($setting, $deal->refresh(), $budget);
                }
            }
            if (! $plan || $plan->pending || $plan->cancelled || ($action !== 'match' && $plan->paid())) {
                throw new AdeskException('Этот платёж нельзя изменить.', false);
            }
            if ($action === 'match') {
                $this->import->match($setting, $deal, $plan, (int) $input['operation_id'], (bool) ($input['adjust_plan'] ?? false));
            } else {
                $payload = ['uuid' => $plan->uuid];
                if ($action === 'edit') {
                    $payload += ['amount' => (int) $input['amount'], 'date' => $input['date']];
                    $this->checkBudget($deal, $budget, $payload['amount'] - $plan->amount);
                }
                DB::transaction(function () use ($plan, $action, $setting, $deal, $payload) {
                    $plan->update(['pending' => $action]);
                    $deal->increment('revision');
                    Sync::enqueue($setting->id, $action, $payload, $deal);
                });
            }
        } elseif ($action === 'refresh' && $deal) {
            Sync::enqueue($setting->id, 'scan', ['contractor' => $deal->contractor_id], $deal);
        } elseif ($action === 'retry' && $deal) {
            $sync = $setting->syncs()->where('deal_id', $deal->id)->where('status', 'failed')
                ->findOrFail($input['sync_id']);
            $sync->update(['status' => 'pending', 'available_at' => now(), 'attempts' => 0]);
            \App\Jobs\Payments\ProcessSync::dispatch($sync->id);
        }

        return $this->show($setting, $deal?->refresh(), $budget);
    }

    private function create(Setting $setting, ?Deal $deal, array $input, array $lead, int $budget): Deal
    {
        $this->checkBudget($deal, $budget, array_sum(array_column($input['plans'], 'amount')));
        if (! $deal) {
            $identity = $this->crm->identity($setting, $lead);
            $api = Api::for($setting);
            $matches = $api->contractors($identity['inn']);
            $id = (int) ($input['contractor_id'] ?? 0);
            $project = (int) ($input['project_id'] ?? 0);
            $projects = $project ? $api->projects() : [];
            if (($project && ! isset($projects[$project])) || ($id && ! isset($matches[$id]))
                || (! $id && ($matches || empty($input['create_contractor'])))) {
                throw new AdeskException('Сверьте контрагента и проект в Adesk.', false);
            }
            $name = $matches[$id] ?? trim((string) ($input['contractor_name'] ?? $identity['name']));
            if ($name === '') {
                throw new AdeskException('Укажите имя контрагента.', false);
            }
            $deal = $setting->deals()->make([
                'lead_id' => $lead['id'], 'budget' => $budget, 'contractor_name' => $name,
                'contractor_id' => $id ?: $this->newContractor($setting, $api, $name, $identity['inn']),
                'project_id' => $project ?: null, 'project_name' => $projects[$project] ?? null,
            ]);
        }

        return DB::transaction(function () use ($deal, $setting, $input) {
            if (! $deal->exists) {
                $deal->save();
            }
            foreach ($input['plans'] as $row) {
                $plan = $deal->plans()->create([
                    'uuid' => (string) Str::uuid(), 'amount' => $row['amount'], 'due_date' => $row['date'],
                    'bank_id' => $setting->settings['bank_id'], 'category_id' => $setting->settings['category_id'],
                    'pending' => 'create',
                ]);
                Sync::enqueue($setting->id, 'create', ['uuid' => $plan->uuid], $deal, 'plan:'.$plan->uuid);
            }
            $deal->increment('revision');

            return $deal;
        });
    }

    private function newContractor(Setting $setting, Api $api, string $name, string $inn): int
    {
        // v1 creates a contractor and its requisites with two different POSTs.
        // Keep the first ID even if adding the INN fails after the first POST.
        $key = 'contractor:'.hash_hmac('sha256', $inn, config('app.key'));
        $entry = $setting->syncs()->firstOrCreate(['key' => $key], [
            'kind' => 'contractor', 'status' => 'reserved', 'payload' => [],
        ]);
        $id = $entry->payload['id'] ?? null;
        if (! $id) {
            if (! $entry->wasRecentlyCreated && $entry->status !== 'rejected') {
                throw new AdeskException('Проверьте в Adesk, создан ли контрагент, и заполните его ИНН.', false);
            }
            $entry->update(['status' => 'reserved', 'detail' => 'Проверить создание контрагента.']);
            try {
                $id = $api->createContractor($name);
            } catch (AdeskException $e) {
                if ($e->getCode() === 429 || (! $e->retryable && $e->getCode() > 0)) {
                    $entry->update(['status' => 'rejected', 'detail' => $e->getMessage()]);
                }
                throw $e;
            }
            $entry->checkpoint(['id' => $id]);
        }
        if ($entry->status !== 'done') {
            $entry->update(['detail' => "Контрагент №$id. Проверьте реквизиты."]);
            $api->addRequisites($id, $name, $inn);
            $entry->update(['status' => 'done', 'detail' => null]);
        }

        return $id;
    }

    private function checkBudget(?Deal $deal, int $budget, int $extra): void
    {
        if ($deal && $deal->plans()->whereIn('pending', ['edit', 'cancel'])->exists()) {
            throw new AdeskException('Дождитесь завершения изменения графика.', false);
        }
        $allocated = $deal?->plans()->where('cancelled', false)->sum('amount') ?? 0;
        if ($extra > 0 && $allocated + $extra > $budget) {
            throw new AdeskException('Сумма графика превышает бюджет сделки.', false);
        }
    }

    private function show(Setting $setting, ?Deal $deal, int $budget): array
    {
        $plans = $deal ? $this->ledger->schedule($deal) : [];
        $unmatched = $deal ? $setting->operations()->whereNull('plan_id')->where('planned', false)->where('removed', false)
            ->where('contractor_id', $deal->contractor_id)
            ->when($deal->project_id, fn ($q) => $q->where(fn ($p) => $p->whereNull('project_id')->orWhere('project_id', $deal->project_id)))
            ->orderByDesc('date')->orderByDesc('id')->limit(100)->get(['external_id', 'date', 'amount']) : [];
        $errors = [];
        if ($deal) {
            $failed = $setting->syncs()->where('deal_id', $deal->id)->where('status', 'failed')->latest('id')->get();
            $editable = $failed->filter(fn ($row) => $row->kind === 'create' && empty($row->payload['submitted']))
                ->pluck('payload.uuid')->all();
            foreach ($plans as $index => $plan) {
                $plans[$index]['unsent'] = in_array($plan['uuid'], $editable, true);
            }
            $errors = $failed->take(10)->map(fn ($row) => $row->only('id', 'detail'))->all();
        }

        return [
            'revision' => $deal?->revision ?? 0, 'contractor' => $deal?->contractor_name,
            'project' => $deal?->project_name, 'plans' => $plans, 'unmatched' => $unmatched, 'errors' => $errors,
            'syncing' => $deal && $setting->syncs()->where('deal_id', $deal->id)->whereIn('status', ['pending', 'running'])->exists(),
            'totals' => $this->ledger->totals($budget, $deal?->paid ?? 0, $deal?->overdue ?? 0),
            'today' => today()->toDateString(),
        ];
    }
}
