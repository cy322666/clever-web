<?php

namespace App\Filament\Resources\Integrations\Distribution;

use App\Filament\Resources\Integrations\Distribution\TransactionsResource\Pages;
use App\Models\Integrations\Distribution\DistributionOutcome;
use App\Models\Integrations\Distribution\Setting;
use App\Models\Integrations\Distribution\Transaction;
use App\Services\Distribution\LegacyScheduleHint;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class TransactionsResource extends Resource
{
    protected static ?string $model = Transaction::class;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('user:id')
            ->where('user_id', Auth::id());
    }

    public static function table(Table $table): Table
    {
        $queues = static function (): array {
            static $templates;

            return $templates ??= self::historyTemplates();
        };
        $legacySchedule = new LegacyScheduleHint();

        return $table
            ->columns([

                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->hidden(),

                Tables\Columns\TextColumn::make('type')
                    ->label('Тип распределения')
                    ->hidden()
                    ->formatStateUsing(function (Transaction $transaction) {

                        return match ($transaction->type) {
                            Setting::STRATEGY_SCHEDULE => 'График',
                            Setting::STRATEGY_ROTATION => 'По очереди',
                            Setting::STRATEGY_RANDOM   => 'Вразброс',
                            Setting::STRATEGY_PERCENTAGE => 'По процентам',
                        };
                    }),

                Tables\Columns\TextColumn::make('staff_name')
                    ->label('Ответственный')
                    ->searchable(['staff_name', 'staff_amocrm_id']),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Дата')
                    ->dateTime('d.m H:i')
                    ->dateTimeTooltip('d.m.Y H:i:s')
                    ->sortable(),

                Tables\Columns\TextColumn::make('lead_id')
                    ->url(function (Transaction $transaction): string {
                        static $subdomains = [];

                        $user = Auth::user()?->is_root ? $transaction->user : Auth::user();
                        $subdomain = $subdomains[$user?->id ?? 0] ??= $user?->resolveAmoAccountForWidget('distribution')?->subdomain;

                        return $subdomain
                            ? 'https://' . $subdomain . '.amocrm.ru/leads/detail/' . $transaction->lead_id
                            : '#';
                    }, true)
                    ->label('Сделка')
                    ->searchable(),

                Tables\Columns\TextColumn::make('contact_id')
                    ->url(function (Transaction $transaction): string {
                        static $subdomains = [];

                        $user = Auth::user()?->is_root ? $transaction->user : Auth::user();
                        $subdomain = $subdomains[$user?->id ?? 0] ??= $user?->resolveAmoAccountForWidget('distribution')?->subdomain;

                        return $subdomain
                            ? 'https://' . $subdomain . '.amocrm.ru/contacts/detail/' . $transaction->contact_id
                            : '#';
                    }, true)
                    ->label('Контакт')
                    ->searchable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->formatStateUsing(fn (bool $state, Transaction $record): string => match (true) {
                        $state => 'Распределена',
                        $record->outcome === DistributionOutcome::Pending->value => 'В обработке',
                        default => 'Не распределена',
                    })
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),

                Tables\Columns\TextColumn::make('reason')
                    ->label('Причина')
                    ->state(function (Transaction $record) use ($legacySchedule, $queues): ?string {
                        if ($record->status || $record->outcome === DistributionOutcome::Pending->value) {
                            return null;
                        }

                        if ($record->outcome === null) {
                            $template = $queues()['templates'][$record->queue_uuid] ?? null;

                            return $legacySchedule->for($record, $template) ?? 'Причина не сохранена';
                        }

                        return DistributionOutcome::tryFrom($record->outcome)?->description() ?? 'Причина не сохранена';
                    })
                    ->wrap(),

                Tables\Columns\TextColumn::make('template')
                    ->label('Шаблон')
                    ->state(function (Transaction $record) use ($queues): string {
                        $names = $queues()['names'][$record->distribution_setting_id] ?? [];
                        // A deleted queue's index may now belong to a different queue.
                        if (filled($record->queue_uuid)) {
                            return $names['uuid'][$record->queue_uuid] ?? 'Очередь не найдена';
                        }

                        return $names['index'][$record->template] ?? 'Нет данных';
                    })
                    ->wrap(),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([50, 100])
            ->defaultPaginationPageOption(50)
            ->filters([
                SelectFilter::make('template')
                    ->label('Шаблон распределения')
                    ->placeholder('Все шаблоны')
                    ->options(fn (): array => $queues()['options'])
                    ->query(function (Builder $query, array $data) use ($queues): void {
                        $key = $data['value'] ?? null;
                        if (blank($key)) {
                            return;
                        }

                        $template = is_string($key) ? ($queues()['templates'][$key] ?? null) : null;
                        if (! $template) {
                            $query->whereRaw('1 = 0');

                            return;
                        }

                        $query->where('distribution_setting_id', $template['setting_id'])
                            ->where(function (Builder $match) use ($template): void {
                                $match->where('template', $template['index'])
                                    ->where(fn (Builder $legacy) => $legacy->whereNull('queue_uuid')->orWhere('queue_uuid', ''));

                                if ($template['uuid'] !== null) {
                                    $match->orWhere('queue_uuid', $template['uuid']);
                                }
                            });
                    }),
            ])
            ->hiddenFilterIndicators()
            ->deferFilters(false)
            ->emptyStateHeading('Распределений не найдено')
            ->actions([])
            ->bulkActions([])
            ->emptyStateActions([]);
    }

    private static function historyTemplates(): array
    {
        $names = $options = $templates = [];
        $settings = Setting::query()->where('user_id', Auth::id())->get(['id', 'settings']);
        foreach ($settings as $setting) {
            $queues = json_decode($setting->settings ?? '[]', true);
            foreach (is_array($queues) ? $queues : [] as $index => $queue) {
                if (! is_array($queue)) {
                    continue;
                }

                $name = trim((string) ($queue['name'] ?? ''));
                $name = $name !== '' ? $name : 'Очередь #' . ((int) $index + 1);
                $uuid = $queue['queue_uuid'] ?? null;
                $uuid = is_string($uuid) && filled($uuid) ? $uuid : null;
                $key = $uuid ?? "legacy:{$setting->id}:{$index}";

                $options[$key] = $name;
                $templates[$key] = [
                    'setting_id' => $setting->id, 'index' => (int) $index, 'uuid' => $uuid,
                    'staffs' => $queue['staffs'] ?? [],
                ];
                $names[$setting->id]['index'][$index] = $name;
                if ($uuid !== null) {
                    $names[$setting->id]['uuid'][$uuid] = $name;
                }
            }
        }

        return compact('names', 'options', 'templates');
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTransactions::route('/'),
        ];
    }
}
