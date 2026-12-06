import { useState } from 'react';
import { Form, Head, Link, usePage } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Field, Select } from '@/components/field';
import { AttendantCashTable } from '@/components/attendant-cash-table';
import { formatMoney } from '@/lib/money';
import { useMoney } from '@/lib/use-money';
import { approve, reject, reopen, review, submit } from '@/routes/shifts';
import {
    store as assign,
    destroy as unassign,
} from '@/routes/shifts/assignments';

type Detail = {
    billsOnly: boolean;
    nozzles: {
        nozzle_id: string;
        name: string;
        code: string;
        openingLitres: string;
        closingLitres: string | null;
        dispensedLitres: string | null;
        soldLitres: string;
        varianceLitres: string | null;
    }[];
    methods: { kind: string; currency?: string; amount_minor: number }[];
    sales_minor: number;
    expected_minor: number;
    difference_minor: number | null;
    assignments: {
        id: string;
        attendant: string;
        nozzle: string;
        expected_minor: number;
        counted_minor: number | null;
        status?: string;
        has_sales?: boolean;
    }[];
};

type Props = {
    shift: {
        id: string;
        number: string;
        status: string;
        reconciliation: string | null;
        unresolved: number;
        cashByCurrency:
            | {
                  currency: string;
                  expected_minor: number;
                  counted_minor: number | null;
                  difference_minor: number | null;
              }[]
            | null;
        businessDate: string;
        openingFloatMinor: number;
        closingNote: string | null;
        rejectionReason: string | null;
        submittedBy: string | null;
    };
    detail: Detail;
    attendantCash: Parameters<typeof AttendantCashTable>[0]['rows'];
    attendants: { id: string; name: string }[];
    nozzles: { id: string; name: string; code: string }[];
    /** Pumps with more than one nozzle: assigned whole (petrol and diesel under one attendant). */
    pumps?: { id: string; code: string; nozzles: number }[];
    canOpen: boolean;
    canAssign?: boolean;
    canClose: boolean;
    canApprove: boolean;
    canCorrect: boolean;
    currencies?: { code: string; name: string }[];
    books?: string;
    accountability?: {
        attendants: number;
        assignments: number;
        openAssignments: number;
        pendingHandovers: number;
        completedHandovers: number;
        openExceptions: number;
        pendingDeliveries?: number;
        waterAlerts?: number;
    };
};

export default function ShiftShow({
    shift,
    detail,
    attendants,
    nozzles,
    pumps = [],
    canOpen,
    canAssign = false,
    canClose,
    canApprove,
    currencies = [],
    books,
    accountability,
    attendantCash = [],
}: Props) {
    const money = useMoney();
    const { errors, user, currency } = usePage().props;
    const bookCurrency = books ?? currency ?? 'SSP';
    const open = shift.status === 'open' || shift.status === 'rejected';

    return (
        <>
            <Head title={shift.number} />
            <PageHeader
                title={shift.number}
                description={`${shift.businessDate} · ${shift.status}. Float ${money(shift.openingFloatMinor)}. Expected cash ${money(detail.expected_minor)}.`}
            />
            {shift.status === 'approved' && (
                <div
                    className={`mb-4 border p-3 text-sm ${shift.reconciliation === 'reconciled' ? 'border-emerald-200 bg-emerald-50' : 'border-red-200 bg-red-50'}`}
                >
                    {shift.reconciliation === 'reconciled' ? (
                        <p>
                            Closed and reconciled: every difference on this
                            shift is settled.
                        </p>
                    ) : (
                        <p>
                            Closed, not yet reconciled: {shift.unresolved}{' '}
                            {shift.unresolved === 1
                                ? 'difference is'
                                : 'differences are'}{' '}
                            still open.{' '}
                            <a
                                className="underline"
                                href={`/petrol/exceptions?status=unresolved&shift=${shift.id}`}
                            >
                                See them
                            </a>
                        </p>
                    )}
                </div>
            )}
            {shift.cashByCurrency && shift.cashByCurrency.length > 0 && (
                <ul className="mb-4 grid gap-1 text-sm">
                    {shift.cashByCurrency.map((row) => (
                        <li key={row.currency}>
                            {row.currency}: expected{' '}
                            {formatMoney(row.expected_minor, row.currency)}
                            {row.counted_minor !== null &&
                                ` · counted ${formatMoney(row.counted_minor, row.currency)}`}
                            {row.difference_minor !== null &&
                                row.difference_minor !== 0 &&
                                ` · difference ${formatMoney(row.difference_minor, row.currency)}`}
                        </li>
                    ))}
                </ul>
            )}
            {accountability && (
                <p className="mb-4 text-sm text-muted-foreground">
                    {accountability.attendants} attendants,{' '}
                    {accountability.assignments} assignment periods,{' '}
                    {accountability.openAssignments} still dispensing,{' '}
                    {accountability.completedHandovers} completed handovers,{' '}
                    {accountability.pendingHandovers} pending handovers,{' '}
                    {accountability.openExceptions} open exceptions. Ending one
                    assignment does not close this shift.
                    {typeof accountability.pendingDeliveries === 'number'
                        ? ` ${accountability.pendingDeliveries} deliveries still pending and ${accountability.waterAlerts ?? 0} water alerts. A pending calibration does not hold the cash closing.`
                        : ''}
                </p>
            )}
            {shift.rejectionReason && (
                <p className="mb-4 text-sm text-destructive">
                    {shift.rejectionReason}
                </p>
            )}
            <Panel className="mb-4">
                <PanelHeader title="Nozzles" />
                <PanelBody>
                    <ul className="grid gap-2 text-sm">
                        {detail.nozzles.map((row) => (
                            <li key={row.nozzle_id}>
                                {row.code}: opening {row.openingLitres} L
                                {row.closingLitres
                                    ? `, closing ${row.closingLitres} L, dispensed ${row.dispensedLitres} L`
                                    : ''}
                                , {detail.billsOnly ? 'billed' : 'sold'}{' '}
                                {row.soldLitres} L
                                {detail.billsOnly && row.varianceLitres
                                    ? `, cash ${row.varianceLitres} L`
                                    : ''}
                            </li>
                        ))}
                    </ul>
                    {detail.billsOnly && (
                        <p className="mt-2 text-sm text-muted-foreground">
                            This station records only bills. Litres beyond the
                            bills are counted as cash the attendant on the
                            nozzle collected.
                        </p>
                    )}
                    <ul className="mt-3 text-sm">
                        {detail.methods.map((row) => (
                            <li key={`${row.kind}-${row.currency ?? ''}`}>
                                {row.kind}
                                {row.currency ? ` ${row.currency}` : ''}:{' '}
                                {money(row.amount_minor)}
                            </li>
                        ))}
                    </ul>
                    <p className="mt-3 text-sm">
                        Sales {money(detail.sales_minor)}. Cash difference{' '}
                        {detail.difference_minor === null
                            ? 'not counted'
                            : money(detail.difference_minor)}
                        .
                    </p>
                </PanelBody>
            </Panel>
            <Panel className="mb-4">
                <PanelHeader title="Attendants' cash" />
                <PanelBody>
                    <AttendantCashTable rows={attendantCash} />
                </PanelBody>
            </Panel>
            <Panel className="mb-4">
                <PanelHeader title="Assignments" />
                <PanelBody className="grid gap-3">
                    {errors.assignment && (
                        <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                            {errors.assignment}
                        </p>
                    )}
                    {canAssign &&
                        open &&
                        detail.assignments.some((row) => row.has_sales) && (
                            <p className="text-xs text-muted-foreground">
                                Someone who has already sold is taken off with
                                End dispensing (a closing reading on their
                                pump), so their sales and cash stay with them.
                            </p>
                        )}
                    {detail.assignments.map((row) => (
                        <div
                            key={row.id}
                            className="flex items-center justify-between gap-2 text-sm"
                        >
                            <span>
                                {row.attendant} on {row.nozzle} · expected{' '}
                                {money(row.expected_minor)}
                            </span>
                            {row.status && row.status !== 'active' ? (
                                <span className="text-xs text-muted-foreground">
                                    {row.status === 'break'
                                        ? 'On break'
                                        : 'Ended'}
                                </span>
                            ) : canAssign && open && row.has_sales ? (
                                // Sold already: take them off with a closing reading, keeping their sales and cash.
                                <Button size="sm" variant="outline" asChild>
                                    <Link href="/petrol/handovers">
                                        End dispensing
                                    </Link>
                                </Button>
                            ) : canAssign && open ? (
                                <Form
                                    {...unassign.form([shift.id, row.id])}
                                    options={{ preserveScroll: true }}
                                >
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="outline"
                                    >
                                        Remove
                                    </Button>
                                </Form>
                            ) : null}
                        </div>
                    ))}
                    {canAssign && open && (
                        <Form
                            {...assign.form(shift.id)}
                            className="grid gap-3 md:grid-cols-3"
                        >
                            <Select
                                name="attendant_id"
                                aria-label="Attendant"
                                required
                                placeholder="Attendant"
                                options={attendants.map((row) => ({
                                    value: row.id,
                                    label: row.name,
                                }))}
                            />
                            <PumpOrNozzle pumps={pumps} nozzles={nozzles} />
                            <Button type="submit">Assign</Button>
                        </Form>
                    )}
                </PanelBody>
            </Panel>
            {canClose && open && (
                <Panel className="mb-4">
                    <PanelHeader title="Submit closing" />
                    <PanelBody>
                        <Form {...submit.form(shift.id)} className="grid gap-3">
                            {detail.nozzles.map((row, index) => (
                                <div
                                    key={row.nozzle_id}
                                    className="grid gap-2 md:grid-cols-2"
                                >
                                    <input
                                        type="hidden"
                                        name={`closings[${index}][nozzle_id]`}
                                        value={row.nozzle_id}
                                    />
                                    <Field
                                        id={`closing-${row.code}`}
                                        label={`${row.code} closing litres`}
                                    >
                                        <Input
                                            id={`closing-${row.code}`}
                                            name={`closings[${index}][reading]`}
                                            inputMode="decimal"
                                            required
                                        />
                                    </Field>
                                </div>
                            ))}
                            {detail.assignments.map((row, index) => (
                                <div key={row.id}>
                                    <input
                                        type="hidden"
                                        name={`counts[${index}][id]`}
                                        value={row.id}
                                    />
                                    <Field
                                        id={`count-${row.id}`}
                                        label={`${row.attendant} counted cash`}
                                    >
                                        <Input
                                            id={`count-${row.id}`}
                                            name={`counts[${index}][amount]`}
                                            inputMode="decimal"
                                            defaultValue="0.00"
                                            required
                                        />
                                    </Field>
                                </div>
                            ))}
                            {currencies
                                .filter((row) => row.code !== bookCurrency)
                                .map((row, index) => (
                                    <Field
                                        key={row.code}
                                        id={`counted-${row.code}`}
                                        label={`Counted ${row.code}`}
                                        hint={`Only the ${row.code} in the drawer. ${bookCurrency} is counted below.`}
                                    >
                                        <input
                                            type="hidden"
                                            name={`foreign_counts[${index}][currency]`}
                                            value={row.code}
                                        />
                                        <Input
                                            id={`counted-${row.code}`}
                                            name={`foreign_counts[${index}][amount]`}
                                            inputMode="decimal"
                                            defaultValue="0.00"
                                        />
                                    </Field>
                                ))}
                            <Field
                                id="counted_drawer"
                                label={`Counted drawer (${bookCurrency})`}
                                error={errors.counted_drawer}
                            >
                                <Input
                                    id="counted_drawer"
                                    name="counted_drawer"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                            <Field id="note" label="Note">
                                <Input id="note" name="note" />
                            </Field>
                            <Button type="submit">Submit closing</Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            {canApprove && shift.status === 'closing_submitted' && (
                <Form {...review.form(shift.id)} className="mb-3">
                    <Button type="submit">Start review</Button>
                </Form>
            )}
            {canApprove && shift.status === 'under_review' && user && (
                <div className="flex flex-wrap gap-3">
                    <Form {...approve.form(shift.id)}>
                        <Button type="submit">Approve</Button>
                    </Form>
                    <Form {...reject.form(shift.id)} className="flex gap-2">
                        <Input
                            name="reason"
                            placeholder="Reason"
                            aria-label="Rejection reason"
                            required
                        />
                        <Button type="submit" variant="outline">
                            Reject
                        </Button>
                    </Form>
                </div>
            )}
            {canApprove && shift.status === 'rejected' && (
                <Form {...reopen.form(shift.id)}>
                    <Button type="submit" variant="outline">
                        Reopen
                    </Button>
                </Form>
            )}
        </>
    );
}

/**
 * Where the attendant goes: a whole pump (its nozzles, usually petrol and
 * diesel, under one attendant) or one nozzle.
 */
function PumpOrNozzle({
    pumps,
    nozzles,
}: {
    pumps: { id: string; code: string; nozzles: number }[];
    nozzles: { id: string; code: string }[];
}) {
    const [target, setTarget] = useState('');
    const [kind, id] = target.split(':');

    return (
        <>
            <select
                aria-label="Pump or nozzle"
                required
                value={target}
                onChange={(event) => setTarget(event.target.value)}
                className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm"
            >
                <option value="">Pump or nozzle</option>
                {pumps.length > 0 && (
                    <optgroup label="Whole pump">
                        {pumps.map((pump) => (
                            <option key={pump.id} value={`pump:${pump.id}`}>
                                {pump.code}: all {pump.nozzles} nozzles
                            </option>
                        ))}
                    </optgroup>
                )}
                <optgroup label="One nozzle">
                    {nozzles.map((nozzle) => (
                        <option key={nozzle.id} value={`nozzle:${nozzle.id}`}>
                            {nozzle.code}
                        </option>
                    ))}
                </optgroup>
            </select>
            {kind === 'pump' && (
                <input type="hidden" name="pump_id" value={id} />
            )}
            {kind === 'nozzle' && (
                <input type="hidden" name="nozzle_id" value={id} />
            )}
        </>
    );
}
