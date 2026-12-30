<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Enums\SwapStatus;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Shifts\Rota;
use App\Filament\Staff\Pages\MyShifts;
use App\Filament\Staff\Pages\ShiftRequests;
use App\Filament\Staff\Pages\WeeklyRota;
use App\Filament\Staff\Widgets\Shifts\SwapsTable;
use App\Notifications\DaysChangedForYou;
use App\Notifications\ShiftSwapNews;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
 * Swapping shifts, between two colleagues or offered to everyone (ADR 0085).
 */

beforeEach(function () {
    // Monday noon.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->works = function (string $name, StaffRole $role, array $branches, array $hours = []): Staff {
        $staff = Staff::factory()->for($this->gym)->create(['role' => $role]);
        $staff->user->update(['name' => $name]);
        $staff->assignToBranches(...$branches);
        StaffHour::setFor($staff, array_map(fn (array $one): array => ['weekday' => $one[0], 'branch_id' => ($one[3] ?? $this->main)->id, 'starts_at' => $one[1], 'ends_at' => $one[2]], $hours), $this->owner, CarbonImmutable::now());

        return $staff;
    };
    $this->manager = ($this->works)('Marta', StaffRole::Manager, [$this->main]);
    // Hana mornings, Selam evenings, Tuesday to Thursday.
    $this->hana = ($this->works)('Hana', StaffRole::Receptionist, [$this->main], [[2, '06:00', '14:00'], [3, '06:00', '14:00'], [4, '06:00', '14:00']]);
    $this->selam = ($this->works)('Selam', StaffRole::Receptionist, [$this->main], [[2, '14:00', '22:00'], [4, '14:00', '22:00']]);
    $this->shiftOf = fn (Staff $staff, string $day): ?Shift => Shift::query()->where('staff_id', $staff->id)->onTheRota()->where('day', $day)->orderBy('starts_at')->first();
    $this->rota = fn (): array => Shift::query()->with('staff.user')->onTheRota()->onDays(CarbonImmutable::parse('2026-12-08'), CarbonImmutable::parse('2026-12-10'))->orderBy('starts_at')->get()
        ->map(fn (Shift $shift): string => $shift->day->format('D').' '.$shift->starts_at->setTimezone('Africa/Addis_Ababa')->format('H').' '.$shift->staff->user->name)->all();
    $this->ask = fn (string $day, ?string $backDay = null): ShiftSwap => ShiftSwap::ask(($this->shiftOf)($this->hana, $day), $this->selam, $backDay === null ? null : ($this->shiftOf)($this->selam, $backDay), 'Exam', CarbonImmutable::now());
    $this->to = fn (string $name, mixed ...$parameters): string => route("api.v1.organizations.{$name}", ['organization' => $this->gym->slug, ...$parameters]);
    $this->asBefore = ['Tue 06 Hana', 'Tue 14 Selam', 'Wed 06 Hana', 'Thu 06 Hana', 'Thu 14 Selam'];
    Notification::fake();
});

/**
 * Who was told what, as "Hana staff_swap_asked".
 *
 * @return list<string>
 */
function swapNews(Staff ...$staff): array
{
    $news = [];

    foreach ($staff as $one) {
        foreach (Notification::sent($one, ShiftSwapNews::class) as $notification) {
            $news[] = $one->user->name.' '.$notification->databaseType($one);
        }
    }

    return $news;
}

it('gives a shift to a colleague once they agree and a manager approves', function () {
    $swap = ($this->ask)('2026-12-09');
    expect(($this->rota)())->toBe($this->asBefore)->and(swapNews($this->hana, $this->selam, $this->manager))->toBe(['Selam staff_swap_asked']);

    Notification::fake();
    $swap->accept($this->selam, CarbonImmutable::now());
    expect(($this->rota)())->toBe($this->asBefore)
        ->and(swapNews($this->hana, $this->selam, $this->manager, $this->owner))->toEqualCanonicalizing(['Hana staff_swap_accepted', 'Marta staff_swap_to_approve', $this->owner->user->name.' staff_swap_to_approve']);

    Notification::fake();
    $swap->approve($this->manager, CarbonImmutable::now());
    $after = ['Tue 06 Hana', 'Tue 14 Selam', 'Wed 06 Selam', 'Thu 06 Hana', 'Thu 14 Selam'];
    expect(($this->rota)())->toBe($after)
        ->and(swapNews($this->hana, $this->selam, $this->manager))->toBe(['Hana staff_swap_approved', 'Selam staff_swap_approved']);
    Notification::assertNotSentTo([$this->hana, $this->selam], DaysChangedForYou::class);

    // Making the rota again leaves it as it was swapped.
    Rota::make($this->hana, CarbonImmutable::now());
    Rota::make($this->selam, CarbonImmutable::now());
    expect(($this->rota)())->toBe($after);
});

it('exchanges shifts, also on the same day', function (string $backDay, array $after) {
    $swap = ($this->ask)('2026-12-08', $backDay);
    $swap->accept($this->selam, CarbonImmutable::now());
    $swap->approve($this->owner, CarbonImmutable::now());

    expect(($this->rota)())->toBe($after)->and(swapNews($this->hana))->toContain('Hana staff_exchange_approved');
})->with([
    'the same day' => ['2026-12-08', ['Tue 06 Selam', 'Tue 14 Hana', 'Wed 06 Hana', 'Thu 06 Hana', 'Thu 14 Selam']],
    // Selam then works all of Tuesday, and Hana all of Thursday.
    'another day' => ['2026-12-10', ['Tue 06 Selam', 'Tue 14 Selam', 'Wed 06 Hana', 'Thu 06 Hana', 'Thu 14 Hana']],
]);

it('refuses a swap the rota doesn\'t allow, when asked and when approved', function (Closure $change, string $message) {
    $swap = ($this->ask)('2026-12-09');
    $shiftId = $swap->shift_id;
    $swap->accept($this->selam, CarbonImmutable::now());
    $change->call($this);

    expect(fn () => $swap->approve($this->manager, CarbonImmutable::now()))->toThrow(ShiftRefused::class, $message)
        ->and($swap->refresh()->status)->toBe(SwapStatus::Accepted);
    $swap->withdraw();
    // One that moved was made again, and can be asked for as it is now.
    $shift = Shift::query()->find($shiftId);

    if ($shift !== null) {
        expect(fn () => ShiftSwap::ask($shift, $this->selam, null, null, CarbonImmutable::now()))->toThrow(ShiftRefused::class, $message);
    }
})->with([
    'the colleague is off' => [function () {
        StaffTimeOff::add($this->selam, CarbonImmutable::parse('2026-12-09'), CarbonImmutable::parse('2026-12-09'), null, $this->owner, CarbonImmutable::now(), LeaveKind::Sick);
    }, 'Selam has time off'],
    'the colleague works then' => [function () {
        Shift::setDay($this->selam, CarbonImmutable::parse('2026-12-09'), [['branch_id' => $this->main->id, 'starts_at' => '13:00', 'ends_at' => '20:00']], null, $this->owner, CarbonImmutable::now());
    }, 'Selam already works'],
    'the colleague left the branch' => [function () {
        $this->selam->assignToBranches($this->bole);
    }, 'Selam doesn\'t work at that branch'],
    'the colleague has another role' => [function () {
        $this->selam->update(['role' => StaffRole::Accountant]);
    }, 'same role'],
    'it started' => [function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-09 06:00', 'Africa/Addis_Ababa'));
    }, 'started, moved or gone'],
    'it moved' => [function () {
        StaffHour::setFor($this->hana, [['weekday' => 3, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '14:00']], $this->owner, CarbonImmutable::now());
    }, 'started, moved or gone'],
]);

it('ends by itself when the shift goes, leaving the shift free to ask again', function () {
    $swap = ($this->ask)('2026-12-08', '2026-12-10');
    expect(fn () => ($this->ask)('2026-12-08'))->toThrow(ShiftRefused::class, 'another swap');
    // Selam's shift is wanted too.
    expect(fn () => ShiftSwap::ask(($this->shiftOf)($this->selam, '2026-12-10'), $this->hana, null, null, CarbonImmutable::now()))->toThrow(ShiftRefused::class);

    ($this->shiftOf)($this->selam, '2026-12-10')->takeOff(null, $this->owner, CarbonImmutable::now());

    expect($swap->refresh()->statusOn(CarbonImmutable::now()))->toBe(SwapStatus::Lapsed)
        ->and(ShiftSwap::query()->open(CarbonImmutable::now())->count())->toBe(0)
        ->and(($this->ask)('2026-12-09')->statusOn(CarbonImmutable::now()))->toBe(SwapStatus::Asked);
});

it('is settled once, and an accepted one can still be given up', function () {
    $swap = ($this->ask)('2026-12-09');
    expect(fn () => $swap->approve($this->manager, CarbonImmutable::now()))->toThrow(ShiftRefused::class);

    $swap->accept($this->selam, CarbonImmutable::now());
    $stale = ShiftSwap::query()->findOrFail($swap->id);
    Notification::fake();
    $swap->withdraw();

    expect(swapNews($this->selam))->toBe(['Selam staff_swap_withdrawn'])
        ->and(fn () => $stale->approve($this->manager, CarbonImmutable::now()))->toThrow(ShiftRefused::class)
        ->and(($this->rota)())->toBe($this->asBefore);
});

it('is answered only by the colleague, then by who manages them both', function () {
    $other = ($this->works)('Liya', StaffRole::Receptionist, [$this->main]);
    $elsewhere = ($this->works)('Dawit', StaffRole::Manager, [$this->bole]);
    Sanctum::actingAs($this->hana->user);

    $this->getJson(($this->to)('shifts.colleagues', shift: ($this->shiftOf)($this->hana, '2026-12-08')->id))->assertOk()
        ->assertJsonPath('data.*.name', ['Liya', 'Selam'])
        ->assertJsonPath('data.1.can_take', true)
        // Every shift of hers but none that Hana works at already.
        ->assertJsonPath('data.1.exchanges.0.starts_at', '2026-12-08T14:00:00+03:00');
    $this->postJson(($this->to)('shift-swaps.store'), ['shift_id' => ($this->shiftOf)($this->selam, '2026-12-08')->id, 'colleague_staff_id' => $this->hana->id])->assertForbidden();
    $id = $this->postJson(($this->to)('shift-swaps.store'), ['shift_id' => ($this->shiftOf)($this->hana, '2026-12-09')->id, 'colleague_staff_id' => $this->selam->id])->assertCreated()->assertJsonPath('data.can_accept', false)->json('data.id');
    $this->postJson(($this->to)('shift-swaps.accept', shift_swap: $id))->assertForbidden();

    foreach ([$other, $elsewhere, $this->manager] as $staff) {
        Sanctum::actingAs($staff->user);
        $this->getJson(($this->to)('shift-swaps.index'))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(($this->to)('shift-swaps.accept', shift_swap: $id))->assertForbidden();
    }

    Sanctum::actingAs($this->selam->user);
    $this->getJson(($this->to)('shift-swaps.index', waiting: 1))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.can_accept', true);
    $this->postJson(($this->to)('shift-swaps.accept', shift_swap: $id))->assertOk()->assertJsonPath('data.status', 'accepted');
    $this->postJson(($this->to)('shift-swaps.approve', shift_swap: $id))->assertForbidden();

    Sanctum::actingAs($elsewhere->user);
    $this->postJson(($this->to)('shift-swaps.approve', shift_swap: $id))->assertForbidden();

    Sanctum::actingAs($this->manager->user);
    $this->getJson(($this->to)('shift-swaps.index', waiting: 1))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.can_approve', true);
    $this->postJson(($this->to)('shift-swaps.approve', shift_swap: $id))->assertOk()->assertJsonPath('data.status', 'approved');

    Sanctum::actingAs($this->selam->user);
    $this->getJson(($this->to)('my-shifts.index'))->assertOk()->assertJsonPath('data.1.swapped_with', 'Hana');
});

it('goes from My shifts to Requests to the rota in the panel', function () {
    $asks = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    StaffHour::setFor($asks, [['weekday' => 3, 'branch_id' => $this->main->id, 'starts_at' => '14:00', 'ends_at' => '22:00']], $this->owner, CarbonImmutable::now());
    $shift = ($this->shiftOf)($asks, '2026-12-09');

    Livewire::test(MyShifts::class)
        ->callTableAction('swapShift', $shift, ['how' => 'take', 'colleague_staff_id' => $this->selam->id, 'note' => 'Exam'])
        ->assertHasNoTableActionErrors()
        ->assertSee('Swap waits for Selam')
        ->assertTableActionHidden('swapShift', $shift);

    $swap = ShiftSwap::query()->sole();
    $swap->accept($this->selam, CarbonImmutable::now());
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    expect(ShiftRequests::getNavigationBadge())->toBe('1');

    Livewire::test(ShiftRequests::class)->assertSeeLivewire(SwapsTable::class);
    Livewire::test(SwapsTable::class)
        ->assertCanSeeTableRecords([$swap])
        ->assertTableActionHidden('accept', $swap)
        ->mountTableAction('approve', $swap)
        ->assertMountedActionModalSee("instead of {$asks->user->name}")
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect(($this->shiftOf)($this->selam, '2026-12-09')?->swapped_with_staff_id)->toBe($asks->id);
    Livewire::test(WeeklyRota::class)->assertSeeHtml("Swapped with {$asks->user->name}");
});

it('offers a shift to everyone who could take it, and gives it to the first', function () {
    $liya = ($this->works)('Liya', StaffRole::Receptionist, [$this->main]);
    $busy = ($this->works)('Sara', StaffRole::Receptionist, [$this->main], [[3, '10:00', '18:00']]);
    $off = ($this->works)('Tigist', StaffRole::Receptionist, [$this->main]);
    StaffTimeOff::add($off, CarbonImmutable::parse('2026-12-09'), CarbonImmutable::parse('2026-12-09'), null, $this->owner, CarbonImmutable::now());
    $bole = ($this->works)('Dawit', StaffRole::Receptionist, [$this->bole]);
    Notification::fake();
    Sanctum::actingAs($this->hana->user);
    $body = ['shift_id' => ($this->shiftOf)($this->hana, '2026-12-09')->id, 'for_everyone' => true];
    $this->postJson(($this->to)('shift-swaps.store'), [...$body, 'colleague_staff_id' => $liya->id])->assertJsonValidationErrors(['colleague_staff_id']);
    $id = $this->postJson(($this->to)('shift-swaps.store'), $body)->assertCreated()->assertJsonPath('data.colleague', null)->json('data.id');

    expect(swapNews($this->hana, $this->selam, $liya, $busy, $off, $bole, $this->manager))->toBe(['Selam staff_shift_offered', 'Liya staff_shift_offered']);

    foreach ([[$liya, 1], [$busy, 0], [$off, 0], [$bole, 0], [$this->manager, 0]] as [$staff, $sees]) {
        Sanctum::actingAs($staff->user);
        $this->getJson(($this->to)('shift-swaps.index', waiting: 1))->assertOk()->assertJsonCount($sees, 'data');
    }

    Sanctum::actingAs($busy->user);
    $this->postJson(($this->to)('shift-swaps.accept', shift_swap: $id))->assertUnprocessable();
    Sanctum::actingAs($bole->user);
    $this->postJson(($this->to)('shift-swaps.accept', shift_swap: $id))->assertForbidden();

    // Both open it; Liya is first, and Hana is told who it was.
    $selams = ShiftSwap::query()->findOrFail($id);
    Notification::fake();
    Sanctum::actingAs($liya->user);
    $this->postJson(($this->to)('shift-swaps.accept', shift_swap: $id))->assertOk()->assertJsonPath('data.colleague.name', 'Liya');
    expect(Notification::sent($this->hana, ShiftSwapNews::class)->sole()->toArray($this->hana)['details']['colleague'])->toBe('Liya');
    expect(fn () => $selams->accept($this->selam, CarbonImmutable::now()))->toThrow(ShiftRefused::class);
    Sanctum::actingAs($this->selam->user);
    $this->getJson(($this->to)('shift-swaps.index'))->assertOk()->assertJsonCount(0, 'data');

    ShiftSwap::query()->findOrFail($id)->approve($this->manager, CarbonImmutable::now());
    expect(($this->rota)())->toContain('Wed 06 Liya')->not->toContain('Wed 06 Hana');
});

it('is taken from Requests in the panel, and not offered when nobody could take it', function () {
    StaffTimeOff::add($this->hana, CarbonImmutable::parse('2026-12-08'), CarbonImmutable::parse('2026-12-08'), null, $this->owner, CarbonImmutable::now());
    expect(fn () => ShiftSwap::offer(($this->shiftOf)($this->selam, '2026-12-08'), null, CarbonImmutable::now()))->toThrow(ShiftRefused::class, 'No colleague');
    $swap = ShiftSwap::offer(($this->shiftOf)($this->hana, '2026-12-09'), null, CarbonImmutable::now());
    $taker = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(SwapsTable::class)
        ->assertTableActionHidden('decline', $swap)
        ->callTableAction('accept', $swap)
        ->assertHasNoTableActionErrors();

    expect($swap->refresh()->colleague_staff_id)->toBe($taker->id)->and($swap->status)->toBe(SwapStatus::Accepted);
});
