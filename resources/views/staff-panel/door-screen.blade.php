{{-- The door screen (ADR 0050): refreshes every 5 seconds. Inline styles: the panel has no Tailwind build of its own. --}}
<x-filament-panels::page>
    <div wire:poll.5s style="display: grid; gap: 1rem;">
        <div style="display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; justify-content: space-between;">
            <x-filament::input.wrapper style="max-width: 20rem;">
                <x-filament::input.select wire:model.live="branch">
                    <option value="">{{ __('All my branches') }}</option>
                    @foreach ($this->branches() as $branchOption)
                        <option value="{{ $branchOption->getKey() }}">{{ $branchOption->name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>

            @php($today = $this->today())
            <div style="display: flex; gap: 1.5rem; font-size: 1.125rem;">
                <span><strong style="font-size: 1.75rem;">{{ $today['allowed'] }}</strong> {{ __('let in today') }}</span>
                <span><strong style="font-size: 1.75rem;">{{ $today['denied'] }}</strong> {{ __('turned away') }}</span>
                <span><strong style="font-size: 1.75rem;">{{ $this->insideNow() }}</strong> {{ __('in now, about') }}</span>
            </div>
        </div>

        @if ($clockIn = $this->clockInCode())
            <div style="display: flex; flex-wrap: wrap; gap: .5rem 1.5rem; align-items: center; justify-content: space-between; padding: 1rem 1.25rem; border-radius: .75rem; background: var(--primary-50); color: var(--gray-900); border: 2px solid var(--primary-500);">
                <div>
                    <div style="font-weight: 700; font-size: 1.125rem;">{{ __('Staff clock-in code, :branch', ['branch' => $clockIn['branch']]) }}</div>
                    <div style="color: var(--gray-600); font-size: .875rem;">{{ trans_choice('{1} A new one in 1 second. This one works a minute longer.|[2,*] A new one in :count seconds. This one works a minute longer.', $clockIn['seconds']) }}</div>
                </div>
                <div style="font-size: 3rem; line-height: 1; font-weight: 800; letter-spacing: .35em; font-variant-numeric: tabular-nums;">{{ $clockIn['code'] }}</div>
            </div>
        @endif

        @if ($holiday = $this->tomorrowsHoliday())
            <div role="status" style="padding: .75rem 1rem; border-radius: .75rem; font-weight: 600; background: var(--info-50); color: var(--info-700); border: 1px solid var(--info-200);">
                {{ __('Tomorrow: :holiday', ['holiday' => $holiday]) }}
            </div>
        @endif

        @php($latest = $this->latest())

        @if ($latest->isEmpty())
            <x-filament::section>
                <p style="text-align: center; color: var(--gray-500);">{{ __('No check-ins yet. Scans at the door show here as they happen.') }}</p>
            </x-filament::section>
        @else
            <div style="display: grid; gap: .75rem; grid-template-columns: repeat(auto-fill, minmax(18rem, 1fr));">
                @foreach ($latest as $checkIn)
                    @php($letIn = $checkIn->reason_code === null)
                    <div style="display: flex; gap: .75rem; align-items: center; padding: .75rem; border-radius: .75rem; border: 2px solid {{ $letIn ? 'var(--success-500)' : 'var(--danger-500)' }}; background: {{ $letIn ? 'var(--success-50)' : 'var(--danger-50)' }};">
                        <img src="{{ $this->photoOf($checkIn) }}" alt="" width="64" height="64" style="border-radius: 9999px; object-fit: cover; width: 64px; height: 64px;">
                        <div style="min-width: 0;">
                            <div style="font-weight: 700; font-size: 1.125rem; color: var(--gray-900);">{{ $checkIn->member?->full_name ?? __('Unknown code') }}</div>
                            <div style="font-weight: 600; color: {{ $letIn ? 'var(--success-700)' : 'var(--danger-700)' }};">
                                {{ $letIn ? __('Let in') : __('Turned away') }}@unless ($letIn): {{ __($checkIn->reason_code->label()) }}@endunless
                            </div>
                            <div style="color: var(--gray-500); font-size: .875rem;">{{ $this->timeOf($checkIn) }} · {{ $checkIn->branch?->name }}</div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-panels::page>
