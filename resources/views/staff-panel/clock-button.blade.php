{{-- Clock in or out from any page (ADR 0079). Inline styles: the panel has no Tailwind build of its own. --}}
<div style="display: flex; align-items: center;">
    @if ($isIn)
        {{ $this->clockOutAction }}
    @elseif ($canClockIn)
        {{ $this->clockInAction }}
    @endif

    <x-filament-actions::modals />
</div>
