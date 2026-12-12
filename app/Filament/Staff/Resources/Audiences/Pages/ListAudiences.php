<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Audiences\Pages;

use App\Filament\Staff\Resources\Audiences\AudienceResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Audiences are saved from the Members list (Save as audience), so this
 * list has no Add button.
 */
class ListAudiences extends ListRecords
{
    protected static string $resource = AudienceResource::class;
}
