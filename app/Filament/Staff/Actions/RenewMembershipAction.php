<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Exceptions\MembershipRefused;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\Pricing;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Support\Dates;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Renew in one step (ADR 0050): the plan of the member's latest membership
 * again, from the first free day, at the best price they have today (their
 * discount group's, as Sell gives it), with the payment taken at once if an
 * amount is given. The sale and the payment follow Sell's and Take
 * payment's rules, so the money log, receipts and messages are the same.
 */
class RenewMembershipAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'renew';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Renew'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->modalIcon(Heroicon::OutlinedArrowPath)
            ->color('success')
            ->modalWidth(Width::Large)
            ->visible(fn (Member $record): bool => Gate::allows('create', Membership::class) && ! $record->trashed() && self::planToRenew($record) !== null)
            ->modalHeading(fn (Member $record): string => __('Renew :name', ['name' => $record->full_name]))
            ->modalDescription(fn (Member $record): string => self::summaryOf($record))
            ->modalSubmitActionLabel(__('Renew'))
            ->schema(fn (Member $record): array => [
                TextInput::make('amount')->label(__('Amount paid now'))
                    ->prefix('ETB')
                    ->default(self::priceFor($record)?->toDecimal())
                    ->helperText(__('Leave it empty to take the payment later.'))
                    ->live(onBlur: true)
                    ->rules([new ValidMoneyAmount]),
                Grid::make(2)->schema([
                    Select::make('method')->label(__('Method'))
                        ->native(false)
                        ->options(collect(PaymentMethod::forTheDesk())->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => __($method->label())])->all())
                        ->default(PaymentMethod::Cash->value)
                        ->requiredWith('amount')
                        ->live(),
                    Select::make('branch_id')->label(__('Branch'))
                        ->native(false)
                        ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                        ->default(MemberResource::onlyBranchWorkedAt())
                        ->requiredWith('amount'),
                ]),
                TextInput::make('reference')
                    ->label(__('Transaction number'))
                    ->placeholder(__('From the SMS or the bank slip, such as CJ12ABC34D'))
                    ->prefixIcon(Heroicon::OutlinedHashtag)
                    ->visible(fn (Get $get): bool => filled($get('amount')) && (PaymentMethod::tryFrom((string) $get('method'))?->hasReference() ?? false))
                    ->required()
                    ->maxLength(100)
                    ->rules(fn (Get $get): array => [MoneyAction::notRecordedAlready(PaymentMethod::tryFrom((string) $get('method')))]),
                AgreePartsAction::switchToAgreeAfterwards()
                    ->label(__('Pay the rest in parts')),
            ])
            ->action(function (array $data, Member $record, Action $action): void {
                $plan = self::planToRenew($record);

                if ($plan === null) {
                    Refusals::halt($action, MembershipRefused::planNotOnSale());
                }

                $startsOn = Membership::firstFreeDayFor($record, self::today());
                $refusal = Membership::refusalToSell($record, $plan, $startsOn, self::today());

                if ($refusal !== null) {
                    Refusals::halt($action, $refusal);
                }

                $staff = app(CurrentStaff::class)->get();

                try {
                    [$membership, $payment] = DB::transaction(function () use ($record, $plan, $startsOn, $staff, $data): array {
                        $membership = Membership::sellAt(Pricing::bestFor($record, $plan, self::today(), null), $record, $plan, $startsOn, $staff);

                        if (blank($data['amount'] ?? null)) {
                            return [$membership, null];
                        }

                        return [$membership, Payment::receive(
                            $membership,
                            Money::of((string) $data['amount'], $membership->price->currency),
                            PaymentMethod::from((string) $data['method']),
                            filled($data['reference'] ?? null) ? Payment::tidyReference((string) $data['reference']) : null,
                            Branch::query()->findOrFail((int) $data['branch_id']),
                            self::today(),
                            $staff,
                        )];
                    });
                } catch (PaymentRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(__(':plan renewed, from :date.', ['plan' => $plan->name, 'date' => Dates::long($startsOn)]))
                    ->body($payment === null ? null : __(':amount received, receipt :receipt.', ['amount' => $payment->amount->format(), 'receipt' => $payment->receipt_number]))
                    ->send();

                if (($data['in_parts'] ?? false) === true && Payment::balanceOf($membership)->balanceDue->isPositive()) {
                    $action->redirect(AgreePartsAction::pageAfterSelling(MembershipResource::class, $membership, $data));
                }
            });
    }

    /**
     * The plan of the member's latest membership, if it is still on sale at
     * their home branch.
     */
    public static function planToRenew(Member $member): ?Plan
    {
        $latest = Membership::query()->whereBelongsTo($member)->notCancelled()->orderByDesc('ends_on')->first();

        if ($latest === null) {
            return null;
        }

        return Plan::query()->onSaleAt($member->home_branch_id)->whereKey($latest->plan_id)->first();
    }

    private static function priceFor(Member $member): ?Money
    {
        $plan = self::planToRenew($member);

        return $plan === null ? null : Pricing::bestFor($member, $plan, self::today(), null)->price;
    }

    /**
     * "Monthly again, from 1 January 2027 to 31 January 2027, for 2,500.00 ETB."
     */
    private static function summaryOf(Member $member): string
    {
        $plan = self::planToRenew($member);

        if ($plan === null) {
            return '';
        }

        $startsOn = Membership::firstFreeDayFor($member, self::today());

        return __(':plan again, from :from to :to, for :price.', [
            'plan' => $plan->name,
            'from' => Dates::long($startsOn),
            'to' => Dates::long($plan->endsOnFor($startsOn)),
            'price' => Pricing::bestFor($member, $plan, self::today(), null)->price->format(),
        ]);
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
