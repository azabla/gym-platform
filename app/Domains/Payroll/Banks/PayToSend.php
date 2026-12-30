<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Banks;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\LeftOutOfBankFile;
use App\Domains\Payroll\Enums\PayAccountStatus;
use App\Domains\Payroll\Models\BankFileLine;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayAccount;
use App\Domains\Payroll\Sheets\PaySheets;
use Carbon\CarbonImmutable;

/**
 * A month's approved pay not paid yet, sorted by the bank it goes through
 * (ADR 0086), with who is left out and why. Only the people whose pay the
 * reader sees.
 */
final readonly class PayToSend
{
    /**
     * @param  list<PayForOneBank>  $banks
     * @param  list<array{staff: Staff, why: LeftOutOfBankFile}>  $leftOut  by name
     */
    private function __construct(public array $banks, public array $leftOut) {}

    public static function in(Organization $gym, CarbonImmutable $month, Staff $reader): self
    {
        $month = $month->startOfMonth();
        $people = MonthPay::people($gym, $month, $reader);
        $ids = array_values(array_map(intval(...), $people->modelKeys()));
        $pays = MonthPay::query()->with('lines')
            ->whereIn('staff_id', $ids)
            ->where('month', $month->toDateString())
            ->whereNotNull('approved_at')
            ->whereNull('paid_at')
            ->get()
            ->keyBy('staff_id');
        $inAFile = BankFileLine::holding(array_values(array_map(intval(...), $pays->modelKeys())));
        $accounts = PayAccount::of($ids);
        $banks = [];
        $leftOut = [];

        foreach ($people as $person) {
            $pay = $pays->get($person->id);

            if ($pay === null) {
                continue;
            }

            $account = $accounts[$person->id][PayAccountStatus::InUse->value] ?? null;
            $amount = PaySheets::fixed($pay)->net();
            $why = match (true) {
                in_array($pay->id, $inAFile, true) => LeftOutOfBankFile::InAFile,
                ! $amount->isPositive() => LeftOutOfBankFile::NothingToSend,
                isset($accounts[$person->id][PayAccountStatus::InUse->value]) => null,
                isset($accounts[$person->id][PayAccountStatus::Waiting->value]) => LeftOutOfBankFile::AccountWaiting,
                default => LeftOutOfBankFile::NoAccount,
            };

            if ($why !== null || $account === null) {
                $leftOut[] = ['staff' => $person, 'why' => $why ?? LeftOutOfBankFile::NoAccount];

                continue;
            }

            $banks[$account->bank->value.' '.mb_strtolower((string) $account->other_bank)][] = ['pay' => $pay, 'account' => $account, 'amount' => $amount];
        }

        $order = array_flip(array_map(fn (Bank $bank): string => $bank->value, Bank::cases()));
        uasort($banks, fn (array $one, array $other): int => [$order[$one[0]['account']->bank->value], (string) $one[0]['account']->other_bank] <=> [$order[$other[0]['account']->bank->value], (string) $other[0]['account']->other_bank]);

        return new self(array_values(array_map(fn (array $transfers): PayForOneBank => new PayForOneBank($transfers), $banks)), $leftOut);
    }
}
