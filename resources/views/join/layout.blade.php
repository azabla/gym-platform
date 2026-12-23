<!DOCTYPE html>
<html lang="{{ $language->value }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <style>
        :root { color-scheme: light dark; --bg: #f4f4f5; --card: #fff; --text: #18181b; --muted: #52525b; --accent: #b45309; --error: #b91c1c; --border: #d4d4d8; }
        @media (prefers-color-scheme: dark) { :root { --bg: #09090b; --card: #18181b; --text: #f4f4f5; --muted: #a1a1aa; --border: #3f3f46; --error: #f87171; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; background: var(--bg); color: var(--text); font: 16px/1.5 system-ui, sans-serif; }
        main { width: 100%; max-width: 440px; background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 24px; }
        nav { text-align: right; font-size: .875rem; }
        nav a { color: var(--muted); }
        h1 { font-size: 1.375rem; margin: 8px 0; overflow-wrap: anywhere; }
        p { color: var(--muted); margin: 0 0 20px; }
        label { display: block; font-weight: 600; margin: 0 0 4px; }
        label small { color: var(--muted); font-weight: 400; }
        input, select, textarea { width: 100%; padding: 10px 12px; margin: 0 0 16px; border: 1px solid var(--border); border-radius: 8px; background: var(--card); color: var(--text); font: inherit; }
        .agree { display: flex; gap: 10px; align-items: flex-start; font-weight: 400; margin: 0 0 16px; }
        .agree input { width: auto; margin: 5px 0 0; }
        button { width: 100%; padding: 12px; border: 0; border-radius: 8px; background: var(--accent); color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        .error { color: var(--error); margin: -12px 0 16px; font-size: .875rem; }
        .form-error { color: var(--error); }
        .invited { padding: 10px 12px; border: 1px solid var(--accent); border-radius: 8px; color: var(--text); }
        .website { position: absolute; left: -9999px; }
    </style>
</head>
<body>
    <main>
        <nav>
            @php($other = $language === \App\Domains\Shared\Language\Language::English ? \App\Domains\Shared\Language\Language::Amharic : \App\Domains\Shared\Language\Language::English)
            <a href="{{ route('join', array_filter(['gym' => $gym, 'lang' => $other->value, 'ref' => $inviteCode ?? ''])) }}" lang="{{ $other->value }}">{{ __('join.other_language') }}</a>
        </nav>
        @yield('content')
    </main>
</body>
</html>
