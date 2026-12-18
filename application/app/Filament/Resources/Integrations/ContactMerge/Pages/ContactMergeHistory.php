<?php

namespace App\Filament\Resources\Integrations\ContactMerge\Pages;

use App\Filament\Resources\Integrations\ContactMerge\Schemas\ContactComparison;
use App\Filament\Resources\Integrations\ContactMerge\Widgets\ContactMergeHistoryStats;
use App\Filament\Resources\Integrations\ContactMergeResource;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Access;
use App\Services\ContactMerge\HistoryContacts;
use App\Services\ContactMerge\Operations;
use App\Services\ContactMerge\SettingsEditor;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;

final class ContactMergeHistory extends ListRecords
{
    private const STATUS_LABELS = [
        'analyzed' => 'Найдены дубли',
        'queued' => 'В очереди',
        'verifying' => 'Проверяем склейку',
        'merged' => 'Объединено',
        'undo_queued' => 'Ожидает отмены',
        'undo_verifying' => 'Проверяем отмену',
        'undone' => 'Отменено',
        'skipped' => 'Пропущено',
        'failed' => 'Ошибка',
        'review' => 'Требует проверки',
    ];

    protected static string $resource = ContactMergeResource::class;

    protected static ?string $title = 'История склейки контактов';

    #[Locked]
    public int $settingId;

    private ?Setting $setting = null;

    private ?bool $undoAllowed = null;

    private ?array $customFields = null;

    public function mount(int|string|null $record = null): void
    {
        abort_unless(filter_var($record, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), 404);
        $this->settingId = (int) $record;
        parent::mount();
    }

    private function setting(): Setting
    {
        if ($this->setting) {
            return $this->setting;
        }

        abort_unless(auth()->user()?->active, 403);
        $setting = ContactMergeResource::getEloquentQuery()->with('account')->findOrFail($this->settingId);
        abort_if($setting->account && (int) $setting->account->user_id !== (int) $setting->user_id, 404);

        return $this->setting = $setting;
    }

    protected function authorizeAccess(): void
    {
        $this->setting();
    }

    public function hydrate(): void
    {
        $this->authorizeAccess();
    }

    protected function getHeaderWidgets(): array
    {
        return [ContactMergeHistoryStats::make(['settingId' => $this->setting()->getKey()])];
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('settings')->label('Вернуться в настройки')->icon('heroicon-o-arrow-left')
            ->url(fn (): string => ContactMergeResource::getUrl('edit', ['record' => $this->settingId]))];
    }

    public function table(Table $table): Table
    {
        $compare = Action::make('compareContacts')
            ->label('Сравнить контакты')->modalHeading('')
            ->modalAutofocus(false)->modalCloseButton(false)
            ->modalWidth(Width::FiveExtraLarge)->modalSubmitAction(false)->modalCancelActionLabel('Закрыть')
            ->extraModalFooterActions(function (?Operation $record): array {
                $url = $record ? app(HistoryContacts::class)->resultUrl($this->setting(), $record) : null;

                return $url ? [
                    Action::make('openResultContact')->label('Открыть')
                        ->icon('heroicon-o-arrow-top-right-on-square')->url($url)->openUrlInNewTab()
                        ->extraAttributes(['rel' => 'noopener noreferrer']),
                ] : [];
            })
            ->modalContent(function (?Operation $record): Schema {
                abort_unless($record, 404);
                $pair = app(HistoryContacts::class)->pair($this->setting(), $record->id);

                return Schema::make($this)->key('compareContacts')->components(ContactComparison::schema($pair, $record->reasons));
            });

        return $table
            ->query(fn (): Builder => Operation::historyFor($this->setting()))
            ->columns([
                TextColumn::make('created_at')->label('Дата')->dateTime('d.m H:i')->dateTimeTooltip('d.m.Y H:i')->sortable(),
                TextColumn::make('primary_id')->label('Основной ID')->color('primary')->tooltip('Сравнить контакты')->action($compare),
                TextColumn::make('secondary_id')->label('Второй ID')->color('primary')->tooltip('Сравнить контакты')->action($compare),
                TextColumn::make('source')->label('Источник')->formatStateUsing(fn (string $state): string => match ($state) {
                    'base', 'scan' => 'Обработка базы', 'webhook' => 'Вебхук', default => $state,
                }),
                TextColumn::make('reasons')->label('Причина')->placeholder('Нет данных')->wrap()
                    ->formatStateUsing(fn (string $state): string => $this->fieldLabel($state)),
                TextColumn::make('status')->label('Статус')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'failed' => 'danger', 'review' => 'warning', 'merged' => 'success',
                        'queued', 'verifying', 'undo_queued', 'undo_verifying' => 'info', default => 'gray',
                    }),
                TextColumn::make('detail')->label('Результат')->wrap(),
            ])
            ->defaultSort('id', 'desc')->recordUrl(null)->recordAction('compareContacts')
            ->poll(fn (): ?string => ($this->mountedActions[0]['name'] ?? null) === 'compareContacts' ? null : '30s')
            ->paginated([20, 40, 100])->defaultPaginationPageOption(40)
            ->emptyStateHeading('Записей не найдено')->emptyStateIcon('heroicon-o-list-bullet')
            ->filters([
                Filter::make('contact_id')->label('ID контакта')
                    ->schema([TextInput::make('value')->label('ID контакта')->integer()->minValue(1)])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }
                        $id = filter_var($data['value'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

                        return $id ? $query->where(fn (Builder $q) => $q->where('primary_id', $id)->orWhere('secondary_id', $id))
                            : $query->whereRaw('1 = 0');
                    })
                    ->indicateUsing(fn (array $data): ?string => filled($data['value'] ?? null) && is_scalar($data['value'])
                        ? 'ID контакта '.$data['value'] : null),
                SelectFilter::make('status')->label('Статус')->placeholder('Все статусы')->options(self::STATUS_LABELS),
                Filter::make('period')->label('Период')->schema([
                    DatePicker::make('from')->label('С даты'),
                    DatePicker::make('to')->label('По дату')->afterOrEqual('from'),
                ])->query(function (Builder $query, array $data): Builder {
                    if (Validator::make($data, ['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'])->fails()) {
                        return $query->whereRaw('1 = 0');
                    }

                    return $query->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['to'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date));
                })->indicateUsing(fn (array $data): array => array_filter([
                    'from' => filled($data['from'] ?? null) && is_string($data['from']) ? 'С '.$data['from'] : null,
                    'to' => filled($data['to'] ?? null) && is_string($data['to']) ? 'По '.$data['to'] : null,
                ])),
            ])
            ->recordActions([
                Action::make('undo')->label('Отменить')->icon('heroicon-o-arrow-uturn-left')->color('warning')
                    ->visible(fn (Operation $record): bool => $this->canUndo() && $record->can_undo)
                    ->requiresConfirmation()->modalHeading('Отменить склейку?')->modalSubmitActionLabel('Отменить склейку')
                    ->action(fn (Operation $record) => $this->queueUndo([$record->getKey()])),
            ])
            ->checkIfRecordIsSelectableUsing(fn (Operation $record): bool => $this->canUndo() && $record->can_undo)
            ->selectCurrentPageOnly()->maxSelectableRecords(250)
            ->toolbarActions([
                BulkAction::make('undoSelected')->label('Отменить выбранные склейки')
                    ->icon('heroicon-o-arrow-uturn-left')->color('warning')->visible(fn (): bool => $this->canUndo())
                    ->requiresConfirmation()->modalHeading('Отменить выбранные склейки?')->modalSubmitActionLabel('Отменить склейки')
                    ->action(fn (Collection $records) => $this->queueUndo($records->modelKeys()))->deselectRecordsAfterCompletion(),
            ]);
    }

    private function fieldLabel(string $key): string
    {
        if (str_starts_with($key, 'cf:')) {
            $this->customFields ??= array_column(app(SettingsEditor::class)->catalogs($this->setting())['fields'], 'name', 'id');
            $id = substr($key, 3);

            return $this->customFields[$id] ?? 'Поле №'.$id;
        }

        return match ($key) {
            'phone' => 'Телефон', 'email' => 'Email', 'name' => 'Полное имя', 'first_name' => 'Имя', 'last_name' => 'Фамилия',
            default => $key,
        };
    }

    private function canUndo(): bool
    {
        return $this->undoAllowed ??= app(Access::class)->canRun($this->setting());
    }

    private function queueUndo(array $ids): void
    {
        $setting = $this->setting()->refresh();
        abort_unless((int) $setting->user_id === (int) auth()->id() && app(Access::class)->canRun($setting), 403);
        $count = app(Operations::class)->queueUndo($setting, $ids);
        $message = Notification::make();
        if ($count) {
            $message->success()->title('Поставлено в очередь на отмену: '.$count);
        } else {
            $message->warning()->title('Доступных для отмены склеек нет');
        }
        $message->send();
    }
}
