<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\PaymentLinks;

use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Models\PaymentLink;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Resources\Concerns\LimitsToTheStaffMembersBranches;
use App\Filament\Staff\Resources\Concerns\ShowsGymTime;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\PaymentLinks\Pages\ListPaymentLinks;
use App\Filament\Staff\Resources\PaymentLinks\Pages\ViewPaymentLink;
use App\Filament\Staff\Resources\Payments\PaymentResource;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use App\Filament\Staff\Support\ActivityHistory;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Links to Chapa's payment page, made at the desk or by members in the app,
 * as the API's payment links list shows them. A pending link's checkout
 * address is there to copy and send; Check now asks Chapa whether it was
 * paid, and Cancel withdraws it. Trainers don't handle money, so the payment
 * link policy keeps this from them. See ADR 0009 and ADR 0029.
 */
class PaymentLinkResource extends Resource
{
    use LimitsToTheStaffMembersBranches;
    use ShowsGymTime;
    use TranslatesItsLabels;

    protected static ?string $model = PaymentLink::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 2;

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('At a glance'))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->schema([
                        Grid::make(['default' => 2, 'lg' => 4])->schema([
                            TextEntry::make('amount')->label(__('Amount'))
                                ->state(fn (PaymentLink $record): string => $record->amount->format())
                                ->size('lg')
                                ->weight(FontWeight::Bold),
                            TextEntry::make('status')->label(__('Status'))
                                ->badge()
                                ->formatStateUsing(fn (PaymentLinkStatus $state): string => Badges::label($state))
                                ->color(fn (PaymentLinkStatus $state): string => Badges::color($state))
                                ->icon(fn (PaymentLinkStatus $state): ?Heroicon => Badges::icon($state)),
                            TextEntry::make('member.full_name')
                                ->label(__('Member'))
                                ->weight(FontWeight::SemiBold)
                                ->url(fn (PaymentLink $record): string => MemberResource::getUrl('view', ['record' => $record->member_id])),
                            TextEntry::make('for')->label(__('For'))->state(fn (PaymentLink $record): string => self::whatItIsFor($record))->badge()->color('primary')
                                ->url(fn (PaymentLink $record): ?string => match (true) {
                                    $record->training_pack_id !== null => TrainingPackResource::getUrl('view', ['record' => $record->training_pack_id]),
                                    $record->class_pass_id !== null => ClassPassResource::getUrl('view', ['record' => $record->class_pass_id]),
                                    $record->invoice_id !== null => InvoiceResource::getUrl('view', ['record' => $record->invoice_id]),
                                    default => null,
                                }),
                        ]),
                        TextEntry::make('checkout_url')
                            ->label(__('Link to send the member'))
                            ->copyable()
                            ->copyMessage(__('Copied'))
                            ->icon(Heroicon::OutlinedLink)
                            ->visible(fn (PaymentLink $record): bool => $record->status === PaymentLinkStatus::Pending),
                    ]),
                Section::make(__('Details'))
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                        TextEntry::make('createdBy.user.name')->label(__('Created by'))->placeholder(__('The member, in the app')),
                        TextEntry::make('created_at')->label(__('Created'))->formatStateUsing(Dates::asDateTime(self::gymTimezone())),
                        TextEntry::make('payment.receipt_number')
                            ->label(__('Receipt'))
                            ->placeholder(__('None'))
                            ->url(fn (PaymentLink $record): ?string => $record->payment_id === null ? null : PaymentResource::getUrl('view', ['record' => $record->payment_id])),
                        TextEntry::make('chapa_reference')->label(__('Chapa reference'))->copyable()->placeholder(__('None')),
                        TextEntry::make('sms_sent_at')->label(__('Texted to the member'))->formatStateUsing(Dates::asDateTime(self::gymTimezone()))->placeholder(__('Not yet')),
                        TextEntry::make('cancelled_at')
                            ->label(__('Cancelled'))
                            ->formatStateUsing(Dates::asDateTime(self::gymTimezone()))
                            ->visible(fn (PaymentLink $record): bool => $record->cancelled_at !== null),
                    ]),
                Section::make(__('Refund'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->columns(['default' => 1, 'md' => 3])
                    ->visible(fn (PaymentLink $record): bool => $record->refunded_at !== null)
                    ->schema([
                        TextEntry::make('refunded_at')->label(__('Refunded'))->formatStateUsing(Dates::asDateTime(self::gymTimezone())),
                        TextEntry::make('refundedBy.user.name')->label(__('Refunded by')),
                        TextEntry::make('refund_note')->label(__('Refund note'))->placeholder(__('None')),
                    ]),
                ActivityHistory::section(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedLink, __('No payment links here'), __('Create one from a membership\'s page to let the member pay online, or change the filters.'))
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'plan', 'membership.plan', 'trainingPackage', 'trainingPack.package', 'trainer.user', 'classPassType', 'classPass.passType', 'invoice', 'branch', 'createdBy.user']))
            ->searchPlaceholder(__('Member name'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('Created'))
                    ->formatStateUsing(Dates::asDateTime(self::gymTimezone()))
                    ->description(fn (PaymentLink $record): string => (string) $record->created_at?->diffForHumans())
                    ->sortable(),
                TextColumn::make('member.full_name')->label(__('Member'))->weight(FontWeight::SemiBold)->searchable(),
                TextColumn::make('for')->label(__('For'))
                    ->state(fn (PaymentLink $record): string => self::whatItIsFor($record))
                    ->badge()
                    ->color(fn (PaymentLink $record): string => match (true) {
                        $record->isToBuyTraining(), $record->isToBuyClassPass(), $record->isForAPlan() => 'info',
                        $record->isForTraining(), $record->isForClassPass() => 'success',
                        default => 'primary',
                    }),
                Tables::money('amount', fn (PaymentLink $record) => $record->amount),
                Tables::badge('status'),
                IconColumn::make('texted')
                    ->label(__('Texted'))
                    ->state(fn (PaymentLink $record): bool => $record->sms_sent_at !== null)
                    ->boolean()
                    ->trueIcon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                    ->falseIcon(Heroicon::OutlinedMinus)
                    ->trueColor('info')
                    ->falseColor('gray')
                    ->toggleable(),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                TextColumn::make('createdBy.user.name')->label(__('Created by'))->placeholder(__('In the app'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->native(false)->options(Badges::options(PaymentLinkStatus::class)),
                SelectFilter::make('branch')->label(__('Branch'))->native(false)->relationship('branch', 'name', self::onlyTheirBranches(...)),
                SelectFilter::make('for')->label(__('For'))
                    ->native(false)
                    ->options([
                        'membership' => __('Paying a membership'),
                        'plan' => __('Buying a plan in the app'),
                        'training' => __('Paying training'),
                        'buying_training' => __('Buying training in the app'),
                        'class_pass' => __('Paying a class pass'),
                        'buying_class_pass' => __('Buying a class pass in the app'),
                        'invoice' => __('Paying an invoice'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'membership' => $query->whereNotNull('membership_id')->whereNull('plan_id'),
                        'plan' => $query->whereNotNull('plan_id'),
                        'training' => $query->whereNotNull('training_pack_id')->whereNull('training_package_id'),
                        'buying_training' => $query->whereNotNull('training_package_id'),
                        'class_pass' => $query->whereNotNull('class_pass_id')->whereNull('class_pass_type_id'),
                        'buying_class_pass' => $query->whereNotNull('class_pass_type_id'),
                        'invoice' => $query->whereNotNull('invoice_id'),
                        default => $query,
                    }),
                TernaryFilter::make('texted')->label(__('Texted'))
                    ->native(false)
                    ->attribute('sms_sent_at')
                    ->nullable()
                    ->placeholder(__('Texted or not'))
                    ->trueLabel(__('Texted to the member'))
                    ->falseLabel(__('Not texted')),
                Tables::dateRange('created', 'created_at', __('Created'), isMoment: true),
                SelectFilter::make('member')->label(__('Member'))
                    ->native(false)
                    ->relationship('member', 'full_name')
                    ->searchable(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * Only the links of the staff member's branches: another branch's link
     * isn't listed or opened (ADR 0025). Link queries are already limited to
     * the current gym (ADR 0003).
     *
     * @return Builder<PaymentLink>
     */
    public static function getEloquentQuery(): Builder
    {
        return PaymentLink::query()->forAnyOf(self::staffBranchIds());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentLinks::route('/'),
            'view' => ViewPaymentLink::route('/{record}'),
        ];
    }

    /**
     * A membership or training being paid, or a plan or training being bought
     * in the app (ADR 0053).
     */
    private static function whatItIsFor(PaymentLink $paymentLink): string
    {
        return match (true) {
            $paymentLink->invoice_id !== null => __('Invoice :invoice', ['invoice' => (string) $paymentLink->invoice?->label()]),
            $paymentLink->isToBuyTraining() => __('Buying :package with :trainer', ['package' => $paymentLink->planName(), 'trainer' => (string) $paymentLink->trainer?->user?->name]),
            $paymentLink->isForTraining() => __(':package training', ['package' => $paymentLink->planName()]),
            $paymentLink->isToBuyClassPass() => __('Buying :pass', ['pass' => $paymentLink->planName()]),
            $paymentLink->isForClassPass() => __(':pass class pass', ['pass' => $paymentLink->planName()]),
            $paymentLink->isForAPlan() => __('Buying :plan', ['plan' => $paymentLink->planName()]),
            default => $paymentLink->planName(),
        };
    }
}
