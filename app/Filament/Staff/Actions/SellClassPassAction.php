<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Support\Dates;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Sell a class pass to the member (ADR 0057): a pass on sale at the branch,
 * from today. The member then pays for it with Take payment, as for training.
 */
class SellClassPassAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'sellClassPass';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Sell class pass'))
            ->icon(Heroicon::OutlinedTicket)
            ->modalIcon(Heroicon::OutlinedTicket)
            ->modalWidth(Width::Large)
            ->color('gray')
            ->modalDescription(fn (Member $record): string => __('Group classes for :name without a plan that includes them. They pay for it afterwards with Take payment.', ['name' => $record->full_name]))
            ->visible(fn (Member $record): bool => Gate::allows('create', ClassPass::class) && ! $record->trashed())
            ->schema(fn (Member $record): array => [
                Select::make('branch_id')
                    ->label(__('Branch'))
                    ->required()
                    ->native(false)
                    ->options(fn (): array => self::staff()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->default(fn (): ?int => self::staff()->worksAt($record->homeBranch) ? $record->home_branch_id : null)
                    ->live(),
                Select::make('class_pass_type_id')
                    ->label(__('Class pass'))
                    ->required()
                    ->native(false)
                    ->options(fn (Get $get): array => is_numeric($get('branch_id'))
                        ? ClassPassType::query()->onSaleAt((int) $get('branch_id'))->orderBy('name')->pluck('name', 'id')->all()
                        : [])
                    ->helperText(__('The passes on sale at the branch.'))
                    ->live(),
                ...SaleDiscountFields::fields($record, fn (Get $get): ?Sale => self::saleOf($get('class_pass_type_id'))),
                TextEntry::make('summary')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->color('gray')
                    ->state(fn (Get $get): string => self::summaryOf($get('class_pass_type_id'))),
                AgreePartsAction::switchToAgreeAfterwards(),
            ])
            ->action(function (array $data, Member $record, Action $action): void {
                $passType = ClassPassType::query()->findOrFail((int) $data['class_pass_type_id']);
                $branch = Branch::query()->findOrFail((int) $data['branch_id']);

                $salePrice = SaleDiscountFields::priceFrom($data, $record, self::saleOf($passType->id) ?? throw new LogicException('No pass type.'), $action);

                try {
                    $pass = ClassPass::sell($record, $passType, $branch, self::staff(), $salePrice);
                } catch (ClassRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(__(':pass sold for :price.', ['pass' => $passType->name, 'price' => $salePrice->price->format()]))
                    ->body(__('Take the payment from its page.'))
                    ->send();

                $action->redirect(AgreePartsAction::pageAfterSelling(ClassPassResource::class, $pass, $data));
            });
    }

    /**
     * "10 classes for 1,500.00 ETB, to use by 29 January 2027", for the pass chosen.
     */
    private static function summaryOf(mixed $passTypeId): string
    {
        $passType = is_numeric($passTypeId) ? ClassPassType::query()->find((int) $passTypeId) : null;

        if ($passType === null) {
            return __('Choose a pass to see its classes, price and last day.');
        }

        $covers = $passType->covers_every_class
            ? __('Every class.')
            : __('Only :classes.', ['classes' => $passType->classTypes()->orderBy('name')->pluck('name')->implode(', ')]);

        return __(':classes for :price, to use by :last_day.', [
            'classes' => trans_choice('{1} 1 class|[2,*] :count classes', $passType->classes_count),
            'price' => $passType->price->format(),
            'last_day' => Dates::long($passType->endsOnFor(app(CurrentOrganization::class)->get()->today())),
        ]).' '.$covers;
    }

    /**
     * The class pass chosen, as Pricing sees a sale (ADR 0058).
     */
    public static function saleOf(mixed $passTypeId): ?Sale
    {
        $passType = is_numeric($passTypeId) ? ClassPassType::query()->find((int) $passTypeId) : null;

        return $passType === null ? null : new Sale(SaleKind::ClassPass, $passType->id, $passType->name, $passType->price);
    }

    private static function staff(): Staff
    {
        return app(CurrentStaff::class)->get();
    }
}
