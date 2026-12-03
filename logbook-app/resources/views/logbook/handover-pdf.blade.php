<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $handover->reference }}</title>
    <style>
        @page { margin: 32px 36px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; line-height: 1.45; }
        h1 { font-size: 16px; margin: 2px 0 6px; }
        h2 { font-size: 11px; margin: 16px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #d1d5db; }
        .muted { color: #6b7280; }
        table { width: 100%; border-collapse: collapse; }
        .facts td { padding: 3px 8px 3px 0; vertical-align: top; }
        .facts td.k { color: #6b7280; width: 28%; }
        .sign td { width: 50%; padding: 8px 12px 8px 0; vertical-align: top; }
        .line { border-bottom: 1px solid #111827; height: 28px; margin-bottom: 3px; }
        .pre { white-space: pre-line; }
        .footer { margin-top: 20px; font-size: 8px; color: #6b7280; border-top: 1px solid #e5e7eb; padding-top: 6px; }
    </style>
</head>
<body>
    @php
        $fmt = fn ($at) => $at ? \Carbon\CarbonImmutable::parse($at)->setTimezone($timezone)->format('j M Y H:i') : '—';
        $isIssue = $handover->kind === 'issue';
        $resource = $handover->resource;
    @endphp

    <div class="muted">{{ $organization }} · Miles Assets Management System</div>
    <h1>{{ $isIssue ? 'Asset issue form' : 'Asset return form' }} · {{ $handover->reference }}</h1>

    <h2>Asset</h2>
    <table class="facts">
        <tr><td class="k">Asset ID</td><td>{{ $resource->code }}</td></tr>
        <tr><td class="k">Name</td><td>{{ $resource->name }}</td></tr>
        <tr><td class="k">Manufacturer / model</td><td>{{ trim(($resource->manufacturer ?? '').' '.($resource->model ?? '')) ?: '—' }}</td></tr>
        <tr><td class="k">Serial number</td><td>{{ $resource->serial_number ?? '—' }}</td></tr>
    </table>

    <h2>Handover</h2>
    <table class="facts">
        <tr><td class="k">{{ $isIssue ? 'Issued to' : 'Returned by' }}</td><td>{{ $holder }}</td></tr>
        @if (! empty($accountable))
            <tr><td class="k">Accountable custodian</td><td>{{ $accountable }} (acknowledges for the office; not a personal allocation)</td></tr>
        @endif
        <tr><td class="k">{{ $isIssue ? 'Issuing officer' : 'Receiving officer' }}</td><td>{{ $handover->officer?->name ?? 'Not confirmed yet' }}</td></tr>
        <tr><td class="k">Date and time</td><td>{{ $fmt($handover->created_at) }}</td></tr>
        @if (! $isIssue)
            <tr><td class="k">Receipt confirmed</td><td>{{ $handover->status === 'received' ? $fmt($handover->officer_confirmed_at) : 'Waiting for receipt' }}</td></tr>
            <tr><td class="k">Returned to</td><td>{{ $handover->returnLocation?->path() ?? '—' }}</td></tr>
        @endif
        @if ($handover->source_reference)
            <tr><td class="k">Related record</td><td>{{ ucfirst($handover->source) }} {{ $handover->source_reference }}</td></tr>
        @endif
        @if ($handover->assignment->expected_return_on && $isIssue)
            <tr><td class="k">Expected back</td><td>{{ $handover->assignment->expected_return_on->toDateString() }}</td></tr>
        @endif
        <tr><td class="k">Condition</td><td>{{ $handover->condition ? ($conditions[$handover->condition] ?? $handover->condition) : 'Not recorded' }}</td></tr>
        <tr><td class="k">{{ $isIssue ? 'Accessories issued' : 'Accessories returned' }}</td><td>{{ implode(', ', $handover->accessories ?? []) ?: 'None' }}</td></tr>
        @if (! $isIssue)
            <tr><td class="k">Missing accessories</td><td>{{ implode(', ', $handover->missing_accessories ?? []) ?: 'None' }}</td></tr>
            <tr><td class="k">Damage</td><td>{{ $handover->damaged ? 'Yes' : 'No' }}</td></tr>
            <tr><td class="k">Reported faults</td><td class="pre">{{ $handover->faults ?? 'None' }}</td></tr>
        @endif
        @if ($handover->remarks)
            <tr><td class="k">Remarks</td><td class="pre">{{ $handover->remarks }}</td></tr>
        @endif
    </table>

    <h2>Acknowledgement</h2>
    <p>
        @if ($handover->holder_ack_method === 'in_app')
            Acknowledged in the application by {{ $accountable ?? $holder }} on {{ $fmt($handover->holder_acknowledged_at) }} (signed-in account).
        @elseif ($handover->holder_ack_method === 'paper')
            Signed paper form recorded by {{ $ackRecorder ?? 'an officer' }} on {{ $fmt($handover->holder_acknowledged_at) }}. Kept at: {{ $handover->holder_ack_note }}.
        @elseif ($handover->holder_ack_method === 'not_required')
            Held by a department or location: no personal acknowledgement.
        @else
            Not acknowledged yet. Sign below and return this form to the asset officer.
        @endif
    </p>
    <table class="sign">
        <tr>
            <td><div class="line"></div>{{ $isIssue ? 'Issuing officer' : 'Returned by' }}: name, signature, date</td>
            <td><div class="line"></div>{{ $isIssue ? 'Received by' : 'Receiving officer' }}: name, signature, date</td>
        </tr>
    </table>

    <div class="footer">
        Generated {{ $fmt(now()) }} ({{ $timezone }}). An acknowledgement in the application records who confirmed it while signed in; it is not a qualified digital signature.
    </div>
</body>
</html>
