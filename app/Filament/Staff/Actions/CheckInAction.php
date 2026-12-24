<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Photos;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Check a member in at the desk, at a branch the staff member works at. The
 * door's rules decide (ADR 0011 and ADR 0016), and every attempt is kept, let
 * in or turned away with the reason. See ADR 0018.
 */
class CheckInAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'checkIn';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Check in'))
            ->icon(Heroicon::OutlinedArrowRightEndOnRectangle)
            ->modalIcon(Heroicon::OutlinedArrowRightEndOnRectangle)
            ->color('success')
            ->visible(fn (): bool => Gate::allows('create', CheckIn::class))
            ->schema([
                Select::make('branch_id')
                    ->label(__('Branch'))
                    ->required()
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->default(MemberResource::onlyBranchWorkedAt()),
            ])
            ->action(function (array $data, Member $record): void {
                $checkIn = CheckIn::atDesk(
                    $record,
                    Branch::query()->findOrFail((int) $data['branch_id']),
                    app(CurrentStaff::class)->get(),
                );

                if ($checkIn->reason_code === null) {
                    $late = self::lateWith($record);
                    $body = self::photoOf($record).$late;
                    $notification = Notification::make()
                        ->success()
                        ->title(__(':name is let in.', ['name' => $record->full_name]))
                        ->body($body === '' ? null : $body);

                    // They are let in all the same: the desk talks to them about it (ADR 0077).
                    ($late === '' ? $notification : $notification->warning()->persistent())->send();

                    return;
                }

                Notification::make()
                    ->danger()
                    ->title(__(':name is turned away.', ['name' => $record->full_name]))
                    ->body(__($checkIn->reason_code->label()))
                    ->send();
            });
    }

    /**
     * "Late with 500.00 ETB for Monthly, due 20 Dec 2026", a line for each
     * sale with a late part, for staff who see money; empty when there is
     * none.
     */
    private static function lateWith(Member $member): string
    {
        if (Gate::denies('viewAny', PaymentAgreement::class)) {
            return '';
        }

        $lines = [];

        foreach (PaymentAgreement::lateOfMembers([$member->id], app(CurrentOrganization::class)->get()->today())[$member->id] ?? [] as $late) {
            $lines[] = '<p>'.e(__('Late with :amount for :for, due :day.', [
                'amount' => $late['standing']->late->format(),
                'for' => $late['agreement']->saleName(),
                'day' => Dates::short($late['standing']->nextPart()->part->due_on),
            ])).'</p>';
        }

        return implode('', $lines);
    }

    /**
     * The member's photo, so the desk sees it is them (ADR 0036), or nothing
     * when they have none. Filament shows a notification's body as cleaned
     * HTML.
     */
    private static function photoOf(Member $member): ?string
    {
        if ($member->photo_path === null) {
            return null;
        }

        return sprintf(
            '<img src="%s" alt="%s" width="96" height="96">',
            e(Photos::urlFor($member)),
            e((string) $member->full_name),
        );
    }
}
