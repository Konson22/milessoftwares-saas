<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Cashier report {{ $report['date'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #012769; }
        h1 { font-size: 15px; margin: 0 0 8px; }
        h2 { font-size: 12px; margin: 16px 0 6px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border-bottom: 1px solid #c8d3e6; padding: 3px 4px; text-align: left; }
        td.n, th.n { text-align: right; }
        .short { color: #b00020; font-weight: bold; }
    </style>
</head>
<body>
    @php($m = fn ($minor, $currency) => $minor === null ? '–' : \App\Support\Money::format((int) $minor, $currency))
    <h1>Cashier report · {{ $report['date'] }}</h1>
    <table>
        <thead>
            <tr>
                <th>Shift</th><th>Cashier</th><th>Time</th><th>Cur.</th>
                <th class="n">Opening</th><th class="n">Hand-ins</th><th class="n">Sales at desk</th><th class="n">Expenses</th>
                <th class="n">To safe</th><th class="n">Payouts</th><th class="n">Adjust.</th><th class="n">Should hold</th><th class="n">Counted</th><th class="n">Difference</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['rows'] as $row)
                <tr>
                    <td>{{ $row['shift'] }}</td><td>{{ $row['cashier'] }}</td><td>{{ $row['from'] }}–{{ $row['to'] ?? 'open' }}</td><td>{{ $row['currency'] }}</td>
                    @foreach (['opening', 'handIns', 'sales', 'expenses', 'toSafe', 'payouts', 'adjustments', 'expected', 'counted'] as $column)
                        <td class="n">{{ $m($row[$column], $row['currency']) }}</td>
                    @endforeach
                    <td class="n {{ ($row['difference'] ?? 0) < 0 ? 'short' : '' }}">{{ $m($row['difference'], $row['currency']) }}</td>
                </tr>
            @empty
                <tr><td colspan="14">No cashier sessions on this date.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Expenses paid from the drawer</h2>
    <table>
        <thead><tr><th>Ref.</th><th>Category</th><th>Description</th><th>Payee</th><th class="n">Amount</th><th>Status</th><th>Authorised</th><th>Paid by</th></tr></thead>
        <tbody>
            @forelse ($report['expenses'] as $row)
                <tr>
                    <td>{{ $row['reference'] }}</td><td>{{ $row['category'] }}</td><td>{{ $row['description'] }}</td><td>{{ $row['payee'] }}</td>
                    <td class="n">{{ $m($row['paid'], $row['currency']) }}</td><td>{{ $row['status'] }}</td>
                    <td>{{ $row['selfAuthorised'] ? 'cashier, within limit' : $row['approvedBy'] }}</td><td>{{ $row['paidBy'] }}</td>
                </tr>
            @empty
                <tr><td colspan="8">None.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
