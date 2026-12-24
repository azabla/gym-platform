<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Members\Pages;

use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Members\Exceptions\MemberErasureRefused;
use App\Domains\Members\Models\Member;
use App\Domains\Members\Photos\MemberPhoto;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\Measurement;
use App\Filament\Staff\Actions\ChangePlanAction;
use App\Filament\Staff\Actions\CheckInAction;
use App\Filament\Staff\Actions\DiscountGroupAction;
use App\Filament\Staff\Actions\GivePromoCodeAction;
use App\Filament\Staff\Actions\MemberPhotoAction;
use App\Filament\Staff\Actions\RaiseInvoiceAction;
use App\Filament\Staff\Actions\RenewMembershipAction;
use App\Filament\Staff\Actions\SellClassPassAction;
use App\Filament\Staff\Actions\SellMembershipAction;
use App\Filament\Staff\Actions\SellProductsAction;
use App\Filament\Staff\Actions\SellTrainingAction;
use App\Filament\Staff\Resources\CheckIns\CheckInResource;
use App\Filament\Staff\Resources\ClassBookings\ClassBookingResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Members\Progress\MemberProgress;
use App\Filament\Staff\Resources\Members\Referrals\MemberReferrals;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\Payments\PaymentResource;
use App\Filament\Staff\Resources\ShopSales\ShopSaleResource;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Widgets\MeasurementChart;
use App\Reports\MemberData;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A member, with links to their memberships, payments and check-ins: the
 * Members domain doesn't know about those, so they are lists filtered to the
 * member rather than relations.
 */
class ViewMember extends ViewRecord
{
    protected static string $resource = MemberResource::class;

    /**
     * The chart of their progress, for staff who may track the member (ADR 0074).
     */
    protected function getFooterWidgets(): array
    {
        $member = $this->getRecord();

        return $member instanceof Member && MemberProgress::mayTrack($member) && Measurement::query()->where('member_id', $member->getKey())->exists()
            ? [MeasurementChart::class]
            : [];
    }

    protected function getHeaderActions(): array
    {
        $member = $this->getRecord();
        assert($member instanceof Member);
        $filteredToMember = ['filters' => ['member' => ['value' => $member->getKey()]]];

        return [
            CheckInAction::make(),
            RenewMembershipAction::make(),
            ChangePlanAction::make(),
            SellMembershipAction::make(),
            SellTrainingAction::make(),
            SellClassPassAction::make(),
            RaiseInvoiceAction::make(),
            SellProductsAction::make(),
            MemberProgress::actions($member),
            DiscountGroupAction::make(),
            GivePromoCodeAction::make(),
            MemberReferrals::setAction(),
            MemberPhotoAction::make(),
            Action::make('removePhoto')
                ->label(__('Remove photo'))
                ->icon(Heroicon::OutlinedTrash)
                ->color('gray')
                ->visible(fn (Member $record): bool => $record->photo_path !== null && Gate::allows('update', $record))
                ->requiresConfirmation()
                ->modalIcon(Heroicon::OutlinedCamera)
                ->modalDescription(__('The member\'s photo is deleted. The desk can add another, or the member can from the app.'))
                ->action(function (Member $record): void {
                    app(MemberPhoto::class)->remove($record);

                    Notification::make()->success()->title(__('Photo removed.'))->send();
                }),
            Action::make('memberships')->label(__('Memberships'))
                ->icon(Heroicon::OutlinedIdentification)
                ->color('gray')
                ->url(MembershipResource::getUrl('index', $filteredToMember))
                ->visible(MembershipResource::canViewAny()),
            Action::make('payments')->label(__('Payments'))
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('gray')
                ->url(PaymentResource::getUrl('index', $filteredToMember))
                ->visible(PaymentResource::canViewAny()),
            Action::make('shopSales')->label(__('Shop sales'))
                ->icon(Heroicon::OutlinedShoppingBag)
                ->color('gray')
                ->url(ShopSaleResource::getUrl('index', $filteredToMember))
                ->visible(fn (Member $record): bool => ShopSaleResource::canViewAny() && ShopSale::query()->where('member_id', $record->getKey())->exists()),
            Action::make('classes')
                ->label(__('Classes'))
                ->icon(Heroicon::OutlinedUserGroup)
                ->color('gray')
                ->url(ClassBookingResource::getUrl('index', $filteredToMember))
                ->visible(ClassBookingResource::canViewAny()),
            Action::make('checkIns')
                ->label(__('Check-ins'))
                ->icon(Heroicon::OutlinedArrowRightEndOnRectangle)
                ->color('gray')
                ->url(CheckInResource::getUrl('index', $filteredToMember))
                ->visible(CheckInResource::canViewAny()),
            Action::make('downloadData')
                ->label(__('Download member\'s data'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (Member $record): bool => Gate::allows('downloadData', $record))
                ->requiresConfirmation()
                ->modalIcon(Heroicon::OutlinedArrowDownTray)
                ->modalHeading(__('Download the member\'s data?'))
                ->modalDescription(__('A ZIP with everything the gym holds about them: details, memberships, payments, visits, messages and photo, for the member to keep. The download is noted in the money log.'))
                ->modalSubmitActionLabel(__('Download ZIP'))
                ->action(function (Member $record): BinaryFileResponse {
                    $export = new MemberData($record, app(CurrentOrganization::class)->get());
                    $path = $export->write();
                    $record->logDataCopy(app(CurrentStaff::class)->get());

                    return response()->download($path, $export->filename(), ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
                }),
            Action::make('erase')
                ->label(__('Erase member'))
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->visible(fn (Member $record): bool => ! $record->isBeingErased() && Gate::allows('erase', $record))
                ->modalIcon(Heroicon::OutlinedTrash)
                ->modalHeading(__('Erase this member?'))
                ->modalDescription(fn (): string => __('They are archived now, their running memberships are cancelled and their QR code stops working. Their details, photo and messages are erased on :date unless an owner undoes it; payments and visits stay, with no name. They are told by SMS.', [
                    'date' => Dates::long(app(CurrentOrganization::class)->get()->today()->addDays(Member::DAYS_UNTIL_ERASED)),
                ]))
                ->modalSubmitActionLabel(__('Erase member'))
                ->schema([
                    Textarea::make('reason')
                        ->label(__('Why'))
                        ->placeholder(__('Asked at the desk on 29 November'))
                        ->required()
                        ->maxLength(1000),
                    TextInput::make('confirm')
                        ->label(__('Type the member\'s full name to confirm'))
                        ->placeholder(fn (Member $record): string => $record->full_name)
                        ->required()
                        ->in(fn (Member $record): array => [$record->full_name])
                        ->validationMessages(['in' => __('Type the name exactly as shown.')]),
                ])
                ->action(function (Member $record, array $data, Action $action): void {
                    $owed = Payment::balancesDueOf([(int) $record->getKey()])[(int) $record->getKey()] ?? Money::zero();

                    try {
                        if ($owed->isPositive()) {
                            throw MemberErasureRefused::owesMoney($owed->format());
                        }

                        $record->requestErasure(app(CurrentStaff::class)->get(), (string) $data['reason']);
                    } catch (MemberErasureRefused $refused) {
                        Notification::make()->danger()->title($refused->getMessage())->send();
                        $action->halt();
                    }

                    Notification::make()->success()->title(__('The member will be erased. They were told by SMS.'))->send();
                }),
            Action::make('undoErasure')
                ->label(__('Undo erasure'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('success')
                ->visible(fn (Member $record): bool => $record->isBeingErased() && Gate::allows('erase', $record))
                ->requiresConfirmation()
                ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
                ->modalDescription(__('The member is back on the list with their details. Memberships cancelled when it was asked stay cancelled; sell a new one at the desk.'))
                ->action(function (Member $record): void {
                    $record->undoErasure();
                    Notification::make()->success()->title(__('The member won\'t be erased.'))->send();
                }),
            EditAction::make()->visible(fn (Member $record): bool => ! $record->isBeingErased()),
            DeleteAction::make()->label(__('Archive'))->modalHeading(__('Archive this member?')),
        ];
    }
}
