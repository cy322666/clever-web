<?php

namespace App\Jobs\ImportExcel;

use App\Jobs\Concerns\BuildsHorizonTags;
use App\Models\Integrations\ImportExcel\ImportSetting;
use App\Services\ImportExcel\ExcelImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class ParseImportFile implements ShouldQueue, ShouldBeUnique
{
    use BuildsHorizonTags, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 180;
    public int $tries = 1;
    public int $uniqueFor = 600;

    public function __construct(
        public int $settingId,
        public ?string $filePath = null,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        $key = "import-excel:parse:{$this->settingId}";

        return isset($this->filePath) ? $key.':'.hash('sha256', $this->filePath) : $key;
    }

    public function tags(): array
    {
        return $this->horizonTags([
            'widget:import-excel',
            'queue:default',
            $this->modelHorizonTag('import_setting', $this->settingId),
        ]);
    }

    public function handle(): void
    {
        $setting = ImportSetting::query()
            ->with('user')
            ->find($this->settingId);

        if (!$setting || !$setting->active || !$setting->file_path) {
            return;
        }

        if (isset($this->filePath) && $setting->file_path !== $this->filePath) {
            return;
        }

        $path = Storage::disk('exports')->path($setting->file_path);

        if (!is_file($path)) {
            Log::warning(__METHOD__ . ' import file not found', [
                'setting_id' => $setting->id,
                'file_path' => $setting->file_path,
                'resolved_path' => $path,
            ]);
            return;
        }

        $this->prepareTemporaryDirectory();

        $import = new ExcelImport($setting);
        DB::transaction(fn () => Excel::import($import, $path));

        $account = $setting->amoAccount(false, 'import-excel');
        foreach ($import->recordIds() as $recordId) {
            ProcessImportRow::dispatch($setting->id, $recordId, $account)->afterCommit();
        }
    }

    private function prepareTemporaryDirectory(): void
    {
        $path = sys_get_temp_dir() . '/clever-laravel-excel';

        File::ensureDirectoryExists($path, 0775, true);

        config(['excel.temporary_files.local_path' => $path]);
    }
}
