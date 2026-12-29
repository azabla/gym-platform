<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\Pricing;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Rules\ValidMoneyAmount;
use App\Rules\ValidPhoneNumber;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A visitor who walks in for a day (ADR 0050): with just a name and phone,
 * the desk registers them (or finds them by phone), sells a walk-in plan
 * for today, takes the payment and lets them in, all at once, with Sell's,
 * Take payment's and the door's rules.
 */
class WalkInAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'walkIn';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Walk-in'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->modalIcon(Heroicon::OutlinedUserPlus)
            ->color('primary')
            ->modalWidth(Width::Large)
            ->modalHeading(__('Sell a walk-in pass'))
            ->modalDescription(__('Registers the visitor, or finds them by phone, sells the pass for today, takes the payment and lets them in.'))
            ->modalSubmitActionLabel(__('Sell and let in'))
            ->visible(fn (): bool => Gate::allows('create', Membership::class) && Gate::allows('create', Member::class) && Plan::query()->where('sold_to_walk_ins', true)->exists())
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('full_name')->label(__('Full name'))->required()->maxLength(255)->placeholder('Hana Girma'),
                    TextInput::make('phone')->label(__('Phone'))->tel()->required()->rules([new ValidPhoneNumber])->placeholder('0911 23 45 67')
                        ->helperText(__('A member with this phone is used as they are.')),
                ]),
                Grid::make(2)->schema([
                    Select::make('branch_id')->label(__('Branch'))
                        ->required()
                        ->native(false)
                        ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                        ->default(MemberResource::onlyBranchWorkedAt())
                        ->live(),
                    Select::make('plan_id')->label(__('Pass'))
                        ->required()
                        ->native(false)
                        ->options(fn (Get $get): array => filled($get('branch_id'))
                            ? Plan::query()->where('sold_to_walk_ins', true)->onSaleAt((int) $get('branch_id'))->orderBy('price_minor')->pluck('name', 'id')->all()
                            : [])
                        ->live()
                        ->afterStateUpdated(fn (mixed $state, Set $set): mixed => $set('amount', is_numeric($state) ? Plan::query()->find((int) $state)?->price->toDecimal() : null)),
                ]),
                Grid::make(2)->schema([
                    TextInput::make('amount')->label(__('Amount'))->prefix('ETB')->required()->rules([new ValidMoneyAmount]),
                    Select::make('method')->label(__('Method'))
                        ->required()
                        ->native(false)
                        ->options(collect(PaymentMethod::forTheDesk())->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => __($method->label())])->all())
                        ->default(PaymentMethod::Cash->value)
                        ->live(),
                ]),
                TextInput::make('reference')
                    ->label(__('Transaction number'))
                    ->placeholder(__('From the SMS or the bank slip, such as CJ12ABC34D'))
                    ->prefixIcon(Heroicon::OutlinedHashtag)
                    ->visible(fn (Get $get): bool => PaymentMethod::tryFrom((string) $get('method'))?->hasReference() ?? false)
                    ->required()
                    ->maxLength(100)
                    ->rules(fn (Get $get): array => [MoneyAction::notRecordedAlready(PaymentMethod::tryFrom((string) $get('method')))]),
            ])
            ->action(function (array $data, Action $action): void {
                $branch = Branch::query()->findOrFail((int) $data['branch_id']);
                $plan = Plan::query()->where('sold_to_walk_ins', true)->findOrFail((int) $data['plan_id']);
                $staff = app(CurrentStaff::class)->get();
                $today = app(CurrentOrganization::class)->get()->today();
                $member = self::memberFor(PhoneNumber::of((string) $data['phone']), (string) $data['full_name'], $branch);

                $refusal = Membership::refusalToSell($member, $plan, $today, $today);

                if ($refusal !== null) {
                    Refusals::halt($action, $refusal);
                }

                try {
                    $checkIn = DB::transaction(function () use ($member, $plan, $branch, $staff, $today, $data): CheckIn {
                        if (! $member->exists) {
                            app(Packages::class)->requireRoomFor(Limit::Members);
                            $member->save();
                            Referrals::recordFromTheirLead($member);
                        }

                        $membership = Membership::sellAt(Pricing::bestFor($member, $plan, $today, null), $member, $plan, $today, $staff);
                        Payment::receive(
                            $membership,
                            Money::of((string) $data['amount'], $membership->price->currency),
                            PaymentMethod::from((string) $data['method']),
                            filled($data['reference'] ?? null) ? Payment::tidyReference((string) $data['reference']) : null,
                            $branch,
                            $today,
                            $staff,
                        );

                        return CheckIn::atDesk($member, $branch, $staff);
                    });
                } catch (PaymentRefused|NotInPackage $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $notification = $checkIn->reason_code === null
                    ? Notification::make()->success()->title(__(':name has a :plan and is let in.', ['name' => $member->full_name, 'plan' => $plan->name]))
                    : Notification::make()->warning()->title(__(':name has a :plan, but is turned away.', ['name' => $member->full_name, 'plan' => $plan->name]))->body(__($checkIn->reason_code->label()));

                $notification->send();
            });
    }

    /**
     * The gym's member with the phone, or a new one at the branch, not yet saved.
     */
    private static function memberFor(PhoneNumber $phone, string $name, Branch $branch): Member
    {
        $member = Member::query()->where('phone', $phone->e164)->first();

        if ($member !== null) {
            return $member;
        }

        $member = new Member;
        $member->fill(['full_name' => trim($name), 'phone' => $phone->e164]);
        $member->organization()->associate(app(CurrentOrganization::class)->get());
        $member->homeBranch()->associate($branch);

        return $member;
    }
}
