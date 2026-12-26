<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Policies\PayPolicy;
use App\Domains\Shared\Dates\ReadableDate;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PayTermsFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * What a staff member is paid from a day on (ADR 0080): a monthly salary, an
 * hourly rate or their sessions only, and whether income tax and pension are
 * taken from it. A month has one: a change starts on the 1st, and only
 * someone's first may start partway. Past months keep what they had, and
 * every change is in the money log.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $staff_id
 * @property CarbonImmutable $month
 * @property CarbonImmutable $starts_on
 * @property PayBasis $basis
 * @property Money|null $amount
 * @property bool $takes_tax
 * @property bool $takes_pension
 * @property int $set_by_staff_id
 * @property-read Staff $staff
 */
#[UseFactory(PayTermsFactory::class)]
#[UsePolicy(PayPolicy::class)]
class PayTerms extends Model
{
    /** @use HasFactory<PayTermsFactory> */
    use BelongsToOrganization, HasFactory;

    /** How many months ahead a change may be set. */
    public const MOST_MONTHS_AHEAD = 12;

    protected $table = 'pay_terms';

    /**
     * Set what the person is paid from a day on, from the start of last month
     * at the earliest. Setting it again for the same month replaces it; what
     * is set for later months stays.
     *
     * @throws PayRefused when the day or the amount isn't allowed
     */
    public static function setFor(Staff $person, PayBasis $basis, ?Money $amount, CarbonImmutable $startsOn, bool $takesTax, bool $takesPension, Staff $by): self
    {
        if ($person->trashed()) {
            throw PayRefused::staffArchived();
        }

        if (! app(Packages::class)->includes(Feature::StaffPay)) {
            throw PayRefused::notInPackage();
        }

        if ($basis === PayBasis::Hourly && ! app(Packages::class)->includes(Feature::Shifts)) {
            throw PayRefused::noHoursWithoutShifts();
        }

        if ($basis->hasAmount() && ($amount === null || ! $amount->isPositive())) {
            throw PayRefused::amountNeeded();
        }

        self::refuseAnOutOfRangeStart($person, $startsOn);

        return DB::transaction(function () use ($person, $basis, $amount, $startsOn, $takesTax, $takesPension, $by): self {
            // One change at a time for a person.
            Staff::query()->whereKey($person->id)->lockForUpdate()->first();

            $month = $startsOn->startOfMonth();
            $before = self::query()->where('staff_id', $person->id)->where('month', '<', $month->toDateString())->orderByDesc('month')->first();
            $terms = self::query()->where('staff_id', $person->id)->where('month', $month->toDateString())->first();
            $wasPaidBefore = $before !== null && $before->basis !== PayBasis::None;

            if ($wasPaidBefore && ! $startsOn->equalTo($month)) {
                throw PayRefused::changesOnTheFirst();
            }

            if ($basis === PayBasis::None && ! $wasPaidBefore && $terms === null) {
                throw PayRefused::notPaidHereYet();
            }

            $next = self::query()->where('staff_id', $person->id)->where('month', '>', $month->toDateString())->orderBy('month')->first();

            if (MonthPay::anyApproved($person->id, $month, $next?->month)) {
                throw PayRefused::monthsApproved();
            }

            // A copy, as a model keeps the money it was asked for and would save it again.
            $was = $terms === null ? $before : clone $terms;

            $terms ??= new self;
            $terms->forceFill([
                'organization_id' => $person->organization_id,
                'staff_id' => $person->id,
                'month' => $month,
                'starts_on' => $startsOn,
                'basis' => $basis,
                'amount_minor' => $basis->hasAmount() ? $amount?->minor : null,
                'currency' => $basis->hasAmount() ? $amount?->currency->value : null,
                'takes_tax' => $takesTax,
                'takes_pension' => $takesPension,
                'set_by_staff_id' => $by->id,
            ])->save();

            Activity::record(ActivityAction::PayTermsSet, $person, $by, null, [
                'person' => $person->user->name,
                'basis' => $basis->value,
                'amount' => $terms->amount,
                'was_basis' => $was?->basis->value,
                'was_amount' => $was?->amount,
                'starts_on' => $startsOn,
            ]);

            return $terms;
        });
    }

    /**
     * What each person is paid in the month, by staff id: those paid here at
     * all, and only the people given, when any are.
     *
     * @param  list<int>|null  $staffIds
     * @return array<int, self>
     */
    public static function inMonth(CarbonImmutable $month, ?array $staffIds = null): array
    {
        $terms = [];

        $rows = self::query()
            ->where('month', '<=', $month->startOfMonth()->toDateString())
            ->when($staffIds !== null, fn (Builder $query) => $query->whereIn('staff_id', $staffIds))
            ->selectRaw('DISTINCT ON (staff_id) *')
            ->orderBy('staff_id')
            ->orderByDesc('month')
            ->get();

        foreach ($rows as $row) {
            if ($row->basis !== PayBasis::None) {
                $terms[$row->staff_id] = $row;
            }
        }

        return $terms;
    }

    /**
     * The earliest day pay may start: the first of last month, so the month
     * just ended can still be paid.
     */
    public static function earliestStart(Organization $gym): CarbonImmutable
    {
        return $gym->today()->startOfMonth()->subMonth();
    }

    public static function latestStart(Organization $gym): CarbonImmutable
    {
        return $gym->today()->startOfMonth()->addMonths(self::MOST_MONTHS_AHEAD);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    private static function refuseAnOutOfRangeStart(Staff $person, CarbonImmutable $startsOn): void
    {
        $gym = Organization::query()->findOrFail($person->organization_id);
        $earliest = self::earliestStart($gym);
        $latest = self::latestStart($gym);

        if ($startsOn->lessThan($earliest)) {
            throw PayRefused::startsTooEarly(ReadableDate::short($earliest, app()->getLocale()));
        }

        if ($startsOn->greaterThan($latest)) {
            throw PayRefused::startsTooLate(ReadableDate::short($latest, app()->getLocale()));
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'month' => 'immutable_date',
            'starts_on' => 'immutable_date',
            'basis' => PayBasis::class,
            'amount' => AsMoney::class.':amount_minor,currency',
            'takes_tax' => 'boolean',
            'takes_pension' => 'boolean',
            'set_by_staff_id' => 'integer',
        ];
    }
}
