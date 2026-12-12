<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Audiences\AudienceMembers;
use App\Domains\Members\Models\Audience;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\Audiences\AudienceResource;
use App\Filament\Staff\Support\AudienceFilters;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Save the Members list's filters as an audience (ADR 0065), to give an
 * offer or send an announcement to later: who is in it is worked out each
 * time it is used. The list needs at least one filter set.
 */
class SaveAudienceAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'saveAudience';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Save as audience'))
            ->icon(Heroicon::OutlinedUserGroup)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedUserGroup)
            ->modalHeading(__('Save these filters as an audience'))
            ->modalDescription(fn (ListRecords $livewire): string => self::summaryOf($livewire))
            ->visible(fn (): bool => Gate::allows('create', Audience::class))
            ->schema([
                TextInput::make('name')->label(__('Name'))
                    ->required()
                    ->maxLength(60)
                    ->placeholder(__('To win back at Main'))
                    ->prefixIcon(Heroicon::OutlinedUserGroup)
                    ->helperText(__('Who is in it is worked out each time it is used, so it follows the members.')),
            ])
            ->action(function (array $data, ListRecords $livewire, Action $action): void {
                $rules = AudienceFilters::rulesFrom($livewire->tableFilters);

                if ($rules->isEmpty()) {
                    Notification::make()->danger()->title(__('Set at least one filter first.'))->send();
                    $action->halt();

                    return;
                }

                $audience = Audience::named(app(CurrentStaff::class)->get(), (string) $data['name'], $rules);

                Notification::make()->success()
                    ->title(__('Audience :name saved.', ['name' => $audience->name]))
                    ->actions([Action::make('open')->label(__('Open'))->url(AudienceResource::getUrl('index'))])
                    ->send();
            });
    }

    /**
     * "Who it holds now: 42 members. Members to win back, Home branch: Main."
     */
    private static function summaryOf(ListRecords $livewire): string
    {
        $rules = AudienceFilters::rulesFrom($livewire->tableFilters);

        if ($rules->isEmpty()) {
            return __('Set at least one filter first.');
        }

        $count = AudienceMembers::matching($rules, app(CurrentStaff::class)->get())->count();

        return trans_choice('{0} It holds no member now.|{1} It holds 1 member now.|[2,*] It holds :count members now.', $count).' '.implode(', ', AudienceFilters::describe($rules)).'.';
    }
}
