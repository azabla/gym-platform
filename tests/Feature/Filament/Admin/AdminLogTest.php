<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\Enums\PlatformActionKind;
use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Activity\PlatformLog;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Admin\Resources\Gyms\Pages\ViewGym;
use App\Filament\Admin\Resources\PlatformActivity\Pages\ListPlatformActivity;
use App\Reports\PlatformLogText;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-29 23:30', 'Africa/Addis_Ababa'));
    $this->admin = actingAsPlatformAdminInPanel();
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym']);
    $this->other = Organization::factory()->create(['name' => 'Bole Fitness']);
    $this->paused = PlatformLog::record(PlatformAction::GymPaused, $this->admin, $this->gym, ['reason' => 'Owner asked.']);
    $this->travel(1)->hours();
    $this->opened = PlatformLog::record(PlatformAction::GymOpened, null, $this->other, ['name' => 'Bole Fitness', 'slug' => 'bole-fitness']);
});

it('shows who did what, when and to which gym, newest first', function () {
    Livewire::test(ListPlatformActivity::class)
        ->assertCanSeeTableRecords([$this->opened, $this->paused], inOrder: true)
        ->assertSee(['29 Dec 2026, 23:30', 'Selam Tadesse', 'Gym paused', 'Owner asked.'])
        ->assertSee(['30 Dec 2026, 00:30', 'Server command', 'Bole Fitness, at /staff/bole-fitness']);
});

it('filters by who, gym, kind and day in Addis Ababa', function (string $filter, Closure $value) {
    Livewire::test(ListPlatformActivity::class)
        ->filterTable($filter, $value->call($this))
        ->assertCanSeeTableRecords([$this->paused])
        ->assertCanNotSeeTableRecords([$this->opened]);
})->with([
    'who' => ['who', fn () => $this->admin->id],
    'gym' => ['gym', fn () => $this->gym->id],
    'day' => ['done', fn () => ['from' => '2026-12-29', 'to' => '2026-12-29']],
]);

it('filters by kind, and by what was done on the server', function () {
    Livewire::test(ListPlatformActivity::class)
        ->filterTable('kind', PlatformActionKind::Billing->value)
        ->assertCountTableRecords(0)
        ->resetTableFilters()
        ->filterTable('who', 'server')
        ->assertCanSeeTableRecords([$this->opened])
        ->assertCanNotSeeTableRecords([$this->paused]);
});

it('shows a gym\'s own lines in History on its page', function () {
    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->assertSee('29 Dec 2026, 23:30 · Selam Tadesse: Gym paused. Owner asked.')
        ->assertDontSee('at /staff/bole-fitness');
});

it('has words for every action, also when a detail is missing', function (PlatformAction $action) {
    $line = new PlatformActivity;
    $line->forceFill(['action' => $action, 'details' => []]);

    expect(PlatformLogText::of($line))->toBeString()
        ->and($action->label())->not->toBe('')
        ->and($action->kind()->actions())->toContain($action);
})->with(PlatformAction::cases());

it('says what changed in the order of the form, whatever order it was kept in', function () {
    $line = PlatformLog::record(PlatformAction::BillingChanged, $this->admin, $this->gym, [
        'tin_was' => null, 'tin' => '0012345678', 'plan' => 'Premium', 'plan_was' => 'Standard',
    ]);

    expect(PlatformLogText::of($line->refresh()))->toBe('plan: Premium (was Standard) · TIN: 0012345678 (was none)');
});
