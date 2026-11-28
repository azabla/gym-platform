{{-- A platform admin's support visit, across the top of every page (ADR 0048). Inline styles: the panel has no Tailwind build of its own. --}}
<div class="fi-support-banner" role="status" style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; padding: .75rem 1rem; font-size: .875rem; font-weight: 600; background: var(--info-600); color: #fff;">
    <span>{{ $message }}</span>
    <form method="POST" action="{{ $endUrl }}" style="margin: 0;">
        @csrf
        <button type="submit" style="font-weight: 600; text-decoration: underline; color: inherit; background: none; border: 0; cursor: pointer;">{{ $endLabel }}</button>
    </form>
</div>
