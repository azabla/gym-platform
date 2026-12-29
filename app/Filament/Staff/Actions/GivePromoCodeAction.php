<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Give the member a promo code of their own (ADR 0061), such as a win-back
 * or an apology: used once, by them only, ending after the days the gym chose unless staff
 * choose another day. The member is told the code.
 */
class GivePromoCodeAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'givePromoCode';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Give a promo code'))
            ->icon(Heroicon::OutlinedGift)
            ->modalIcon(Heroicon::OutlinedGift)
            ->modalHeading(fn (Member $record): string => __('A promo code for :member', ['member' => $record->full_name]))
            ->modalDescription(__('Only this member can use it, once. They are told the code in the app, or by SMS if they don\'t use it.'))
            ->visible(fn (Member $record): bool => ! $record->isBeingErased() && Gate::allows('giveTo', [PromoCode::class, $record]))
            ->fillForm(fn (): array => self::defaults())
            ->schema(self::fields(offerRequired: false))
            ->action(function (array $data, Member $record, Action $action): void {
                self::haltUnlessItCoversSomething($data, $action);

                $promoCode = PromoCode::giveTo(
                    $record,
                    (string) $data['discount'],
                    app(CurrentStaff::class)->get(),
                    self::today(),
                    endsOn: CarbonImmutable::parse((string) $data['ends_on']),
                    coversPlans: (bool) $data['covers_plans'],
                    training: (bool) $data['covers_training'] ? Coverage::All : Coverage::None,
                    classPasses: (bool) $data['covers_class_passes'] ? Coverage::All : Coverage::None,
                    note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                    offer: filled($data['offer'] ?? null) ? (string) $data['offer'] : null,
                );

                Notification::make()->success()
                    ->title(__('Promo code :code given.', ['code' => $promoCode->code]))
                    ->body(__(':member has been told the code.', ['member' => $record->full_name]))
                    ->send();
            });
    }

    /**
     * What the form starts with: everything covered, ending after the days the gym chose.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'ends_on' => self::today()->addDays(GymRules::of(app(CurrentOrganization::class)->get())->promo_code_days)->toDateString(),
            'covers_plans' => true,
            'covers_training' => true,
            'covers_class_passes' => true,
        ];
    }

    /**
     * The form, for one member or, with the offer's name required, for many (ADR 0062).
     *
     * @return array<int, Component>
     */
    public static function fields(bool $offerRequired): array
    {
        return [
            TextInput::make('offer')->label(__('Offer'))
                ->maxLength(60)
                ->required($offerRequired)
                ->placeholder(__('Win back December'))
                ->prefixIcon(Heroicon::OutlinedMegaphone)
                ->helperText($offerRequired
                    ? __('A name for the offer, so its codes are found and counted together.')
                    : __('Optional: a name its codes share, to find and count them together.')),
            Section::make(__('The discount'))
                ->description(__('A percentage or an amount off, and until when.'))
                ->icon(Heroicon::OutlinedReceiptPercent)
                ->schema([
                    TextInput::make('discount')->label(__('Discount'))
                        ->required()
                        ->maxLength(20)
                        ->placeholder('20% or 500')
                        ->live(debounce: 500)
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            try {
                                Discount::parse(trim((string) $value), '');
                            } catch (InvalidDiscount) {
                                $fail(__('Type a percentage such as 20% or an amount such as 500.'));
                            }
                        })
                        ->helperText(fn (Get $get): string => self::previewOf((string) $get('discount'))),
                    DatePicker::make('ends_on')->hint(Dates::otherCalendarHint())
                        ->label(__('Last day'))
                        ->required()
                        ->minDate(fn (): string => self::today()->toDateString()),
                ])->columns(2),
            Section::make(__('What it covers'))
                ->description(__('Everything by default. For chosen plans or packages, edit it under Promo codes afterwards.'))
                ->icon(Heroicon::OutlinedSquares2x2)
                ->schema([
                    Toggle::make('covers_plans')->label(__('Memberships')),
                    Toggle::make('covers_training')->label(__('Personal training')),
                    Toggle::make('covers_class_passes')->label(__('Class passes')),
                ])->columns(3),
            Textarea::make('note')->label(__('Why it was given'))
                ->maxLength(200)
                ->rows(2)
                ->placeholder(__('Sorry about the broken shower'))
                ->helperText(__('For staff only; the member doesn\'t see it.')),
        ];
    }

    /**
     * Stop when the code would cover nothing at all.
     *
     * @param  array<string, mixed>  $data
     */
    public static function haltUnlessItCoversSomething(array $data, Action $action): void
    {
        if ((bool) $data['covers_plans'] || (bool) $data['covers_training'] || (bool) $data['covers_class_passes']) {
            return;
        }

        Notification::make()->danger()->title(__('Choose at least one thing the code covers.'))->send();
        $action->halt();
    }

    /**
     * "500.00 ETB off a 2,000.00 ETB sale leaves 1,500.00 ETB", for a feel of the discount.
     */
    private static function previewOf(string $typed): string
    {
        if (blank($typed)) {
            return __('Such as 20% for a fifth off, or 500 for 500 birr off.');
        }

        try {
            $example = Money::of('2,000');
            $price = Discount::parse(trim($typed), '')->appliedTo($example);
        } catch (InvalidDiscount) {
            return __('Type a percentage such as 20% or an amount such as 500.');
        }

        return __('On a sale of :list, the member pays :price.', ['list' => $example->format(), 'price' => $price->format()]);
    }

    public static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
