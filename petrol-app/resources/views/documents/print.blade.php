<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $number }}</title>
    <style>
        @page { size: A4; margin: 16mm 14mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 11px; color: #1f2937; margin: 0; background: #ffffff; }
        .sheet { max-width: 182mm; margin: 0 auto; position: relative; }
        table { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: top; }
        .logo { max-height: 64px; max-width: 200px; margin-bottom: 6px; }
        .org-name { font-size: 15px; font-weight: bold; color: #0f2a4a; }
        .muted { color: #6b7280; }
        .doc-title { font-size: 24px; font-weight: bold; color: #0f2a4a; text-align: right; letter-spacing: 1px; text-transform: uppercase; }
        .doc-number { font-size: 13px; text-align: right; margin-top: 2px; }
        .facts td { padding: 1px 0; }
        .facts td.k { color: #6b7280; padding-right: 10px; text-align: right; }
        .facts td.v { text-align: right; width: 1%; white-space: nowrap; }
        .rule { border: 0; border-top: 2px solid #0f2a4a; margin: 14px 0; }
        .party-label { font-size: 9px; text-transform: uppercase; letter-spacing: 1px; color: #6b7280; }
        .party-name { font-size: 13px; font-weight: bold; margin: 2px 0; }
        .lines { margin-top: 16px; }
        .lines th { background: #0f2a4a; color: #ffffff; text-align: left; padding: 6px 8px; font-size: 10px; text-transform: uppercase; letter-spacing: 0.5px; }
        .lines td { padding: 7px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .num, .lines th.num { text-align: right; white-space: nowrap; }
        .totals { margin-top: 10px; }
        .totals td { padding: 4px 8px; }
        .totals td.k { text-align: right; color: #4b5563; }
        .totals td.v { text-align: right; width: 40mm; white-space: nowrap; }
        .totals tr.grand td { font-weight: bold; font-size: 13px; border-top: 2px solid #0f2a4a; color: #0f2a4a; }
        .notes { margin-top: 18px; padding: 10px; border: 1px solid #e5e7eb; background: #f8fafc; white-space: pre-line; }
        .footnote { margin-top: 10px; color: #b91c1c; }
        .stamp { position: absolute; top: 70mm; left: 0; right: 0; text-align: center; font-size: 72px; font-weight: bold; color: #f1d4d4; transform: rotate(-18deg); text-transform: uppercase; z-index: 0; }
        .stamp.paid { color: #d3ecdc; }
        .content { position: relative; z-index: 1; }
        .footer { margin-top: 28px; padding-top: 8px; border-top: 1px solid #e5e7eb; font-size: 9px; color: #6b7280; text-align: center; white-space: pre-line; }
        .toolbar { position: sticky; top: 0; background: #0f2a4a; padding: 10px; text-align: center; margin-bottom: 18px; }
        .toolbar a, .toolbar button { display: inline-block; margin: 0 4px; padding: 7px 14px; border: 0; border-radius: 4px; background: #ffffff; color: #0f2a4a; font: inherit; font-weight: bold; text-decoration: none; cursor: pointer; }
    </style>
    @unless ($forPdf)
        <style>
            @media print { .toolbar { display: none; } body { background: #ffffff; } }
            @media screen { body { background: #e5e7eb; } .sheet { background: #ffffff; padding: 16mm 14mm; margin: 0 auto 24px; max-width: 210mm; } }
        </style>
    @endunless
</head>
<body>
@unless ($forPdf)
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print</button>
        @isset($pdfUrl)<a href="{{ $pdfUrl }}">Download PDF</a>@endisset
        @isset($backUrl)<a href="{{ $backUrl }}">Back</a>@endisset
    </div>
@endunless
<div class="sheet">
    @if ($stamp)
        <div class="stamp {{ $stamp === 'Paid' ? 'paid' : '' }}">{{ $stamp }}</div>
    @endif
    <div class="content">
        <table class="head">
            <tr>
                <td style="width: 55%">
                    @if ($organization['logo'])
                        <img class="logo" src="{{ $organization['logo'] }}" alt="">
                    @endif
                    <div class="org-name">{{ $organization['name'] }}</div>
                    @if ($organization['branch'])<div>{{ $organization['branch'] }}</div>@endif
                    @if ($organization['address'])<div class="muted" style="white-space: pre-line">{{ $organization['address'] }}</div>@endif
                    @if ($organization['phone'])<div class="muted">{{ $organization['phone'] }}</div>@endif
                    @if ($organization['email'])<div class="muted">{{ $organization['email'] }}</div>@endif
                    @if ($organization['taxId'])<div class="muted">Tax ID {{ $organization['taxId'] }}</div>@endif
                </td>
                <td>
                    <div class="doc-title">{{ $title }}</div>
                    <div class="doc-number">No. {{ $number }}</div>
                    <table class="facts" style="margin-top: 8px">
                        @foreach ($facts as $label => $value)
                            <tr><td class="k">{{ $label }}</td><td class="v">{{ $value }}</td></tr>
                        @endforeach
                    </table>
                </td>
            </tr>
        </table>

        <hr class="rule">

        @if ($party)
            <div class="party-label">{{ $party['label'] }}</div>
            <div class="party-name">{{ $party['name'] }}</div>
            @foreach ($party['lines'] as $line)
                <div class="muted">{{ $line }}</div>
            @endforeach
        @endif

        @php($detailed = collect($lines)->contains(fn ($line) => $line['quantity'] !== null))
        <table class="lines">
            <thead>
                <tr>
                    <th style="width: 6%">#</th>
                    <th>Description</th>
                    @if ($detailed)
                        <th class="num" style="width: 14%">Qty</th>
                        <th class="num" style="width: 16%">Unit price</th>
                    @endif
                    <th class="num" style="width: 18%">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $i => $line)
                    <tr>
                        <td>{{ $i + 1 }}</td>
                        <td>{{ $line['description'] }}</td>
                        @if ($detailed)
                            <td class="num">{{ $line['quantity'] }}{{ $line['unit'] ? ' '.$line['unit'] : '' }}</td>
                            <td class="num">{{ $line['price'] }}</td>
                        @endif
                        <td class="num">{{ $line['amount'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <table class="totals">
            @foreach ($totals as $label => $value)
                <tr class="{{ in_array($label, ['Total', 'Amount received', 'Balance due'], true) ? 'grand' : '' }}">
                    <td class="k">{{ $label }}</td>
                    <td class="v">{{ $value }}</td>
                </tr>
            @endforeach
        </table>

        @if ($notes)
            <div class="notes">{{ $notes }}</div>
        @endif
        @if ($footnote)
            <div class="footnote">{{ $footnote }}</div>
        @endif

        <div class="footer">
            @if ($organization['footer']){{ $organization['footer'] }}
@endif
Printed {{ $printedAt }}
        </div>
    </div>
</div>
@if (! $forPdf && request()->boolean('print'))
    <script>window.addEventListener('load', () => window.print());</script>
@endif
</body>
</html>
