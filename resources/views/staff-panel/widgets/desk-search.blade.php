{{-- The desk's search box (ADR 0050): type a name or phone, or scan a member's QR code, and press Enter. --}}
<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-magnifying-glass" :heading="__('Find a member')" :description="__('Type a name or phone, or scan their QR code, then press Enter.')">
        <form wire:submit="open">
            <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
                <x-filament::input
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('Name, phone or QR code')"
                    autocomplete="off"
                    autofocus
                />
            </x-filament::input.wrapper>
        </form>

        @php($matches = $this->matches())

        @if ($matches->isNotEmpty())
            <ul style="margin-top: .75rem; display: grid; gap: .25rem;">
                @foreach ($matches as $member)
                    <li>
                        <a href="{{ $this->urlOf($member) }}" class="fi-link" style="display: flex; justify-content: space-between; gap: 1rem; padding: .5rem .75rem; border-radius: .5rem;">
                            <span style="font-weight: 600;">{{ $member->full_name }}</span>
                            <span style="color: var(--gray-500);">{{ $member->phone }} · {{ $member->homeBranch?->name }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @elseif (mb_strlen(trim($search)) >= 2 && ! str_starts_with(strtoupper(trim($search)), 'GQ1'))
            <p style="margin-top: .75rem; color: var(--gray-500);">{{ __('No member found.') }}</p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
