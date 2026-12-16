import { Form, Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Banknote,
    CircleCheck,
    ClipboardCheck,
    Fuel,
    RotateCcw,
    Scale,
    TriangleAlert,
    UserPlus,
    Wallet,
    type LucideIcon,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { AttendantCashTable } from '@/components/attendant-cash-table';
import { DataTable, TableEmpty, Td, Th } from '@/components/data-table';
import { Field, Select } from '@/components/field';
import { FormActions, FormSection } from '@/components/form-section';
import { PageHeader } from '@/components/page-header';
import { StatCard } from '@/components/stat-card';
import { StatusBadge, statusLabel } from '@/components/status-badge';
import { formatMoney } from '@/lib/money';
import { useMoney } from '@/lib/use-money';
import { index as exceptionsIndex } from '@/routes/exceptions';
import { index as handoversIndex } from '@/routes/handovers';
import {
    approve,
    index as shiftsIndex,
    reject,
    reopen,
    review,
    submit,
} from '@/routes/shifts';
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
    const difference = detail.difference_minor;

    return (
        <>
            <Head title={shift.number} />
            <PageHeader
                title={`Shift ${shift.number}`}
                badges={<StatusBadge status={shift.status} />}
                description={`${longDate(shift.businessDate)} · opening float ${money(shift.openingFloatMinor)}${shift.submittedBy ? ` · closing submitted by ${shift.submittedBy}` : ''}`}
                actions={
                    <>
                        <Button variant="ghost" asChild>
                            <Link href={shiftsIndex()}>
                                <ArrowLeft aria-hidden />
                                All shifts
                            </Link>
                        </Button>
                        {canApprove && shift.status === 'closing_submitted' && (
                            <Form {...review.form(shift.id)}>
                                {({ processing }) => (
                                    <Button type="submit" disabled={processing}>
                                        <ClipboardCheck aria-hidden />
                                        Start review
                                    </Button>
                                )}
                            </Form>
                        )}
                        {canApprove &&
                            shift.status === 'under_review' &&
                            user && (
                                <Form {...approve.form(shift.id)}>
                                    {({ processing }) => (
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            <CircleCheck aria-hidden />
                                            Approve
                                        </Button>
                                    )}
                                </Form>
                            )}
                        {canApprove && shift.status === 'rejected' && (
                            <Form {...reopen.form(shift.id)}>
                                {({ processing }) => (
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        <RotateCcw aria-hidden />
                                        Reopen
                                    </Button>
                                )}
                            </Form>
                        )}
                    </>
                }
            />

            {/* What needs attention first */}
            <div className="grid gap-2 empty:hidden">
                {shift.status === 'approved' &&
                    (shift.reconciliation === 'reconciled' ? (
                        <Callout tone="success" icon={CircleCheck}>
                            Closed and reconciled: every difference on this
                            shift is settled.
                        </Callout>
                    ) : (
                        <Callout tone="danger" icon={TriangleAlert}>
                            Closed, not yet reconciled: {shift.unresolved}{' '}
                            {shift.unresolved === 1
                                ? 'difference is'
                                : 'differences are'}{' '}
                            still open.{' '}
                            <Link
                                className="font-medium underline"
                                href={exceptionsIndex({
                                    query: {
                                        status: 'unresolved',
                                        shift: shift.id,
                                    },
                                })}
                            >
                                See them
                            </Link>
                        </Callout>
                    ))}
                {shift.rejectionReason && (
                    <Callout tone="danger" icon={TriangleAlert}>
                        <span className="font-medium">Rejected:</span>{' '}
                        {shift.rejectionReason}
                    </Callout>
                )}
                {canApprove && shift.status === 'under_review' && user && (
                    <Callout tone="warning" icon={ClipboardCheck}>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span>
                                Check the readings and counts below, then
                                approve, or send it back with a reason.
                            </span>
                            <Form
                                {...reject.form(shift.id)}
                                className="flex w-full gap-2 sm:w-auto"
                            >
                                {({ processing }) => (
                                    <>
                                        <Input
                                            name="reason"
                                            placeholder="Reason for sending back"
                                            aria-label="Rejection reason"
                                            required
                                            className="sm:w-64"
                                        />
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            disabled={processing}
                                        >
                                            Reject
                                        </Button>
                                    </>
                                )}
                            </Form>
                        </div>
                    </Callout>
                )}
            </div>

            {/* Headline figures */}
            <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="Sales"
                    value={money(detail.sales_minor)}
                    icon={Fuel}
                    hint={`${detail.nozzles.length} nozzle${detail.nozzles.length === 1 ? '' : 's'} on this shift`}
                />
                <StatCard
                    label="Expected cash"
                    value={money(detail.expected_minor)}
                    icon={Wallet}
                    hint="Float plus cash sales"
                />
                <StatCard
                    label="Cash difference"
                    value={
                        difference === null ? (
                            <span className="text-muted-foreground">
                                Not counted
                            </span>
                        ) : (
                            <span
                                className={cn(
                                    difference < 0 &&
                                        'text-[var(--status-danger)]',
                                    difference > 0 &&
                                        'text-[var(--status-warning)]',
                                )}
                            >
                                {signed(difference, money)}
                            </span>
                        )
                    }
                    icon={Scale}
                    hint={
                        difference === null
                            ? 'Counted at closing'
                            : difference === 0
                              ? 'Balanced'
                              : difference < 0
                                ? 'Short'
                                : 'Over'
                    }
                />
                <StatCard
                    label="Opening float"
                    value={money(shift.openingFloatMinor)}
                    icon={Banknote}
                    hint={shift.closingNote ?? undefined}
                />
            </div>

            {accountability && (
                <dl className="mt-4 grid grid-cols-2 gap-px border bg-border sm:grid-cols-3 xl:grid-cols-6">
                    <Fact
                        label="Attendants"
                        value={accountability.attendants}
                    />
                    <Fact
                        label="Assignment periods"
                        value={accountability.assignments}
                    />
                    <Fact
                        label="Still dispensing"
                        value={accountability.openAssignments}
                    />
                    <Fact
                        label="Handovers done"
                        value={accountability.completedHandovers}
                    />
                    <Fact
                        label="Handovers pending"
                        value={accountability.pendingHandovers}
                        warn
                    />
                    <Fact
                        label="Open exceptions"
                        value={accountability.openExceptions}
                        warn
                    />
                    {typeof accountability.pendingDeliveries === 'number' && (
                        <Fact
                            label="Deliveries pending"
                            value={accountability.pendingDeliveries}
                            warn
                        />
                    )}
                    {typeof accountability.waterAlerts === 'number' && (
                        <Fact
                            label="Water alerts"
                            value={accountability.waterAlerts}
                            warn
                        />
                    )}
                </dl>
            )}

            <div className="mt-4 grid gap-4 xl:grid-cols-3">
                <Panel className="xl:col-span-2">
                    <PanelHeader
                        title="Nozzles"
                        description={
                            detail.billsOnly
                                ? 'Bills only: litres beyond the bills count as cash the attendant collected'
                                : 'Meter readings against what was sold'
                        }
                    />
                    <DataTable>
                        <thead>
                            <tr>
                                <Th>Nozzle</Th>
                                <Th num>Opening</Th>
                                <Th num>Closing</Th>
                                <Th num>Dispensed</Th>
                                <Th num>
                                    {detail.billsOnly ? 'Billed' : 'Sold'}
                                </Th>
                                {detail.billsOnly && <Th num>Cash</Th>}
                            </tr>
                        </thead>
                        <tbody>
                            {detail.nozzles.length === 0 ? (
                                <TableEmpty colSpan={detail.billsOnly ? 6 : 5}>
                                    No nozzles on this shift yet.
                                </TableEmpty>
                            ) : (
                                detail.nozzles.map((row) => (
                                    <tr key={row.nozzle_id}>
                                        <Td>
                                            <span className="font-medium">
                                                {row.code}
                                            </span>
                                            <span className="ml-2 text-xs text-muted-foreground">
                                                {row.name}
                                            </span>
                                        </Td>
                                        <Td num>{row.openingLitres} L</Td>
                                        <Td num>
                                            {row.closingLitres
                                                ? `${row.closingLitres} L`
                                                : '—'}
                                        </Td>
                                        <Td num>
                                            {row.dispensedLitres
                                                ? `${row.dispensedLitres} L`
                                                : '—'}
                                        </Td>
                                        <Td num className="font-medium">
                                            {row.soldLitres} L
                                        </Td>
                                        {detail.billsOnly && (
                                            <Td num>
                                                {row.varianceLitres
                                                    ? `${row.varianceLitres} L`
                                                    : '—'}
                                            </Td>
                                        )}
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </DataTable>
                </Panel>
                <Panel>
                    <PanelHeader title="How it was paid" />
                    <DataTable>
                        <thead>
                            <tr>
                                <Th>Method</Th>
                                <Th num>Amount</Th>
                            </tr>
                        </thead>
                        <tbody>
                            {detail.methods.length === 0 ? (
                                <TableEmpty colSpan={2}>
                                    No payments yet.
                                </TableEmpty>
                            ) : (
                                detail.methods.map((row) => (
                                    <tr
                                        key={`${row.kind}-${row.currency ?? ''}`}
                                    >
                                        <Td>
                                            {METHOD_LABELS[row.kind] ??
                                                statusLabel(row.kind)}
                                            {row.currency && (
                                                <span className="ml-1 text-xs text-muted-foreground">
                                                    {row.currency}
                                                </span>
                                            )}
                                        </Td>
                                        <Td num>
                                            {row.currency
                                                ? formatMoney(
                                                      row.amount_minor,
                                                      row.currency,
                                                  )
                                                : money(row.amount_minor)}
                                        </Td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                        <tfoot>
                            <tr>
                                <Td>Sales</Td>
                                <Td num>{money(detail.sales_minor)}</Td>
                            </tr>
                        </tfoot>
                    </DataTable>
                </Panel>
            </div>

            {shift.cashByCurrency && shift.cashByCurrency.length > 0 && (
                <Panel className="mt-4">
                    <PanelHeader
                        title="Cash by currency"
                        description="Each currency counted on its own; never added together"
                    />
                    <DataTable>
                        <thead>
                            <tr>
                                <Th>Currency</Th>
                                <Th num>Expected</Th>
                                <Th num>Counted</Th>
                                <Th num>Difference</Th>
                            </tr>
                        </thead>
                        <tbody>
                            {shift.cashByCurrency.map((row) => (
                                <tr key={row.currency}>
                                    <Td className="font-medium">
                                        {row.currency}
                                    </Td>
                                    <Td num>
                                        {formatMoney(
                                            row.expected_minor,
                                            row.currency,
                                        )}
                                    </Td>
                                    <Td num>
                                        {row.counted_minor === null
                                            ? '—'
                                            : formatMoney(
                                                  row.counted_minor,
                                                  row.currency,
                                              )}
                                    </Td>
                                    <Td
                                        num
                                        className={cn(
                                            'font-medium',
                                            (row.difference_minor ?? 0) < 0 &&
                                                'text-[var(--status-danger)]',
                                            (row.difference_minor ?? 0) > 0 &&
                                                'text-[var(--status-warning)]',
                                        )}
                                    >
                                        {row.difference_minor === null
                                            ? '—'
                                            : signed(
                                                  row.difference_minor,
                                                  (minor) =>
                                                      formatMoney(
                                                          minor,
                                                          row.currency,
                                                      ),
                                              )}
                                    </Td>
                                </tr>
                            ))}
                        </tbody>
                    </DataTable>
                </Panel>
            )}

            <Panel className="mt-4">
                <PanelHeader
                    title="Assignments"
                    description="Who is on which pump or nozzle, and the cash each should hand in"
                />
                {errors.assignment && (
                    <p
                        role="alert"
                        className="border-b border-[var(--status-danger-border)] bg-[var(--status-danger-bg)] px-3 py-2 text-sm text-[var(--status-danger)]"
                    >
                        {errors.assignment}
                    </p>
                )}
                <DataTable>
                    <thead>
                        <tr>
                            <Th>Attendant</Th>
                            <Th>Nozzle</Th>
                            <Th num>Expected</Th>
                            <Th num>Counted</Th>
                            <Th>Status</Th>
                            <Th className="w-1">
                                <span className="sr-only">Actions</span>
                            </Th>
                        </tr>
                    </thead>
                    <tbody>
                        {detail.assignments.length === 0 ? (
                            <TableEmpty colSpan={6}>
                                No one is assigned yet.
                            </TableEmpty>
                        ) : (
                            detail.assignments.map((row) => {
                                const active =
                                    !row.status || row.status === 'active';

                                return (
                                    <tr key={row.id}>
                                        <Td className="font-medium">
                                            {row.attendant}
                                        </Td>
                                        <Td>{row.nozzle}</Td>
                                        <Td num>{money(row.expected_minor)}</Td>
                                        <Td num>
                                            {row.counted_minor === null
                                                ? '—'
                                                : money(row.counted_minor)}
                                        </Td>
                                        <Td>
                                            {row.status === 'break' ? (
                                                <StatusBadge tone="warning">
                                                    On break
                                                </StatusBadge>
                                            ) : active ? (
                                                <StatusBadge tone="success">
                                                    Dispensing
                                                </StatusBadge>
                                            ) : (
                                                <StatusBadge tone="neutral">
                                                    Ended
                                                </StatusBadge>
                                            )}
                                        </Td>
                                        <Td className="text-right whitespace-nowrap">
                                            {!active ? null : canAssign &&
                                              open &&
                                              row.has_sales ? (
                                                // Sold already: take them off with a closing reading, keeping their sales and cash.
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link
                                                        href={handoversIndex()}
                                                    >
                                                        End dispensing
                                                    </Link>
                                                </Button>
                                            ) : canAssign && open ? (
                                                <Form
                                                    {...unassign.form([
                                                        shift.id,
                                                        row.id,
                                                    ])}
                                                    options={{
                                                        preserveScroll: true,
                                                    }}
                                                >
                                                    {({ processing }) => (
                                                        <Button
                                                            type="submit"
                                                            size="sm"
                                                            variant="ghost"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            Remove
                                                        </Button>
                                                    )}
                                                </Form>
                                            ) : null}
                                        </Td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </DataTable>
                {canAssign && open && (
                    <div className="border-t bg-muted px-3 py-3">
                        {detail.assignments.some((row) => row.has_sales) && (
                            <p className="mb-2 text-xs text-muted-foreground">
                                Someone who has already sold is taken off with
                                End dispensing (a closing reading on their
                                pump), so their sales and cash stay with them.
                            </p>
                        )}
                        <Form
                            {...assign.form(shift.id)}
                            options={{ preserveScroll: true }}
                            className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]"
                        >
                            {({ processing }) => (
                                <>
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
                                    <PumpOrNozzle
                                        pumps={pumps}
                                        nozzles={nozzles}
                                    />
                                    <Button type="submit" disabled={processing}>
                                        <UserPlus aria-hidden />
                                        Assign
                                    </Button>
                                </>
                            )}
                        </Form>
                    </div>
                )}
            </Panel>

            <Panel className="mt-4">
                <PanelHeader
                    title="Attendants' cash"
                    description="Sold for cash, handed in, counted, and what is still out"
                />
                <PanelBody>
                    <AttendantCashTable rows={attendantCash} />
                </PanelBody>
            </Panel>

            {canClose && open && (
                <Panel className="mt-4 overflow-visible">
                    <PanelHeader
                        title="Submit closing"
                        description="Closing meter readings and the cash counted; a manager reviews it next"
                    />
                    <Form {...submit.form(shift.id)}>
                        {({ processing }) => (
                            <>
                                <FormSection
                                    title="Closing readings"
                                    description="The meter on each nozzle now."
                                    className="sm:grid-cols-2 lg:grid-cols-3"
                                >
                                    {detail.nozzles.map((row, index) => (
                                        <Field
                                            key={row.nozzle_id}
                                            id={`closing-${row.code}`}
                                            label={`${row.code} closing litres`}
                                            hint={`Opened at ${row.openingLitres} L`}
                                            required
                                        >
                                            <input
                                                type="hidden"
                                                name={`closings[${index}][nozzle_id]`}
                                                value={row.nozzle_id}
                                            />
                                            <Input
                                                id={`closing-${row.code}`}
                                                name={`closings[${index}][reading]`}
                                                inputMode="decimal"
                                                required
                                            />
                                        </Field>
                                    ))}
                                </FormSection>
                                {detail.assignments.length > 0 && (
                                    <FormSection
                                        title="Cash counted per attendant"
                                        description="What each attendant handed in."
                                        className="sm:grid-cols-2 lg:grid-cols-3"
                                    >
                                        {detail.assignments.map(
                                            (row, index) => (
                                                <Field
                                                    key={row.id}
                                                    id={`count-${row.id}`}
                                                    label={`${row.attendant} counted cash`}
                                                    hint={`Expected ${money(row.expected_minor)}`}
                                                    required
                                                >
                                                    <input
                                                        type="hidden"
                                                        name={`counts[${index}][id]`}
                                                        value={row.id}
                                                    />
                                                    <Input
                                                        id={`count-${row.id}`}
                                                        name={`counts[${index}][amount]`}
                                                        inputMode="decimal"
                                                        defaultValue="0.00"
                                                        required
                                                    />
                                                </Field>
                                            ),
                                        )}
                                    </FormSection>
                                )}
                                <FormSection
                                    title="Drawer"
                                    description="Each currency counted on its own."
                                    className="sm:grid-cols-2 lg:grid-cols-3"
                                >
                                    <Field
                                        id="counted_drawer"
                                        label={`Counted drawer (${bookCurrency})`}
                                        error={errors.counted_drawer}
                                        required
                                    >
                                        <Input
                                            id="counted_drawer"
                                            name="counted_drawer"
                                            inputMode="decimal"
                                            required
                                            aria-invalid={
                                                errors.counted_drawer
                                                    ? true
                                                    : undefined
                                            }
                                        />
                                    </Field>
                                    {currencies
                                        .filter(
                                            (row) => row.code !== bookCurrency,
                                        )
                                        .map((row, index) => (
                                            <Field
                                                key={row.code}
                                                id={`counted-${row.code}`}
                                                label={`Counted ${row.code}`}
                                                hint={`Only the ${row.code} in the drawer`}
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
                                    <Field id="note" label="Note">
                                        <Input id="note" name="note" />
                                    </Field>
                                </FormSection>
                                <FormActions note="Submitted closings are locked until a manager reviews them.">
                                    <Button type="submit" disabled={processing}>
                                        {processing
                                            ? 'Submitting…'
                                            : 'Submit closing'}
                                    </Button>
                                </FormActions>
                            </>
                        )}
                    </Form>
                </Panel>
            )}
        </>
    );
}

const METHOD_LABELS: Record<string, string> = {
    cash: 'Cash',
    mobile_money: 'Mobile money',
    bank_transfer: 'Bank transfer',
    credit: 'Customer credit',
};

const CALLOUTS = {
    success:
        'border-[var(--status-success-border)] bg-[var(--status-success-bg)] [&>svg]:text-[var(--status-success)]',
    warning:
        'border-[var(--status-warning-border)] bg-[var(--status-warning-bg)] [&>svg]:text-[var(--status-warning)]',
    danger: 'border-[var(--status-danger-border)] bg-[var(--status-danger-bg)] [&>svg]:text-[var(--status-danger)]',
};

/** A notice with an icon, so the meaning never rests on colour alone. */
function Callout({
    tone,
    icon: Icon,
    children,
}: {
    tone: keyof typeof CALLOUTS;
    icon: LucideIcon;
    children: ReactNode;
}) {
    return (
        <div
            className={cn(
                'flex items-start gap-2 border px-3 py-2 text-sm',
                CALLOUTS[tone],
            )}
        >
            <Icon className="mt-0.5 size-4 shrink-0" aria-hidden />
            <div className="min-w-0 flex-1">{children}</div>
        </div>
    );
}

function Fact({
    label,
    value,
    warn,
}: {
    label: string;
    value: number;
    warn?: boolean;
}) {
    return (
        <div className="bg-card px-3 py-2">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    'mt-0.5 text-lg font-semibold tabular-nums',
                    warn && value > 0 && 'text-[var(--status-warning)]',
                )}
            >
                {value}
            </dd>
        </div>
    );
}

function signed(minor: number, money: (minor: number) => string): string {
    return minor > 0 ? `+${money(minor)}` : money(minor);
}

/** "Tuesday, 8 December 2026" from "2026-12-08". */
function longDate(date: string): string {
    const [y, m, d] = date.split('-').map(Number);
    if (!y || !m || !d) {
        return date;
    }

    return new Date(y, m - 1, d).toLocaleDateString([], {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });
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
                className="h-8 w-full border border-input bg-card px-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring"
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
