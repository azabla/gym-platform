<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'name' => 'Demo Gym']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '0911 22 33 44']);
});

it('lets the member download their own data in the app, three times an hour', function () {
    actingAsMember($this->member);

    $response = $this->get('/api/v1/me/gyms/demo-gym/my-data')->assertOk()->assertDownload();
    expect($response->headers->get('Content-Type'))->toBe('application/zip');

    $this->get('/api/v1/me/gyms/demo-gym/my-data')->assertOk();
    $this->get('/api/v1/me/gyms/demo-gym/my-data')->assertOk();
    $this->get('/api/v1/me/gyms/demo-gym/my-data')->assertTooManyRequests();

    actingAsOrganization($this->gym);
    expect(ActivityRecord::query()->where('action', ActivityAction::MemberDataCopied)->count())->toBe(3);
});

it('gives owners, and managers at the member\'s branch, the member\'s data in the staff API', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $this->get("/api/v1/organizations/demo-gym/members/{$this->member->id}/data")->assertOk()->assertDownload();

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $this->get("/api/v1/organizations/demo-gym/members/{$this->member->id}/data")->assertOk();

    actingAsStaff($this->gym, StaffRole::Manager, $this->bole);
    $this->getJson("/api/v1/organizations/demo-gym/members/{$this->member->id}/data")->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->getJson("/api/v1/organizations/demo-gym/members/{$this->member->id}/data")->assertForbidden();
});

it('downloads the member\'s data from their page, for owners only among these', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('downloadData')
        ->assertFileDownloaded('demo-gym-member-hana-girma-'.$this->gym->today()->toDateString().'.zip');

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);
    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])->assertActionHidden('downloadData');
});
