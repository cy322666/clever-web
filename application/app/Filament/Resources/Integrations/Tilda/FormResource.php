<?php

namespace App\Filament\Resources\Integrations\Tilda;

use App\Support\ErrorMessage;
use App\Helpers\Traits\TenantResource;
use App\Filament\Resources\Integrations\Tilda\FormResource\Pages;
use App\Jobs\Tilda\FormSend;
use App\Models\Core\Account;
use App\Models\Integrations\Tilda\Form;
use Filament\Actions\BulkAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Auth;

class FormResource extends Resource
{
    use TenantResource;

    protected static ?string $model = Form::class;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([

                Tables\Columns\TextColumn::make('id')
                    ->label('ID'),

                Tables\Columns\TextColumn::make('user.email')
                    ->label('Клиент')
                    ->searchable()
                    ->sortable()
                    ->hidden(fn() => !Auth::user()->is_root),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Создан')
                    ->dateTime('Y-m-d H:i:s')
                    ->sortable(),

                Tables\Columns\TextColumn::make('lead_id')
                    ->url(function (Form $form): string {
                        static $subdomains = [];

                        $user = Auth::user()?->is_root ? $form->user : Auth::user();
                        $subdomain = $subdomains[$user?->id ?? 0] ??= $user?->resolveAmoAccountForWidget(Account::DEFAULT_WIDGET)?->subdomain;

                        return $subdomain
                            ? 'https://' . $subdomain . '.amocrm.ru/leads/detail/' . $form->lead_id
                            : '#';
                    }, true)
                    ->label('Сделка'),

                Tables\Columns\TextColumn::make('contact_id')
                    ->url(function (Form $form): string {
                        static $subdomains = [];

                        $user = Auth::user()?->is_root ? $form->user : Auth::user();
                        $subdomain = $subdomains[$user?->id ?? 0] ??= $user?->resolveAmoAccountForWidget(Account::DEFAULT_WIDGET)?->subdomain;

                        return $subdomain
                            ? 'https://' . $subdomain . '.amocrm.ru/contacts/detail/' . $form->contact_id
                            : '#';
                    }, true)
                    ->label('Контакт'),

                Tables\Columns\TextColumn::make('status')
                    ->state(fn (Form $record): string => $record->deliveryStatus())
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Ошибка' => 'danger',
                        'Выгружен' => 'success',
                        default => 'gray',
                    })
                    ->tooltip(fn (Form $record): ?string => filled($record->last_error) ? ErrorMessage::forDisplay($record->last_error) : null)
                    ->sortable()
                    ->label('Статус'),

                Tables\Columns\TextColumn::make('site')
                    ->label('Форма'),

                Tables\Columns\TextColumn::make('body')
                    ->formatStateUsing(function ($state) {
                        return json_encode(json_decode($state), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                    })
                    ->toggleable()
                    ->fontFamily('mono')
                    ->wrap()
                    ->toggledHiddenByDefault(true),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([50, 100])
            ->defaultPaginationPageOption(50)
            ->filters([])
            ->actions([])
            ->bulkActions([
                BulkAction::make('dispatched')
                    ->action(function (Collection $collection) {

                        $collection->each(function (Form $form) {

                            $user    = $form->user;
                            $setting = $user->tilda_settings;
                            $account = $setting?->amoAccount(false);

                            sleep(2);

                            if ($setting && $account) {
                                FormSend::dispatch($form, $account, $setting);
                            }
                        });
                    })
                    ->label('Выгрузить')
            ])
            ->emptyStateActions([]);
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
            'index' => Pages\ListForms::route('/'),
        ];
    }
}
