<?php

namespace App\Jobs\ImportExcel;

use App\Jobs\Concerns\BuildsHorizonTags;
use App\Models\Core\Account;
use App\Models\Integrations\ImportExcel\ImportRecord;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

class ProcessImportRow implements ShouldQueue, ShouldBeUnique
{
    use BuildsHorizonTags, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 30;
    public int $tries = 1;
    public int $uniqueFor = 900;

    public function __construct(
        public int $settingId,
        public int $recordId,
        public ?Account $account = null,
    ) {
        $this->onQueue('import_excel');
    }

    public function tags(): array
    {
        return $this->horizonTags([
            'widget:import-excel',
            'queue:import_excel',
            $this->accountHorizonTags($this->account),
            $this->modelHorizonTag('import_setting', $this->settingId),
            $this->modelHorizonTag('import_record', $this->recordId),
        ]);
    }

    public function uniqueId(): string
    {
        return "import-excel:{$this->settingId}:{$this->recordId}";
    }

    public function handle(): void
    {
        $record = ImportRecord::query()->find($this->recordId);

        if (!$record || $record->status === ImportRecord::STATUS_COMPLETED) {
            return;
        }

        Artisan::call('app:import-excel', [
            'setting_id' => $this->settingId,
            'record_id' => $this->recordId,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        ImportRecord::query()
            ->whereKey($this->recordId)
            ->where('import_id', $this->settingId)
            ->where('status', ImportRecord::STATUS_PROCESSING)
            ->update([
                'status' => ImportRecord::STATUS_FAILED,
                'error_message' => $exception instanceof TimeoutExceededException
                    ? 'Превышено время выгрузки. Перед повтором проверьте созданные карточки в amoCRM.'
                    : 'Выгрузка прервана. Проверьте данные строки и повторите отправку.',
            ]);
    }
}
