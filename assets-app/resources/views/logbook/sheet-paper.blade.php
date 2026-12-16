<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $sheet->code }} · {{ $sheet->name }}</title>
    <style>
        @page { margin: 22px 24px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #111827; }
        h1 { font-size: 13px; margin: 0 0 2px; }
        h2 { font-size: 10px; margin: 0 0 4px; }
        .muted { color: #6b7280; }
        .week { page-break-after: always; }
        .week:last-child { page-break-after: auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { text-align: left; vertical-align: top; padding: 3px 4px; border: 1px solid #9ca3af; }
        th { background: #e5e7eb; font-weight: bold; }
        td.out { background: #fde2e1; font-weight: bold; }
        .sign { margin-top: 14px; }
        .sign td { border: none; padding-top: 18px; }
        .line { border-top: 1px solid #111827; padding-top: 2px; }
    </style>
</head>
<body>
    @forelse ($weeks as $week)
        <div class="week">
            <div class="muted">{{ $organization }} · {{ config('app.name') }}</div>
            <h1>{{ $sheet->code }} · {{ $sheet->name }}</h1>
            <h2>Week of {{ \Carbon\CarbonImmutable::parse($week['from'])->format('D d M Y') }} to {{ \Carbon\CarbonImmutable::parse($week['to'])->format('D d M Y') }}</h2>
            <div class="muted">{{ count($week['rows']) }} {{ count($week['rows']) === 1 ? 'entry' : 'entries' }}@if ($applied) · {{ implode(' · ', $applied) }}@endif</div>
            <table>
                <thead>
                    <tr>
                        <th style="width: 8%">When</th>
                        @foreach ($columns as $column)
                            <th>{{ $column['label'] }}@if (! empty($column['unit'])) ({{ $column['unit'] }})@endif</th>
                        @endforeach
                        <th style="width: 8%">By</th>
                        <th style="width: 8%">Reference</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($week['rows'] as $row)
                        <tr>
                            <td>{{ $row['at'] }}</td>
                            @foreach ($row['cells'] as $cell)
                                <td class="{{ $cell['out'] ? 'out' : '' }}">{{ $cell['text'] ?? '' }}</td>
                            @endforeach
                            <td>{{ $row['by'] }}</td>
                            <td>{{ $row['reference'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <table class="sign">
                <tr>
                    <td style="width: 33%"><div class="line">Checked by</div></td>
                    <td style="width: 33%"><div class="line">Signature</div></td>
                    <td><div class="line">Date</div></td>
                </tr>
            </table>
            <div class="muted" style="margin-top: 8px">Printed {{ now($timezone)->format('Y-m-d H:i') }} ({{ $timezone }}) by {{ $printedBy }}. Shaded: outside the normal range.</div>
        </div>
    @empty
        <div class="muted">{{ $organization }} · {{ config('app.name') }}</div>
        <h1>{{ $sheet->code }} · {{ $sheet->name }}</h1>
        <p>No entries in this period.</p>
    @endforelse
</body>
</html>
