<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * A staff member's own paid months (ADR 0080), with a payslip to print for
 * each. Nobody else's, and nothing before it is paid.
 */
class MyPay extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Shifts;

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'My pay';

    protected ?string $subheading = 'What you were paid each month, with a payslip to print.';

    public static function canAccess(): bool
    {
        return Gate::allows('seeOwnPay', MonthPay::class);
    }

    /**
     * In the menu once their pay is set, so a gym that pays staff another way
     * has no empty page there.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return parent::shouldRegisterNavigation() && self::canAccess() && PayTerms::query()->where('staff_id', app(CurrentStaff::class)->get()->id)->exists();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedWallet, __('Nothing paid yet'), __('A month shows here once it is paid.'))
            ->query(fn (): Builder => MonthPay::query()
                ->where('staff_id', app(CurrentStaff::class)->get()->id)
                ->whereNotNull('paid_at'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['lines', 'staff'])->orderByDesc('month'))
            ->description(fn (): ?string => self::advanceLeft())
            ->recordUrl(fn (MonthPay $record): string => self::payslipOf($record), shouldOpenInNewTab: true)
            ->columns([
                TextColumn::make('month')->label(__('Month'))
                    ->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn (MonthPay $record): string => Dates::month($record->month)),
                Tables::money('earned', fn (MonthPay $record): Money => $record->sheet()->earned(), __('Earned')),
                Tables::money('taken_off', fn (MonthPay $record): Money => $record->sheet()->takenOff(), __('Deductions')),
                Tables::money('net', fn (MonthPay $record): Money => $record->sheet()->net(), __('Paid'))
                    ->weight(FontWeight::Bold),
                TextColumn::make('paid_on')->label(__('Paid on'))
                    ->formatStateUsing(Dates::asDate())
                    ->description(fn (MonthPay $record): ?string => $record->expense_id === null ? null : Badges::label($record->paid_method)),
            ])
            ->recordActions([
                Action::make('payslip')->label(__('Payslip'))
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->url(fn (MonthPay $record): string => self::payslipOf($record), shouldOpenInNewTab: true),
            ]);
    }

    /**
     * The address of the payslip to read or print.
     */
    public static function payslipOf(MonthPay $pay): string
    {
        return Filament::getPanel('staff')->route('payslip', ['tenant' => Filament::getTenant(), 'pay' => $pay->id]);
    }

    /**
     * "You have 2,000.00 ETB of an advance left to give back."
     */
    private static function advanceLeft(): ?string
    {
        $staffId = app(CurrentStaff::class)->get()->id;
        $left = SalaryAdvance::leftOf([$staffId])[$staffId];

        return $left->isZero() ? null : __('You have :left of an advance left to give back.', ['left' => $left->format()]);
    }
}
