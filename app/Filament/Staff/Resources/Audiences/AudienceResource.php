<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Audiences;

use App\Audiences\AudienceMembers;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Enums\Gender;
use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Audiences\Pages\EditAudience;
use App\Filament\Staff\Resources\Audiences\Pages\ListAudiences;
use App\Filament\Staff\Support\AudienceFilters;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

/**
 * The gym's saved audiences (ADR 0065): each with the filters that find
 * its members and how many it holds now, at the staff member's branches.
 * Audiences are saved from the Members list; here they are opened there
 * again, changed or archived.
 */
class AudienceResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = Audience::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Audience'))
                ->description(__('Who is in it is worked out each time it is used, so it follows the members.'))
                ->icon(Heroicon::OutlinedUserGroup)
                ->schema([
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(60)->placeholder(__('To win back at Main')),
                ]),
            Section::make(__('Members it holds'))
                ->description(__('The filters of the Members list. At least one.'))
                ->icon(Heroicon::OutlinedFunnel)
                ->columns(2)
                ->schema([
                    Select::make('home_branch_id')->label(__('Home branch'))->native(false)
                        ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                        ->placeholder(__('Any')),
                    Select::make('membership_today')->label(__('Membership today'))->native(false)
                        ->options(AudienceFilters::membershipTodayOptions())
                        ->placeholder(__('Any')),
                    Select::make('discount_group_id')->label(__('Discount group'))->native(false)
                        ->options(fn (): array => DiscountGroup::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->placeholder(__('Any')),
                    Select::make('gender')->label(__('Gender'))->native(false)
                        ->options(Badges::options(Gender::class))
                        ->placeholder(__('Any')),
                    DatePicker::make('registered_from')->hint(Dates::otherCalendarHint())->label(__(':label from', ['label' => __('Registered')])),
                    DatePicker::make('registered_to')->hint(Dates::otherCalendarHint())->label(__(':label to', ['label' => __('Registered')]))->afterOrEqual('registered_from'),
                    Toggle::make('owes')->label(__('Owes money')),
                    Toggle::make('to_win_back')->label(__('To win back')),
                    Toggle::make('missed_classes')->label(__('Missed classes')),
                    Toggle::make('sent_by_a_member')->label(__('Sent by a member')),
                    Toggle::make('late_with_a_part')->label(__('Late with a part')),
                ]),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedUserGroup, __('No audiences yet'), __('On the Members list, set filters such as To win back, then choose Save as audience.'))
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('createdBy.user'))
            ->searchPlaceholder(__('Name'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->weight(FontWeight::SemiBold)->searchable()->sortable(),
                TextColumn::make('rules')->label(__('Members it holds'))
                    ->badge()
                    ->color('gray')
                    ->state(fn (Audience $record): array => AudienceFilters::describe($record->audienceRules())),
                TextColumn::make('members_now')->label(__('Members now'))
                    ->alignEnd()
                    ->state(fn (Audience $record, HasTable $livewire): string => number_format(self::countsOnThePage($livewire)[$record->id] ?? 0)),
                TextColumn::make('createdBy.user.name')->label(__('Saved by'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TrashedFilter::make()->label(__('Archived')),
                SelectFilter::make('created_by_staff_id')->label(__('Saved by'))->native(false)->relationship('createdBy.user', 'name'),
            ])
            ->recordActions([
                Action::make('openInMembers')->label(__('Open in Members'))
                    ->icon(Heroicon::OutlinedFunnel)
                    ->url(fn (Audience $record): string => AudienceFilters::membersUrl($record->audienceRules())),
                EditAction::make(),
                DeleteAction::make()->label(__('Archive'))->modalHeading(__('Archive this audience?'))
                    ->modalDescription(__('It can no longer be chosen. Offers and announcements already set to go to it still go.')),
                RestoreAction::make(),
            ]);
    }

    /**
     * @return Builder<Audience>
     */
    public static function getEloquentQuery(): Builder
    {
        return Audience::query()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAudiences::route('/'),
            'edit' => EditAudience::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * The rules on the form, as the form's fields hold them.
     *
     * @param  array<string, mixed>  $data
     */
    public static function rulesIn(array $data): AudienceRules
    {
        return AudienceRules::fromArray($data);
    }

    /**
     * How many members each audience on the page holds now, counted once
     * for the page.
     *
     * @return array<int, int>
     */
    private static function countsOnThePage(HasTable $livewire): array
    {
        static $counts = [];
        $records = Tables::pageRecords($livewire);
        $key = implode(',', array_map(fn ($record): string => (string) $record->getKey(), $records));

        return $counts[$key] ??= AudienceMembers::countsOf(array_values(array_filter($records, fn ($record): bool => $record instanceof Audience)), app(CurrentStaff::class)->get());
    }
}
