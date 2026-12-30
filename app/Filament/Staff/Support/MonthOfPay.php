<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Models\BankFileLine;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SalariesElsewhere;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Everyone's pay in a month, as far as the staff member may see it (ADR
 * 0080), looked up once for a page.
 */
final readonly class MonthOfPay
{
    /**
     * @param  Collection<int, Staff>  $people  paid here in the month, by name
     * @param  Collection<int, Staff>  $withoutPay  working here with no pay set
     * @param  array<int, PaySheet>  $sheets  by staff id
     * @param  array<int, Money>  $paidElsewhere  what salary expenses of the month name people for, by staff id
     * @param  list<int>  $inBankFiles  the staff ids of those whose pay waits in a bank file (ADR 0086)
     */
    private function __construct(
        public CarbonImmutable $month,
        public Collection $people,
        public Collection $withoutPay,
        public array $sheets,
        public array $paidElsewhere,
        public array $inBankFiles,
    ) {}

    public static function of(CarbonImmutable $month): self
    {
        $gym = app(CurrentOrganization::class)->get();
        $reader = app(CurrentStaff::class)->get();
        $people = MonthPay::people($gym, $month, $reader);

        return new self(
            $month,
            $people,
            MonthPay::withoutPaySet($gym, $month, $reader),
            app(PaySheets::class)->of($gym, $month, $people, CarbonImmutable::now()),
            SalariesElsewhere::naming($people, $month),
            BankFileLine::staffWaitingIn($month),
        );
    }

    /**
     * One figure of everyone's pay, added up.
     *
     * @param  callable(PaySheet): Money  $figure
     */
    public function total(callable $figure): Money
    {
        return array_reduce($this->sheets, fn (Money $sum, PaySheet $sheet): Money => $sum->add($figure($sheet)), Money::zero());
    }
}
