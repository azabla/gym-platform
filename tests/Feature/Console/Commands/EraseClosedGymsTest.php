<?php

declare(strict_types=1);

use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Receipts\ExpenseReceipt;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Exceptions\GymSuspensionRefused;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Notifications\GymClosed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Africa/Addis_Ababa'));
    $this->admin = User::factory()->create();
    $this->admin->makePlatformAdmin();

    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $branch = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->member = Member::factory()->for($branch, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '+251911223344', 'email' => 'hana@example.com']);
    $this->memberUser = User::factory()->withPhone('+251911223344')->create(['name' => 'Hana Girma']);
    $membership = Membership::sell($this->member, Plan::factory()->for($this->gym)->create(['price' => Money::of('3,000')]), CarbonImmutable::parse('2026-11-01'), $this->owner);
    $this->payment = Payment::receive($membership, Money::of('3,000'), PaymentMethod::Cash, null, $branch, CarbonImmutable::parse('2026-11-01'), $this->owner);
    $this->expense = Expense::factory()->for($this->gym)->create(['payee' => 'Landlord Abebe', 'note' => 'Rent']);
    Lead::factory()->for($this->gym)->create(['full_name' => 'Dawit Alemu', 'phone' => '+251922000111']);

    // The owner also works at another gym, so their account stays.
    $this->elsewhere = Organization::factory()->create();
    actingAsOrganization($this->elsewhere);
    Staff::factory()->for($this->elsewhere)->create(['user_id' => $this->owner->user_id]);
    actingAsOrganization($this->gym);
    $this->onlyHere = Staff::factory()->for($this->gym)->create();

    $this->gym->close($this->admin, 'Owner sold the gym.');
});

it('reminds the owners once, a week before the data is erased', function () {
    // Erased on 8 February, 90 days after closing: nothing on 31 January, the reminder on 1 February.
    $this->travelTo(CarbonImmutable::parse('2027-01-31 10:00', 'Africa/Addis_Ababa'));
    $this->artisan('gyms:erase-closed')->assertSuccessful();

    Notification::assertNotSentTo($this->owner, GymClosed::class, fn (GymClosed $message): bool => $message->databaseType($this->owner) === 'staff_gym_erased_soon');

    $this->travelTo(CarbonImmutable::parse('2027-02-01 10:00', 'Africa/Addis_Ababa'));
    $this->artisan('gyms:erase-closed')->assertSuccessful();
    $this->artisan('gyms:erase-closed')->assertSuccessful();

    Notification::assertSentToTimes($this->owner, GymClosed::class, 2);
    expect($this->gym->refresh()->isErased())->toBeFalse();
});

it('forgets the gym\'s people on the day and keeps the money, with no one named', function () {
    app(ExpenseReceipt::class)->attach($this->expense, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    $receipt = (string) $this->expense->receipt_path;

    $this->travelTo(CarbonImmutable::parse('2027-02-08 03:00', 'Africa/Addis_Ababa'));
    $this->artisan('gyms:erase-closed')->assertSuccessful();

    Storage::disk('local')->assertMissing($receipt);

    $this->gym->refresh();
    $member = DB::table('members')->where('id', $this->member->id)->first();

    expect($this->gym->isErased())->toBeTrue()
        ->and($member->full_name)->toBe('Erased member')
        ->and($member->email)->toBeNull()
        ->and($member->phone)->toBe("erased:{$this->member->id}")
        ->and($member->deleted_at)->not->toBeNull()
        ->and(ActivityRecord::query()->acrossOrganizations()->where('organization_id', $this->gym->id)->count())->toBe(0)
        ->and(DB::table('payments')->where('id', $this->payment->id)->value('amount_minor'))->toBe(300000)
        ->and(DB::table('expenses')->where('id', $this->expense->id)->value('payee'))->toBeNull()
        ->and(DB::table('leads')->where('organization_id', $this->gym->id)->exists())->toBeFalse()
        ->and(DB::table('staff')->where('organization_id', $this->gym->id)->whereNull('deleted_at')->count())->toBe(0);

    expect($this->memberUser->refresh()->name)->toBe('Erased')
        ->and($this->memberUser->phone)->toBeNull()
        ->and($this->onlyHere->user->refresh()->name)->toBe('Erased')
        ->and($this->owner->user->refresh()->name)->not->toBe('Erased');

    expect(fn () => $this->gym->reopen($this->admin))->toThrow(GymSuspensionRefused::class, 'erased');
});

it('still refuses to change or delete the money log of a gym not erased', function () {
    expect(fn () => DB::table('activity_records')->where('organization_id', $this->gym->id)->delete())->toThrow(Exception::class, 'never changed or deleted');
});
