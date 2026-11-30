<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassTypes;

use App\Domains\Classes\Models\ClassType;
use App\Domains\Memberships\Models\Plan;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\ClassTypes\Pages\CreateClassType;
use App\Filament\Staff\Resources\ClassTypes\Pages\EditClassType;
use App\Filament\Staff\Resources\ClassTypes\Pages\ListClassTypes;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * The group classes the gym runs (ADR 0055), such as Boxing or Yoga, and the
 * plans that let members take them: every plan, or only chosen ones.
 */
class ClassTypeResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = ClassType::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Classes;

    protected static ?int $navigationSort = 9;

    public static function getModelLabel(): string
    {
        return __('class type');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Class types');
    }

    public static function getNavigationLabel(): string
    {
        return __('Class types');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Class'))
                    ->description(__('As members see it on the timetable in the app.'))
                    ->icon(Heroicon::OutlinedSquares2x2)
                    ->schema([
                        TextInput::make('name')->label(__('Name'))
                            ->placeholder(__('Boxing'))
                            ->required()
                            ->maxLength(100)
                            ->rules(fn (?ClassType $record): array => [self::nameNoOtherClassHas($record)]),
                        Textarea::make('description')->label(__('Description'))
                            ->placeholder(__('Pads, bags and footwork. Gloves are lent at the desk.'))
                            ->maxLength(1000)
                            ->rows(2)
                            ->autosize(),
                    ]),
                Section::make(__('Who can take it'))
                    ->description(__('Members take classes through their plan. Members without such a plan can\'t book it.'))
                    ->icon(Heroicon::OutlinedTag)
                    ->schema([
                        Toggle::make('in_every_plan')
                            ->label(__('In every plan'))
                            ->default(true)
                            ->live(),
                        Select::make('plan_ids')
                            ->label(__('Plans'))
                            ->multiple()
                            ->native(false)
                            ->required(fn (Get $get): bool => ! $get('in_every_plan'))
                            ->visible(fn (Get $get): bool => ! $get('in_every_plan'))
                            ->options(fn (): array => Plan::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->helperText(__('Members whose membership is of one of these plans can book it.')),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedSquares2x2, __('No classes yet'), __('Add the group classes you run, such as Boxing or Yoga, then put them on the timetable.'))
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('plans'))
            ->searchPlaceholder(__('Class name'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (ClassType $record): ?string => $record->description === null ? null : str($record->description)->limit(60)->toString())
                    ->searchable()
                    ->sortable(),
                TextColumn::make('plans_list')->label(__('In plans'))
                    ->badge()
                    ->color(fn (ClassType $record): string => $record->in_every_plan ? 'primary' : 'gray')
                    ->state(fn (ClassType $record): array => $record->in_every_plan ? [__('Every plan')] : $record->plans->sortBy('name')->pluck('name')->all()),
            ])
            ->filters([
                TernaryFilter::make('in_every_plan')->label(__('In plans'))
                    ->native(false)
                    ->placeholder(__('Every class'))
                    ->trueLabel(__('In every plan'))
                    ->falseLabel(__('In chosen plans')),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClassTypes::route('/'),
            'create' => CreateClassType::route('/create'),
            'edit' => EditClassType::route('/{record}/edit'),
        ];
    }

    /**
     * Save the class type from the form, and the plans it is in.
     *
     * @param  array<string, mixed>  $data
     */
    public static function saveClassType(ClassType $classType, array $data): ClassType
    {
        return DB::transaction(function () use ($classType, $data): ClassType {
            $classType->fill(['name' => $data['name'], 'description' => $data['description'] ?? null])->save();

            ($data['in_every_plan'] ?? true)
                ? $classType->includeInEveryPlan()
                : $classType->includeOnlyIn(...Plan::query()->whereKey(array_map('intval', (array) ($data['plan_ids'] ?? [])))->get()->all());

            return $classType;
        });
    }

    public static function archiveAction(): Action
    {
        return Action::make('archive')->label(__('Archive'))
            ->color('danger')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->requiresConfirmation()
            ->modalHeading(__('Archive this class?'))
            ->modalDescription(__('No new classes of it are put on the timetable. Classes already on it go ahead.'))
            ->visible(fn (ClassType $record): bool => Gate::allows('delete', $record))
            ->action(function (ClassType $record, Action $action): void {
                $record->delete();

                Notification::make()->success()->title(__('Class archived.'))->send();

                $action->redirect(self::getUrl('index'));
            });
    }

    private static function nameNoOtherClassHas(?ClassType $ignoring): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoring): void {
            if (is_string($value) && ClassType::nameTakenBy($value, $ignoring) !== null) {
                $fail(__('Another class of this gym already has this name.'));
            }
        };
    }
}
