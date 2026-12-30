<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Leads;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Exceptions\LeadRefused;
use App\Domains\Memberships\Exceptions\ReferralRefused;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Notifications\Sms\SmsParts;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Members\Referrals\MemberReferrals;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Notifications\LeadText;
use App\Rules\ValidPhoneNumber;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * What staff do with leads (ADR 0075), from the list and a lead's page.
 * Each goes through the lead's own rules; what they refuse is shown in
 * their words.
 */
final class LeadActions
{
    public static function add(): Action
    {
        return Action::make('addLead')
            ->label(__('Add lead'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->modalIcon(Heroicon::OutlinedUserPlus)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription(__('Someone who asked about joining. If their phone already has a lead, this is added to it.'))
            ->visible(fn (): bool => Gate::allows('create', Lead::class))
            ->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('full_name')->label(__('Name'))->required()->maxLength(120)->placeholder('Dawit Alemu'),
                    TextInput::make('phone')->label(__('Phone'))->tel()->required()->placeholder('0911 23 45 67')->rules([new ValidPhoneNumber]),
                    TextInput::make('email')->label(__('Email'))->email()->maxLength(190)->placeholder('dawit@example.com'),
                    self::sourceField(),
                    self::branchField()->default(fn (): ?int => MemberResource::onlyBranchWorkedAt()),
                    self::followUpField(),
                    MemberReferrals::field()
                        ->live()
                        ->afterStateUpdated(fn (Set $set, mixed $state): mixed => filled($state) ? $set('source', LeadSource::Referral->value) : null),
                    self::interestField(),
                ]),
            ])
            ->action(function (array $data, Action $action): void {
                $lead = self::orRefuse($action, fn (): Lead => Lead::add(
                    (string) $data['full_name'],
                    PhoneNumber::of((string) $data['phone']),
                    self::sourceIn($data),
                    self::branchIn($data),
                    self::staff(),
                    email: $data['email'] ?? null,
                    interest: $data['interest'] ?? null,
                    followUpOn: self::dayIn($data),
                    referredBy: filled($data['referred_by_member_id'] ?? null) ? Member::query()->findOrFail((int) $data['referred_by_member_id']) : null,
                ));

                Notification::make()->success()
                    ->title($lead->wasRecentlyCreated ? __('Lead added.') : __(':name already had a lead with this phone. It was added to their history.', ['name' => $lead->full_name]))
                    ->send();

                // The lead they already had may be at a branch this staff member doesn't work at.
                $action->redirect(Gate::allows('view', $lead) ? LeadResource::getUrl('view', ['record' => $lead]) : LeadResource::getUrl());
            });
    }

    public static function logNote(): Action
    {
        return Action::make('logNote')
            ->label(__('Log a call or note'))
            ->icon(Heroicon::OutlinedPhone)
            ->modalIcon(Heroicon::OutlinedPhone)
            ->modalDescription(fn (Lead $record): string => __('What :name said, and when to follow up next.', ['name' => $record->full_name]))
            ->visible(fn (Lead $record): bool => self::mayWorkOn($record))
            ->schema([
                Select::make('kind')->label(__('What happened'))
                    ->required()
                    ->native(false)
                    ->default(LeadNoteKind::Call->value)
                    ->options(self::optionsOf(LeadNoteKind::logged())),
                Textarea::make('body')->label(__('Note'))->required()->maxLength(1000)->rows(3)->placeholder(__('Wants a morning plan, will decide after payday.')),
                self::followUpField(),
            ])
            ->action(function (array $data, Lead $record, Action $action): void {
                self::orRefuse($action, fn () => $record->logNote(LeadNoteKind::from((string) $data['kind']), (string) $data['body'], self::staff(), self::dayIn($data)));

                Notification::make()->success()->title(__('Logged.'))->send();
            });
    }

    public static function text(): Action
    {
        return Action::make('text')
            ->label(__('Text'))
            ->icon(Heroicon::OutlinedChatBubbleLeft)
            ->modalIcon(Heroicon::OutlinedChatBubbleLeft)
            ->color('gray')
            ->modalDescription(fn (Lead $record): string => __('An SMS to :phone, starting with the gym\'s name. It is kept in their history.', ['phone' => $record->phone]))
            ->modalSubmitActionLabel(__('Send'))
            ->visible(fn (Lead $record): bool => self::mayWorkOn($record))
            ->schema([
                Textarea::make('text')->label(__('Text message'))->required()->maxLength(LeadText::LONGEST)->rows(3)->placeholder(__('Hello Dawit, your free trial day is ready whenever you are.')),
                self::followUpField(),
            ])
            ->action(function (array $data, Lead $record, Action $action): void {
                self::orRefuse($action, fn () => self::requireSmsFor($record, (string) $data['text']));
                self::orRefuse($action, fn () => $record->logNote(LeadNoteKind::Sms, (string) $data['text'], self::staff(), self::dayIn($data)));
                $record->notify(LeadText::to($record, (string) $data['text']));

                Notification::make()->success()->title(__('The text is on its way.'))->send();
            });
    }

    public static function startTrial(): Action
    {
        return Action::make('startTrial')
            ->label(__('Start trial'))
            ->icon(Heroicon::OutlinedBeaker)
            ->modalIcon(Heroicon::OutlinedBeaker)
            ->color('success')
            ->modalDescription(fn (Lead $record): string => __('Registers :name as a member with a free membership from today, so the desk and the door let them in. One trial for each phone number.', ['name' => $record->full_name]))
            ->visible(fn (Lead $record): bool => self::mayWorkOn($record) && $record->trial_started_at === null && Plan::query()->where('for_trials', true)->exists())
            ->schema([
                self::branchField()->required()->live()->default(fn (Lead $record): ?int => $record->branch_id ?? MemberResource::onlyBranchWorkedAt()),
                Select::make('plan_id')->label(__('Trial'))
                    ->required()
                    ->native(false)
                    ->options(fn (Get $get): array => is_numeric($get('branch_id'))
                        ? Plan::query()->where('for_trials', true)->validAt((int) $get('branch_id'))->orderBy('name')->pluck('name', 'id')->all()
                        : [])
                    ->helperText(__('Choose the branch first.')),
            ])
            ->action(function (array $data, Lead $record, Action $action): void {
                $trial = self::orRefuse($action, fn () => $record->startTrial(self::staff(), Branch::query()->findOrFail((int) $data['branch_id']), Plan::query()->findOrFail((int) $data['plan_id'])));

                Notification::make()->success()
                    ->title(__(':name\'s trial runs until :date.', ['name' => $record->full_name, 'date' => Dates::short($trial->ends_on)]))
                    ->send();
            });
    }

    public static function register(): Action
    {
        return Action::make('register')
            ->label(__('Register as member'))
            ->icon(Heroicon::OutlinedIdentification)
            ->modalIcon(Heroicon::OutlinedIdentification)
            ->modalDescription(fn (Lead $record): string => __('Registers :name with the details here, or finds the member with their phone, and opens their page to sell a plan. They have joined once they buy one.', ['name' => $record->full_name]))
            ->visible(fn (Lead $record): bool => self::mayWorkOn($record) && $record->member_id === null && Gate::allows('create', Member::class))
            ->schema([
                self::branchField()->label(__('Home branch'))->required()->default(fn (Lead $record): ?int => $record->branch_id ?? MemberResource::onlyBranchWorkedAt()),
            ])
            ->action(function (array $data, Lead $record, Action $action): void {
                $member = self::orRefuse($action, fn (): Member => $record->register(self::staff(), Branch::query()->findOrFail((int) $data['branch_id'])));

                Notification::make()->success()->title(__(':name is registered.', ['name' => $member->full_name]))->send();

                $action->redirect(MemberResource::getUrl('view', ['record' => $member]));
            });
    }

    public static function followUp(): Action
    {
        return Action::make('followUp')
            ->label(__('Follow-up'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalIcon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->modalDescription(__('Who follows this lead up, and on which day. Leave the day empty for none.'))
            ->visible(fn (Lead $record): bool => self::mayWorkOn($record))
            ->fillForm(fn (Lead $record): array => ['assigned_staff_id' => $record->assigned_staff_id, 'next_follow_up_on' => $record->next_follow_up_on?->toDateString()])
            ->schema([
                Select::make('assigned_staff_id')->label(__('Assigned to'))
                    ->native(false)
                    ->placeholder(__('Nobody'))
                    ->options(fn (Lead $record): array => self::whoMayFollowUp($record->branch)),
                self::followUpField(),
            ])
            ->action(function (array $data, Lead $record, Action $action): void {
                self::orRefuse($action, function () use ($data, $record): null {
                    $record->assignTo(filled($data['assigned_staff_id'] ?? null) ? Staff::query()->findOrFail((int) $data['assigned_staff_id']) : null);
                    $record->followUpOn(self::dayIn($data));

                    return null;
                });

                Notification::make()->success()->title(__('Follow-up saved.'))->send();
            });
    }

    public static function change(): Action
    {
        return Action::make('changeLead')
            ->label(__('Change details'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription(__('The phone number stays: another number is another lead.'))
            ->visible(fn (Lead $record): bool => self::mayWorkOn($record))
            ->fillForm(fn (Lead $record): array => [
                'full_name' => $record->full_name,
                'email' => $record->email,
                'source' => $record->source->value,
                'branch_id' => $record->branch_id,
                'interest' => $record->interest,
            ])
            ->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('full_name')->label(__('Name'))->required()->maxLength(120),
                    TextInput::make('email')->label(__('Email'))->email()->maxLength(190),
                    self::sourceField(),
                    self::branchField(),
                    self::interestField(),
                ]),
            ])
            ->action(function (array $data, Lead $record, Action $action): void {
                self::orRefuse($action, function () use ($data, $record): null {
                    $record->changeDetails(self::staff(), (string) $data['full_name'], $data['email'] ?? null, self::sourceIn($data), $data['interest'] ?? null, self::branchIn($data));

                    return null;
                });

                Notification::make()->success()->title(__('Lead changed.'))->send();
            });
    }

    public static function lose(): Action
    {
        return Action::make('lose')
            ->label(__('Mark lost'))
            ->icon(Heroicon::OutlinedXCircle)
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalDescription(__('They won\'t join, so nobody follows them up. You can reopen the lead later.'))
            ->visible(fn (Lead $record): bool => self::mayWorkOn($record))
            ->schema([
                TextInput::make('reason')->label(__('Reason'))->required()->maxLength(500)->placeholder(__('Too far from home')),
            ])
            ->action(function (array $data, Lead $record, Action $action): void {
                self::orRefuse($action, function () use ($data, $record): null {
                    $record->lose((string) $data['reason'], self::staff());

                    return null;
                });

                Notification::make()->success()->title(__('Lead marked lost.'))->send();
            });
    }

    public static function reopen(): Action
    {
        return Action::make('reopen')
            ->label(__('Reopen'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->requiresConfirmation()
            ->modalDescription(__('Follow this lead up again.'))
            ->visible(fn (Lead $record): bool => $record->lost_at !== null && Gate::allows('update', $record))
            ->action(function (Lead $record, Action $action): void {
                self::orRefuse($action, function () use ($record): null {
                    $record->reopen(self::staff());

                    return null;
                });

                Notification::make()->success()->title(__('Lead reopened.'))->send();
            });
    }

    /**
     * For someone who asks the gym to forget them: at once, for good.
     */
    public static function erase(): Action
    {
        return Action::make('eraseLead')
            ->label(__('Erase lead'))
            ->icon(Heroicon::OutlinedTrash)
            ->modalIcon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Their details and history are erased for good, now. If they are a member, the member stays.'))
            ->visible(fn (Lead $record): bool => Gate::allows('delete', $record))
            ->action(function (Lead $record, Action $action): void {
                $record->delete();

                Notification::make()->success()->title(__('Lead erased.'))->send();

                $action->redirect(LeadResource::getUrl('index'));
            });
    }

    /**
     * The staff who may follow up leads at the branch, by id.
     *
     * @return array<int, string>
     */
    public static function whoMayFollowUp(?Branch $branch): array
    {
        return Staff::query()->whereIn('role', Lead::ROLES)->with('user')->get()
            ->filter(fn (Staff $staff): bool => Lead::mayFollowUp($staff, $branch))
            ->mapWithKeys(fn (Staff $staff): array => [$staff->id => (string) $staff->user?->name])
            ->sort()
            ->all();
    }

    private static function mayWorkOn(Lead $lead): bool
    {
        return $lead->isOpen() && Gate::allows('update', $lead);
    }

    private static function sourceField(): Select
    {
        return Select::make('source')->label(__('Where they came from'))
            ->required()
            ->native(false)
            ->default(LeadSource::Desk->value)
            ->options(fn (?Lead $record): array => self::optionsOf($record?->source === LeadSource::OnlineForm ? LeadSource::cases() : LeadSource::forStaff()));
    }

    private static function branchField(): Select
    {
        return Select::make('branch_id')->label(__('Branch'))
            ->native(false)
            ->placeholder(__('Not sure yet'))
            ->options(fn (): array => self::staff()->branchesWorkedAt()->pluck('name', 'id')->all());
    }

    private static function interestField(): Textarea
    {
        return Textarea::make('interest')->label(__('What they want'))
            ->maxLength(500)
            ->rows(2)
            ->columnSpanFull()
            ->placeholder(__('A monthly plan, mornings; asked about group classes.'));
    }

    private static function followUpField(): DatePicker
    {
        return DatePicker::make('next_follow_up_on')->hint(Dates::otherCalendarHint())
            ->label(__('Follow up on'))
            ->native(false)
            ->displayFormat('j M Y')
            ->minDate(fn (): string => app(CurrentOrganization::class)->get()->today()->toDateString());
    }

    /**
     * @param  list<BackedEnum>  $cases
     * @return array<string, string>
     */
    private static function optionsOf(array $cases): array
    {
        $options = [];

        foreach ($cases as $case) {
            $options[(string) $case->value] = Badges::label($case);
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function sourceIn(array $data): LeadSource
    {
        return $data['source'] instanceof LeadSource ? $data['source'] : LeadSource::from((string) $data['source']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function branchIn(array $data): ?Branch
    {
        return filled($data['branch_id'] ?? null) ? Branch::query()->findOrFail((int) $data['branch_id']) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function dayIn(array $data): ?CarbonImmutable
    {
        return filled($data['next_follow_up_on'] ?? null) ? CarbonImmutable::parse((string) $data['next_follow_up_on']) : null;
    }

    private static function staff(): Staff
    {
        return app(CurrentStaff::class)->get();
    }

    /**
     * At the gym's limit a text would be held without a word (ADR 0084), so
     * whoever writes one is told before it is kept as sent.
     *
     * @throws NotInPackage
     */
    private static function requireSmsFor(Lead $lead, string $text): void
    {
        $refusal = app(Packages::class)->refusalToAdd(Limit::Sms, SmsParts::of(LeadText::to($lead, $text)->toSms($lead)));

        if ($refusal !== null) {
            throw $refusal;
        }
    }

    /**
     * Do it, or stop the action with why the lead's rules refuse.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $act
     * @return TResult
     */
    private static function orRefuse(Action $action, Closure $act): mixed
    {
        try {
            return $act();
        } catch (LeadRefused|ReferralRefused|NotInPackage $refusal) {
            Refusals::halt($action, $refusal);
        }
    }
}
