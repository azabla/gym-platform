<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\PlatformActivity;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\Enums\PlatformActionKind;
use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Admin\Resources\Gyms\GymResource;
use App\Filament\Admin\Resources\PlatformActivity\Pages\ListPlatformActivity;
use App\Filament\Admin\Support\ChecksTheKindOfAdmin;
use App\Filament\Staff\Support\Tables;
use App\Reports\PlatformLogText;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who did what in the admin panel (ADR 0083), for full admins: to gyms, their
 * billing, plans, holidays and each other. Read only.
 */
class PlatformActivityResource extends Resource
{
    use ChecksTheKindOfAdmin;

    /** The platform's own time, as lines may be about no gym. */
    private const TIMEZONE = 'Africa/Addis_Ababa';

    protected static ?string $model = PlatformActivity::class;

    protected static ?string $modelLabel = 'line';

    protected static ?string $pluralModelLabel = 'Admin log';

    protected static ?string $navigationLabel = 'Admin log';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 8;

    protected static ?string $slug = 'log';

    /**
     * @return Builder<PlatformActivity>
     */
    public static function getEloquentQuery(): Builder
    {
        return PlatformActivity::query()->with(['admin', 'gym']);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedClipboardDocumentList, 'Nothing here', 'What admins do shows here as they do it. Try other filters.')
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('occurred_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('occurred_at')->label('When')->dateTime('j M Y, H:i', self::TIMEZONE)->sortable(),
                TextColumn::make('by')
                    ->label('Who')
                    ->state(fn (PlatformActivity $record): string => PlatformLogText::by($record))
                    ->weight(FontWeight::SemiBold),
                TextColumn::make('action')
                    ->label('What')
                    ->formatStateUsing(fn (PlatformAction $state): string => $state->label())
                    ->badge()
                    ->color(fn (PlatformAction $state): string => $state->isSerious() ? 'danger' : 'gray'),
                TextColumn::make('gym.name')
                    ->label('Gym')
                    ->placeholder('—')
                    ->url(fn (PlatformActivity $record): ?string => $record->organization_id === null ? null : GymResource::getUrl('view', ['record' => $record->organization_id])),
                TextColumn::make('details')
                    ->state(fn (PlatformActivity $record): string => PlatformLogText::of($record))
                    ->wrap(),
            ])
            ->filters([
                Tables::dateRange('done', 'occurred_at', 'Done', isMoment: true, timezone: self::TIMEZONE),
                SelectFilter::make('kind')
                    ->label('What')
                    ->native(false)
                    ->options(collect(PlatformActionKind::cases())->mapWithKeys(fn (PlatformActionKind $kind): array => [$kind->value => $kind->label()])->all())
                    ->query(fn (Builder $query, array $data): Builder => ($kind = PlatformActionKind::tryFrom((string) ($data['value'] ?? ''))) === null
                        ? $query
                        : $query->whereIn('action', $kind->actions())),
                SelectFilter::make('who')
                    ->native(false)
                    ->searchable()
                    ->options(fn (): array => self::everyoneInTheLog())
                    ->query(fn (Builder $query, array $data): Builder => match (true) {
                        blank($data['value'] ?? null) => $query,
                        $data['value'] === 'server' => $query->whereNull('user_id'),
                        default => $query->where('user_id', (int) $data['value']),
                    }),
                SelectFilter::make('gym')
                    ->native(false)
                    ->searchable()
                    ->options(fn (): array => Organization::query()->orderBy('name')->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('organization_id', (int) $data['value']) : $query),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlatformActivity::route('/'),
        ];
    }

    /**
     * Admins of today and before, and the server's commands.
     *
     * @return array<int|string, string>
     */
    private static function everyoneInTheLog(): array
    {
        $people = User::query()
            ->whereIn('id', PlatformActivity::query()->select('user_id')->whereNotNull('user_id'))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (User $user): array => [(int) $user->getKey() => $user->name])
            ->all();

        return $people + ['server' => 'Server command'];
    }
}
