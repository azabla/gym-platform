<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * What a gym gives for bringing a friend (ADR 0076): owners set the
 * member's reward and the friend's welcome, or leave both empty to turn it
 * off. Codes already given stay as they are.
 */
class ReferralTermsAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'changeReferralTerms';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Change'))
            ->modalHeading(__('Change refer a friend'))
            ->icon(Heroicon::OutlinedGift)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedGift)
            ->modalWidth(Width::Large)
            ->modalDescription(__('Each side gets a promo code of their own. Leave both empty to turn it off; codes already given stay.'))
            ->visible(fn (): bool => Gate::allows('update', app(CurrentOrganization::class)->get()) && app(Packages::class)->includes(Feature::Offers))
            ->fillForm(fn (): array => self::terms()->only(['reward', 'welcome']))
            ->schema([
                self::discountField('reward')
                    ->label(__('The member gets'))
                    ->helperText(__('Once the friend\'s first plan is paid in full. It is for memberships, training and class passes, and lasts :days days.', ['days' => GymRules::of(app(CurrentOrganization::class)->get())->reward_code_days])),
                self::discountField('welcome')
                    ->label(__('The friend gets'))
                    ->helperText(__('When they are registered. It is for a membership, and lasts :days days.', ['days' => GymRules::of(app(CurrentOrganization::class)->get())->welcome_code_days])),
            ])
            ->action(function (array $data): void {
                $terms = self::terms();
                $terms->set($data['reward'] ?? null, $data['welcome'] ?? null);

                Notification::make()->success()
                    ->title($terms->areOn() ? __('Refer a friend is on.') : __('Refer a friend is off.'))
                    ->send();
            });
    }

    private static function discountField(string $name): TextInput
    {
        return TextInput::make($name)
            ->maxLength(20)
            ->placeholder('10% or 300')
            ->prefixIcon(Heroicon::OutlinedReceiptPercent)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    Discount::parse(trim((string) $value), '');
                } catch (InvalidDiscount) {
                    $fail(__('Type a percentage such as 20% or an amount such as 500.'));
                }
            });
    }

    private static function terms(): ReferralTerms
    {
        return ReferralTerms::of(app(CurrentOrganization::class)->get());
    }
}
