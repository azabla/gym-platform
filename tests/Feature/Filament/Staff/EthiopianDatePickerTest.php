<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\EthiopianCalendar\EthiopianDate;
use App\Filament\Staff\Resources\Members\Pages\EditMember;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create();
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->branch, 'homeBranch')->create(['date_of_birth' => '1995-09-12']);
});

it('draws date fields as the Ethiopian calendar for staff reading Amharic, keeping a Gregorian value', function () {
    $staff = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $staff->user->update(['message_language' => 'am']);
    app()->setLocale('am');

    Livewire::test(EditMember::class, ['record' => $this->member->getRouteKey()])
        ->assertSeeHtml('fi-fo-ethiopian-date-picker')
        ->assertSee(['መስከረም', 'ጳጉሜን'])
        ->assertFormSet(['date_of_birth' => '1995-09-12'])
        ->fillForm(['date_of_birth' => '1996-01-20'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->member->refresh()->date_of_birth->toDateString())->toBe('1996-01-20')
        ->and((Dates::otherCalendarHint())('1996-01-20'))->toBe('20 Jan 1996');
});

it('keeps Filament\'s Gregorian picker in English', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    app()->setLocale('en');

    Livewire::test(EditMember::class, ['record' => $this->member->getRouteKey()])
        ->assertDontSeeHtml('fi-fo-ethiopian-date-picker');

    expect((Dates::otherCalendarHint())('1996-01-20'))->toBeNull();
});

it('converts in the browser exactly as EthiopianDate does on the server', function () {
    $days = ['2023-09-12', '2024-01-20', '2024-02-29', '2026-09-10', '2026-09-11', '2027-09-11', '2027-09-12', '1995-09-12', '2031-12-31'];
    $script = 'const c = '.DatePicker::script().";\n"
        .'const days = '.json_encode($days).";\n"
        .'console.log(JSON.stringify(days.map((day) => { const e = c.toEthiopian(day); return [e, c.toGregorian(e[0], e[1], e[2])] })))';

    $result = Process::input($script)->run('node');
    $converted = json_decode($result->output(), true);

    foreach ($days as $index => $day) {
        $ethiopian = EthiopianDate::fromGregorian($day);

        expect($converted[$index][0])->toBe([$ethiopian->year, $ethiopian->month, $ethiopian->day])
            ->and($converted[$index][1])->toBe($day);
    }
})->skip(fn (): bool => Process::run('node --version')->failed(), 'Node.js is not installed here.');
