<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassBookings;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\ClassBookings\Pages\ListClassBookings;
use App\Filament\Staff\Resources\GroupClasses\GroupClassResource;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

/**
 * Every member's places in classes (ADR 0055): who booked what, who came and
 * who didn't. A member's page links here for their history; the status
 * filter finds the no-shows. Staff see the classes at their branches, a
 * trainer only those they teach.
 */
class ClassBookingResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = ClassBooking::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Classes;

    protected static ?int $navigationSort = 3;

    public static function getModelLabel(): string
    {
        return __('booking');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Bookings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Bookings');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedClipboardDocumentCheck, __('No bookings here'), __('Members book classes in the app or at the desk. Change the filters to see more.'))
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'groupClass.classType', 'groupClass.branch', 'bookedBy.user', 'classPass']))
            ->searchPlaceholder(__('Member name'))
            ->columns([
                TextColumn::make('member.full_name')->label(__('Member'))->weight(FontWeight::SemiBold)
                    ->description(fn (ClassBooking $record): string => (string) $record->member?->phone)
                    ->searchable(),
                TextColumn::make('groupClass.classType.name')->label(__('Class'))->badge()->color('primary')
                    ->url(fn (ClassBooking $record): string => GroupClassResource::getUrl('view', ['record' => $record->group_class_id])),
                TextColumn::make('when')->label(__('When'))
                    ->state(fn (ClassBooking $record): string => $record->groupClass === null ? '' : GroupClassResource::whenOf($record->groupClass)),
                Tables::badge('status'),
                TextColumn::make('groupClass.branch.name')->label(__('Branch'))->badge()->color('gray')->toggleable(),
                TextColumn::make('booked_with')->label(__('Booked with'))
                    ->badge()
                    ->color(fn (ClassBooking $record): string => $record->class_pass_id === null ? 'gray' : 'info')
                    ->state(fn (ClassBooking $record): string => $record->bookedWith())
                    ->toggleable(),
                TextColumn::make('booked_by')->label(__('Booked'))
                    ->state(fn (ClassBooking $record): string => $record->booked_by_staff_id === null ? __('In the app') : (string) $record->bookedBy?->user?->name)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('member')->label(__('Member'))->native(false)->relationship('member', 'full_name')->searchable(),
                SelectFilter::make('status')->label(__('Status'))->native(false)->options(Badges::options(ClassBookingStatus::class)),
                SelectFilter::make('booked_with')->label(__('Booked with'))
                    ->native(false)
                    ->options(['plan' => __('Plan'), 'class_pass' => __('Class pass')])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'plan' => $query->whereNull('class_pass_id'),
                        'class_pass' => $query->whereNotNull('class_pass_id'),
                        default => $query,
                    }),
                SelectFilter::make('class_type')->label(__('Class'))
                    ->native(false)
                    ->relationship('groupClass.classType', 'name', fn (Builder $query): Builder => $query->withoutGlobalScope(SoftDeletingScope::class)),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => self::theirBranches()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereRelation('groupClass', 'branch_id', (int) $data['value'])
                        : $query),
                Tables::dateRange('booked', 'created_at', __('Booked'), isMoment: true),
            ]);
    }

    /**
     * @return Builder<ClassBooking>
     */
    public static function getEloquentQuery(): Builder
    {
        $staff = app(CurrentStaff::class)->get();
        $branchIds = $staff->limitedToBranchIds();

        return ClassBooking::query()
            ->when($branchIds !== null, fn (Builder $query) => $query->whereHas('groupClass', fn (Builder $classes) => $classes->whereIn('branch_id', $branchIds)))
            ->when($staff->role === StaffRole::Trainer, fn (Builder $query) => $query->whereHas('groupClass', fn (Builder $classes) => $classes->where('trainer_staff_id', $staff->id)));
    }

    public static function canViewAny(): bool
    {
        return app(CurrentStaff::class)->has() && app(Packages::class)->shows(Feature::Classes);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClassBookings::route('/'),
        ];
    }

    /**
     * @return Builder<Branch>
     */
    private static function theirBranches(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? Branch::query() : Branch::query()->whereKey($branchIds);
    }
}
