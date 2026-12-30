<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Banks\PayForOneBank;
use App\Domains\Payroll\Banks\PayToSend;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\BankFile;
use App\Filament\Staff\Pages\BankFiles;
use App\Filament\Staff\Support\Dates;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Make a file for each bank with a month's approved pay (ADR 0086). First it
 * shows what goes in each, and who is left out and why.
 */
class MakeBankFilesAction extends Action
{
    private ?Closure $month = null;

    public static function getDefaultName(): ?string
    {
        return 'makeBankFiles';
    }

    /**
     * @param  Closure(): CarbonImmutable  $month  the month the page shows
     */
    public function inMonth(Closure $month): static
    {
        $this->month = $month;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Make bank files'))
            ->icon(Heroicon::OutlinedDocumentArrowDown)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedDocumentArrowDown)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (): string => __('Bank files for :month', ['month' => Dates::month($this->monthShown())]))
            ->modalDescription(__('One file for each bank, with everyone approved and not paid yet. The money isn\'t sent from here: you give the file to the bank.'))
            ->modalSubmitActionLabel(__('Make them'))
            ->modalSubmitAction(fn (Action $action): Action|false => $this->toSend()->banks === [] ? false : $action)
            ->schema(fn (): array => $this->whatGoesWhere())
            ->action(function (Action $action): void {
                Gate::authorize('makeBankFile', BankFile::class);

                try {
                    $files = BankFile::makeAll(app(CurrentOrganization::class)->get(), $this->monthShown(), app(CurrentStaff::class)->get());
                } catch (PayRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(trans_choice('{1} 1 bank file made. Download it and give it to the bank.|[2,*] :count bank files made. Download each and give it to its bank.', count($files)))->send();
                $this->redirect(BankFiles::getUrl());
            });
    }

    /**
     * @return list<Component>
     */
    private function whatGoesWhere(): array
    {
        $toSend = $this->toSend();

        return [
            ...($toSend->banks === [] ? [Callout::make(__('Nobody\'s approved pay can go in a bank file now.'))->warning()] : []),
            TextEntry::make('banks')->label(__('What goes in each'))
                ->visible($toSend->banks !== [])
                ->state(array_map(fn (PayForOneBank $one): string => trans_choice('{1} :bank: 1 person, :total|[2,*] :bank: :count people, :total', count($one->transfers), ['bank' => $one->bankName(), 'total' => $one->total()->format()]), $toSend->banks))
                ->listWithLineBreaks()
                ->bulleted(),
            TextEntry::make('left_out')->label(__('Left out'))
                ->visible($toSend->leftOut !== [])
                ->state(array_map(fn (array $one): string => $one['staff']->user?->name.': '.__($one['why']->label()), $toSend->leftOut))
                ->listWithLineBreaks()
                ->bulleted(),
        ];
    }

    private function toSend(): PayToSend
    {
        return PayToSend::in(app(CurrentOrganization::class)->get(), $this->monthShown(), app(CurrentStaff::class)->get());
    }

    private function monthShown(): CarbonImmutable
    {
        return $this->month === null ? app(CurrentOrganization::class)->get()->today()->startOfMonth() : ($this->month)();
    }
}
