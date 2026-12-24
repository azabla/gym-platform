<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Exceptions\AgreementRefused;
use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * Agree with the member how they pay what is still owed on a membership,
 * training or a class pass (ADR 0077): how many parts, each with a day and
 * an amount. Equal parts within the gym's limits are filled in to start
 * from, and any of them can be changed. PaymentAgreement::agree() has the
 * rules. A sale with the "Pay in parts" switch on opens it on the sale's
 * page, once the price is final.
 */
class AgreePartsAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'agreeParts';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (Membership|TrainingPack|ClassPass $record): string => PaymentAgreement::runningFor($record) === null ? __('Agree parts') : __('Change parts'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalIcon(Heroicon::OutlinedCalendarDays)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(__('Agree parts'))
            ->modalDescription(fn (Membership|TrainingPack|ClassPass $record): string => self::introductionTo($record))
            ->modalSubmitActionLabel(__('Agree'))
            ->color('gray')
            ->visible(fn (Membership|TrainingPack|ClassPass $record): bool => self::mayAgree() && Payment::balanceOf($record)->balanceDue->isPositive())
            ->fillForm(function (Membership|TrainingPack|ClassPass $record): array {
                $count = Payment::balanceOf($record)->amountPaid->isPositive() ? 1 : 2;

                return ['count' => $count, 'parts' => self::suggestedFor($record, $count)];
            })
            ->schema(fn (Membership|TrainingPack|ClassPass $record): array => [
                Select::make('count')
                    ->label(__('How many parts'))
                    ->options(fn (): array => self::countsFor($record))
                    ->selectablePlaceholder(false)
                    ->native(false)
                    ->required()
                    ->live()
                    ->dehydrated(false)
                    ->afterStateUpdated(fn (mixed $state, Set $set) => $set('parts', self::suggestedFor($record, max(1, (int) $state))))
                    ->helperText(__('Choosing fills in equal parts. Change any date or amount below.')),
                Repeater::make('parts')
                    ->label(__('Parts'))
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->live()
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        DatePicker::make('due_on')->hint(Dates::otherCalendarHint())->live()
                            ->label(__('Due on'))
                            ->required()
                            ->native(false)
                            ->displayFormat('j M Y')
                            ->minDate(self::today()->toDateString()),
                        TextInput::make('amount')->label(__('Amount'))
                            ->required()
                            ->prefix('ETB')
                            ->placeholder('500')
                            ->rules([new ValidMoneyAmount])
                            ->live(onBlur: true),
                    ]),
                TextEntry::make('sum')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->color(fn (Get $get): string => self::differenceIn($get('parts'), $record)?->isZero() === true ? 'success' : 'warning')
                    ->state(fn (Get $get): string => self::sumInWords($get('parts'), $record)),
                Textarea::make('note')->label(__('Note'))
                    ->maxLength(500)
                    ->rows(2)
                    ->placeholder(__('Such as: pays after payday'))
                    ->helperText(__('For staff; the member isn\'t shown it in the app.')),
            ])
            ->action(function (array $data, Membership|TrainingPack|ClassPass $record, Action $action): void {
                try {
                    $agreement = PaymentAgreement::agree($record, self::partsFrom($data['parts'] ?? [], $record), app(CurrentStaff::class)->get(), $data['note'] ?? null);
                } catch (AgreementRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(trans_choice('{1} Agreed: 1 part.|[2,*] Agreed: :count parts.', $agreement->parts->count()))
                    ->body(__('The member is told, and reminded before and after each date.'))
                    ->send();
            });
    }

    /**
     * Whether the staff member may agree parts at all: receptionists can't
     * where the gym's limits leave it to owners and managers.
     */
    public static function mayAgree(): bool
    {
        return Gate::allows('create', PaymentAgreement::class)
            && AgreementLimits::of(app(CurrentOrganization::class)->get())->letAgree(app(CurrentStaff::class)->get());
    }

    /**
     * The switch on the forms that sell: agree the parts right after.
     */
    public static function switchToAgreeAfterwards(): Toggle
    {
        return Toggle::make('in_parts')
            ->label(__('Pay in parts'))
            ->helperText(__('You agree the dates and amounts next, on its page.'))
            ->visible(fn (): bool => self::mayAgree())
            ->default(false);
    }

    /**
     * The sale's page after selling it, with Agree parts open when the
     * switch was on.
     *
     * @param  class-string<resource>  $resource
     * @param  array<string, mixed>  $data
     */
    public static function pageAfterSelling(string $resource, Membership|TrainingPack|ClassPass $sale, array $data): string
    {
        return $resource::getUrl('view', ['record' => $sale, ...(($data['in_parts'] ?? false) === true ? ['action' => self::getDefaultName()] : [])]);
    }

    /**
     * "Still owed: 1,000.00 ETB. You can agree 3 parts at most, the last one
     * within 30 days." The limits are only said to those they bind.
     */
    private static function introductionTo(Membership|TrainingPack|ClassPass $sale): string
    {
        $limits = AgreementLimits::of(app(CurrentOrganization::class)->get());
        $introduction = [__('Still owed: :owed.', ['owed' => Payment::balanceOf($sale)->balanceDue->format()])];

        if (! PaymentAgreement::mayGoPastTheLimits(app(CurrentStaff::class)->get())) {
            $introduction[] = trans_choice('{1} You can agree 1 part at most, within :days days.|[2,*] You can agree :count parts at most, the last within :days days.', $limits->most_parts, ['days' => $limits->most_days]);
        }

        if (PaymentAgreement::runningFor($sale) !== null) {
            $introduction[] = __('These parts replace the ones agreed before.');
        }

        return implode(' ', $introduction);
    }

    /**
     * How many parts the staff member can choose: up to the gym's limit, or
     * the most there can be for those who may go past it. One part only
     * makes sense once something is paid.
     *
     * @return array<int, string>
     */
    private static function countsFor(Membership|TrainingPack|ClassPass $sale): array
    {
        $most = PaymentAgreement::mayGoPastTheLimits(app(CurrentStaff::class)->get())
            ? PaymentAgreement::MOST_PARTS
            : AgreementLimits::of(app(CurrentOrganization::class)->get())->most_parts;
        $counts = [];

        for ($count = Payment::balanceOf($sale)->amountPaid->isPositive() ? 1 : 2; $count <= $most; $count++) {
            $counts[$count] = trans_choice('{1} 1 part|[2,*] :count parts', $count);
        }

        return $counts;
    }

    /**
     * @return array<string, array{due_on: string, amount: string}>
     */
    private static function suggestedFor(Membership|TrainingPack|ClassPass $sale, int $count): array
    {
        $parts = [];

        foreach (PaymentAgreement::suggest($sale, $count) as $part) {
            $parts[(string) Str::uuid()] = ['due_on' => $part['due_on']->toDateString(), 'amount' => $part['amount']->toDecimal()];
        }

        return $parts;
    }

    /**
     * The form's parts as PaymentAgreement::agree() takes them.
     *
     * @param  array<array-key, mixed>  $parts
     * @return list<array{due_on: CarbonImmutable, amount: Money}>
     */
    private static function partsFrom(array $parts, Membership|TrainingPack|ClassPass $sale): array
    {
        return array_values(array_map(fn (array $part): array => [
            'due_on' => CarbonImmutable::parse((string) $part['due_on'])->startOfDay(),
            'amount' => Money::of((string) $part['amount'], $sale->price->currency),
        ], array_filter($parts, 'is_array')));
    }

    /**
     * What is owed less what the parts add up to so far, or null while an
     * amount can't be read.
     */
    private static function differenceIn(mixed $parts, Membership|TrainingPack|ClassPass $sale): ?Money
    {
        $left = Payment::balanceOf($sale)->balanceDue;

        foreach (is_array($parts) ? $parts : [] as $part) {
            try {
                $left = $left->subtract(Money::of((string) ($part['amount'] ?? ''), $left->currency));
            } catch (Throwable) {
                return null;
            }
        }

        return $left;
    }

    private static function sumInWords(mixed $parts, Membership|TrainingPack|ClassPass $sale): string
    {
        $difference = self::differenceIn($parts, $sale);

        return match (true) {
            $difference === null => __('Fill in every amount.'),
            $difference->isZero() => __('The parts add up to what is owed.'),
            $difference->isPositive() => __(':amount still to share out.', ['amount' => $difference->format()]),
            default => __(':amount more than is owed.', ['amount' => $difference->negate()->format()]),
        };
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
