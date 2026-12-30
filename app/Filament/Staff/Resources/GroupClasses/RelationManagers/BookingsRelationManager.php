<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\GroupClasses\RelationManagers;

use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Actions\LateFeeField;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Tables;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Who is in the class (ADR 0055): booked members, the waiting list in its
 * order, and, after the class, who came. The desk and the class's trainer
 * book a member and give up a place for them.
 */
class BookingsRelationManager extends RelationManager
{
    protected static string $relationship = 'bookings';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Members');
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedUsers, __('Nobody booked yet'), __('Members book in the app, or book one here with Book a member.'))
            ->defaultSort('id')
            ->description(fn (): string => $this->placesOf($this->getOwnerRecord()))
            ->modifyQueryUsing(fn ($query) => $query->with(['member', 'bookedBy.user', 'classPass']))
            ->columns([
                TextColumn::make('member.full_name')->label(__('Member'))
                    ->weight('semibold')
                    ->description(fn (ClassBooking $record): string => (string) $record->member?->phone)
                    ->url(fn (ClassBooking $record): string => MemberResource::getUrl('view', ['record' => $record->member_id]))
                    ->searchable(),
                Tables::badge('status'),
                TextColumn::make('booked_with')->label(__('Booked with'))
                    ->badge()
                    ->color(fn (ClassBooking $record): string => $record->class_pass_id === null ? 'gray' : 'info')
                    ->state(fn (ClassBooking $record): string => $record->bookedWith()),
                TextColumn::make('booked_by')->label(__('Booked'))
                    ->state(fn (ClassBooking $record): string => $record->booked_by_staff_id === null ? __('In the app') : (string) $record->bookedBy?->user?->name),
                TextColumn::make('created_at')->label(__('When booked'))->since()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->native(false)->options(Badges::options(ClassBookingStatus::class)),
            ])
            ->headerActions([
                Action::make('markTheRestNoShow')->label(__('Mark the rest no-show'))
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription(__('Everyone booked who isn\'t marked as came is marked a no-show.'))
                    ->visible(fn (): bool => $this->groupClass()->cancelled_at === null && $this->groupClass()->starts_at->isPast() && Gate::allows('run', $this->groupClass()))
                    ->action(function (Action $action): void {
                        try {
                            $count = $this->groupClass()->markTheRestNoShow(app(CurrentStaff::class)->get(), CarbonImmutable::now());
                        } catch (ClassRefused $refusal) {
                            Refusals::halt($action, $refusal);
                        }

                        Notification::make()->success()->title(trans_choice('{0} Nobody was left to mark.|{1} 1 member marked a no-show.|[2,*] :count members marked no-shows.', $count))->send();
                    }),
                Action::make('bookMember')->label(__('Book a member'))
                    ->icon(Heroicon::OutlinedUserPlus)
                    ->modalIcon(Heroicon::OutlinedUserPlus)
                    ->modalDescription(__('Members whose membership that day includes this class. When the class is full, they join the waiting list.'))
                    ->visible(fn (): bool => $this->groupClass()->cancelled_at === null && $this->groupClass()->starts_at->isFuture() && Gate::allows('run', $this->groupClass()))
                    ->schema([
                        Select::make('member_id')->label(__('Member'))
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Member::query()->search($search)->limit(20)->get()
                                ->mapWithKeys(fn (Member $member): array => [$member->id => "{$member->full_name} · {$member->phone}"])->all())
                            ->getOptionLabelUsing(fn (mixed $value): ?string => Member::query()->find($value)?->full_name),
                    ])
                    ->action(function (array $data, Action $action): void {
                        try {
                            $booking = $this->groupClass()->book(Member::query()->findOrFail((int) $data['member_id']), app(CurrentStaff::class)->get(), CarbonImmutable::now());
                        } catch (ClassRefused $refusal) {
                            Refusals::halt($action, $refusal);
                        }

                        Notification::make()->success()
                            ->title($booking->status === ClassBookingStatus::Waiting ? __('The class is full: on the waiting list.') : __('Place booked.'))
                            ->send();
                    }),
            ])
            ->recordActions([
                $this->markAction('markCame', __('Came'), Heroicon::OutlinedCheckCircle, 'success', ClassBookingStatus::Attended),
                $this->markAction('markNoShow', __('No-show'), Heroicon::OutlinedNoSymbol, 'danger', ClassBookingStatus::NoShow),
                Action::make('cancelBooking')->label(__('Give up the place'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('The member\'s place is given up. If the class is full, the first member waiting gets it and is told.'))
                    ->visible(fn (ClassBooking $record): bool => in_array($record->status, [ClassBookingStatus::Booked, ClassBookingStatus::Waiting], true)
                        && $this->groupClass()->starts_at->isFuture() && Gate::allows('run', $this->groupClass()))
                    ->schema(fn (ClassBooking $record): array => [LateFeeField::for($record)])
                    ->action(function (ClassBooking $record, array $data, Action $action): void {
                        try {
                            MissedFees::cancelAsStaff($record, app(CurrentStaff::class)->get(), LateFeeField::charged($data), CarbonImmutable::now());
                        } catch (ClassRefused $refusal) {
                            Refusals::halt($action, $refusal);
                        }

                        Notification::make()->success()->title(__('Place given up.'))->send();
                    }),
            ]);
    }

    /**
     * Mark that the member came, or didn't, once the class has started.
     */
    private function markAction(string $name, string $label, Heroicon $icon, string $color, ClassBookingStatus $status): Action
    {
        return Action::make($name)->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (ClassBooking $record): bool => $record->status !== $status
                && $record->refusalToMark($this->groupClass(), CarbonImmutable::now()) === null
                && Gate::allows('run', $this->groupClass()))
            ->action(function (ClassBooking $record, Action $action) use ($status): void {
                try {
                    $record->mark($status, app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (ClassRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $note = $status === ClassBookingStatus::NoShow ? LateFeeField::noteOnNoShow($record) : null;

                if ($note !== null) {
                    Notification::make()->warning()->title(__('Marked no-show.'))->body($note)->send();
                }
            });
    }

    private function groupClass(): GroupClass
    {
        $groupClass = $this->getOwnerRecord();

        assert($groupClass instanceof GroupClass);

        return $groupClass;
    }

    /**
     * "12 of 20 places taken, 3 waiting."
     */
    private function placesOf(Model $groupClass): string
    {
        if (! $groupClass instanceof GroupClass) {
            return '';
        }

        return __(':booked of :capacity places taken, :waiting waiting.', [
            'booked' => $groupClass->bookedCount(),
            'capacity' => $groupClass->capacity,
            'waiting' => $groupClass->waitingCount(),
        ]);
    }
}
