<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Admins\Pages;

use App\Filament\Admin\Resources\Admins\AdminResource;
use Filament\Resources\Pages\ListRecords;

class ListAdmins extends ListRecords
{
    protected static string $resource = AdminResource::class;

    protected ?string $subheading = 'Who runs the platform. Every change here asks for your own authenticator code and is kept in the Admin log.';

    protected function getHeaderActions(): array
    {
        return [
            AdminResource::addAction(),
        ];
    }
}
