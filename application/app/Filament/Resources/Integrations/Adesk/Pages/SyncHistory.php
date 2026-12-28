<?php

namespace App\Filament\Resources\Integrations\Adesk\Pages;

use App\Filament\Resources\Integrations\Adesk\AdeskResource;
use App\Jobs\Payments\ProcessSync;
use App\Models\Payments\Sync;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;

class SyncHistory extends ListRecords
{
    protected static string $resource = AdeskResource::class;

    protected static ?string $title = 'Adesk · Журнал синхронизации';

    private const STATES = ['pending' => 'В очереди', 'running' => 'Обработка', 'done' => 'Готово', 'failed' => 'Ошибка',
        'reserved' => 'Сверка', 'rejected' => 'Отклонено', 'cancelled' => 'Отменено'];

    private const KINDS = [
        'adjust' => 'Остаток плана',
        'webhook' => 'Вебхук', 'scan' => 'Сверка', 'crm' => 'Обновление amoCRM', 'contractor' => 'Контрагент',
        'create' => 'Создание плана', 'edit' => 'Изменение плана', 'cancel' => 'Отмена плана', 'overdue' => 'Просрочка',
    ];

    #[Locked]
    public int $settingId;

    public function mount(int|string|null $record = null): void
    {
        $this->settingId = (int) $record;
        parent::mount();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(AdeskResource::canViewAny() && AdeskResource::getEloquentQuery()->whereKey($this->settingId)->exists(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('edit')->label('Настройки')->url(AdeskResource::getUrl('edit', ['record' => $this->settingId]))];
    }

    public function table(Table $table): Table
    {
        $this->authorizeAccess();

        return $table->query(Sync::query()->where('connection_id', $this->settingId))
            ->defaultSort('id', 'desc')->recordUrl(null)->recordAction(null)
            ->columns([
                TextColumn::make('created_at')->label('Дата')->dateTime('d.m.Y H:i:s'),
                TextColumn::make('kind')->label('Действие')->formatStateUsing(fn ($state) => self::KINDS[$state] ?? $state),
                TextColumn::make('deal.lead_id')->label('Сделка'),
                TextColumn::make('status')->label('Состояние')->badge()->formatStateUsing(fn ($state) => self::STATES[$state] ?? $state),
                TextColumn::make('attempts')->label('Попытки'),
                TextColumn::make('detail')->label('Подробности')->wrap(),
            ])->filters([SelectFilter::make('status')->label('Состояние')->options(self::STATES)])
            ->recordActions([Action::make('retry')->label('Повторить')->visible(fn (Sync $record) => $record->status === 'failed')
                ->action(function (Sync $record) {
                    $this->authorizeAccess();
                    if (Sync::where('connection_id', $this->settingId)->whereKey($record->id)->where('status', 'failed')
                        ->update(['status' => 'pending', 'attempts' => 0, 'available_at' => now()])) {
                        ProcessSync::dispatch($record->id);
                    }
                })]);
    }
}
