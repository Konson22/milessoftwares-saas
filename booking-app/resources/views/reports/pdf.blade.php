<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $report['title'] }}</title>
    <style>
        @page { margin: 22mm 14mm 18mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #1f2937; }
        header { border-bottom: 2px solid #0b3a75; padding-bottom: 8px; margin-bottom: 10px; }
        header table { width: 100%; }
        .org { font-size: 13pt; font-weight: bold; color: #0b3a75; }
        h1 { font-size: 12pt; margin: 2px 0 0; }
        .meta { color: #4b5563; font-size: 8pt; margin: 1px 0; }
        table.data { width: 100%; border-collapse: collapse; margin-top: 8px; }
        table.data th { background: #dce6f2; color: #0b3a75; text-align: left; padding: 4px 5px; border: 1px solid #b8c7dc; font-size: 8pt; }
        table.data td { padding: 3px 5px; border: 1px solid #d9dee5; }
        table.data tr.total td { font-weight: bold; background: #f1f4f8; }
        .r { text-align: right; }
        .cards td { border: 1px solid #d9dee5; padding: 5px 8px; }
        .cards .v { font-size: 12pt; font-weight: bold; color: #0b3a75; }
        .note { color: #4b5563; font-size: 8pt; margin-top: 6px; }
        footer { position: fixed; bottom: -10mm; left: 0; right: 0; font-size: 7.5pt; color: #6b7280; }
    </style>
</head>
<body>
<footer>Miles Booking — Meeting Hall Booking System · {{ $organization }} · Generated {{ $generated }}</footer>
<header>
    <table>
        <tr>
            @if ($logo)
                <td style="width: 60px"><img src="{{ $logo }}" style="max-height: 46px; max-width: 56px"></td>
            @endif
            <td>
                <div class="org">{{ $organization }}</div>
                <h1>{{ $report['title'] }}</h1>
                @foreach ($filters as $line)
                    <div class="meta">{{ $line }}</div>
                @endforeach
                <div class="meta">Generated {{ $generated }} by {{ $by }}</div>
            </td>
        </tr>
    </table>
</header>

@if (! empty($report['cards']))
    <table class="cards" style="width: 100%; border-collapse: collapse;">
        <tr>
            @foreach ($report['cards'] as $card)
                <td><div class="meta">{{ $card['label'] }}</div><div class="v">{{ $card['value'] }}</div></td>
            @endforeach
        </tr>
    </table>
@endif

@include('reports.pdf-table', ['columns' => $report['columns'], 'rows' => $report['rows'], 'totals' => $report['totals'] ?? null])

@if (! empty($report['extra']))
    <h1 style="margin-top: 14px">{{ $report['extra']['title'] }}</h1>
    @include('reports.pdf-table', ['columns' => $report['extra']['columns'], 'rows' => $report['extra']['rows'], 'totals' => null])
@endif

@foreach ($report['notes'] ?? [] as $note)
    <p class="note">{{ $note }}</p>
@endforeach
</body>
</html>
