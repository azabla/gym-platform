<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Billing\Balances\PartStanding;
use App\Domains\Billing\Enums\AgreedPartStatus;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Models\TrainingPack;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * The parts agreed for a sale, on its page, for those who see its money
 * (ADR 0077): each with its day, its amount, what is still owed on it and
 * whether it is paid or late.
 */
final class AgreedParts
{
    public static function section(): Section
    {
        return Section::make(__('Paid in parts'))
            ->description(fn (Membership|TrainingPack|ClassPass $record): string => self::agreedBy($record))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->visible(fn (Membership|TrainingPack|ClassPass $record): bool => self::shownFor($record) !== null)
            ->schema([
                RepeatableEntry::make('agreed_parts')->label(__('Paid in parts'))
                    ->hiddenLabel()
                    ->state(fn (Membership|TrainingPack|ClassPass $record): array => self::rowsFor($record))
                    ->table([
                        TableColumn::make(__('Due on')),
                        TableColumn::make(__('Amount')),
                        TableColumn::make(__('Still owed')),
                        TableColumn::make(__('Status')),
                    ])
                    ->schema([
                        TextEntry::make('due_on')->label(__('Due on'))->hiddenLabel()->weight(FontWeight::SemiBold),
                        TextEntry::make('amount')->label(__('Amount'))->hiddenLabel(),
                        TextEntry::make('owed')->label(__('Still owed'))->hiddenLabel(),
                        TextEntry::make('status')->label(__('Status'))->hiddenLabel()
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => Badges::label(AgreedPartStatus::from($state)))
                            ->color(fn (string $state): string => Badges::color(AgreedPartStatus::from($state)))
                            ->icon(fn (string $state): ?Heroicon => Badges::icon(AgreedPartStatus::from($state))),
                    ]),
            ]);
    }

    /**
     * The agreement to show: running, its sale not cancelled, and theirs to see.
     */
    private static function shownFor(Membership|TrainingPack|ClassPass $sale): ?PaymentAgreement
    {
        if (Gate::denies('viewAny', PaymentAgreement::class)) {
            return null;
        }

        $running = PaymentAgreement::runningFor($sale);

        return $running === null || $running->isEnded() ? null : $running;
    }

    /**
     * "Agreed by Selam on 10 Dec 2026. Pays after payday."
     */
    private static function agreedBy(Membership|TrainingPack|ClassPass $sale): string
    {
        $agreement = self::shownFor($sale);

        if ($agreement === null) {
            return '';
        }

        return trim(__('Agreed by :name on :day.', ['name' => (string) $agreement->agreedBy?->user?->name, 'day' => Dates::short($agreement->agreed_on)]).' '.$agreement->note);
    }

    /**
     * @return list<array{due_on: string, amount: string, owed: string, status: string}>
     */
    private static function rowsFor(Membership|TrainingPack|ClassPass $sale): array
    {
        $standing = self::shownFor($sale)?->standingOn(app(CurrentOrganization::class)->get()->today());

        return array_map(fn (PartStanding $part): array => [
            'due_on' => Dates::short($part->part->due_on),
            'amount' => $part->part->amount->format(),
            'owed' => $part->owed->format(),
            'status' => $part->status->value,
        ], $standing->parts ?? []);
    }
}
