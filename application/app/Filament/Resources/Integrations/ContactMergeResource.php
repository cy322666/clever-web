<?php

namespace App\Filament\Resources\Integrations;

use App\Filament\Resources\Integrations\ContactMerge\Pages\ContactMergeHistory;
use App\Filament\Resources\Integrations\ContactMerge\Pages\ManageContactMerge;
use App\Filament\Resources\Integrations\ContactMerge\Widgets\ContactMergeHistoryStats;
use App\Helpers\Traits\SettingResource;
use App\Helpers\Traits\TenantResource;
use App\Models\Integrations\ContactMerge\Setting;
use Filament\Resources\Resource;

final class ContactMergeResource extends Resource
{
    use SettingResource, TenantResource;

    protected static ?string $model = Setting::class;
    protected static ?string $slug = 'integrations/contact-merge';
    protected static ?string $recordTitleAttribute = 'Автосклейка дублей контактов';
    protected static ?string $modelLabel = 'Автосклейка дублей контактов';
    protected static ?string $pluralModelLabel = 'Автосклейка дублей контактов';
    protected static bool $shouldRegisterNavigation = false;

    public static function getPages(): array
    {
        return [
            'edit' => ManageContactMerge::route('/{record}/edit'),
            'history' => ContactMergeHistory::route('/{record}/history'),
        ];
    }

    public static function getWidgets(): array
    {
        return [ContactMergeHistoryStats::class];
    }
}
