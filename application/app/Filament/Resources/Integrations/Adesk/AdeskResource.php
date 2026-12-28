<?php

namespace App\Filament\Resources\Integrations\Adesk;

use App\Filament\Resources\Integrations\Adesk\Pages\EditAdesk;
use App\Filament\Resources\Integrations\Adesk\Pages\SyncHistory;
use App\Helpers\Traits\SettingResource;
use App\Helpers\Traits\TenantResource;
use App\Models\App;
use App\Models\Integrations\Adesk\Setting;
use Filament\Resources\Resource;

class AdeskResource extends Resource
{
    use SettingResource, TenantResource;

    protected static ?string $model = Setting::class;

    protected static ?string $slug = 'integrations/adesk';

    protected static ?string $recordTitleAttribute = 'Adesk';

    protected static ?string $modelLabel = 'Adesk';

    protected static ?string $pluralModelLabel = 'Adesk';

    protected static bool $shouldRegisterNavigation = false;

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user?->active && App::allowsWidget('adesk', $user) && parent::canViewAny();
    }

    public static function getPages(): array
    {
        return [
            'edit' => EditAdesk::route('/{record}/edit'),
            'history' => SyncHistory::route('/{record}/history'),
        ];
    }
}
