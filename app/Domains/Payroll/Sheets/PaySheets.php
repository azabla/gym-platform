<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Sheets;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Pay\PersonHours;
use App\Domains\Organizations\Pay\SessionEarnings;
use App\Domains\Organizations\Pay\WorkedHours;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\MonthPayLine;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\Statutory\IncomeTax;
use App\Domains\Payroll\Statutory\Pension;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out what everyone's pay for a month comes to (ADR 0080). Ask for a
 * whole month at once, so its hours and sessions are looked up once.
 *
 * A salary is counted in proportion to the days the person was here; an hour
 * of it is worth its share of the hours on their rota that month.
 */
final class PaySheets
{
    public function __construct(private WorkedHours $workedHours, private SessionEarnings $sessionEarnings) {}

    /**
     * @param  Collection<int, Staff>  $people  the gym's own, archived ones too
     * @return array<int, PaySheet> by staff id, for those paid here in the month
     */
    public function of(Organization $gym, CarbonImmutable $month, Collection $people, CarbonImmutable $now): array
    {
        $month = $month->startOfMonth();
        $before = $month->subMonth();
        $people = $people->keyBy('id');
        $ids = array_values(array_map(intval(...), $people->keys()->all()));
        $pays = MonthPay::query()->with('lines')->whereIn('staff_id', $ids)->whereIn('month', [$month->toDateString(), $before->toDateString()])->get()
            ->groupBy(fn (MonthPay $pay): string => $pay->month->toDateString());
        $these = ($pays->get($month->toDateString()) ?? new Collection)->keyBy('staff_id');
        $approvedBefore = ($pays->get($before->toDateString()) ?? new Collection)->filter(fn (MonthPay $pay): bool => $pay->approved_at !== null)->keyBy('staff_id');
        $terms = PayTerms::inMonth($month, $ids);
        $open = array_filter($terms, fn (PayTerms $one): bool => $these->get($one->staff_id)?->approved_at === null && $people->has($one->staff_id));

        $facts = $this->factsOf($gym, $month, $open, $people, $now);
        $toCarry = array_filter(PayTerms::inMonth($before, array_keys($open)), fn (PayTerms $one): bool => $approvedBefore->has($one->staff_id));
        $factsBefore = $this->factsOf($gym, $before, $toCarry, $people, $now);
        $settings = PaySettings::of($gym);
        $openIds = array_keys($open);
        $advancesDue = SalaryAdvance::dueBy($month, $openIds);
        $advancesLeft = SalaryAdvance::leftOf($openIds);
        $repeating = RepeatingAmount::inMonth($month, $openIds);
        $extraPercent = $settings->extra_hours_percent;
        $sheets = [];

        foreach ($people as $id => $person) {
            $pay = $these->get($id);

            if ($pay?->approved_at !== null) {
                $sheets[$id] = self::fixed($pay);
            } elseif (isset($open[$id])) {
                $suggested = self::suggested($gym, $open[$id], $month, $person, $facts[$id], $extraPercent);

                if (isset($toCarry[$id])) {
                    $suggested[] = self::carried($gym, $toCarry[$id], $before, $person, $approvedBefore->get($id), $factsBefore[$id], $extraPercent);
                }

                $sheets[$id] = self::workedOut($gym, $open[$id], $month, $person, $facts[$id], $repeating[$id] ?? [], $suggested, $pay, $settings, self::hasLeftBy($gym, $person, $month) ? $advancesLeft[$id] : $advancesDue[$id], $advancesLeft[$id]);
            }
        }

        return $sheets;
    }

    /**
     * One person's pay for the month, or null when they aren't paid here then.
     */
    public function for(Staff $person, CarbonImmutable $month, CarbonImmutable $now): ?PaySheet
    {
        $gym = Organization::query()->findOrFail($person->organization_id);

        return $this->of($gym, $month, new Collection([$person]), $now)[$person->id] ?? null;
    }

    /**
     * The days of the month the person is paid for: from the day their pay
     * starts to the day they left.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function daysPaid(Organization $gym, PayTerms $terms, CarbonImmutable $month, Staff $person): array
    {
        $lastDay = $month->endOfMonth()->startOfDay();
        $left = $person->deleted_at === null ? null : CarbonImmutable::parse($person->deleted_at->setTimezone($gym->timezone)->toDateString());

        return [$month->max($terms->starts_on), $left === null ? $lastDay : $lastDay->min($left)];
    }

    /**
     * What each person did in the days they are paid for. Sessions count for
     * the whole month, as from that month on they are paid with it.
     *
     * @param  array<int, PayTerms>  $terms
     * @param  Collection<int, Staff>  $people
     * @return array<int, MonthFacts>
     */
    private function factsOf(Organization $gym, CarbonImmutable $month, array $terms, Collection $people, CarbonImmutable $now): array
    {
        if ($terms === []) {
            return [];
        }

        $wholeMonth = [$month, $month->endOfMonth()->startOfDay()];
        $everyone = $this->workedHours->between($gym, $wholeMonth[0], $wholeMonth[1], $now);
        $sessions = $this->sessionEarnings->inMonth($gym, $month);
        $facts = [];

        foreach ($terms as $id => $one) {
            $days = self::daysPaid($gym, $one, $month, $people->firstOrFail(fn (Staff $person): bool => $person->id === $id));
            $hours = $days[0]->equalTo($wholeMonth[0]) && $days[1]->equalTo($wholeMonth[1])
                ? $everyone
                : $this->workedHours->between($gym, $days[0], $days[1], $now, $id);

            $facts[$id] = new MonthFacts($hours[$id] ?? new PersonHours, $sessions[$id]['sessions'] ?? 0, $sessions[$id]['earned'] ?? Money::zero());
        }

        return $facts;
    }

    /**
     * What a salary comes to for the days of the month the person was here.
     */
    private static function salaryFor(Organization $gym, PayTerms $terms, CarbonImmutable $month, Staff $person): Money
    {
        [$first, $last] = self::daysPaid($gym, $terms, $month, $person);

        return ($terms->amount ?? Money::zero())->share(max(0, (int) $first->diffInDays($last) + 1), $month->daysInMonth);
    }

    /**
     * What the hours suggest for a salary: missed shifts, late minutes and
     * unpaid leave taken off, and extra hours added. An hourly rate is already paid for
     * the hours worked and no others.
     *
     * @return list<Suggestion>
     */
    private static function suggested(Organization $gym, PayTerms $terms, CarbonImmutable $month, Staff $person, MonthFacts $facts, int $extraPercent): array
    {
        $hours = $facts->hours;

        if ($terms->basis !== PayBasis::Monthly || $hours->rotaMinutes === 0) {
            return [];
        }

        $salary = self::salaryFor($gym, $terms, $month, $person);
        $rota = ['rota_minutes' => $hours->rotaMinutes];

        return [
            new Suggestion(PayLineKind::ExtraHours, $salary->share($hours->extraMinutes, $hours->rotaMinutes)->percentage($extraPercent * 100), ['minutes' => $hours->extraMinutes, 'percent' => $extraPercent, ...$rota]),
            new Suggestion(PayLineKind::Missed, $salary->share(min($hours->missedMinutes, $hours->rotaMinutes), $hours->rotaMinutes)->negate(), ['shifts' => $hours->missedShifts, 'minutes' => $hours->missedMinutes, ...$rota]),
            new Suggestion(PayLineKind::Late, $salary->share(min($hours->lateOrEarlyMinutes, $hours->rotaMinutes), $hours->rotaMinutes)->negate(), ['times' => $hours->timesLateOrEarly, 'minutes' => $hours->lateOrEarlyMinutes, ...$rota]),
            new Suggestion(PayLineKind::Unpaid, $salary->share(min($hours->unpaidMinutes, $hours->rotaMinutes), $hours->rotaMinutes)->negate(), ['days' => $hours->unpaidDays, 'minutes' => $hours->unpaidMinutes, ...$rota]),
        ];
    }

    /**
     * What changed in the month before since its pay was approved: sessions
     * marked late, times put right, and the days that were still to come.
     * What was wrongly taken off or added is put right only if it was.
     */
    private static function carried(Organization $gym, PayTerms $terms, CarbonImmutable $month, Staff $person, MonthPay $approved, MonthFacts $now, int $extraPercent): Suggestion
    {
        $then = MonthFacts::fromArray($approved->facts ?? []);
        $amount = $now->sessionsEarned->subtract($then->sessionsEarned);
        $details = ['month' => $month->toDateString(), 'sessions' => $now->sessions - $then->sessions];
        // The part for normal hours, which pension is taken from.
        $normal = Money::zero();

        if ($terms->basis === PayBasis::Hourly) {
            $minutes = $now->hours->workedMinutes - $then->hours->workedMinutes;
            $normal = self::hoursAt($terms->amount ?? Money::zero(), abs($minutes))->multiply($minutes <=> 0);
            $amount = $amount->add($normal);
            $details['worked_minutes'] = $minutes;
        }

        if ($terms->basis === PayBasis::Monthly && $now->hours->rotaMinutes > 0) {
            $salary = self::salaryFor($gym, $terms, $month, $person);
            $changes = [
                [PayLineKind::ExtraHours, 'extra_minutes', $now->hours->extraMinutes - $then->hours->extraMinutes, $extraPercent],
                [PayLineKind::Missed, 'missed_minutes', $now->hours->missedMinutes - $then->hours->missedMinutes, -100],
                [PayLineKind::Late, 'late_minutes', $now->hours->lateOrEarlyMinutes - $then->hours->lateOrEarlyMinutes, -100],
                [PayLineKind::Unpaid, 'unpaid_minutes', $now->hours->unpaidMinutes - $then->hours->unpaidMinutes, -100],
            ];

            foreach ($changes as [$kind, $detail, $minutes, $percent]) {
                $counted = $approved->lines->contains(fn (MonthPayLine $line): bool => $line->kind === $kind && ! $line->amount->isZero());

                if ($minutes > 0 || ($minutes < 0 && $counted)) {
                    $change = $salary->share(abs($minutes), $now->hours->rotaMinutes)->multiply($minutes <=> 0)->percentage($percent * 100);
                    $amount = $amount->add($change);
                    $normal = $kind === PayLineKind::ExtraHours ? $normal : $normal->add($change);
                    $details[$detail] = $minutes;
                }
            }
        }

        return new Suggestion(PayLineKind::Carried, $amount, [...$details, 'normal_minor' => $normal->minor]);
    }

    /**
     * Pay still open: what counts by itself, what was decided of the
     * suggestions, and what was typed.
     *
     * @param  list<RepeatingAmount>  $repeating
     * @param  list<Suggestion>  $suggested
     */
    private static function workedOut(Organization $gym, PayTerms $terms, CarbonImmutable $month, Staff $person, MonthFacts $facts, array $repeating, array $suggested, ?MonthPay $pay, PaySettings $settings, Money $advanceDue, Money $advanceLeft): PaySheet
    {
        $status = $pay === null ? MonthPayStatus::Preparing : $pay->status();
        $id = $pay?->id;
        $kept = $pay === null ? new Collection : $pay->lines->toBase();
        $lines = [...self::counted($gym, $terms, $month, $person, $facts), ...self::repeating($gym, $terms, $month, $person, $repeating)];
        $suggestions = [];

        foreach ($suggested as $suggestion) {
            [$suggestions, $lines] = self::withDecision($suggestion, $kept, $suggestions, $lines);
        }

        foreach ($kept as $line) {
            if ($line->kind->isTyped()) {
                $lines[] = $line->onSheet();
            }
        }

        $lines = [...$lines, ...self::takenByLaw($lines, $terms, $settings, $month)];
        // An advance is taken back only from what is left of the pay after everything else.
        $payLeft = array_reduce($lines, fn (int $sum, SheetLine $line): int => $sum + $line->amount->minor, 0);
        $advance = new Suggestion(PayLineKind::Advance, Money::ofMinor(-min($advanceDue->minor, max(0, $payLeft))), ['left_minor' => $advanceLeft->minor]);
        [$suggestions, $lines] = self::withDecision($advance, $kept, $suggestions, $lines);

        return new PaySheet(
            staffId: $person->id,
            month: $month,
            status: $status,
            basis: $terms->basis,
            rate: $terms->amount,
            facts: $facts,
            lines: self::inOrder($lines),
            suggestions: $suggestions,
            id: $id,
        );
    }

    /**
     * The suggestion with what was decided about it, and the line it counts
     * as. One of nothing isn't suggested, and a decision about another
     * amount no longer stands.
     *
     * @param  Collection<int, MonthPayLine>  $kept
     * @param  list<Suggestion>  $suggestions
     * @param  list<SheetLine>  $lines
     * @return array{0: list<Suggestion>, 1: list<SheetLine>}
     */
    private static function withDecision(Suggestion $suggestion, Collection $kept, array $suggestions, array $lines): array
    {
        if ($suggestion->amount->isZero()) {
            return [$suggestions, $lines];
        }

        $decision = $kept->first(fn (MonthPayLine $line): bool => $line->kind === $suggestion->kind);
        $stands = $decision !== null && $decision->suggested_minor === $suggestion->amount->minor;
        $suggestions[] = new Suggestion($suggestion->kind, $suggestion->amount, $suggestion->details, $stands ? $decision->amount : null, $decision !== null && ! $stands);

        if ($stands && ! $decision->amount->isZero()) {
            $lines[] = new SheetLine($suggestion->kind, $decision->amount, $suggestion->details, isTaxed: $suggestion->kind !== PayLineKind::Advance, note: $decision->note, id: $decision->id);
        }

        return [$suggestions, $lines];
    }

    /**
     * Whether the month is the last one the person is paid here.
     */
    private static function hasLeftBy(Organization $gym, Staff $person, CarbonImmutable $month): bool
    {
        return $person->deleted_at !== null && $person->deleted_at->setTimezone($gym->timezone)->format('Y-m') <= $month->format('Y-m');
    }

    /**
     * What counts by itself: the salary or the hours at their rate, and the
     * sessions given.
     *
     * @return list<SheetLine>
     */
    private static function counted(Organization $gym, PayTerms $terms, CarbonImmutable $month, Staff $person, MonthFacts $facts): array
    {
        $lines = [];

        if ($terms->basis === PayBasis::Monthly) {
            [$first, $last] = self::daysPaid($gym, $terms, $month, $person);
            $lines[] = new SheetLine(PayLineKind::Salary, self::salaryFor($gym, $terms, $month, $person), ['days' => max(0, (int) $first->diffInDays($last) + 1), 'of_days' => $month->daysInMonth]);
        }

        if ($terms->basis === PayBasis::Hourly) {
            $rate = $terms->amount ?? Money::zero();
            $lines[] = new SheetLine(PayLineKind::Hours, self::hoursAt($rate, $facts->hours->workedMinutes), ['minutes' => $facts->hours->workedMinutes, 'rate_minor' => $rate->minor]);
        }

        if ($facts->sessions > 0 || $terms->basis === PayBasis::Sessions) {
            $lines[] = new SheetLine(PayLineKind::Sessions, $facts->sessionsEarned, ['sessions' => $facts->sessions]);
        }

        return $lines;
    }

    /**
     * The allowances and deductions that repeat (ADR 0086). An allowance is
     * for the days the person was here, like a salary, and so is the part of
     * it that isn't taxed; a deduction is taken whole.
     *
     * @param  list<RepeatingAmount>  $repeating
     * @return list<SheetLine>
     */
    private static function repeating(Organization $gym, PayTerms $terms, CarbonImmutable $month, Staff $person, array $repeating): array
    {
        [$first, $last] = self::daysPaid($gym, $terms, $month, $person);
        $days = max(0, (int) $first->diffInDays($last) + 1);
        $lines = [];

        foreach ($repeating as $one) {
            if ($one->kind === PayLineKind::RepeatingDeduction) {
                $lines[] = new SheetLine($one->kind, $one->amount->negate(), ['repeating_amount_id' => $one->id], isTaxed: false, note: $one->name);

                continue;
            }

            $amount = $one->amount->share($days, $month->daysInMonth);

            if ($amount->isPositive()) {
                $untaxed = $one->untaxed->share($days, $month->daysInMonth);
                $lines[] = new SheetLine($one->kind, $amount, ['days' => $days, 'of_days' => $month->daysInMonth, 'untaxed_minor' => $untaxed->minor, 'repeating_amount_id' => $one->id], isTaxed: $untaxed->isLessThan($amount), note: $one->name);
            }
        }

        return $lines;
    }

    /**
     * The income tax and pension the law takes, for a gym that takes them
     * and a person whose pay says so. Tax is on everything taxed, before the
     * pension; pension only on what they earned in their normal hours.
     *
     * @param  list<SheetLine>  $lines
     * @return list<SheetLine>
     */
    private static function takenByLaw(array $lines, PayTerms $terms, PaySettings $settings, CarbonImmutable $month): array
    {
        $taken = [];
        $taxed = array_reduce($lines, fn (Money $sum, SheetLine $line): Money => $sum->add($line->taxed()), Money::zero());
        $normal = array_reduce($lines, fn (Money $sum, SheetLine $line): Money => $sum->add(self::forNormalHours($line)), Money::zero());

        if ($settings->takes_tax && $terms->takes_tax && $taxed->isPositive()) {
            $tax = IncomeTax::on($taxed, $month);

            if ($tax->isPositive()) {
                $taken[] = new SheetLine(PayLineKind::IncomeTax, $tax->negate(), ['on_minor' => $taxed->minor], isTaxed: false);
            }
        }

        if ($settings->takes_pension && $terms->takes_pension && $normal->isPositive()) {
            $pension = Pension::on($normal, $month);
            $percentages = Pension::percentages($month);
            $taken[] = new SheetLine(PayLineKind::Pension, $pension['person']->negate(), ['on_minor' => $normal->minor, 'percent' => $percentages['person'], 'gym_minor' => $pension['gym']->minor, 'gym_percent' => $percentages['gym']], isTaxed: false);
        }

        return $taken;
    }

    /**
     * How much of the line is for the person's normal hours: their salary or
     * hourly pay, less what they missed or had off unpaid. Of what was carried from the month
     * before, the part that was, and no more than was counted of it.
     */
    private static function forNormalHours(SheetLine $line): Money
    {
        if ($line->kind !== PayLineKind::Carried) {
            return in_array($line->kind, [PayLineKind::Salary, PayLineKind::Hours, PayLineKind::Missed, PayLineKind::Late, PayLineKind::Unpaid], true) ? $line->amount : Money::zero();
        }

        $normal = (int) ($line->details['normal_minor'] ?? 0);

        return ($normal <=> 0) === ($line->amount->minor <=> 0)
            ? Money::ofMinor(min(abs($normal), abs($line->amount->minor)) * ($normal <=> 0))
            : Money::zero();
    }

    /**
     * Pay approved, as it was fixed. A suggestion left out isn't a line.
     */
    public static function fixed(MonthPay $pay): PaySheet
    {
        return new PaySheet(
            staffId: $pay->staff_id,
            month: $pay->month,
            status: $pay->status(),
            basis: $pay->basis ?? PayBasis::None,
            rate: $pay->rate,
            facts: MonthFacts::fromArray($pay->facts ?? []),
            lines: self::inOrder(array_values($pay->lines
                ->reject(fn (MonthPayLine $line): bool => $line->kind->isSuggested() && $line->amount->isZero())
                ->map(fn (MonthPayLine $line): SheetLine => $line->onSheet())
                ->all())),
            id: $pay->id,
        );
    }

    private static function hoursAt(Money $rate, int $minutes): Money
    {
        return $rate->share($minutes, 60);
    }

    /**
     * @param  list<SheetLine>  $lines
     * @return list<SheetLine>
     */
    private static function inOrder(array $lines): array
    {
        $order = array_flip(array_map(fn (PayLineKind $kind): string => $kind->value, PayLineKind::cases()));
        usort($lines, fn (SheetLine $one, SheetLine $other): int => [$order[$one->kind->value], $one->id] <=> [$order[$other->kind->value], $other->id]);

        return $lines;
    }
}
