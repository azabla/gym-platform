<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Lets owners switch off the features their gym doesn't use, and on again
 * (ADR 0082), of those its platform plan includes. What is still open in one
 * is said before it is switched off.
 */
class ChooseFeaturesAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'chooseFeatures';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Change'))
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedPuzzlePiece)
            ->modalHeading(__('What the gym uses'))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription(__('Untick what the gym doesn\'t use. Nothing new starts in it, and it leaves the menus and the members app once what is open is finished. Nothing is deleted, and the price of your platform plan stays the same.'))
            ->visible(fn (): bool => Gate::allows('update', self::gym()))
            ->fillForm(fn (): array => ['features' => array_map(fn (Feature $feature): string => $feature->value, app(Packages::class)->of()->features)])
            ->schema(fn (): array => [
                CheckboxList::make('features')
                    ->label(__('Used at the gym'))
                    ->options(self::each(fn (Feature $feature): string => __($feature->label())))
                    ->descriptions(self::each(fn (Feature $feature): string => __($feature->description())))
                    ->columns(['default' => 1, 'md' => 2])
                    ->live(),
                TextEntry::make('open')
                    ->label(__('Still to finish in what you switch off'))
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->iconColor('warning')
                    ->state(fn (Get $get): array => self::openIn(self::unticked((array) $get('features'))))
                    ->visible(fn (Get $get): bool => self::openIn(self::unticked((array) $get('features'))) !== [])
                    ->listWithLineBreaks(),
            ])
            ->action(function (array $data): void {
                Gate::authorize('update', self::gym());
                HiddenFeature::setTo(self::gym(), self::unticked((array) ($data['features'] ?? [])), app(CurrentStaff::class)->get());

                Notification::make()->success()->title(__('Saved.'))->send();
            });
    }

    /**
     * What is open in each of the features, such as "Member invoices: 3 invoices to be paid".
     *
     * @param  list<Feature>  $features
     * @return list<string>
     */
    public static function openIn(array $features): array
    {
        $lines = [];

        foreach ($features as $feature) {
            $open = app(Packages::class)->openIn($feature);

            if ($open !== []) {
                $lines[] = __(':feature: :open', ['feature' => __($feature->label()), 'open' => implode(', ', $open)]);
            }
        }

        return $lines;
    }

    /**
     * @param  array<array-key, mixed>  $ticked
     * @return list<Feature>
     */
    private static function unticked(array $ticked): array
    {
        return array_values(array_filter(app(Packages::class)->inPlan()->features, fn (Feature $feature): bool => ! in_array($feature->value, $ticked, true)));
    }

    /**
     * @param  callable(Feature): string  $text
     * @return array<string, string>
     */
    private static function each(callable $text): array
    {
        $texts = [];

        foreach (app(Packages::class)->inPlan()->features as $feature) {
            $texts[$feature->value] = $text($feature);
        }

        return $texts;
    }

    private static function gym(): Organization
    {
        return app(CurrentOrganization::class)->get();
    }
}
