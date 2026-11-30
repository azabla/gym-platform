<?php

declare(strict_types=1);

use App\Domains\Attendance\Credentials\Gq1;
use App\Domains\Attendance\Enums\CredentialRevocation;
use App\Domains\Attendance\Models\AccessCredential;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Widgets\DeskSearch;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create();
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $this->hanaAtBole = Member::factory()->for($this->bole, 'homeBranch')->create(['full_name' => 'Hana Alemu', 'phone' => '0911 00 00 01']);
    $this->hanaAtMain = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '0911 22 33 44']);
});

it('shows matches as a name is typed, the staff member\'s branch first, and opens the first on Enter', function () {
    Livewire::test(DeskSearch::class)
        ->set('search', 'Hana')
        ->assertSeeInOrder(['Hana Girma', 'Hana Alemu'])
        ->call('open')
        ->assertRedirect(MemberResource::getUrl('view', ['record' => $this->hanaAtMain]));

    Livewire::test(DeskSearch::class)
        ->set('search', '0911223344')
        ->assertSee('Hana Girma')
        ->assertDontSee('Hana Alemu');
});

it('opens the member of a scanned QR code without letting them in, and refuses a code that isn\'t current', function () {
    $credential = AccessCredential::factory()->for($this->hanaAtBole)->create();
    $code = Gq1::payload($credential->rawSecret(), $credential->publicId(), Gq1::stepAt(CarbonImmutable::now()->getTimestamp()));

    Livewire::test(DeskSearch::class)
        ->set('search', $code)
        ->call('open')
        ->assertRedirect(MemberResource::getUrl('view', ['record' => $this->hanaAtBole]));

    expect(CheckIn::query()->count())->toBe(0);

    $credential->revoke(CredentialRevocation::SignedOut);

    Livewire::test(DeskSearch::class)
        ->set('search', $code)
        ->call('open')
        ->assertNoRedirect()
        ->assertNotified('This code isn\'t a member\'s current QR code. Ask them to open it again in the app.');
});
