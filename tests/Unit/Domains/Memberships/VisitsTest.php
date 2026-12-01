<?php

declare(strict_types=1);

use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Visits\VisitDays;
use App\Domains\Memberships\Visits\Visits;
use Carbon\CarbonImmutable;

/**
 * A source giving fixed days for membership 1.
 *
 * @param  list<string>  $used
 * @param  list<string>  $held
 */
function fixedVisitDays(array $used, array $held = []): VisitDays
{
    return new class($used, $held) implements VisitDays
    {
        /**
         * @param  list<string>  $used
         * @param  list<string>  $held
         */
        public function __construct(private array $used, private array $held) {}

        public function usedDays(string $timezone, array $membershipIds): array
        {
            return [1 => $this->used];
        }

        public function heldDays(string $timezone, array $membershipIds): array
        {
            return [1 => $this->held];
        }
    };
}

beforeEach(function () {
    $this->pack = (new Membership)->forceFill(['id' => 1, 'visit_limit' => 5]);
});

it('counts a day used by two sources once, and leaves used days out of the held ones', function () {
    $visits = new Visits([
        fixedVisitDays(['2026-12-01', '2026-12-02']),
        fixedVisitDays(['2026-12-02'], ['2026-12-02', '2026-12-05', '2026-12-05']),
    ]);

    expect($visits->usedOn('Africa/Addis_Ababa', $this->pack))->toBe([1 => 2])
        ->and($visits->heldOn('Africa/Addis_Ababa', $this->pack))->toBe([1 => 1])
        ->and($visits->freeOn('Africa/Addis_Ababa', $this->pack))->toBe([1 => 2])
        ->and($visits->heldDaysFor($this->pack, 'Africa/Addis_Ababa'))->toBe(['2026-12-05'])
        ->and($visits->usedOnDay($this->pack, CarbonImmutable::parse('2026-12-02'), 'Africa/Addis_Ababa'))->toBeTrue()
        ->and($visits->heldForDay($this->pack, CarbonImmutable::parse('2026-12-05'), 'Africa/Addis_Ababa'))->toBeTrue();
});

it('has nothing free to count on a membership without a visit limit', function () {
    $visits = new Visits([fixedVisitDays(['2026-12-01'])]);

    expect($visits->freeOn('Africa/Addis_Ababa', $this->pack->forceFill(['visit_limit' => null])))->toBe([1 => null]);
});
