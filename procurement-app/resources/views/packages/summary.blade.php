@php
    $date = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value)->format('j M Y, H:i') : '—';
    $late = ['strict' => 'Refused', 'record_late' => 'Kept for the record, not eligible', 'exception' => 'Accepted with a written reason'];
    $words = fn (?string $value) => $value === null ? '—' : ucfirst(str_replace('_', ' ', $value));
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $event->number }} · procurement file</title>
    <style>
        body { margin: 0; padding: 32px; font-family: "Segoe UI", Helvetica, Arial, sans-serif; color: #1b2433; font-size: 13px; line-height: 1.45; background: #ffffff; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        h2 { font-size: 15px; margin: 28px 0 8px; padding-bottom: 4px; border-bottom: 2px solid #0b4fae; color: #0b4fae; }
        h3 { font-size: 13px; margin: 16px 0 6px; }
        table { width: 100%; border-collapse: collapse; margin: 4px 0 8px; }
        th, td { text-align: left; vertical-align: top; padding: 5px 8px; border: 1px solid #dde3ec; }
        th { background: #f1f4f9; font-weight: 600; }
        dl { display: grid; grid-template-columns: 220px 1fr; gap: 4px 16px; margin: 0; }
        dt { color: #4a5568; }
        dd { margin: 0; }
        .muted { color: #6b7280; }
        .note { border: 1px solid #f0c36d; background: #fff8e6; padding: 8px 12px; margin: 8px 0; }
        @media print { body { padding: 0; } h2 { break-after: avoid; } tr { break-inside: avoid; } }
    </style>
</head>
<body>
    <p class="muted">Miles Procurement · procurement file prepared by {{ $preparedBy }} on {{ $date($preparedAt) }}</p>
    <h1>{{ $event->number }} · {{ $event->title }}</h1>
    <p>{{ $methodLabel }} · status {{ $words($event->status) }}@if ($event->sealed) · sealed @endif</p>
    @if (! $pricesOpen)
        <p class="note">The sealed bids of this event were not opened when this file was prepared, so prices are left out.</p>
    @endif

    <h2>Requisition</h2>
    <dl>
        <dt>Number</dt><dd>{{ $requisition->number }} · {{ $requisition->title }}</dd>
        <dt>Requested by</dt><dd>{{ $requester ?? '—' }}{{ $requisition->department_name ? ' · '.$requisition->department_name : '' }}</dd>
        <dt>Justification</dt><dd>{{ $requisition->justification }}</dd>
        <dt>Estimated total</dt><dd>{{ \App\Procurement\Money::format($requisition->total_minor, $requisition->currency) }}</dd>
        <dt>Funding</dt><dd>{{ $requisition->getAttribute('funding_reference') ?? '—' }}</dd>
    </dl>
    <table>
        <tr><th>Item</th><th>Quantity</th><th>Funding</th></tr>
        @foreach ($lines as $line)
            <tr><td>{{ $line['description'] }}</td><td>{{ rtrim(rtrim((string) $line['quantity'], '0'), '.') }} {{ $line['unit'] }}</td><td>{{ $line['funding'] ?? '—' }}</td></tr>
        @endforeach
    </table>

    <h2>Policy followed</h2>
    <dl>
        <dt>Policy profile</dt><dd>{{ $policy['profile'] ?? 'The organization’s policy' }}</dd>
        <dt>Quotations expected</dt><dd>{{ $policy['min_quotations'] }}</dd>
        <dt>Quotations after the deadline</dt><dd>{{ $late[$policy['late_policy']] ?? $policy['late_policy'] }}</dd>
        <dt>Evaluation committee</dt><dd>{{ $policy['committee_required'] ? 'Required' : 'Not required' }}</dd>
        <dt>Conflict-of-interest declarations</dt><dd>{{ $policy['conflict_declaration'] ? 'Required before scoring' : 'Not required' }}</dd>
        <dt>Deciding one’s own submissions</dt><dd>{{ $policy['allow_self_approval'] ? 'Allowed' : 'Not allowed' }}</dd>
        <dt>Evaluation method</dt><dd>{{ $evaluationLabel }}@if ($event->financial_weight !== null) · price weight {{ $event->financial_weight }}%@endif @if ($event->min_technical_score !== null) · technical minimum {{ (float) $event->min_technical_score }}%@endif</dd>
        <dt>Quotations due</dt><dd>{{ $date($event->quotes_due_at) }}</dd>
        <dt>Issued</dt><dd>{{ $date($event->getAttribute('issued_at')) }}</dd>
        <dt>Closed</dt><dd>{{ $date($event->getAttribute('closed_at')) }}</dd>
        @if ($event->sealed)
            <dt>Sealed bids opened</dt><dd>{{ $event->bids_opened_at ? $date($event->bids_opened_at).' by '.$bidsOpenedBy : 'Not opened' }}</dd>
        @endif
    </dl>

    <h2>Approvals</h2>
    @if ($approvals === [])
        <p class="muted">No approval steps.</p>
    @else
        <table>
            <tr><th>Record</th><th>Round · step</th><th>Approver</th><th>Decision</th><th>By</th><th>When</th><th>Note</th></tr>
            @foreach ($approvals as $a)
                <tr><td>{{ $a['type'] }} {{ $a['number'] }}</td><td>{{ $a['round'] }} · {{ $a['step'] }}</td><td>{{ $a['approver'] }}</td><td>{{ $words($a['status']) }}</td><td>{{ $a['decidedBy'] ?? '—' }}</td><td>{{ $date($a['decidedAt']) }}</td><td>{{ $a['note'] ?? '' }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Invited suppliers</h2>
    <p>{{ $invited === [] ? '—' : implode(', ', $invited) }}</p>

    <h2>Offers</h2>
    @if ($quotations === [])
        <p class="muted">No offers.</p>
    @else
        <table>
            <tr><th>Supplier</th><th>Received</th><th>Status</th><th>Total</th><th>In {{ $base }}</th><th>Compliance</th><th>Technical</th><th>Points</th><th>Rank</th></tr>
            @foreach ($quotations as $q)
                <tr>
                    <td>{{ $q['supplier'] }}</td>
                    <td>{{ $date($q['received']) }}@if ($q['late'])<br><span class="muted">late{{ $q['eligible'] ? ', accepted: '.$q['lateReason'] : ', not eligible' }}</span>@endif</td>
                    <td>{{ $words($q['status']) }}</td>
                    <td>{{ $q['total'] ?? 'sealed' }}</td>
                    <td>{{ $q['totalBase'] ?? 'sealed' }}</td>
                    <td>{{ $words($q['compliance']) }}</td>
                    <td>{{ $q['technical'] !== null ? $q['technical'].'%' : '—' }}</td>
                    <td>{{ $q['points'] ?? '—' }}</td>
                    <td>{{ $q['rank'] ?? '—' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>Evaluation</h2>
    @if ($criteria === [])
        <p class="muted">No criteria.</p>
    @else
        <table>
            <tr><th>Criterion</th><th>Kind</th><th>Weight</th></tr>
            @foreach ($criteria as $c)
                <tr><td>{{ $c['name'] }}</td><td>{{ $c['kind'] === 'pass_fail' ? ($c['mandatory'] ? 'Pass/fail, mandatory' : 'Pass/fail') : 'Score out of '.$c['max'] }}</td><td>{{ $c['weight'] !== null ? (float) $c['weight'].'%' : '—' }}</td></tr>
            @endforeach
        </table>
        @php $names = collect($criteria)->pluck('name', 'id'); @endphp
        @foreach ($quotations as $q)
            @if ($q['scores'] !== [])
                <h3>{{ $q['supplier'] }}</h3>
                <table>
                    <tr><th>Evaluator</th><th>Criterion</th><th>Result</th><th>Note</th></tr>
                    @foreach ($q['scores'] as $s)
                        <tr>
                            <td>{{ $s['evaluator'] }}@if (! $s['counted'])<br><span class="muted">not counted: declared a conflict</span>@endif</td>
                            <td>{{ $names[$s['criterion']] ?? '—' }}</td>
                            <td>{{ $s['score'] !== null ? (float) $s['score'] : ($s['passed'] === null ? '—' : ($s['passed'] ? 'Pass' : 'Fail')) }}</td>
                            <td>{{ $s['note'] ?? '' }}</td>
                        </tr>
                    @endforeach
                </table>
            @endif
        @endforeach
    @endif

    <h2>Committee and declarations</h2>
    @if ($committee['name'])
        <p>{{ $committee['name'] }}: @foreach ($committee['members'] as $m){{ $m['name'] }} ({{ $m['roleLabel'] }})@if (! $loop->last), @endif @endforeach</p>
    @else
        <p class="muted">No committee.</p>
    @endif
    @if ($committee['declarations'] !== [])
        <table>
            <tr><th>Person</th><th>Declaration</th><th>Details</th><th>When</th></tr>
            @foreach ($committee['declarations'] as $d)
                <tr><td>{{ $d['name'] }}</td><td>{{ $d['conflict'] ? 'Conflict of interest' : 'No conflict' }}</td><td>{{ $d['details'] ?? '' }}</td><td>{{ $date($d['at']) }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Award</h2>
    @forelse ($awards as $a)
        <dl>
            <dt>Supplier</dt><dd>{{ $a['supplier'] }} · {{ $a['total'] }} · {{ $words($a['status']) }}</dd>
            <dt>Recommended by</dt><dd>{{ $a['by'] }}</dd>
            <dt>Justification</dt><dd>{{ $a['justification'] }}</dd>
            @if ($a['deviation'])<dt>Why not the expected offer</dt><dd>{{ $a['deviation'] }}</dd>@endif
        </dl>
    @empty
        <p class="muted">No award.</p>
    @endforelse

    <h2>Orders, receipts and invoices</h2>
    @forelse ($orders as $o)
        <h3>{{ $o['number'] ?? 'Draft order' }} · {{ $o['supplier'] }} · {{ $o['total'] }} · {{ $words($o['status']) }}@if ($o['revision'] > 0) · revision {{ $o['revision'] }}@endif</h3>
        @if ($o['receipts'] !== [])
            <table>
                <tr><th>Receipt</th><th>Inspection</th><th>Received by</th><th>When</th></tr>
                @foreach ($o['receipts'] as $r)
                    <tr><td>{{ $r['number'] }}</td><td>{{ $words($r['inspection']) }}</td><td>{{ $r['by'] }}</td><td>{{ $date($r['at']) }}</td></tr>
                @endforeach
            </table>
        @endif
        @if ($o['invoices'] !== [])
            <table>
                <tr><th>Invoice</th><th>Amount</th><th>Match</th><th>Status</th><th>Payment</th></tr>
                @foreach ($o['invoices'] as $i)
                    <tr><td>{{ $i['number'] }}</td><td>{{ $i['amount'] }}</td><td>{{ $words($i['match']) }}</td><td>{{ $words($i['status']) }}</td><td>{{ $words($i['payment']) }}</td></tr>
                @endforeach
            </table>
        @endif
    @empty
        <p class="muted">No purchase order.</p>
    @endforelse

    <h2>Attachments</h2>
    @if ($files === [])
        <p class="muted">No files attached.</p>
    @else
        <table>
            <tr><th>File in this package</th><th>Attached to</th></tr>
            @foreach ($files as $f)
                <tr><td>{{ $f['name'] }}@if ($f['missing']) <span class="muted">(file missing from storage)</span>@endif</td><td>{{ $f['record'] }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Audit trail</h2>
    <table>
        <tr><th>When</th><th>What</th><th>Record</th><th>By</th></tr>
        @foreach ($audit as $row)
            <tr><td>{{ $date($row['at']) }}</td><td>{{ $row['action'] }}</td><td>{{ $row['subject'] }}</td><td>{{ $row['by'] ?? 'System' }}</td></tr>
        @endforeach
    </table>
</body>
</html>
