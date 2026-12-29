<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Gyms\Pages;

use App\Domains\Identity\Models\User;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\SupportVisit;
use App\Filament\Admin\Resources\GymInvoices\GymInvoiceResource;
use App\Filament\Admin\Resources\Gyms\GymBilling;
use App\Filament\Admin\Resources\Gyms\GymResource;
use App\Filament\Admin\Support\AdminAccess;
use App\Filament\Staff\PanelUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

class ViewGym extends ViewRecord
{
    protected static string $resource = GymResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pause')
                ->authorize(AdminAccess::isFull(...))
                ->label('Pause gym')
                ->icon(Heroicon::OutlinedPauseCircle)
                ->color('danger')
                ->visible(fn (): bool => ! $this->gym()->isSuspended())
                ->modalIcon(Heroicon::OutlinedPauseCircle)
                ->modalHeading(fn (): string => 'Pause '.$this->gym()->name.'?')
                ->modalDescription('Its staff can\'t sign in, its members\' app shows the gym as paused, the door turns everyone away, and it sends no reminders or messages. Nothing is deleted: resuming brings everything back.')
                ->modalSubmitActionLabel('Pause gym')
                ->schema([
                    Textarea::make('reason')
                        ->label('Why')
                        ->placeholder('Hasn\'t paid for November; owner asked to close for renovation…')
                        ->helperText('Kept in the gym\'s pause history for the next admin.')
                        ->required()
                        ->maxLength(1000),
                ])
                ->action(function (array $data): void {
                    $this->gym()->suspend($this->admin(), (string) $data['reason']);
                    Notification::make()->success()->title('Gym paused.')->send();
                }),
            Action::make('resume')
                ->authorize(AdminAccess::isFull(...))
                ->label('Resume gym')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->color('success')
                ->visible(fn (): bool => $this->gym()->isSuspended() && ! $this->gym()->isClosed())
                ->modalIcon(Heroicon::OutlinedPlayCircle)
                ->modalHeading(fn (): string => 'Resume '.$this->gym()->name.'?')
                ->modalDescription(fn (): string => 'Its staff, members\' app, door and messages work again as before. '.$this->extensionSummary())
                ->modalSubmitActionLabel('Resume gym')
                ->schema([
                    Textarea::make('note')
                        ->label('Note')
                        ->placeholder('Paid on 2 December')
                        ->helperText('Optional.')
                        ->maxLength(1000),
                ])
                ->action(function (array $data): void {
                    $this->gym()->resume($this->admin(), isset($data['note']) ? (string) $data['note'] : null);
                    Notification::make()->success()->title('Gym resumed.')->send();
                }),
            Action::make('close')
                ->authorize(AdminAccess::isFull(...))
                ->label('Close gym')
                ->icon(Heroicon::OutlinedLockClosed)
                ->color('danger')
                ->visible(fn (): bool => ! $this->gym()->isClosed())
                ->modalIcon(Heroicon::OutlinedLockClosed)
                ->modalHeading(fn (): string => 'Close '.$this->gym()->name.' for good?')
                ->modalDescription(fn (): string => sprintf(
                    'It stops as a pause does and is no longer billed. Its owners are told by SMS and can download its members, memberships, payments and expenses until %s, when its members\' and staff\'s personal details, photos and receipts are erased. Until then you can reopen it.',
                    $this->gym()->today()->addDays(Organization::DAYS_UNTIL_ERASED)->format('j M Y'),
                ))
                ->modalSubmitActionLabel('Close gym')
                ->schema([
                    Textarea::make('reason')
                        ->label('Why')
                        ->placeholder('Owner sold the gym; asked to leave the platform…')
                        ->required()
                        ->maxLength(1000),
                    TextInput::make('confirm')
                        ->label('Type the gym\'s address to confirm')
                        ->placeholder(fn (): string => $this->gym()->slug)
                        ->required()
                        ->in(fn (): array => [$this->gym()->slug])
                        ->validationMessages(['in' => 'Type the address exactly as shown.']),
                ])
                ->action(function (array $data): void {
                    $this->gym()->close($this->admin(), (string) $data['reason']);
                    Notification::make()->success()->title('Gym closed. Its owners were told.')->send();
                }),
            Action::make('reopen')
                ->authorize(AdminAccess::isFull(...))
                ->label('Reopen gym')
                ->icon(Heroicon::OutlinedLockOpen)
                ->color('success')
                ->visible(fn (): bool => $this->gym()->isClosed() && ! $this->gym()->isErased())
                ->modalIcon(Heroicon::OutlinedLockOpen)
                ->modalHeading(fn (): string => 'Reopen '.$this->gym()->name.'?')
                ->modalDescription(fn (): string => 'Nothing is erased, and its staff, members\' app, door and messages work again as before. Set up its billing again if it should be billed. '.$this->extensionSummary())
                ->modalSubmitActionLabel('Reopen gym')
                ->schema([
                    Textarea::make('note')->label('Note')->placeholder('Owner changed their mind')->helperText('Optional.')->maxLength(1000),
                ])
                ->action(function (array $data): void {
                    $this->gym()->reopen($this->admin(), isset($data['note']) ? (string) $data['note'] : null);
                    Notification::make()->success()->title('Gym reopened.')->send();
                }),
            Action::make('support')
                ->label('Open support access')
                ->icon(Heroicon::OutlinedLifebuoy)
                ->color('info')
                ->visible(fn (): bool => ! $this->gym()->isErased())
                ->modalIcon(Heroicon::OutlinedLifebuoy)
                ->modalHeading(fn (): string => 'Open '.$this->gym()->name.'\'s staff panel?')
                ->modalDescription('You see it as an owner would for an hour, read-only: nothing can be changed. Its owners are told at once, by SMS too, with your name and reason, and see every visit.')
                ->modalSubmitActionLabel('Open the staff panel')
                ->schema([
                    Textarea::make('reason')
                        ->label('Why')
                        ->placeholder('Owner called: the members list shows the wrong branch…')
                        ->helperText('The owners read this.')
                        ->required()
                        ->maxLength(1000),
                ])
                ->action(function (array $data): void {
                    SupportVisit::start($this->admin(), $this->gym(), (string) $data['reason']);
                    Auth::guard('staff_panel')->login(PanelUser::query()->findOrFail($this->admin()->getKey()));

                    $this->redirect(route('filament.staff.pages.dashboard', ['tenant' => $this->gym()->slug]));
                }),
            EditAction::make(),
            GymBilling::setUpAction($this->gym()),
            GymBilling::changeAction($this->gym()),
            GymBilling::extendTrialAction($this->gym()),
            Action::make('invoices')
                ->authorize(AdminAccess::isFull(...))
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->url(fn (): string => GymInvoiceResource::getUrl('index', ['filters' => ['gym' => ['value' => $this->gym()->getKey()]]])),
            Action::make('resendInvite')
                ->label('Resend owner invite')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->requiresConfirmation()
                ->modalIcon(Heroicon::OutlinedPaperAirplane)
                ->modalHeading('Resend the owner\'s invite?')
                ->modalDescription(fn (): string => 'A new link to set their password goes by SMS to '.$this->ownerName().'. Earlier links stop working.')
                ->disabled(fn (): bool => ! $this->ownerNeedsAnInvite())
                ->tooltip(fn (): ?string => $this->ownerNeedsAnInvite() ? null : 'The owner has set a password. If they forgot it, they use "Forgot your password?".')
                ->action(function (): void {
                    if ($this->gym()->inviteOwnerAgain($this->admin())) {
                        Notification::make()->success()->title('Invite sent by SMS.')->send();
                    }
                }),
        ];
    }

    private function gym(): Organization
    {
        /** @var Organization */
        return $this->getRecord();
    }

    private function admin(): User
    {
        return AdminAccess::admin();
    }

    /**
     * What resuming gives back to members (ADR 0048): the days the gym was
     * shut and how many memberships get them.
     */
    private function extensionSummary(): string
    {
        $gym = $this->gym();

        if ($gym->suspended_at === null) {
            return '';
        }

        $firstPausedDay = CarbonImmutable::parse($gym->suspended_at->setTimezone($gym->timezone)->toDateString());
        $lastPausedDay = $gym->today()->subDay();

        if ($lastPausedDay->lessThan($firstPausedDay)) {
            return 'It was paused today, so no membership is extended.';
        }

        $days = (int) $firstPausedDay->diffInDays($lastPausedDay) + 1;
        $memberships = Membership::query()->acrossOrganizations()
            ->where('organization_id', $gym->getKey())
            ->notCancelled()
            ->overlapping($firstPausedDay, $lastPausedDay)
            ->count();

        return sprintf(
            'It was shut for %d %s, so %d %s will be extended by the paused days each had, and their members told the new end date.',
            $days,
            $days === 1 ? 'day' : 'days',
            $memberships,
            $memberships === 1 ? 'membership' : 'memberships',
        );
    }

    private function ownerNeedsAnInvite(): bool
    {
        $owner = $this->gym()->firstOwner();

        return $owner !== null && $owner->user->password === null;
    }

    private function ownerName(): string
    {
        $owner = $this->gym()->firstOwner();

        return $owner === null ? 'the owner' : $owner->user->name;
    }
}
