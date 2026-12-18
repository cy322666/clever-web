<?php

namespace App\Filament\Resources\Integrations\ContactMerge\Schemas;

use App\Services\ContactMerge\Rules\ContactValues;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\FontWeight;
use Illuminate\Support\Carbon;

final class ContactComparison
{
    public static function schema(array $pair, array $reasons): array
    {
        $labels = ['name' => 'Имя', 'phone' => 'Телефон', 'email' => 'Email'];
        $values = [];
        foreach ($pair as $side => $contact) {
            $card = $contact['card'];
            $values[$side]['name'] = $card['name'] ?? trim(($card['first_name'] ?? '').' '.($card['last_name'] ?? ''));
            foreach ($card['custom_fields_values'] ?? [] as $field) {
                $key = ContactValues::fieldKey($field);
                $labels[$key] ??= $field['field_name'] ?? 'Поле №'.$field['field_id'];
                foreach ($field['values'] ?? [] as $entry) {
                    $value = $entry['value'] ?? null;
                    if (is_bool($value)) {
                        $value = $value ? 'Да' : 'Нет';
                    }
                    if (is_scalar($value) && filled($value)) {
                        $values[$side][$key][] = (string) $value;
                    }
                }
            }
            foreach (['tags', 'leads', 'companies'] as $type) {
                foreach ($card['_embedded'][$type] ?? [] as $item) {
                    $values[$side][$type][] = $item['name'] ?? '№'.$item['id'];
                }
            }
            if (! empty($card['responsible_user_id'])) {
                $values[$side]['responsible'] = 'ID '.$card['responsible_user_id'];
            }
            if (! empty($card['created_at'])) {
                $values[$side]['created'] = Carbon::createFromTimestamp($card['created_at'], config('app.timezone'))->format('d.m.Y H:i');
            }
        }

        foreach (['tags' => 'Теги', 'leads' => 'Сделки', 'companies' => 'Компании', 'responsible' => 'Ответственный', 'created' => 'Создан'] as $key => $label) {
            if (isset($values[0][$key]) || isset($values[1][$key])) {
                $labels[$key] = $label;
            }
        }

        $sections = [];
        foreach ($pair as $side => $contact) {
            $entries = [];
            if ($contact['card']) {
                foreach ($labels as $key => $label) {
                    $entry = TextEntry::make('contact_'.$side.'_'.$key)->label($label)
                        ->state($values[$side][$key] ?? [])->placeholder('Нет данных')->inlineLabel()->wrap()
                        ->listWithLineBreaks()->limitList(3)->expandableLimitedList();
                    if ($key === 'name') {
                        $entry->weight(FontWeight::SemiBold);
                    }
                    if (in_array($key, $reasons, true)) {
                        $entry->color('primary');
                    }
                    if ($key === 'tags') {
                        $entry->badge()->color('gray');
                    }
                    $entries[] = $entry;
                }
            } else {
                $entries[] = TextEntry::make('missing_'.$side)->hiddenLabel()->state('Данные недоступны')->color('gray');
            }
            $title = $side === 0 ? 'Основной контакт' : 'Второй контакт';
            $sections[] = Section::make($title.' №'.$contact['id'])->compact()
                ->description($contact['source'])->schema($entries);
        }

        return [Grid::make(['md' => 2])->schema($sections)];
    }
}
