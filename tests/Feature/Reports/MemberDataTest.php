<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Members\Models\Member;
use App\Domains\Members\Photos\MemberPhoto;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Reports\MemberData;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create(['name' => 'Main Branch']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->member = Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '+251911223344', 'email' => 'hana@example.com']);
});

it('puts everything the gym holds about the member in one ZIP, with a note in their language', function () {
    $membership = Membership::sell($this->member, Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('3,000')]), CarbonImmutable::parse('2026-11-01'), $this->owner);
    Payment::receive($membership, Money::of('3,000'), PaymentMethod::Cash, null, $this->branch, CarbonImmutable::parse('2026-11-01'), $this->owner);
    Invoice::raise($this->owner, $this->member, $this->branch, [['description' => 'Towel', 'quantity' => 2, 'unit_price' => Money::of('50')]], note: 'Two towels lost');
    PaymentAgreement::factory()->about($membership)->withParts(['2026-11-01' => '1000', '2026-11-20' => '2000'])->create(['agreed_on' => '2026-11-01', 'note' => 'After payday']);
    CheckIn::factory()->for($this->member)->for($this->branch)->create(['checked_in_at' => CarbonImmutable::parse('2026-11-20 07:15', 'Africa/Addis_Ababa')->utc()]);
    DB::table('notifications')->insert([
        'id' => (string) Str::uuid(), 'type' => 'payment_succeeded', 'notifiable_type' => 'member', 'notifiable_id' => $this->member->id,
        'data' => json_encode(['details' => ['amount' => '3,000.00 ETB', 'plan' => 'Monthly', 'gym' => 'Demo Gym'], 'data' => []]), 'created_at' => now(),
    ]);
    app(MemberPhoto::class)->store($this->member, UploadedFile::fake()->image('me.jpg', 400, 400)->getContent());
    Measurement::record($this->member, CarbonImmutable::parse('2026-11-27'), ['weight' => 82.46, 'waist' => 91], $this->owner, 'Before breakfast');
    ProgressGoal::set($this->member, Measure::Weight, 75, CarbonImmutable::parse('2027-03-01'), $this->owner);
    $this->member->update(['message_language' => 'am']);

    $export = new MemberData($this->member->refresh(), $this->gym);
    $zip = new ZipArchive;
    $zip->open($export->write());

    expect($export->filename())->toBe('demo-gym-member-hana-girma-2026-11-28.zip')
        ->and($zip->getFromName('README.txt'))->toContain('ስለእርስዎ')
        ->and($zip->getFromName('details.csv'))->toContain('"Hana Girma",+251911223344,hana@example.com')
        ->and($zip->getFromName('memberships.csv'))->toContain('Monthly,2026-11-01')
        ->and($zip->getFromName('payments.csv'))->toContain('3000.00,ETB,Cash,"Main Branch"')
        ->and($zip->getFromName('invoices.csv'))->toContain('INV-1,2026-11-28,,"2 x Towel at 50.00",100.00,ETB,"Two towels lost"')
        ->and($zip->getFromName('agreed-parts.csv'))->toContain('Monthly,2026-11-01,2,2026-11-20,2000.00,ETB,"After payday",')
        ->and($zip->getFromName('visits.csv'))->toContain('"2026-11-20 07:15","Main Branch","Let in"')
        ->and($zip->getFromName('measurements.csv'))->toContain('2026-11-27,82.5,,,,91,,,,,,"Before breakfast"')
        ->and($zip->getFromName('goals.csv'))->toContain('Weight,"82.5 kg","75.0 kg",2027-03-01,Active')
        ->and($zip->getFromName('messages.csv'))->toContain('3,000.00 ETB')
        ->and($zip->getFromName('photo.jpg'))->not->toBeFalse();
});

it('logs each copy taken, by staff or by the member', function () {
    $this->member->logDataCopy($this->owner);
    $this->member->logDataCopy(null);

    $entries = ActivityRecord::query()->where('action', ActivityAction::MemberDataCopied)->orderBy('id')->get();

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->staff_id)->toBe($this->owner->id)
        ->and($entries[1]->details['by_member'])->toBeTrue();
});
