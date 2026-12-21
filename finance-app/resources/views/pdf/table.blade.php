<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    @page { margin: 60px 36px 50px 36px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
    h1 { font-size: 15px; margin: 0 0 2px; }
    .org { font-size: 11px; font-weight: bold; }
    .head { width: 100%; margin-bottom: 6px; border-collapse: collapse; }
    .head td { border: 0; padding: 0; vertical-align: middle; }
    .logo { max-height: 44px; max-width: 160px; }
    .meta { color: #555; margin-bottom: 8px; }
    table { width: 100%; border-collapse: collapse; }
    thead { display: table-header-group; }
    th { background: #021A30; color: #fff; text-align: left; padding: 4px 5px; }
    td { padding: 3px 5px; border-bottom: 1px solid #ddd; }
    .n { text-align: right; white-space: nowrap; }
    .sign { margin-top: 28px; }
    .sign span { display: inline-block; width: 40%; border-top: 1px solid #111; margin-right: 8%; padding-top: 3px; }
    .warn { color: #8a4b00; margin-top: 6px; }
    #footer { position: fixed; bottom: -30px; left: 0; right: 0; color: #666; font-size: 8px; }
</style>
</head>
<body>
<div id="footer">Generated {{ $at }} by {{ $by }}</div>
<script type="text/php">
    $pdf->page_text($pdf->get_width() - 80, $pdf->get_height() - 28, "Page {PAGE_NUM} of {PAGE_COUNT}", $fontMetrics->get_font("DejaVu Sans"), 8, [0.4, 0.4, 0.4]);
</script>
<table class="head"><tr>@if($logo)<td style="width: 170px"><img class="logo" src="{{ $logo }}"></td>@endif<td><div class="org">{{ $organization }}</div></td><td style="text-align: right; color: #555">@if($part){{ $part }}@endif</td></tr></table>
<h1>{{ $title }}</h1>
<div class="meta">Currency: {{ $currency }}@if($filters !== '') &nbsp;·&nbsp; {{ $filters }}@endif</div>
<table>
    <thead><tr>@foreach($headings as $i => $heading)<th @class(['n' => $numeric[$i]])>{{ $heading }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach($rows as $row)
        <tr>@foreach($row as $i => $cell)<td @class(['n' => $numeric[$i]])>{{ $cell }}</td>@endforeach</tr>
    @endforeach
    </tbody>
</table>
@if($truncated)<div class="warn">Only the first {{ number_format($limit) }} rows are included. The Excel export has every row.</div>@endif
<div class="sign"><span>Prepared by</span><span>Approved by</span></div>
</body>
</html>
