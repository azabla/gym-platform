<?php

declare(strict_types=1);

use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;
use App\Filament\Admin\Resources\AnnouncedHolidays\Pages\ListAnnouncedHolidays;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00'));
    actingAsPlatformAdminInPanel();
});

it('lists the coming Islamic holiday dates and lets an admin correct one', function () {
    $fitr = AnnouncedHoliday::query()->where('holiday', PublicHoliday::EidAlFitr)->whereYear('date', 2027)->sole();
    $past = AnnouncedHoliday::query()->where('holiday', PublicHoliday::EidAlFitr)->whereYear('date', 2026)->sole();

    Livewire::test(ListAnnouncedHolidays::class)
        ->assertCanSeeTableRecords([$fitr])
        ->assertCanNotSeeTableRecords([$past])
        ->callAction(TestAction::make('edit')->table($fitr), ['holiday' => 'eid_al_fitr', 'date' => '2027-03-09'])
        ->assertHasNoActionErrors();

    expect($fitr->refresh()->date->toDateString())->toBe('2027-03-09');
});

it('adds a year\'s date, but not a second one for the same holiday that year', function () {
    Livewire::test(ListAnnouncedHolidays::class)
        ->callAction('create', ['holiday' => 'mawlid', 'date' => '2031-07-02'])
        ->assertHasNoActionErrors();

    Livewire::test(ListAnnouncedHolidays::class)
        ->callAction('create', ['holiday' => 'mawlid', 'date' => '2031-07-05'])
        ->assertHasActionErrors(['date']);

    expect(AnnouncedHoliday::query()->where('holiday', PublicHoliday::Mawlid)->whereYear('date', 2031)->count())->toBe(1);
});
