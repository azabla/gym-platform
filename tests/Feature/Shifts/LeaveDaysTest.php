<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Models\LeaveDay;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerTimeOff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/*
 * The kinds of time off and the days of leave they take (ADR 0085).
 */

beforeEach(function () {
    Notification::fake();
    // Monday noon.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->window = fn (int $weekday, string $from, string $until): array => ['weekday' => $weekday, 'branch_id' => $this->main->id, 'starts_at' => $from, 'ends_at' => $until];
    $this->setWeek = fn (array ...$windows) => StaffHour::setFor($this->hana, $windows, $this->owner, CarbonImmutable::now());
    $this->give = fn (string $from, string $until, LeaveKind $kind = LeaveKind::Annual): StaffTimeOff => StaffTimeOff::add($this->hana, CarbonImmutable::parse($from), CarbonImmutable::parse($until), null, $this->owner, CarbonImmutable::now(), $kind);
    // The days counted, such as "2026-12-09 annual 480".
    $this->leaveOf = fn (Staff $staff): array => LeaveDay::query()->where('staff_id', $staff->id)->orderBy('day')->get()
        ->map(fn (LeaveDay $leave): string => "{$leave->day->toDateString()} {$leave->kind->value} {$leave->minutes}")->all();
});

it('counts the days they would have worked, with their hours, and gives them back when the time off is removed', function () {
    ($this->setWeek)(($this->window)(1, '06:00', '14:00'), ($this->window)(3, '22:00', '06:00'), ($this->window)(5, '08:00', '10:00'), ($this->window)(5, '12:00', '15:00'));
    BranchClosure::factory()->for($this->main)->create(['starts_on' => '2026-12-14', 'ends_on' => '2026-12-14', 'opens_at' => null, 'closes_at' => null]);

    $timeOff = ($this->give)('2026-12-08', '2026-12-16');

    expect(($this->leaveOf)($this->hana))->toBe(['2026-12-09 annual 480', '2026-12-11 annual 300', '2026-12-16 annual 480']);

    // A later change of the week doesn't change what was taken.
    ($this->setWeek)();
    expect(LeaveDay::query()->count())->toBe(3);

    $timeOff->remove($this->owner, CarbonImmutable::now());
    expect(LeaveDay::query()->count())->toBe(0);
});

it('counts a day changed by hand as it was set, and every day but Sunday for someone with no week', function () {
    ($this->setWeek)(($this->window)(3, '06:00', '14:00'), ($this->window)(4, '06:00', '14:00'));
    $set = fn (string $day, array $hours) => Shift::setDay($this->hana, CarbonImmutable::parse($day), $hours, null, $this->owner, CarbonImmutable::now());
    $set('2026-12-09', []);
    $set('2026-12-11', [['branch_id' => $this->main->id, 'starts_at' => '10:00', 'ends_at' => '12:00']]);
    ($this->give)('2026-12-09', '2026-12-12');

    $selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    StaffTimeOff::add($selam, CarbonImmutable::parse('2026-12-12'), CarbonImmutable::parse('2026-12-14'), null, $this->owner, CarbonImmutable::now(), LeaveKind::Sick);

    expect(($this->leaveOf)($this->hana))->toBe(['2026-12-10 annual 480', '2026-12-11 annual 120'])
        ->and(($this->leaveOf)($selam))->toBe(['2026-12-12 sick 0', '2026-12-14 sick 0']);
});

it('counts a day once when two cover it, as the one given last says', function () {
    ($this->setWeek)(($this->window)(3, '06:00', '14:00'), ($this->window)(4, '06:00', '14:00'));
    ($this->give)('2026-12-09', '2026-12-10');
    $sick = ($this->give)('2026-12-10', '2026-12-10', LeaveKind::Sick);

    expect(($this->leaveOf)($this->hana))->toBe(['2026-12-09 annual 480', '2026-12-10 sick 480']);

    $sick->remove($this->owner, CarbonImmutable::now());

    expect(($this->leaveOf)($this->hana))->toBe(['2026-12-09 annual 480', '2026-12-10 annual 480']);
});

it('counts trainers\' time off from their Trainer hours', function () {
    $trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    TrainerHour::setFor($trainer, [($this->window)(3, '07:00', '09:00')]);

    $timeOff = TrainerTimeOff::add($trainer, CarbonImmutable::parse('2026-12-08'), CarbonImmutable::parse('2026-12-10'), null, $this->owner, CarbonImmutable::now(), LeaveKind::Unpaid);
    expect(($this->leaveOf)($trainer))->toBe(['2026-12-09 unpaid 120']);

    $timeOff->remove();
    expect(LeaveDay::query()->count())->toBe(0);
});

it('takes no more than a year at once', function () {
    expect(fn () => ($this->give)('2026-12-08', '2027-12-09'))->toThrow(ShiftRefused::class, 'Time off can last up to 366 days. Add the rest after it.');
    ($this->give)('2026-12-08', '2027-12-08');
});
