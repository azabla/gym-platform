{{-- What is wrong with the system, across the top of every admin page (ADR 0084). Inline styles: the panel has no Tailwind build of its own. --}}
<div class="fi-problems-bar" role="alert" style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; margin-top: 1rem; padding: .75rem 1rem; border-radius: .75rem; font-size: .875rem; font-weight: 500; background: var(--danger-50); color: var(--danger-700); border: 1px solid var(--danger-200);">
    <div>
        @foreach ($lines as $line)
            <div>{{ $line }}</div>
        @endforeach
    </div>
    <a href="{{ $url }}" style="font-weight: 600; text-decoration: underline; color: inherit;">See Health</a>
</div>
