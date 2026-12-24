<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\MembershipStatus;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Sell personal training to the member (ADR 0052): a package on sale at the
 * branch, a trainer who works there, and a first day from today on. The
 * member then pays for it with Take payment, like a membership. The desk is
 * told when the member has no valid membership, but may still sell.
 */
class SellTrainingAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'sellTraining';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Sell training'))
            ->icon(Heroicon::OutlinedRectangleStack)
            ->modalIcon(Heroicon::OutlinedRectangleStack)
            ->modalWidth(Width::Large)
            ->color('gray')
            ->modalDescription(fn (Member $record): string => __('Personal training for :name. They pay for it afterwards with Take payment.', ['name' => $record->full_name]))
            ->visible(fn (Member $record): bool => Gate::allows('create', TrainingPack::class) && ! $record->trashed())
            ->schema(fn (Member $record): array => [
                Grid::make(2)->schema([
                    Select::make('branch_id')
                        ->label(__('Branch'))
                        ->required()
                        ->native(false)
                        ->options(fn (): array => self::staff()->branchesWorkedAt()->pluck('name', 'id')->all())
                        ->default(fn (): ?int => self::staff()->worksAt($record->homeBranch) ? $record->home_branch_id : null)
                        ->live(),
                    DatePicker::make('starts_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('Starts on'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->minDate(self::today()->toDateString())
                        ->default(self::today()->toDateString()),
                ]),
                Select::make('training_package_id')
                    ->label(__('Training package'))
                    ->required()
                    ->native(false)
                    ->options(fn (Get $get): array => is_numeric($get('branch_id'))
                        ? TrainingPackage::query()->onSaleAt((int) $get('branch_id'))->orderBy('name')->pluck('name', 'id')->all()
                        : [])
                    ->helperText(__('The packages on sale at the branch.'))
                    ->live(),
                Select::make('trainer_staff_id')
                    ->label(__('Trainer'))
                    ->required()
                    ->native(false)
                    ->options(fn (Get $get): array => self::trainersAt($get('branch_id')))
                    ->helperText(__('Trainers who work at the branch.')),
                ...SaleDiscountFields::fields($record, fn (Get $get): ?Sale => self::saleOf($get('training_package_id'))),
                TextEntry::make('summary')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->color('gray')
                    ->state(fn (Get $get): string => self::summaryOf($get('training_package_id'), $get('starts_on'))),
                AgreePartsAction::switchToAgreeAfterwards(),
                TextEntry::make('no_membership')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->color('warning')
                    ->visible(fn (): bool => ! self::hasValidMembership($record))
                    ->state(__('This member has no valid membership today. You can still sell training.')),
            ])
            ->action(function (array $data, Member $record, Action $action): void {
                $package = TrainingPackage::query()->findOrFail((int) $data['training_package_id']);
                $trainer = Staff::query()->findOrFail((int) $data['trainer_staff_id']);
                $branch = Branch::query()->findOrFail((int) $data['branch_id']);

                $salePrice = SaleDiscountFields::priceFrom($data, $record, self::saleOf($package->id) ?? throw new LogicException('No package.'), $action);

                try {
                    $pack = TrainingPack::sell($record, $package, $trainer, $branch, CarbonImmutable::parse((string) $data['starts_on']), self::staff(), $salePrice);
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(__(':package sold, with :trainer, for :price.', ['package' => $package->name, 'trainer' => $trainer->user->name, 'price' => $salePrice->price->format()]))
                    ->body(__('Take the payment from its page.'))
                    ->send();

                $action->redirect(AgreePartsAction::pageAfterSelling(TrainingPackResource::class, $pack, $data));
            });
    }

    /**
     * The training package chosen, as Pricing sees a sale (ADR 0058).
     */
    public static function saleOf(mixed $packageId): ?Sale
    {
        $package = is_numeric($packageId) ? TrainingPackage::query()->find((int) $packageId) : null;

        return $package === null ? null : new Sale(SaleKind::Training, $package->id, $package->name, $package->price);
    }

    /**
     * The trainers who work at the branch, by name.
     *
     * @return array<int, string>
     */
    public static function trainersAt(mixed $branchId): array
    {
        $branch = is_numeric($branchId) ? Branch::query()->find((int) $branchId) : null;

        if ($branch === null) {
            return [];
        }

        return Staff::query()->where('role', StaffRole::Trainer)->with('user')->get()
            ->filter(fn (Staff $staff): bool => TrainingPack::canTrainAt($staff, $branch))
            ->mapWithKeys(fn (Staff $staff): array => [$staff->id => (string) $staff->user?->name])
            ->sort()
            ->all();
    }

    /**
     * "10 sessions for 6,000.00 ETB, to use by 28 Jan 2027", for the package and day chosen.
     */
    private static function summaryOf(mixed $packageId, mixed $startsOn): string
    {
        $package = is_numeric($packageId) ? TrainingPackage::query()->find((int) $packageId) : null;

        if ($package === null || ! is_string($startsOn) || $startsOn === '') {
            return __('Choose a package to see its sessions, price and last day.');
        }

        return __(':sessions for :price, to use by :last_day.', [
            'sessions' => trans_choice('{1} 1 session|[2,*] :count sessions', $package->sessions_count),
            'price' => $package->price->format(),
            'last_day' => Dates::long($package->endsOnFor(CarbonImmutable::parse($startsOn))),
        ]);
    }

    private static function hasValidMembership(Member $member): bool
    {
        $today = self::today();

        return Membership::query()->whereBelongsTo($member)->notCancelled()->get()
            ->contains(fn (Membership $membership): bool => in_array($membership->statusOn($today), [MembershipStatus::Active, MembershipStatus::Frozen], true));
    }

    private static function staff(): Staff
    {
        return app(CurrentStaff::class)->get();
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
