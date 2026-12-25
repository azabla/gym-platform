<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\PaidHow;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Support\Dates;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Record that one person's approved month was paid out (ADR 0080), which adds
 * the expense. Its page says whose it shows for.
 */
class MarkPaidAction extends Action
{
    private ?Closure $month = null;

    public static function getDefaultName(): ?string
    {
        return 'markPaid';
    }

    /**
     * @param  Closure(): CarbonImmutable  $month  the month the page shows
     */
    public function inMonth(Closure $month): static
    {
        $this->month = $month;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Mark paid'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (Staff $record): string => __('Pay :name for :month', ['name' => (string) $record->user?->name, 'month' => Dates::month($this->monthShown())]))
            ->modalDescription(fn (Staff $record): string => $this->netOf($record)->isPositive()
                ? __(':net to pay. It is recorded as a Salaries expense of the whole gym, without their name.', ['net' => $this->netOf($record)->format()])
                : __('Nothing is left to pay out: an advance took it all. It is only marked paid, with no expense.'))
            ->schema(fn (Staff $record): array => $this->netOf($record)->isPositive() ? PaidHowFields::fields() : [])
            ->action(function (array $data, Staff $record, Action $action): void {
                $gym = app(CurrentOrganization::class)->get();

                try {
                    $how = $this->netOf($record)->isPositive() ? PaidHowFields::read($data) : PaidHow::of($gym, $gym->today(), PaymentMethod::Cash);
                    ($this->payOf($record) ?? throw PayRefused::notApprovedYet())->markPaid($how, app(CurrentStaff::class)->get());
                } catch (PayRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Marked paid: :net to :name.', ['net' => $this->netOf($record)->format(), 'name' => (string) $record->user?->name]))->send();
            });
    }

    private function monthShown(): CarbonImmutable
    {
        return $this->month === null ? app(CurrentOrganization::class)->get()->today()->startOfMonth() : ($this->month)();
    }

    private function payOf(Staff $person): ?MonthPay
    {
        return MonthPay::query()->where('staff_id', $person->id)->where('month', $this->monthShown()->toDateString())->first();
    }

    private function netOf(Staff $person): Money
    {
        return $this->payOf($person)?->sheet()->net() ?? Money::zero();
    }
}
