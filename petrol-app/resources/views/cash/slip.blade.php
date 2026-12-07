<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Hand-in {{ $transfer->number }}</title>
    <style>
        body { font-family: system-ui, sans-serif; color: #012769; max-width: 380px; margin: 24px auto; }
        h1 { font-size: 18px; margin: 0 0 12px; }
        dl { display: grid; grid-template-columns: auto 1fr; gap: 6px 12px; margin: 0 0 32px; }
        dt { color: #555; }
        .sign { border-top: 1px solid #012769; padding-top: 4px; margin-top: 40px; font-size: 13px; }
        @media print { button { display: none; } }
    </style>
</head>
<body>
    <h1>Cash hand-in {{ $transfer->number }}</h1>
    <dl>
        <dt>Shift</dt><dd>{{ $shift }}</dd>
        <dt>Attendant</dt><dd>{{ $attendant }}</dd>
        <dt>Received by</dt><dd>{{ $cashier }}</dd>
        <dt>Counted</dt><dd><strong>{{ $amount }}</strong></dd>
        <dt>Time</dt><dd>{{ optional($transfer->confirmed_at ?? $transfer->created_at)->format('Y-m-d H:i') }}</dd>
        @if ($transfer->recorded_by_cashier)
            <dt>Recorded</dt><dd>by the cashier for the attendant</dd>
        @endif
    </dl>
    <p class="sign">Attendant signature</p>
    <p class="sign">Cashier signature</p>
    <button type="button" onclick="window.print()">Print</button>
</body>
</html>
