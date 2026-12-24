<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Changes\PlanChange;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\MembershipStatus;
use App\Domains\Memberships\Exceptions\MembershipRefused;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\Sale;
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
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Change a member's plan partway through (ADR 0078): the new one starts today
 * for its full length, and what they paid and didn't use comes off its price.
 * The desk sees what it comes to before confirming, and can take the payment
 * at once, as in Renew. With money left to give back, only an owner or
 * manager can make it, and Refund opens next. From a membership, or from the
 * member's page for the one they are on.
 */
class ChangePlanAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'changePlan';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Change plan'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->modalIcon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(__('Change plan'))
            ->modalDescription(fn (Model $record): string => self::introductionTo(self::membershipOf($record)))
            ->modalSubmitActionLabel(__('Change plan'))
            ->visible(fn (Model $record): bool => self::isOffered(self::membershipOf($record)))
            ->schema(function (Model $record): array {
                $membership = self::membershipOf($record);

                if ($membership === null) {
                    return [];
                }

                $member = $membership->member()->firstOrFail();
                $fillAmount = fn (Get $get, Set $set) => $set('amount', self::quoteFrom($get, $membership)?->toPay->toDecimal());

                return [
                    Select::make('plan_id')
                        ->label(__('New plan'))
                        ->options(fn (): array => self::plansFor($membership))
                        ->helperText(__('The plans on sale at the member\'s home branch.'))
                        ->required()
                        ->native(false)
                        ->live()
                        ->afterStateUpdated($fillAmount),
                    ...array_map(
                        fn (Field $field): Field => $field->live(onBlur: true)->afterStateUpdated($fillAmount),
                        SaleDiscountFields::fields($member, fn (Get $get): ?Sale => self::saleOf($get('plan_id'))),
                    ),
                    TextEntry::make('summary')
                        ->label(__('What it comes to'))
                        ->visible(fn (Get $get): bool => self::quoteFrom($get, $membership) !== null)
                        ->state(fn (Get $get): array => self::summaryOf(self::quoteFrom($get, $membership)))
                        ->listWithLineBreaks()
                        ->bulleted(),
                    Grid::make(['default' => 1, 'md' => 3])
                        ->visible(fn (Get $get): bool => self::quoteFrom($get, $membership)?->toPay->isPositive() === true)
                        ->schema([
                            TextInput::make('amount')->label(__('Amount paid now'))
                                ->prefix('ETB')
                                ->helperText(__('Leave it empty to take the payment later.'))
                                ->live(onBlur: true)
                                ->rules([new ValidMoneyAmount]),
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
                            TextInput::make('reference')
                                ->label(__('Transaction number'))
                                ->placeholder(__('From the SMS or the bank slip, such as CJ12ABC34D'))
                                ->prefixIcon(Heroicon::OutlinedHashtag)
                                ->columnSpanFull()
                                ->visible(fn (Get $get): bool => filled($get('amount')) && (PaymentMethod::tryFrom((string) $get('method'))?->hasReference() ?? false))
                                ->required()
                                ->maxLength(100)
                                ->rules(fn (Get $get): array => [MoneyAction::notRecordedAlready(PaymentMethod::tryFrom((string) $get('method')))]),
                            AgreePartsAction::switchToAgreeAfterwards()
                                ->label(__('Pay the rest in parts'))
                                ->columnSpanFull(),
                        ]),
                ];
            })
            ->action(function (array $data, Model $record, Action $action): void {
                $membership = self::membershipOf($record);

                if ($membership === null) {
                    Refusals::halt($action, MembershipRefused::alreadyEnded());
                }

                $plan = Plan::query()->findOrFail((int) $data['plan_id']);
                $price = SaleDiscountFields::choiceFrom($data, $membership->member()->firstOrFail(), Sale::ofPlan($plan), $action);
                $staff = app(CurrentStaff::class)->get();

                try {
                    [$new, $payment] = DB::transaction(function () use ($membership, $plan, $price, $staff, $data): array {
                        $new = PlanChange::make($membership, $plan, $price, $staff, self::today());

                        if (blank($data['amount'] ?? null) || Money::of((string) $data['amount'])->isZero()) {
                            return [$new, null];
                        }

                        return [$new, Payment::receive(
                            $new,
                            Money::of((string) $data['amount'], $new->price->currency),
                            PaymentMethod::from((string) $data['method']),
                            filled($data['reference'] ?? null) ? (string) $data['reference'] : null,
                            Branch::query()->findOrFail((int) $data['branch_id']),
                            self::today(),
                            $staff,
                        )];
                    });
                } catch (MembershipRefused|PaymentRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $leftToRefund = Payment::balanceOf($membership->refresh())->leftToRefund;

                Notification::make()->success()
                    ->title(__('Changed to :plan, until :date.', ['plan' => $plan->name, 'date' => Dates::long($new->ends_on)]))
                    ->body(match (true) {
                        $payment !== null => __(':amount received, receipt :receipt.', ['amount' => $payment->amount->format(), 'receipt' => $payment->receipt_number]),
                        $leftToRefund->isPositive() => __('Give :amount back to the member, and record it here.', ['amount' => $leftToRefund->format()]),
                        default => null,
                    })
                    ->send();

                $action->redirect($leftToRefund->isPositive()
                    ? MembershipResource::getUrl('view', ['record' => $membership, 'action' => RefundAction::getDefaultName()])
                    : AgreePartsAction::pageAfterSelling(MembershipResource::class, $new, ['in_parts' => ($data['in_parts'] ?? false) === true && Payment::balanceOf($new)->balanceDue->isPositive()]));
            });
    }

    /**
     * The membership to change: the record itself, or the one the member is
     * on, otherwise their next one.
     */
    private static function membershipOf(Model $record): ?Membership
    {
        return match (true) {
            $record instanceof Membership => $record,
            $record instanceof Member => Membership::atAGlanceFor([(int) $record->getKey()], self::today())->first(),
            default => null,
        };
    }

    private static function isOffered(?Membership $membership): bool
    {
        return $membership !== null
            && Gate::allows('change', $membership)
            && ! in_array($membership->statusOn(self::today()), [MembershipStatus::Cancelled, MembershipStatus::Expired], true)
            && $membership->member?->trashed() === false;
    }

    /**
     * "Monthly until 30 March 2026: price 2,500.00 ETB, paid 2,500.00 ETB."
     */
    private static function introductionTo(?Membership $membership): string
    {
        return $membership === null ? '' : __(':plan until :date: price :price, paid :paid. The new plan starts today, and what they paid and didn\'t use comes off its price.', [
            'plan' => $membership->plan?->name,
            'date' => Dates::long($membership->ends_on),
            'price' => $membership->price->format(),
            'paid' => Payment::balanceOf($membership)->amountPaid->format(),
        ]);
    }

    /**
     * The plans it can be changed to, with their prices.
     *
     * @return array<int, string>
     */
    private static function plansFor(Membership $membership): array
    {
        return Plan::query()
            ->onSaleAt((int) $membership->member()->firstOrFail()->home_branch_id)
            ->whereKeyNot($membership->plan_id)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Plan $plan): array => [$plan->id => "{$plan->name} · {$plan->price->format()}"])
            ->all();
    }

    private static function saleOf(mixed $planId): ?Sale
    {
        $plan = is_numeric($planId) ? Plan::query()->find((int) $planId) : null;

        return $plan === null ? null : Sale::ofPlan($plan);
    }

    /**
     * What the form comes to so far, or null until a plan is chosen.
     */
    private static function quoteFrom(Get $get, Membership $membership): ?PlanChange
    {
        $plan = is_numeric($get('plan_id')) ? Plan::query()->find((int) $get('plan_id')) : null;

        if ($plan === null || $membership->refusalToChangeTo($plan, self::today()) !== null) {
            return null;
        }

        $price = SaleDiscountFields::choiceSoFar($membership->member()->firstOrFail(), Sale::ofPlan($plan), (string) $get('promo_code'), (string) $get('discount'), (string) $get('discount_reason'));

        return PlanChange::quote($membership, $plan, $price, self::today());
    }

    /**
     * The change in words: what is unused and comes off, what is left to pay
     * or give back, and what else it changes.
     *
     * @return list<string>
     */
    private static function summaryOf(?PlanChange $quote): array
    {
        if ($quote === null) {
            return [];
        }

        $unused = $quote->unused;
        $queued = Membership::query()->where('member_id', $quote->membership->member_id)->notCancelled()
            ->where('starts_on', '>', $quote->membership->ends_on->toDateString())->count();

        return array_values(array_filter([
            __('Unused: :left of :days days', ['left' => $unused->daysLeft, 'days' => $unused->days])
                .($unused->visits === null ? '' : ', '.__(':left of :visits visits', ['left' => $unused->visitsLeft, 'visits' => $unused->visits]))
                .', '.__('worth :amount.', ['amount' => $unused->value->format()]),
            __(':plan from :from to :to: :price, less :credit already paid.', [
                'plan' => $quote->plan->name,
                'from' => Dates::short($quote->startsOn),
                'to' => Dates::short($quote->endsOn),
                'price' => $quote->price->format(),
                'credit' => $quote->moved->format(),
            ]),
            __('To pay: :amount.', ['amount' => $quote->toPay->format()]),
            $quote->leftToRefund->isPositive() ? __('To give back: :amount.', ['amount' => $quote->leftToRefund->format()]) : null,
            $quote->leftToRefund->isPositive() && ! $quote->mayBeMadeBy(app(CurrentStaff::class)->get()) ? __('An owner or manager has to make this change, because it leaves money to give back.') : null,
            $quote->stillOwed->isPositive() ? __('Still owed on :plan for the part used: :amount.', ['plan' => (string) $quote->membership->plan?->name, 'amount' => $quote->stillOwed->format()]) : null,
            $queued > 0 ? trans_choice('{1} Their next membership moves to start after it.|[2,*] Their :count next memberships move to start after it.', $queued) : null,
            ...array_map(
                fn (ClassBooking $booking): string => __('Not in the new plan, so their place is cancelled: :class.', ['class' => self::classInWords($booking->groupClass()->firstOrFail())]),
                $quote->places->lost,
            ),
        ], fn (?string $line): bool => $line !== null));
    }

    private static function classInWords(GroupClass $groupClass): string
    {
        $startsAt = $groupClass->starts_at->setTimezone(app(CurrentOrganization::class)->get()->timezone);

        return $groupClass->classType()->firstOrFail()->name.', '.Dates::short($startsAt).' '.$startsAt->format('H:i');
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
