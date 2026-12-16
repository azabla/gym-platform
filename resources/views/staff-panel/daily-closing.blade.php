{{-- One branch's day, for closing up (ADR 0050). Inline styles: the panel has no Tailwind build of its own. --}}
<x-filament-panels::page>
    <div style="display: flex; flex-wrap: wrap; gap: 1rem;">
        <x-filament::input.wrapper style="max-width: 20rem;">
            <x-filament::input.select wire:model.live="branch">
                @foreach ($this->branches() as $branchOption)
                    <option value="{{ $branchOption->getKey() }}">{{ $branchOption->name }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
        <x-filament::input.wrapper style="max-width: 14rem;">
            <x-filament::input type="date" wire:model.live="date" />
        </x-filament::input.wrapper>
    </div>

    @php($closing = $this->closing())

    @if ($closing !== null)
        @php($figures = $closing->figures())

        <h2 style="font-size: 1.25rem; font-weight: 700;">{{ $closing->branch->name }} · {{ $this->dayLabel() }}</h2>

        <div style="display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(18rem, 1fr));">
            <x-filament::section :heading="__('Money taken')" icon="heroicon-o-banknotes">
                <dl style="display: grid; grid-template-columns: 1fr auto; gap: .25rem 1rem;">
                    @foreach ($figures['taken']['by_method'] as $method => $net)
                        <dt>{{ $this->methodLabel($method) }}</dt><dd style="text-align: end;">{{ $net->format() }}</dd>
                    @endforeach
                    <dt>{{ __('Refunded') }}</dt><dd style="text-align: end;">{{ $figures['taken']['refunded']->format() }}</dd>
                    <dt style="font-weight: 700;">{{ __('Net') }}</dt><dd style="text-align: end; font-weight: 700;">{{ $figures['taken']['net']->format() }}</dd>
                    <dt>{{ __('Voided') }}</dt><dd style="text-align: end;">{{ $figures['voided']['count'] }} · {{ $figures['voided']['amount']->format() }}</dd>
                </dl>
            </x-filament::section>

            <x-filament::section :heading="__('Cash')" icon="heroicon-o-calculator">
                <dl style="display: grid; grid-template-columns: 1fr auto; gap: .25rem 1rem;">
                    <dt>{{ __('Cash taken, net') }}</dt><dd style="text-align: end;">{{ $figures['cash_in_hand']->format() }}</dd>
                    <dt>{{ __('Expenses paid') }}</dt><dd style="text-align: end;">{{ $figures['expenses']->format() }}</dd>
                </dl>
                @forelse ($figures['cash_counts'] as $count)
                    <p style="margin-top: .5rem;">{{ $count['staff'] }}: {{ __('counted :counted of :expected', ['counted' => $count['counted']->format(), 'expected' => $count['expected']->format()]) }}@unless ($count['difference']->isZero()) ({{ $count['difference']->format() }})@endunless</p>
                @empty
                    <p style="margin-top: .5rem; color: var(--gray-500);">{{ __('No cash counted that day.') }}</p>
                @endforelse
            </x-filament::section>

            <x-filament::section :heading="__('Door and desk')" icon="heroicon-o-users">
                <dl style="display: grid; grid-template-columns: 1fr auto; gap: .25rem 1rem;">
                    <dt>{{ __('Let in') }}</dt><dd style="text-align: end;">{{ $figures['check_ins']['allowed'] }}</dd>
                    <dt>{{ __('Turned away') }}</dt><dd style="text-align: end;">{{ $figures['check_ins']['denied'] }}</dd>
                    <dt>{{ __('New members') }}</dt><dd style="text-align: end;">{{ $figures['new_members'] }}</dd>
                    <dt>{{ __('Memberships sold') }}</dt><dd style="text-align: end;">{{ $figures['memberships_sold'] }}</dd>
                    @if ($figures['training_sold'] > 0 || $figures['training_taken']->isPositive())
                        <dt>{{ __('Training sold') }}</dt><dd style="text-align: end;">{{ $figures['training_sold'] }}</dd>
                        <dt>{{ __('Taken for training') }}</dt><dd style="text-align: end;">{{ $figures['training_taken']->format() }}</dd>
                    @endif
                    @if ($figures['class_passes_sold'] > 0 || $figures['class_passes_taken']->isPositive())
                        <dt>{{ __('Class passes sold') }}</dt><dd style="text-align: end;">{{ $figures['class_passes_sold'] }}</dd>
                        <dt>{{ __('Taken for class passes') }}</dt><dd style="text-align: end;">{{ $figures['class_passes_taken']->format() }}</dd>
                    @endif
                    @if ($figures['invoices_raised'] > 0 || $figures['invoices_taken']->isPositive())
                        <dt>{{ __('Invoices raised') }}</dt><dd style="text-align: end;">{{ $figures['invoices_raised'] }}</dd>
                        <dt>{{ __('Taken on invoices') }}</dt><dd style="text-align: end;">{{ $figures['invoices_taken']->format() }}</dd>
                    @endif
                    @if ($figures['shop_sales'] > 0 || $figures['shop_taken']->isPositive())
                        <dt>{{ __('Shop sales') }}</dt><dd style="text-align: end;">{{ $figures['shop_sales'] }}</dd>
                        <dt>{{ __('Taken at the shop') }}</dt><dd style="text-align: end;">{{ $figures['shop_taken']->format() }}</dd>
                    @endif
                </dl>
            </x-filament::section>
        </div>
    @endif
</x-filament-panels::page>
