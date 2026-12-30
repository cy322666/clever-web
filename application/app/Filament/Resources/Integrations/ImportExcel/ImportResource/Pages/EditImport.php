<?php

namespace App\Filament\Resources\Integrations\ImportExcel\ImportResource\Pages;

use App\Support\ErrorMessage;
use App\Filament\Resources\Integrations\ImportExcel\ImportResource;
use App\Helpers\Actions\UpdateButton;
use App\Helpers\Traits\SyncAmoCRMPage;
use App\Jobs\ImportExcel\ParseImportFile;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class EditImport extends EditRecord
{
    use SyncAmoCRMPage;

    protected static string $resource = ImportResource::class;

    public function import(): void
    {
        $setting = $this->getRecord();

        if ($setting->user_id !== Auth::id() || !$setting->active) {
            Notification::make()
                ->title('Ошибка')
                ->body('Настройки не активны или не найдены')
                ->danger()
                ->send();
            return;
        }

        $this->save(shouldRedirect: false, shouldSendSavedNotification: false);

        if (!$setting->file_path || !Storage::disk('exports')->exists($setting->file_path)) {
            Notification::make()
                ->title('Ошибка')
                ->body('Выберите файл для импорта')
                ->danger()
                ->send();
            return;
        }

        try {
            ParseImportFile::dispatch($setting->id, $setting->file_path)->afterCommit();

            Notification::make()
                ->title('Импорт запущен')
                ->body('После чтения файла строки автоматически отправятся в amoCRM. Статусы появятся в истории импорта.')
                ->success()
                ->send();

            $this->redirect(ImportResource::getUrl('list'));
        } catch (\Exception $e) {
            Notification::make()
                ->title('Ошибка импорта')
                ->body(ErrorMessage::forDisplay($e->getMessage()))
                ->danger()
                ->send();
        }
    }

    protected function getActions(): array
    {
        return [
            UpdateButton::activeUpdate($this->record),

            UpdateButton::amoCRMSyncButton(
                $this->record->amoAccount(true),
                fn() => $this->amocrmUpdate(),
            ),

            Action::make('list')
                ->label('История импорта')
                ->icon('heroicon-o-list-bullet')
                ->url(ImportResource::getUrl('list')),

            Action::make('import')
                ->label('Начать импорт')
                ->action(fn() => $this->import())
                ->color('primary'),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['file_path'] = ImportResource::normalizeFilePathState($data['file_path'] ?? null);

        if ((!isset($data['headers']) || !is_array($data['headers']) || $data['headers'] === []) && $data['file_path']) {
            $headers = ImportResource::extractHeadersFromFileState($data['file_path']);

            if ($headers !== []) {
                $data['headers'] = $headers;
                $this->record->forceFill(['headers' => $headers])->saveQuietly();
            }
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
//        if (isset($data['fields_mapping']) && is_array($data['fields_mapping'])) {
//            $data['fields_mapping'] = json_encode($data['fields_mapping'], JSON_UNESCAPED_UNICODE);
//        }
//dd($data);
//        $data['fields_leads'] = json_encode($data['fields_leads'], JSON_UNESCAPED_UNICODE);
//        $data['fields_contacts'] = json_encode($data['fields_contacts'], JSON_UNESCAPED_UNICODE);
//        $data['fields_companies'] = json_encode($data['fields_companies'], JSON_UNESCAPED_UNICODE);

        $data['file_path'] = ImportResource::normalizeFilePathState($data['file_path'] ?? null);

        return $data;
    }

    protected function afterSave(): void
    {
        $this->record->refresh();
        $this->refreshFormData(['file_path']);
    }
}
