<?php

declare(strict_types=1);

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = actingAsStaff($this->gym, StaffRole::Owner);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->invoice = Invoice::raise($this->owner, $this->hana, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
});

it('names a member in a line while keeping only who they are, in the panel, the report and the API', function () {
    $record = ActivityRecord::query()->where('action', ActivityAction::InvoiceRaised)->sole();

    expect(DB::table('activity_records')->value('details'))->not->toContain('Hana')
        ->and($record->member_id)->toBe($this->hana->id)
        ->and(MoneyLogText::of($record))->toContain('Hana Girma');

    $this->getJson('/api/v1/organizations/demo-gym/money-log')
        ->assertOk()
        ->assertJsonPath('data.0.details.member', 'Hana Girma');
});

it('no longer names a member once they are erased', function () {
    DB::table('members')->where('id', $this->hana->id)->update(['erase_requested_at' => CarbonImmutable::now()->subDays(31), 'erase_on' => $this->gym->today()->toDateString()]);

    $this->artisan('members:erase-due')->assertSuccessful();

    expect(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::InvoiceRaised)->sole()))
        ->toContain('Erased member')
        ->not->toContain('Hana');
});

it('refuses to log a member by name', function () {
    Activity::record(ActivityAction::InvoiceRaised, $this->invoice, $this->owner, $this->main->id, ['member' => 'Hana Girma']);
})->throws(InvalidArgumentException::class);

it('points the entries written before at their member, takes out the name, and locks the log again', function () {
    $migration = require database_path('migrations/2026_12_31_200000_point_the_money_log_at_members.php');
    $migration->down();
    $old = fn (array $details): int => DB::table('activity_records')->insertGetId([
        'organization_id' => $this->gym->id, 'action' => 'invoice_raised', 'subject_type' => 'invoice', 'subject_id' => $this->invoice->id,
        'details' => json_encode($details), 'occurred_at' => CarbonImmutable::now(),
    ]);
    $named = $old(['member' => 'Hana Girma', 'invoice' => 'INV-1', 'lines' => 1]);
    $untouched = $old(['invoice' => 'INV-1', 'reason' => 'Raised twice']);

    $migration->up();

    $records = ActivityRecord::query()->whereKey([$named, $untouched])->get()->keyBy('id');
    expect($records[$named]->member_id)->toBe($this->hana->id)
        ->and($records[$named]->details)->toEqualCanonicalizing(['invoice' => 'INV-1', 'lines' => 1])
        ->and($records[$untouched]->details)->toEqualCanonicalizing(['invoice' => 'INV-1', 'reason' => 'Raised twice'])
        ->and(fn () => DB::table('activity_records')->where('id', $named)->update(['flagged' => true]))->toThrow(QueryException::class);
});
