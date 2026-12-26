<?php

namespace App\Services\Distribution\Strategies;

use App\Models\Integrations\Distribution\DistributionOutcome;
use App\Models\Integrations\Distribution\Setting;
use App\Models\Integrations\Distribution\Transaction;
use App\Services\Distribution\PercentageShares;
use Illuminate\Support\Facades\DB;

final class PercentageStrategy extends BaseStrategy
{
    public ?string $type;
    private array $weights = [];
    private ?DistributionOutcome $shareError = null;

    public function sliceSchedule(): static
    {
        $this->weights = [];
        $this->shareError = null;
        parent::sliceSchedule();
        if (!$this->activeStaff) {
            return $this;
        }

        $shares = PercentageShares::weights($this->staffs, $this->template['percentages'] ?? null);
        $this->weights = array_intersect_key(array_filter($shares ?? []), array_flip($this->activeStaff));
        $this->activeStaff = array_keys($this->weights);
        if (!$this->activeStaff) {
            $this->shareError = $shares === null ? DistributionOutcome::InvalidShares : DistributionOutcome::NoPositiveShares;
        }

        return $this;
    }

    public function noStaffReason(): DistributionOutcome
    {
        return $this->shareError ?? parent::noStaffReason();
    }

    public function getStaffId(): ?int
    {
        if (!$this->weights) {
            return null;
        }

        return DB::transaction(function (): int {
            [$setting, , , $scores] = $this->lockedCursor();

            // Include in-flight assignments, but never charge failed CRM calls to the queue.
            $pending = Transaction::query()
                ->where('user_id', $this->user->id)
                ->where('distribution_setting_id', $setting->id)
                ->where('type', Setting::STRATEGY_PERCENTAGE)
                ->when($this->queueUuid,
                    fn ($query) => $query->where('queue_uuid', $this->queueUuid),
                    fn ($query) => $query->whereNull('queue_uuid')->where('template', $this->templateIndex))
                ->where('status', false)
                ->where('outcome', DistributionOutcome::Pending->value)
                ->whereIn('staff_amocrm_id', $this->activeStaff)
                ->whereKeyNot($this->transaction->id)
                ->pluck('staff_amocrm_id');

            foreach ($pending as $staffId) {
                $scores = $this->advance($scores, (int) $staffId);
            }
            $scores = $this->advance($scores);
            $next = array_search(max($scores), $scores, true);
            $this->transaction->update(['staff_amocrm_id' => $next, 'outcome' => DistributionOutcome::Pending->value]);

            return $next;
        });
    }

    public function saveAssignment(): void
    {
        DB::transaction(function (): void {
            [$setting, $cursors, $key, $scores] = $this->lockedCursor();
            $cursors[$key] = [
                'weights' => $this->weights,
                'scores' => $this->advance($scores, (int) $this->transaction->staff_amocrm_id),
            ];
            $setting->update(['cursors' => json_encode($cursors, JSON_THROW_ON_ERROR)]);
            $this->transaction->save();
        });
    }

    private function lockedCursor(): array
    {
        $setting = Setting::query()->lockForUpdate()->findOrFail($this->setting->id);
        $cursors = json_decode($setting->cursors ?? '[]', true) ?: [];
        $key = $this->queueUuid ?: 'legacy:'.$this->templateIndex;
        $cursor = $cursors[$key] ?? [];

        $scores = ($cursor['weights'] ?? []) == $this->weights ? ($cursor['scores'] ?? []) : [];

        return [$setting, $cursors, $key, $scores];
    }

    // Smooth weighted round robin: add each share, then debit one whole deal from the winner.
    private function advance(array $scores, ?int $winner = null): array
    {
        foreach ($this->weights as $id => $weight) {
            $scores[$id] = ($scores[$id] ?? 0) + $weight;
        }
        if ($winner !== null) {
            $scores[$winner] -= array_sum($this->weights);
        }

        return $scores;
    }
}
