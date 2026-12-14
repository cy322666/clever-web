<?php

namespace App\Filament\Resources\Integrations\ImportExcel\ImportResource\Pages;

use App\Support\ErrorMessage;
use App\Filament\Resources\Integrations\ImportExcel\ImportResource;
use App\Jobs\ImportExcel\ProcessImportRow;
use App\Models\Integrations\ImportExcel\ImportRecord;
use App\Models\Integrations\ImportExcel\ImportSetting;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkAction as ActionsBulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

class ListImport extends ListRecords
{
    protected static string $resource = ImportResource::class;

    protected static ?string $title = 'История импорта';

    public function table(Table $table): Table
    {
        return $table
            ->poll('5s')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Дата импорта')
                    ->dateTime('Y-m-d H:i:s')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),

                TextColumn::make('filename')
                    ->label('Файл')
                    ->toggleable(isToggledHiddenByDefault: false)
                    ->searchable(),

                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->color(fn(ImportRecord $record): string => match ($record->status) {
                        ImportRecord::STATUS_COMPLETED => 'success',
                        ImportRecord::STATUS_FAILED => 'danger',
                        default => 'warning',
                    })
                    ->sortable()
                    ->formatStateUsing(fn(string $state) => match ($state) {
                        ImportRecord::STATUS_COMPLETED => 'Завершен',
                        ImportRecord::STATUS_FAILED => 'Ошибка',
                        default => 'В процессе',
                    }),

                TextColumn::make('lead_id')
                    ->label('Сделка')
                    ->url(function (ImportRecord $order): string {
                        static $subdomains = [];

                        $user = Auth::user()?->is_root ? $order->user : Auth::user();
                        $subdomain = $subdomains[$user?->id ?? 0] ??= $user?->resolveAmoAccountForWidget('import-excel')?->subdomain;

                        return $subdomain
                            ? 'https://' . $subdomain . '.amocrm.ru/leads/detail/' . $order->lead_id
                            : '#';
                    }, true),

                TextColumn::make('contact_id')
                    ->label('Контакт')
                    ->url(function (ImportRecord $order): string {
                        static $subdomains = [];

                        $user = Auth::user()?->is_root ? $order->user : Auth::user();
                        $subdomain = $subdomains[$user?->id ?? 0] ??= $user?->resolveAmoAccountForWidget('import-excel')?->subdomain;

                        return $subdomain
                            ? 'https://' . $subdomain . '.amocrm.ru/contacts/detail/' . $order->contact_id
                            : '#';
                    }, true),

                TextColumn::make('company_id')
                    ->label('Компания')
                    ->url(function (ImportRecord $order): string {
                        static $subdomains = [];

                        $user = Auth::user()?->is_root ? $order->user : Auth::user();
                        $subdomain = $subdomains[$user?->id ?? 0] ??= $user?->resolveAmoAccountForWidget('import-excel')?->subdomain;

                        return $subdomain
                            ? 'https://' . $subdomain . '.amocrm.ru/companies/detail/' . $order->company_id
                            : '#';
                    }, true),

                TextColumn::make('error_message')
                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? ErrorMessage::forDisplay($state) : null)
                    ->label('Ошибка')
                    ->placeholder('—')
                    ->limit(120)
                    ->tooltip(fn (?string $state): ?string => filled($state) ? ErrorMessage::forDisplay($state) : null)
                    ->wrap()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('row_data') // имя колонки в БД, где лежит JSON-строка
                ->label('Строка')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(function (ImportRecord $record) {
                        $data = $record->row_data;

                        if (is_array($data)) {
                            return json_encode($data, JSON_UNESCAPED_UNICODE);
                        }

                        return (string)$data;
                    })
                    ->wrap(),

                ToggleColumn::make('searched_contact')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->onColor('primary')
                    ->offColor('gray')
                    ->disabled()
                    ->label('Найден контакт'),

                ToggleColumn::make('searched_company')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->onColor('primary')
                    ->offColor('gray')
                    ->disabled()
                    ->label('Найдена компания'),

            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([50, 100, 150])
            ->defaultPaginationPageOption(50)
            ->recordUrl(null)
            ->filters([
                SelectFilter::make('status')->options([
                    ImportRecord::STATUS_PROCESSING => 'Ждет выгрузки',
                    ImportRecord::STATUS_COMPLETED => 'Успешно выгружен',
                    ImportRecord::STATUS_FAILED => 'Ошибка выгрузки',
                ])
            ])
            ->bulkActions([
                ActionsBulkAction::make('run_export')
                    ->label('Запустить выгрузку')
                    ->icon('heroicon-o-play')
                    ->action(function (Collection $records): void {
                        $count = 0;
                        foreach ($records as $record) {
                            if (
                                $record instanceof ImportRecord
                                && $record->import_id
                                && $record->row_data
                                && $record->status !== ImportRecord::STATUS_COMPLETED
                            ) {
                                ProcessImportRow::dispatch($record->import_id, $record->id);
                                $count++;
                            }
                        }
                        Notification::make()
                            ->title('Выгрузка запущена')
                            ->body("В очередь добавлено записей: {$count}.")
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),

                ActionsBulkAction::make('delete')
                    ->label('Отменить выгрузку')
                    ->action(function (Collection $records): void {
                        foreach ($records as $record) {
                            $record->delete();
                        }
                    })
                    ->deselectRecordsAfterCompletion(),
            ])
            ->emptyStateActions([]);
    }

    protected function getTableQuery(): ?Builder
    {
        return ImportRecord::query()
            ->where('user_id', Auth::id())
            ->with('import');
    }

    protected function getHeaderActions(): array
    {
        $setting = ImportSetting::query()
            ->where('user_id', Auth::id())
            ->first();

        return [
            Action::make('settings')
                ->label('Настройки')
                ->icon('heroicon-o-cog-6-tooth')
                ->url(
                    $setting
                        ? ImportResource::getUrl('edit', ['record' => $setting])
                        : ImportResource::getUrl('list')
                )
                ->color('gray'),

            Action::make('import_all')
                ->label('Выгрузить все')
                ->action(function () {
                    $setting = ImportSetting::query()
                        ->where('user_id', Auth::user()->id)
                        ->first();

                    $records = ImportRecord::query()
                        ->where('user_id', Auth::user()->id)
                        ->where('status', '!=', ImportRecord::STATUS_COMPLETED)
                        ->whereNotNull('row_data')
                        ->get();

                    foreach ($records as $record) {
                        ProcessImportRow::dispatch($setting->id, $record->id);
                    }

                    Notification::make()
                        ->title('Импорт запущен')
                        ->body('Данные импортируются в фоновом режиме. Проверьте результаты через некоторое время')
                        ->success()
                        ->send();
                })
                ->color('primary'),

            Action::make('cancel_all')
                ->label('Отменить все')
                ->action(function () {
                    ImportRecord::query()
                        ->where('user_id', Auth::user()->id)
                        ->delete();

                    Notification::make()
                        ->title('Все записи отменены')
                        ->body('Все записи импорта удалены. Чтобы выгрузить новые вернитесь на страницу настроек')
                        ->success()
                        ->send();
                })
                ->color('primary'),
        ];
    }
}
