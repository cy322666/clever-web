<?php

namespace App\Filament\Resources\Integrations\ContactMerge\Pages;

use App\Filament\Resources\Integrations\ContactMerge\Schemas\ContactMergeForm;
use App\Filament\Resources\Integrations\ContactMergeResource;
use App\Models\Billing\SubscriptionPlan;
use App\Models\Core\Account;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\ContactMerge\Access;
use App\Services\ContactMerge\SettingsEditor;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ManageContactMerge extends EditRecord
{
    protected static string $resource = ContactMergeResource::class;
    protected static ?string $title = 'Автосклейка дублей контактов';
    protected string $view = 'filament.contact-merge.settings';

    private ?array $catalogs = null;
    private ?bool $rulesEditable = null;

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();
        $user = auth()->user();
        abort_unless($user?->active && (int) $user->getKey() === (int) $this->getRecord()->user_id, 403);
    }

    public function form(Schema $schema): Schema
    {
        return ContactMergeForm::configure($schema);
    }

    public function canEditRules(): bool
    {
        return $this->rulesEditable ??= app(Access::class)->subscribed($this->getRecord());
    }

    private function catalogs(): array
    {
        return $this->catalogs ??= app(SettingsEditor::class)->catalogs($this->getRecord());
    }

    public function optionsForFields(): array
    {
        $options = ['phone' => 'Телефон', 'email' => 'Email', 'name' => 'Полное имя', 'first_name' => 'Имя', 'last_name' => 'Фамилия'];
        $rules = $this->getRecord()->options();
        $saved = array_merge(...$rules['groups']);
        $saved = array_merge($saved, array_keys($rules['exclude_fields']), array_keys($rules['field_priority']));

        foreach ($this->catalogs()['fields'] as $field) {
            $key = 'cf:'.$field['id'];
            if (! in_array($field['code'] ?? null, ['PHONE', 'EMAIL'], true) || in_array($key, $saved, true)) {
                $options[$key] = $field['name'];
            }
        }
        $counts = array_count_values($options);
        foreach ($options as $key => $label) {
            if ($counts[$label] > 1 && str_starts_with($key, 'cf:')) {
                $options[$key] .= ' (№'.substr($key, 3).')';
            }
        }
        foreach ($saved as $key) {
            $options[$key] ??= 'Поле №'.substr($key, 3);
        }

        return $options;
    }

    public function optionsForTags(): array
    {
        return array_column($this->catalogs()['tags'], 'name', 'id');
    }

    public function optionsForValues(?string $field): array
    {
        foreach ($this->catalogs()['fields'] as $info) {
            if ($field === 'cf:'.$info['id']) {
                return match ($info['type'] ?? null) {
                    'checkbox' => ['1' => 'Да', '0' => 'Нет'],
                    'select', 'multiselect', 'radiobutton' => array_column($info['enums'] ?? [], 'value', 'value'),
                    default => [],
                };
            }
        }

        return [];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $rules = $this->getRecord()->options();
        $rules['groups'] = array_map(fn ($fields) => ['fields' => $fields], $rules['groups']);
        foreach (['exclude_fields' => 'values', 'field_priority' => 'priority'] as $key => $column) {
            $rows = [];
            foreach ($rules[$key] as $field => $value) {
                $rows[] = ['field' => $field, $column => $value];
            }
            $rules[$key] = $rows;
        }

        return $rules;
    }

    public function saveRules(): void
    {
        $this->save(shouldRedirect: false);
    }

    protected function beforeValidate(): void
    {
        abort_unless($this->canEditRules(), 403);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $data['groups'] = array_column($data['groups'], 'fields');
        $data['exclude_fields'] = array_column($data['exclude_fields'], 'values', 'field');
        $data['field_priority'] = array_column($data['field_priority'], 'priority', 'field');

        try {
            app(SettingsEditor::class)->save($record, ['settings' => $data]);
        } catch (ValidationException $error) {
            Notification::make()->danger()->title('Проверьте правила')->body($error->validator->errors()->first())->send();
            throw ValidationException::withMessages(['data' => $error->validator->errors()->first()]);
        }

        return $record->refresh();
    }

    protected function afterSave(): void
    {
        $this->dispatch('contact-merge-rules-saved');
    }

    protected function getSavedNotificationTitle(): string
    {
        return 'Правила сохранены';
    }

    protected function getHeaderActions(): array
    {
        $setting = $this->getRecord();

        return [
            Action::make('enable')->label('Включить')->color(Color::Green)
                ->livewireClickHandlerEnabled(false)
                ->extraAttributes(['data-cm-toggle' => 'on', 'hidden' => (bool) $setting->enabled]),
            Action::make('disable')->label('Выключить')->color(Color::Red)
                ->livewireClickHandlerEnabled(false)
                ->extraAttributes(['data-cm-toggle' => 'off', 'hidden' => ! $setting->enabled]),
            Action::make('connect')->label('Подключить amoCRM')->icon('heroicon-o-key')->color('gray')
                ->visible(fn (): bool => $this->canConnectShared())
                ->livewireClickHandlerEnabled(false)
                ->extraAttributes(['data-cm-connect' => true]),
            Action::make('account')->label('amoCRM')->icon('heroicon-o-link')->color(Color::Slate)
                ->tooltip('Состояние подключения amoCRM')
                ->alpineClickHandler(<<<'JS'
                    $dispatch('open-modal', {id: 'contact-merge-account'})
                    JS)
                ->extraAttributes(['data-cm-account-action' => true, 'hidden' => $this->canConnectShared() || ! $setting->account]),
            Action::make('history')->label('История')->icon('heroicon-o-list-bullet')
                ->url(ContactMergeResource::getUrl('history', ['record' => $setting])),
        ];
    }

    protected function getViewData(): array
    {
        $setting = $this->getRecord();
        $account = $setting->account;
        $subscription = app(WidgetSubscriptionAccessService::class)->statusFor($setting->user_id, 'contact-merge');

        return [
            'canConnectShared' => $this->canConnectShared(),
            'canEditRules' => $this->canEditRules(),
            'canConfigure' => $setting->active && $subscription['active'],
            'account' => $account && (int) $account->user_id === (int) $setting->user_id ? $account : null,
            'subscription' => $subscription,
            'plans' => DatabaseSchema::hasTable('subscription_plans')
                ? SubscriptionPlan::query()->active()->where('widget', 'contact-merge')->orderBy('sort_order')->orderBy('id')
                    ->get(['name', 'price_label', 'price_rub'])
                    ->map(fn (SubscriptionPlan $plan): array => [
                        'term' => Str::after($plan->name, static::$title.' · '),
                        'price' => $plan->price_label ?: ($plan->price_rub === null
                            ? 'По запросу' : number_format($plan->price_rub, 0, ',', ' ').' руб.'),
                    ])
                : collect(),
        ];
    }

    private function canConnectShared(): bool
    {
        $setting = $this->getRecord();
        $account = $setting->account;

        return ! $setting->account_id || ($account && (int) $account->user_id === (int) $setting->user_id
            && in_array($account->widget, [null, Account::DEFAULT_WIDGET], true)
            && (! $account->active || ! $account->amo_account_id || blank($account->refresh_token)));
    }
}
