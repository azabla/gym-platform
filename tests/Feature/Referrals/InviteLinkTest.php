<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym']);
    $this->inTheGym = fn (Closure $do): mixed => app(CurrentOrganization::class)->run($this->gym, $do);
    $this->hana = ($this->inTheGym)(fn (): Member => Member::factory()->for(Branch::factory()->for($this->gym), 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '+251911000011']));
    $this->terms = fn (?string $reward, ?string $welcome) => ($this->inTheGym)(fn () => ReferralTerms::of($this->gym)->set($reward, $welcome));
    $this->signUp = fn (array $answers): TestResponse => $this->post(route('join.store', 'demo-gym'), ['full_name' => 'Dawit Alemu', 'phone' => '0922 11 22 33', 'agree' => '1', ...$answers]);
    $this->leads = fn (): array => Lead::query()->acrossOrganizations()->orderBy('id')->get()->all();
});

it('says a member invited them, without naming the member, and records who sent them', function () {
    ($this->terms)('300', '10%');
    $link = route('join', ['gym' => 'demo-gym', 'ref' => $this->hana->referral_code]);

    $this->get($link)
        ->assertOk()
        ->assertSee('A member of Demo Gym invited you.')
        ->assertSee('You get 10% off a membership once the gym registers you.')
        ->assertDontSee('Hana')
        ->assertSee(e(route('join', ['gym' => 'demo-gym', 'lang' => 'am', 'ref' => $this->hana->referral_code])), false);

    ($this->signUp)(['ref' => strtolower($this->hana->referral_code)])->assertSessionHas('signed_up', true);
    expect(($this->leads)()[0]->referred_by_member_id)->toBe($this->hana->id);
});

it('keeps the code when an answer is wrong, for the form to send again', function () {
    ($this->signUp)(['ref' => $this->hana->referral_code, 'phone' => '123'])
        ->assertRedirect(route('join', ['gym' => 'demo-gym', 'lang' => 'en', 'ref' => $this->hana->referral_code]))
        ->assertSessionHasErrors('phone');
});

it('asks for a code only while the gym gives something, and records a shared link all the same', function () {
    $this->get(route('join', 'demo-gym'))->assertDontSee('Invite code');
    ($this->signUp)(['ref' => $this->hana->referral_code]);
    expect(($this->leads)()[0]->referred_by_member_id)->toBe($this->hana->id);

    $this->flushSession();
    ($this->terms)('300', null);
    $this->get(route('join', 'demo-gym'))->assertSee('Invite code')->assertDontSee('invited you');
});

it('takes the sign-up all the same with a code that is wrong or can\'t be used', function (Closure $answers) {
    ($this->terms)('300', '10%');

    ($this->signUp)($answers->call($this))->assertSessionHas('signed_up', true)->assertSessionHasNoErrors();
    expect(($this->leads)())->toHaveCount(1)
        ->and(($this->leads)()[0]->referred_by_member_id)->toBeNull();
})->with([
    'nobody\'s code' => [fn (): array => ['ref' => 'ZZZZZZ']],
    'not text' => [fn (): array => ['ref' => ['a' => 'b']]],
    'their own code' => [fn (): array => ['ref' => $this->hana->referral_code, 'phone' => '0911000011']],
    'another gym\'s code' => [function (): array {
        $other = Organization::factory()->create();

        return ['ref' => app(CurrentOrganization::class)->run($other, fn (): ?string => Member::factory()->for(Branch::factory()->for($other), 'homeBranch')->create()->referral_code)];
    }],
]);

it('gives the member their code, link, what each side gets and how their friends went, without names', function () {
    actingAsOrganization($this->gym);
    actingAsMember($this->hana);
    $url = route('api.v1.me.gyms.referrals.show', ['organization' => 'demo-gym']);

    $this->getJson($url)->assertOk()->assertExactJson(['data' => [
        'on' => false,
        'code' => $this->hana->referral_code,
        'link' => route('join', ['gym' => 'demo-gym', 'ref' => $this->hana->referral_code]),
        'you_get' => null,
        'friend_gets' => null,
        'friends' => ['sent' => 0, 'joined' => 0, 'rewarded' => 0],
    ]]);

    ReferralTerms::of($this->gym)->set('300', '10%');
    $friend = Member::factory()->for($this->hana->homeBranch, 'homeBranch')->create(['full_name' => 'Dawit Alemu']);
    Referrals::recordFor($friend, $this->hana);
    Membership::sell($friend, Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500')]), $this->gym->today(), Staff::factory()->for($this->gym)->create());

    $this->getJson($url)
        ->assertJsonPath('data.on', true)
        ->assertJsonPath('data.you_get', ['discount' => '300', 'days' => 90])
        ->assertJsonPath('data.friend_gets', ['discount' => '10%', 'days' => 30])
        ->assertJsonPath('data.friends', ['sent' => 1, 'joined' => 1, 'rewarded' => 0])
        ->assertDontSee('Dawit');
});
