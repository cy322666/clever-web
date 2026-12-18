<?php

namespace App\Filament\Resources\Integrations\ContactMerge\Schemas;

use App\Services\ContactMerge\Rules\ContactValues;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

final class ContactMergeForm
{
    private const PRIORITIES = [
        'primary' => 'Основная карточка',
        'secondary' => 'Вторая карточка',
        'oldest' => 'Ранняя карточка',
        'newest' => 'Поздняя карточка',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn ($livewire): bool => ! $livewire->canEditRules())
            ->components([
                Section::make('Обработка')
                    ->columns(2)
                    ->schema([
                        Toggle::make('auto_enabled')
                            ->label('Автосклейка контактов')
                            ->helperText('При создании или изменении контакта и при изменении связанной сделки.'),
                        TextInput::make('delay_seconds')->label('Задержка перед склейкой, сек.')
                            ->integer()->minValue(0)->maxValue(2592000)->default(0)->required(),
                    ]),
                Section::make('Условия совпадения')
                    ->description('Внутри группы должны совпасть все выбранные поля (И). Достаточно совпадения одной группы (ИЛИ).')
                    ->schema([
                        Repeater::make('groups')->hiddenLabel()
                            ->table([TableColumn::make('Поля группы')->markAsRequired()])
                            ->schema([
                                self::contactField('fields')->label('Поля группы')->multiple()
                                    ->minItems(1)->maxItems(50)->default(['phone']),
                            ])
                            ->default([['fields' => ['phone']], ['fields' => ['email']]])
                            ->minItems(1)->maxItems(50)->required()
                            ->deletable(fn (?array $state): bool => count($state ?? []) > 1)
                            ->reorderable(false)->addActionLabel('Добавить группу'),
                    ]),
                Section::make('Исключения')
                    ->columns(2)->collapsible()
                    ->schema([
                        TagsInput::make('exclude_phones')->label('Номера телефонов')
                            ->placeholder('Введите номер и нажмите Enter')
                            ->nestedRecursiveRule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                if (! is_string($value) && ! is_int($value)) {
                                    $fail('Укажите один номер телефона в каждом значении.');
                                } elseif (ContactValues::normalize('phone', $value) === null) {
                                    $fail('Проверьте номер «'.$value.'». Укажите номер целиком, без добавочного.');
                                }
                            }),
                        self::customValuesSelect('exclude_tags', 'Тег')
                            ->label('Теги')
                            ->options(fn ($livewire, $state): array => self::withSelected($livewire->optionsForTags(), $state)),
                        Repeater::make('exclude_fields')->label('Значения полей')
                            ->defaultItems(0)->columns(2)->columnSpanFull()->reorderable(false)
                            ->addActionLabel('Добавить поле контакта')
                            ->schema([
                                self::contactField('field')->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                    ->live()->afterStateUpdated(fn (Set $set) => $set('values', [])),
                                Group::make(function (Get $get, $livewire): array {
                                    $key = $get('field');
                                    $options = filled($key) ? $livewire->optionsForValues($key) : [];

                                    if ($options === []) {
                                        return [TagsInput::make('values')->label('Исключаемые значения')
                                            ->placeholder('Введите значение и нажмите Enter')->required()];
                                    }

                                    return [self::customValuesSelect('values', 'Значение')
                                        ->label('Исключаемые значения')->required()
                                        ->options(fn ($state): array => self::withSelected($options, $state))];
                                }),
                            ]),
                    ]),
                Section::make('Объединение')
                    ->columns(2)->collapsible()
                    ->schema([
                        Select::make('primary')->label('Как выбрать основную карточку')->required()
                            ->selectablePlaceholder(false)->default('oldest')->options([
                                'oldest' => 'Раньше создана',
                                'newest' => 'Позже создана',
                                'with_leads' => 'Есть связанные сделки',
                                'most_filled' => 'Больше заполненных полей',
                            ]),
                        Select::make('responsible')->label('Откуда взять ответственного')->required()
                            ->selectablePlaceholder(false)->default('primary')->options(self::PRIORITIES),
                        Repeater::make('field_priority')->label('Приоритет значений полей')
                            ->defaultItems(0)->columns(2)->columnSpanFull()->reorderable(false)
                            ->addActionLabel('Добавить поле контакта')
                            ->schema([
                                self::contactField('field')->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                                Select::make('priority')->label('Источник значения')->required()
                                    ->selectablePlaceholder(false)->default('primary')->options(self::PRIORITIES),
                            ]),
                    ]),
            ])
            ->columns(1);
    }

    private static function contactField(string $name): Select
    {
        return Select::make($name)->label('Поле контакта')->required()->searchable()->preload()
            ->options(fn ($livewire, $state): array => self::withSelected($livewire->optionsForFields(), $state))
            ->createOptionForm([TextInput::make('id')->label('ID поля контакта')->integer()->minValue(1)->required()])
            ->createOptionUsing(fn (array $data): string => 'cf:'.$data['id'])
            ->createOptionAction(fn (Action $action): Action => $action->label('Указать ID поля')
                ->modalHeading('Указать ID поля контакта')->modalSubmitActionLabel('Выбрать'));
    }

    private static function customValuesSelect(string $name, string $label): Select
    {
        return Select::make($name)->multiple()->searchable()->preload()
            ->createOptionForm([TextInput::make('value')->label($label)->required()])
            ->createOptionUsing(fn (array $data): string => trim($data['value']))
            ->createOptionAction(fn (Action $action): Action => $action->label('Ввести вручную')
                ->modalHeading('Ввести вручную')->modalSubmitActionLabel('Добавить'));
    }

    private static function withSelected(array $options, mixed $state): array
    {
        // Keep saved fields, tags and enum values selectable after a catalog change.
        foreach ((array) $state as $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $options[$value] ??= (string) $value;
            }
        }

        return $options;
    }
}
