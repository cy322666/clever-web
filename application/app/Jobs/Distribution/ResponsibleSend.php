<?php

namespace App\Jobs\Distribution;

use App\Jobs\Concerns\BuildsHorizonTags;
use App\Models\Core\Account;
use App\Models\Integrations\Distribution\DistributionOutcome;
use App\Models\Integrations\Distribution\Transaction;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class ResponsibleSend implements ShouldQueue
{
    use BuildsHorizonTags, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public Account $account;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public $transaction,
        public $setting,
        public $user,
        ?Account $account = null,
    ) {
        $this->onQueue('distribution_transaction');

        $this->account = $account ?? User::findOrFail($this->user)->account;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('distribution:'.$this->transaction))->releaseAfter(10)->expireAfter(360)];
    }

    public static function dispatchFor(Transaction $transaction): void
    {
        try {
            self::dispatch($transaction->id, $transaction->distribution_setting_id, $transaction->user_id);
        } catch (Throwable $exception) {
            $transaction->recordDispatchFailure();
            throw $exception;
        }
    }

    public function tags(): array
    {
        return $this->horizonTags([
            'widget:distribution',
            'queue:distribution_transaction',
            $this->accountHorizonTags($this->account),
            $this->modelHorizonTag('distribution_transaction', $this->transaction),
            $this->modelHorizonTag('distribution_setting', $this->setting),
            $this->modelHorizonTag('user', $this->user),
        ]);
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $exitCode = Artisan::call('app:distribution-responsible-send', [
            'transaction' => $this->transaction,
            'account' => $this->account->id,
            'setting' => $this->setting,
            'user' => $this->user,
        ]);

        if ($exitCode !== 0) {
            throw new \RuntimeException('Не удалось обработать распределение сделки.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        // Only a terminal failure is final. Never expose a raw CRM response in the history.
        $reason = match ((int) $exception?->getCode()) {
            401, 403 => DistributionOutcome::CrmAccess,
            400, 402, 404, 422, 429, 500, 502, 503, 504 => DistributionOutcome::CrmError,
            default => DistributionOutcome::ProcessingFailed,
        };

        Transaction::query()->whereKey($this->transaction)
            ->where('distribution_setting_id', $this->setting)
            ->where('user_id', $this->user)
            ->where('status', false)
            ->update(['outcome' => $reason->value]);
    }
}
