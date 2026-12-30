{{-- One person's pay for a month, to read or print (ADR 0080). --}}
@php
    /** @var \App\Domains\Organizations\Models\Organization $gym */
    /** @var \App\Domains\Payroll\Models\MonthPay $pay */
    /** @var \App\Domains\Payroll\Sheets\PaySheet $sheet */
    $month = \App\Filament\Staff\Support\Dates::month($pay->month);
    $gymsPension = $sheet->owedToTheAuthorities()['gym_pension'];
    $sides = [
        __('Earned') => array_filter($sheet->lines, fn ($line) => ! $line->amount->isNegative()),
        __('Deductions') => array_filter($sheet->lines, fn ($line) => $line->amount->isNegative()),
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Payslip') }} · {{ $pay->staff->user?->name }} · {{ $month }}</title>
    <style>
        :root { --text: #18181b; --muted: #52525b; --border: #d4d4d8; --accent: #4f46e5; --paid: #047857; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 24px 16px; background: #f4f4f5; color: var(--text); font: 15px/1.5 system-ui, "Noto Sans Ethiopic", sans-serif; }
        main { max-width: 680px; margin: 0 auto; background: #fff; border: 1px solid var(--border); border-radius: 12px; padding: 32px; }
        header { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 16px; border-bottom: 2px solid var(--accent); padding-bottom: 16px; margin-bottom: 24px; }
        h1 { margin: 0; font-size: 1.5rem; }
        h2 { margin: 0 0 4px; font-size: .8rem; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); }
        .muted { color: var(--muted); }
        .facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; margin-bottom: 24px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        th, td { text-align: left; padding: 8px 4px; border-bottom: 1px solid var(--border); vertical-align: top; }
        td.amount, th.amount { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        tr.total td { font-weight: 700; font-size: 1.1rem; border-bottom: 0; }
        .stamp { display: inline-block; padding: 4px 12px; border: 2px solid currentColor; border-radius: 6px; font-weight: 700; color: var(--paid); }
        .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 32px; margin-top: 48px; }
        .signatures div { border-top: 1px solid var(--text); padding-top: 4px; }
        .print { padding: 8px 16px; border: 0; border-radius: 8px; background: var(--accent); color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        .actions { max-width: 680px; margin: 0 auto 16px; text-align: right; }
        @media print { body { background: #fff; padding: 0; } main { border: 0; padding: 0; } .actions { display: none; } }
    </style>
</head>
<body>
    <div class="actions"><button type="button" class="print" onclick="window.print()">{{ __('Print') }}</button></div>
    <main>
        <header>
            <div>
                <h1>{{ __('Payslip') }}</h1>
                <div class="muted">{{ $gym->name }} · {{ $month }}</div>
            </div>
            @if ($pay->paid_at !== null)
                <div><span class="stamp">{{ __('Paid') }}</span></div>
            @endif
        </header>

        <section class="facts">
            <div><h2>{{ __('Staff member') }}</h2><strong>{{ $pay->staff->user?->name }}</strong><br><span class="muted">{{ \App\Filament\Staff\Support\Badges::label($pay->staff->role) }}</span></div>
            <div><h2>{{ __('Pay') }}</h2>{{ \App\Filament\Staff\Support\PayText::terms($sheet->basis, $sheet->rate) }}</div>
            @if ($pay->paid_on !== null && $sheet->net()->isPositive())
                <div><h2>{{ __('Paid on') }}</h2>{{ \App\Filament\Staff\Support\Dates::long($pay->paid_on) }}<br><span class="muted">{{ \App\Filament\Staff\Support\Badges::label($pay->paid_method) }}@if ($pay->paid_reference !== null) · {{ $pay->paid_reference }}@endif</span></div>
            @endif
        </section>

        <table>
            @foreach ($sides as $heading => $lines)
                @if ($lines !== [])
                    <thead>
                        <tr><th>{{ $heading }}</th><th class="amount">{{ __('Amount') }}</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr>
                                <td>
                                    {{ $line->kind->isNamedByItsNote() ? $line->note : __($line->kind->label()) }}
                                    @if (($from = \App\Filament\Staff\Support\PayText::from($line->kind, $line->details)) !== null)
                                        <div class="muted">{{ $from }}</div>
                                    @endif
                                    @if (! $line->kind->isNamedByItsNote() && $line->note !== null)
                                        <div class="muted">{{ $line->note }}</div>
                                    @endif
                                </td>
                                <td class="amount">{{ $line->amount->format() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                @endif
            @endforeach
            <tbody>
                <tr class="total"><td>{{ $pay->paid_at === null ? __('To pay') : __('Paid') }}</td><td class="amount">{{ $sheet->net()->format() }}</td></tr>
            </tbody>
        </table>

        @if (! $gymsPension->isZero())
            <p class="muted">{{ __('The gym adds :amount to their pension.', ['amount' => $gymsPension->format()]) }}</p>
        @endif

        <section class="signatures">
            <div class="muted">{{ __('For the gym') }}</div>
            <div class="muted">{{ $pay->staff->user?->name }}</div>
        </section>
    </main>
</body>
</html>
