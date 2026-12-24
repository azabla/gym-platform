<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * The browsers that show a branch's clock-in code (ADR 0079), for owners and
 * managers to see which there are and remove one that is lost or no longer at
 * the branch. They are set up on the door screen itself.
 */
class ClockInScreens extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDeviceTablet;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Shifts;

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Clock-in screens';

    protected ?string $subheading = 'The tablets and computers that show the code staff clock in with. Open the Door screen on one at the branch to add it.';

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', ClockInScreen::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('doorScreen')->label(__('Door screen'))
                ->icon(Heroicon::OutlinedTv)
                ->color('gray')
                ->url(DoorScreen::getUrl()),
        ];
    }

    public function table(Table $table): Table
    {
        $timezone = app(CurrentOrganization::class)->get()->timezone;

        return Tables::standard($table, Heroicon::OutlinedDeviceTablet, __('No screen shows the code yet'), __('Open the Door screen on the tablet or computer at the branch and press Show the clock-in code here.'))
            ->query(fn (): Builder => ClockInScreen::query()->working()->whereIn('branch_id', app(CurrentStaff::class)->get()->branchesWorkedAt()->modelKeys()))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['branch', 'setUpBy.user']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->weight(FontWeight::SemiBold),
                TextColumn::make('branch.name')->label(__('Branch')),
                TextColumn::make('setUpBy.user.name')->label(__('Set up by')),
                TextColumn::make('created_at')->label(__('Set up'))->formatStateUsing(Dates::asDateTime($timezone)),
                TextColumn::make('last_seen_at')->label(__('Last seen'))->formatStateUsing(Dates::asDateTime($timezone))->placeholder(__('Not yet')),
            ])
            ->filters([
                SelectFilter::make('branch_id')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                Action::make('remove')->label(__('Remove'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Remove this screen?'))
                    ->modalDescription(__('It stops showing the code, and the code it shows now no longer works.'))
                    ->visible(fn (ClockInScreen $record): bool => Gate::allows('delete', $record))
                    ->action(function (ClockInScreen $record): void {
                        $record->remove(CarbonImmutable::now());

                        Notification::make()->success()->title(__('Screen removed.'))->send();
                    }),
            ]);
    }
}
