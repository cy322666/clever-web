<?php

namespace App\Services\ImportExcel;

use App\Models\Integrations\ImportExcel\ImportRecord;
use App\Models\Integrations\ImportExcel\ImportSetting;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;

class ExcelImport implements ToCollection, WithHeadingRow, WithChunkReading, WithMultipleSheets
{
    /** @var list<int> */
    private array $recordIds = [];

    public function __construct(public ImportSetting $setting)
    {
        // Оставляем заголовки как в файле (кириллица), без преобразования в slug/латиницу
        HeadingRowFormatter::default(HeadingRowFormatter::FORMATTER_NONE);
    }

    public function chunkSize(): int
    {
        return 200; // Файл будет читаться кусками по 200 строк
    }

    // ГОВОРИМ ЧИТАТЬ ТОЛЬКО ПЕРВЫЙ ЛИСТ
    public function sheets(): array
    {
        return [
            0 => $this, // Индекс 0 — это первая страница. Остальные игнорируются.
        ];
    }

    public function collection(Collection $rows): void
    {
        //TODO костыль
        set_time_limit(600); // Увеличить время выполнения скрипта до 10 минут
        ini_set('memory_limit', '512M');

        $userId = $this->setting->user->id;
        $filename = pathinfo($this->setting->file_path, PATHINFO_FILENAME);
        $dataToInsert = [];

        foreach ($rows as $row) {
            $rowData = $row instanceof Collection ? $row->toArray() : (array)$row;

            if (collect($rowData)->filter(fn($val) => !is_null($val) && $val !== '')->isEmpty()) {
                continue;
            }

            $dataToInsert[] = [
                'import_id' => $this->setting->id,
                'user_id' => $userId,
                'filename' => $filename,
                'status' => ImportRecord::STATUS_PROCESSING,
                'row_data' => json_encode($rowData, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($dataToInsert === []) {
            return;
        }

        // Имя файла и статус могут совпадать у разных запусков. Берём ID из самой вставки.
        $query = ImportRecord::query()->toBase();
        $connection = $query->getConnection();
        if (in_array($connection->getDriverName(), ['pgsql', 'sqlite'], true)) {
            $sql = $query->getGrammar()->compileInsert($query, $dataToInsert).' returning id';
            $inserted = $connection->selectFromWriteConnection($sql, Arr::flatten($dataToInsert, 1));
            foreach ($inserted as $record) {
                $this->recordIds[] = (int) $record->id;
            }

            return;
        }

        foreach ($dataToInsert as $record) {
            $this->recordIds[] = $query->insertGetId($record);
        }
    }

    /** @return list<int> */
    public function recordIds(): array
    {
        return $this->recordIds;
    }

    public function headingRow(): int
    {
        return 1;
    }
}
