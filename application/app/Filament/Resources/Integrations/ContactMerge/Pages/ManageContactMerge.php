<?php

namespace App\Filament\Resources\Integrations\ContactMerge\Pages;

use App\Filament\Resources\Integrations\ContactMergeResource;
use Filament\Resources\Pages\ViewRecord;

final class ManageContactMerge extends ViewRecord
{
    protected static string $resource = ContactMergeResource::class;
    protected static ?string $title = 'Автосклейка дублей контактов';
    protected string $view = 'filament.contact-merge.settings';
}
