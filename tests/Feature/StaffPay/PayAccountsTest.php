<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\PayAccount;
use App\Notifications\PayAccountToConfirm;
use App\Notifications\YourPayAccountChanged;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/*
 * The bank account staff are paid to (ADR 0086).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->owner->user->update(['name' => 'Selam Tesfaye']);
    $this->accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant, 'works_at_all_branches' => true]);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);

    $this->enter = fn (string $number = '1000 1234 5678 9', ?Staff $by = null, ?Staff $person = null, Bank $bank = Bank::Cbe): PayAccount => PayAccount::enter($person ?? $this->hana, $bank, null, 'Hana Girma', $number, $by ?? $this->hana);
    // Each of Hana's accounts, such as "in_use 6789".
    $this->accounts = fn (): array => PayAccount::query()->where('staff_id', $this->hana->id)->orderBy('status')->get()->map(fn (PayAccount $account): string => "{$account->status->value} {$account->last_four}")->all();
    $this->refusal = function (Closure $try): string {
        try {
            $try();
        } catch (PayRefused $refusal) {
            return $refusal->field;
        }

        return 'not refused';
    };
    $this->as = function (Staff $staff): string {
        Sanctum::actingAs($staff->user);

        return "/api/v1/organizations/{$this->gym->slug}";
    };
});

it('waits for an owner, and the one before stays in use until it is confirmed', function () {
    ($this->enter)()->confirm($this->owner);
    $new = ($this->enter)('0123456789012');
    expect(($this->accounts)())->toBe(['in_use 6789', 'waiting 9012']);

    $new->confirm($this->owner);
    expect(($this->accounts)())->toBe(['in_use 9012'])
        ->and($new->refresh()->number)->toBe('0123456789012')
        ->and($new->answered_by_staff_id)->toBe($this->owner->id);
});

it('is used at once when an owner enters it', function () {
    ($this->enter)()->confirm($this->owner);
    ($this->enter)('555555555');
    ($this->enter)('777777777', $this->owner);

    expect(($this->accounts)())->toBe(['in_use 7777']);
});

it('is refused with a reason that stays until another is entered', function () {
    ($this->enter)()->confirm($this->owner);
    $wrong = ($this->enter)('555555555');
    expect(($this->refusal)(fn () => $wrong->refuse($this->owner, ' ')))->toBe('reason');
    $wrong->refuse($this->owner, 'The name isn\'t yours');

    expect(($this->accounts)())->toBe(['in_use 6789', 'refused 5555'])
        ->and($wrong->refresh()->refuse_reason)->toBe('The name isn\'t yours');

    ($this->enter)('888888888');
    expect(($this->accounts)())->toBe(['in_use 6789', 'waiting 8888']);
});

it('never confirms one the owner didn\'t see', function () {
    $seen = ($this->enter)();
    ($this->enter)('999999999');

    expect(($this->refusal)(fn () => $seen->confirm($this->owner)))->toBe('account')
        ->and(($this->refusal)(fn () => $seen->refuse($this->owner, 'Wrong')))->toBe('account')
        ->and(($this->accounts)())->toBe(['waiting 9999']);

    $new = PayAccount::query()->sole();
    $new->confirm($this->owner);
    expect(($this->refusal)(fn () => $new->confirm($this->owner)))->toBe('account');
});

it('refuses a number, a name or a bank that can\'t be right', function (Closure $enter, string $field) {
    ($this->enter)()->confirm($this->owner);
    expect(($this->refusal)(fn () => $enter->call($this)))->toBe($field);
})->with([
    'too short' => [fn () => ($this->enter)('12345'), 'number'],
    'letters' => [fn () => ($this->enter)('ET123456789'), 'number'],
    'the same again' => [fn () => ($this->enter)('1000-1234-5678-9'), 'number'],
    'no name' => [fn () => PayAccount::enter($this->hana, Bank::Cbe, null, ' ', '123456789', $this->hana), 'holder_name'],
    'another bank without its name' => [fn () => PayAccount::enter($this->hana, Bank::Other, ' ', 'Hana', '123456789', $this->hana), 'other_bank'],
]);

it('keeps the number encrypted, and only its last digits in the money log', function () {
    ($this->enter)()->confirm($this->owner);
    ($this->enter)('0123456789012')->refuse($this->owner, 'Not hers');
    ($this->enter)('7777777777', $this->owner)->remove($this->owner);

    $records = ActivityRecord::query()->orderBy('id')->get();
    expect($records->map(MoneyLogText::of(...))->all())->toBe([
        'Hana Girma\'s account at Commercial Bank of Ethiopia ending 6789 waits to be confirmed',
        'Hana Girma\'s account at Commercial Bank of Ethiopia ending 6789 confirmed',
        'Hana Girma\'s account at Commercial Bank of Ethiopia ending 9012 waits to be confirmed (instead of the one ending 6789)',
        'Hana Girma\'s account at Commercial Bank of Ethiopia ending 9012 refused: Not hers',
        'Hana Girma is paid to Commercial Bank of Ethiopia, account ending 7777 (instead of the one ending 6789)',
        'Hana Girma\'s account at Commercial Bank of Ethiopia ending 7777 removed',
    ])->and($records->every(fn (ActivityRecord $record): bool => in_array($record->action, ActivityAction::aboutStaffPay(), true)))->toBeTrue();

    ($this->enter)('4444333322221111');
    expect((string) DB::table('pay_accounts')->value('number'))->not->toContain('4444333322221111')
        ->and(PayAccount::query()->sole()->toJson())->not->toContain('4444333322221111')
        ->and((string) DB::table('activity_records')->get()->toJson())->not->toContain('4444333322221111');
});

it('tells the owners once that one waits, and the person of what others did', function () {
    Notification::fake();
    ($this->enter)();
    Notification::assertSentTo($this->owner, PayAccountToConfirm::class);
    Notification::assertNotSentTo($this->hana, YourPayAccountChanged::class);

    ($this->enter)('999999999', $this->accountant);
    Notification::assertSentToTimes($this->owner, PayAccountToConfirm::class, 1);
    Notification::assertSentToTimes($this->hana, YourPayAccountChanged::class, 1);

    PayAccount::query()->sole()->confirm($this->owner);
    ($this->enter)('888888888', $this->owner)->remove($this->owner);

    $sent = Notification::sent($this->hana, YourPayAccountChanged::class);
    expect($sent->map(fn (YourPayAccountChanged $message): string => $message->databaseType($this->hana))->all())
        ->toBe(['staff_pay_account_entered', 'staff_pay_account_confirmed', 'staff_pay_account_set', 'staff_pay_account_removed'])
        ->and($sent->first()->toPush($this->hana, 'en')->body)->toContain('ending 9999')->not->toContain('99999');
});

it('lets everyone enter their own in the app, and owners confirm or refuse it', function () {
    $api = ($this->as)($this->hana);
    $this->putJson("{$api}/my-pay/account", ['bank' => 'awash', 'holder_name' => 'Hana Girma', 'number' => '0123 4567 8901', 'number_confirmation' => '0123 4567 8902'])
        ->assertUnprocessable()->assertJsonValidationErrors('number');
    $this->putJson("{$api}/my-pay/account", ['bank' => 'awash', 'holder_name' => 'Hana Girma', 'number' => '0123 4567 8901', 'number_confirmation' => '0123 4567 8901'])
        ->assertOk()->assertJsonPath('data.waiting.number', '012345678901')->assertJsonPath('data.in_use', null);
    $this->getJson("{$api}/pay-accounts")->assertForbidden();
    $id = PayAccount::query()->withoutGlobalScopes()->sole()->id;
    $this->postJson("{$api}/pay-accounts/{$id}/confirm")->assertForbidden();

    ($this->as)($this->accountant);
    $this->postJson("{$api}/pay-accounts/{$id}/confirm")->assertForbidden();

    ($this->as)($this->owner);
    $this->getJson("{$api}/pay-accounts")->assertOk()
        ->assertJsonPath('data.0.staff.name', 'Hana Girma')
        ->assertJsonPath('data.0.bank_name', 'Awash Bank')
        ->assertJsonPath('data.0.in_use', null);
    $this->postJson("{$api}/pay-accounts/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'in_use');
    $this->postJson("{$api}/pay-accounts/{$id}/refuse", ['reason' => 'No'])->assertUnprocessable();
    $this->getJson("{$api}/my-pay/account")->assertOk()->assertJsonPath('data.in_use', null)->assertJsonPath('banks.0.value', 'cbe');

    ($this->as)($this->hana);
    $this->getJson("{$api}/my-pay/account")->assertOk()->assertJsonPath('data.in_use.number', '012345678901');
    $this->deleteJson("{$api}/my-pay/account")->assertNoContent();
    $this->deleteJson("{$api}/my-pay/account")->assertNotFound();
});

it('is erased with a closed gym', function () {
    ($this->enter)();
    $this->gym->close(User::factory()->create(['is_platform_admin' => true]), 'Closing');
    $this->travelTo(CarbonImmutable::now()->addDays(Organization::DAYS_UNTIL_ERASED + 1));
    $this->artisan('gyms:erase-closed')->assertSuccessful();

    expect(DB::table('pay_accounts')->count())->toBe(0);
});
