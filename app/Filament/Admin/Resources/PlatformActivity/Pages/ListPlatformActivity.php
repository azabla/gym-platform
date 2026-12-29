<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\PlatformActivity\Pages;

use App\Filament\Admin\Resources\PlatformActivity\PlatformActivityResource;
use Filament\Resources\Pages\ListRecords;

class ListPlatformActivity extends ListRecords
{
    protected static string $resource = PlatformActivityResource::class;

    protected ?string $subheading = 'What platform admins did, newest first. Lines are never changed or deleted.';
}
