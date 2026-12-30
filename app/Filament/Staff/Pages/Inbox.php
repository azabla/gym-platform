<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Identity\Models\User;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\Shift;
use App\Filament\Staff\Resources\Concerns\ShowsGymTime;
use App\Filament\Staff\Resources\Leads\LeadResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\PaymentLinks\PaymentLinkResource;
use App\Filament\Staff\Resources\Payments\PaymentResource;
use App\Filament\Staff\Resources\SupportVisits\SupportVisitResource;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Notifications\MessageText;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The staff member's inbox at the gym: online payments, refunds needed,
 * freezes made in the app and the morning list (ADR 0027). Opening a message
 * marks it read and goes to what it is about; the menu shows how many are
 * unread.
 */
class Inbox extends Page implements HasTable
{
    use InteractsWithTable;
    use ShowsGymTime;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static ?int $navigationSort = 0;

    protected static ?string $title = 'Inbox';

    public static function getNavigationBadge(): ?string
    {
        $unread = app(CurrentStaff::class)->get()->unreadNotifications()->count();

        return $unread > 0 ? (string) $unread : null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(CurrentStaff::class)->get()->notifications()->getQuery())
            ->defaultPaginationPageOption(25)
            ->paginated([10, 25, 50])
            ->filters([
                Filter::make('unread')
                    ->label(__('Unread only'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('read_at')),
            ])
            ->columns([
                IconColumn::make('read_at')
                    ->label('')
                    ->state(fn (DatabaseNotification $record): bool => $record->read_at === null)
                    ->boolean()
                    ->trueIcon(Heroicon::Bell)
                    ->falseIcon(Heroicon::OutlinedCheck)
                    ->trueColor('warning')
                    ->falseColor('gray'),
                TextColumn::make('title')->label(__('Title'))
                    ->weight(fn (DatabaseNotification $record): string => $record->read_at === null ? 'bold' : 'normal')
                    ->state(fn (DatabaseNotification $record): string => self::text($record, 'title'))
                    ->description(fn (DatabaseNotification $record): string => self::text($record, 'body')),
                TextColumn::make('created_at')->label(__('When'))->since()->timezone(self::gymTimezone()),
            ])
            ->recordUrl(null)
            ->recordActions([
                Action::make('open')->label(__('Open'))
                    ->action(function (DatabaseNotification $record, Action $action): void {
                        $record->markAsRead();

                        $action->redirect(self::urlOf($record));
                    }),
            ])
            ->emptyStateHeading(__('Nothing new'))
            ->emptyStateDescription(__('Online payments, refunds to make, freezes made in the app and the morning list of members to call arrive here.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('markAllRead')
                ->label(__('Mark all read'))
                ->visible(fn (): bool => app(CurrentStaff::class)->get()->unreadNotifications()->exists())
                ->action(function (): void {
                    app(CurrentStaff::class)->get()->unreadNotifications()->update(['read_at' => now()]);

                    Notification::make()->success()->title(__('All read.'))->send();
                }),
        ];
    }

    private static function text(DatabaseNotification $notification, string $part): string
    {
        $user = auth()->user();
        $language = $user instanceof User ? $user->messageLanguage()->value : 'en';

        return MessageText::forStaff($notification->type, $part, (array) ($notification->data['details'] ?? []), $language);
    }

    /**
     * What the message is about: a payment, a payment link, a membership, a
     * member, a lead, the platform's bill, a support visit, their own shifts
     * or the rota, staff pay or their own, or else the dashboard and its
     * members to call.
     */
    private static function urlOf(DatabaseNotification $notification): string
    {
        /** @var array<string, string> $data */
        $data = (array) ($notification->data['data'] ?? []);

        return match (true) {
            isset($data['payment_id']) => PaymentResource::getUrl('view', ['record' => $data['payment_id']]),
            isset($data['payment_link_id']) => PaymentLinkResource::getUrl('view', ['record' => $data['payment_link_id']]),
            isset($data['membership_id']) => MembershipResource::getUrl('view', ['record' => $data['membership_id']]),
            isset($data['member_id']) => MemberResource::getUrl('view', ['record' => $data['member_id']]),
            // A lead may have been erased since.
            isset($data['lead_id']) => Lead::query()->whereKey($data['lead_id'])->exists() ? LeadResource::getUrl('view', ['record' => $data['lead_id']]) : LeadResource::getUrl(),
            isset($data['gym_invoice_id']) => PlatformBill::getUrl(),
            isset($data['platform_plan_id']) => PlatformPlanPage::getUrl(),
            isset($data['support_visit_id']) => SupportVisitResource::getUrl(),
            isset($data['shifts_from']) => MyShifts::getUrl(),
            isset($data['shift_id']) => WeeklyRota::getUrl(['week' => Shift::query()->find($data['shift_id'])?->day->toDateString()]),
            isset($data['leave_request_id']), isset($data['shift_swap_id']) => ShiftRequests::getUrl(),
            isset($data['pay_to_approve']) => StaffPay::getUrl(['filters' => ['month' => ['value' => $data['pay_to_approve']]]]),
            isset($data['pay_account_to_confirm']) => PayAccounts::getUrl(['filters' => ['account' => ['value' => 'waiting']]]),
            isset($data['my_pay_account']), isset($data['month_pay_id']), isset($data['salary_advance_id']) => MyPay::getUrl(),
            default => Dashboard::getUrl(),
        };
    }
}
