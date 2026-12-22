<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    @page { margin: 50px 40px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
    h1 { font-size: 18px; margin: 0 0 4px; }
    .org { font-size: 12px; font-weight: bold; }
    .head, .meta { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
    .head td, .meta td { border: 0; padding: 2px 0; vertical-align: top; }
    .logo { max-height: 50px; max-width: 170px; }
    table.lines { width: 100%; border-collapse: collapse; }
    .lines th { background: #021A30; color: #fff; text-align: left; padding: 5px; }
    .lines td { padding: 4px 5px; border-bottom: 1px solid #ddd; }
    .n { text-align: right; white-space: nowrap; }
    .total td { font-weight: bold; border-top: 2px solid #111; border-bottom: 0; }
    .note { margin-top: 10px; color: #8a4b00; }
    .sign { margin-top: 40px; }
    .sign span { display: inline-block; width: 40%; border-top: 1px solid #111; margin-right: 8%; padding-top: 3px; }
</style>
</head>
<body>
<table class="head"><tr>@if($logo)<td style="width: 180px"><img class="logo" src="{{ $logo }}"></td>@endif<td><div class="org">{{ $organization }}</div></td><td style="text-align: right"><h1>Purchase order {{ $order->number }}</h1>{{ $order->order_date->format('j M Y') }}</td></tr></table>
<table class="meta"><tr><td style="width: 50%"><strong>Supplier</strong><br>{{ $order->supplier->name }}</td><td><strong>Currency</strong><br>{{ $currency }}</td></tr></table>
@if($order->status !== 'approved')<div class="note">{{ $order->status === 'pending' ? 'Not yet approved: this is not an order to the supplier.' : 'Cancelled.' }}</div>@endif
<p>{{ $order->description }}</p>
<table class="lines">
    <thead><tr><th>Description</th><th class="n">Quantity</th><th class="n">Unit price</th><th class="n">Amount</th></tr></thead>
    <tbody>
    @forelse($lines as $line)
        <tr><td>{{ $line['description'] }}</td><td class="n">{{ $line['quantity'] }}</td><td class="n">{{ $line['unit'] }}</td><td class="n">{{ $line['amount'] }}</td></tr>
    @empty
        <tr><td>{{ $order->description }}</td><td class="n">1</td><td class="n">{{ $total }}</td><td class="n">{{ $total }}</td></tr>
    @endforelse
    <tr class="total"><td colspan="3" class="n">Total</td><td class="n">{{ $total }}</td></tr>
    </tbody>
</table>
@if($order->three_way)<div class="note">Three-way match: invoices are paid only for what has been received.</div>@endif
<div class="sign"><span>Prepared by {{ $preparedBy }}</span><span>Approved by {{ $approvedBy }}</span></div>
</body>
</html>
