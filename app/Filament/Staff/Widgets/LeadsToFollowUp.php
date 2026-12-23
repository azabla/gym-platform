<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets;

use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Models\Lead;
use App\Filament\Staff\Resources\Leads\LeadResource;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Open leads to follow up today, or that should have been (ADR 0075), the
 * longest waiting first, for those who work with leads.
 */
class LeadsToFollowUp extends TableWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Gate::allows('viewAny', Lead::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Leads to follow up'))
            ->query(fn (): Builder => Lead::query()->atAnyOf($this->branchIds())->dueBy($this->gym()->today())->with(['assignedTo.user'])->orderBy('next_follow_up_on')->orderBy('id'))
            ->columns([
                TextColumn::make('full_name')->label(__('Name')),
                TextColumn::make('phone')->label(__('Phone')),
                TextColumn::make('status')->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (LeadStatus $state): string => Badges::label($state))
                    ->color(fn (LeadStatus $state): string => Badges::color($state)),
                TextColumn::make('next_follow_up_on')->label(__('Follow up on'))->formatStateUsing(Dates::asDate()),
                TextColumn::make('assignedTo.user.name')->label(__('Assigned to'))->placeholder(__('Nobody')),
                TextColumn::make('interest')->label(__('What they want'))->limit(40),
            ])
            ->recordUrl(fn (Lead $record): string => LeadResource::getUrl('view', ['record' => $record]))
            ->emptyStateIcon(Heroicon::OutlinedMegaphone)
            ->emptyStateHeading(__('No leads to follow up'))
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5);
    }
}
