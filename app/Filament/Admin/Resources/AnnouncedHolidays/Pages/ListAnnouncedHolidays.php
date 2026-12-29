<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\AnnouncedHolidays\Pages;

use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;
use App\Filament\Admin\Resources\AnnouncedHolidays\AnnouncedHolidayResource;
use App\Filament\Admin\Support\AdminAccess;
use Carbon\CarbonImmutable;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAnnouncedHolidays extends ListRecords
{
    protected static string $resource = AnnouncedHolidayResource::class;

    protected ?string $subheading = 'Eid al-Fitr, Eid al-Adha and Mawlid depend on the moon. Correct a date here once it is announced; the other holidays are worked out.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('New holiday date')
                ->using(fn (array $data): AnnouncedHoliday => AnnouncedHoliday::announce(
                    PublicHoliday::from((string) $data['holiday']),
                    CarbonImmutable::parse((string) $data['date']),
                    AdminAccess::admin(),
                )),
        ];
    }
}
