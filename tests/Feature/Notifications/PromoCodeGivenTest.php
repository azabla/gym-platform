<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Notifications\Models\PushToken;
use App\Domains\Notifications\Sms\SmsSender;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->pushes = fakePushes();
    $this->texts = new class implements SmsSender
    {
        /** @var list<array{string, string}> */
        public array $sent = [];

        public function send(PhoneNumber $to, string $message): void
        {
            $this->sent[] = [$to->e164, $message];
        }
    };
    app()->instance(SmsSender::class, $this->texts);

    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $main = Branch::factory()->for($this->gym)->create();
    $this->manager = Staff::factory()->for($this->gym)->create();
    $this->tigist = Member::factory()->for($main, 'homeBranch')->create(['phone' => '0922 34 56 78']);
    $this->abebe = Member::factory()->for($main, 'homeBranch')->create(['phone' => '0933 11 22 33']);

    $tigistsPhone = User::factory()->withPhone('0922 34 56 78')->create()->createToken('Tigist\'s phone');
    PushToken::register($tigistsPhone->accessToken->tokenable_id, $tigistsPhone->accessToken->id, 'tigists-fcm-token', null);
});

it('tells the member their code in the inbox and by push, with no SMS when they have the app', function () {
    $code = PromoCode::giveTo($this->tigist, '20%', $this->manager, CarbonImmutable::parse('2026-12-01'));

    $message = $this->tigist->notifications()->sole();
    expect($message->type)->toBe('promo_code_given')
        ->and($message->data['data'])->toEqualCanonicalizing(['promo_code_id' => (string) $code->id, 'code' => $code->code])
        ->and($this->texts->sent)->toBe([]);

    [, $push] = $this->pushes->sent[0];
    expect($push->title)->toBe('A promo code for you')
        ->and($push->body)->toBe("Demo Gym gave you a promo code: {$code->code} takes 20% off. Use it in the app or at the desk by 31 December 2026.");
});

it('sends the code by SMS to a member with no phone signed in to the app', function () {
    $code = PromoCode::giveTo($this->abebe, '500', $this->manager, CarbonImmutable::parse('2026-12-01'), endsOn: CarbonImmutable::parse('2026-12-15'));

    expect($this->abebe->notifications()->count())->toBe(1)
        ->and($this->texts->sent)->toHaveCount(1);
    [$to, $text] = $this->texts->sent[0];
    expect($to)->toBe('+251933112233')
        ->and($text)->toContain("Demo Gym: your promo code {$code->code} takes 500.00 ETB off. Use it by");
});
