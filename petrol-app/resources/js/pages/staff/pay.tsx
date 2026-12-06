import { Form, Head } from '@inertiajs/react';
import {
    Banknote,
    CheckCheck,
    Clock,
    HandCoins,
    Landmark,
    Pencil,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { AppDialog } from '@/components/dialogs';
import { Field } from '@/components/field';
import { RowActions, type RowAction } from '@/components/row-actions';
import { formatMoney, toMajor } from '@/lib/money';
import { terms } from '@/routes/staff';
import * as advances from '@/routes/staff/advances';
import * as payments from '@/routes/staff/payments';

type Person = {
    id: string;
    name: string;
    position: string;
    basis: string;
    rateMinor: number | null;
    currency: string | null;
    owed: { currency: string; minor: number }[];
};

type Decided = {
    id: string;
    person: string;
    currency: string;
    paidFrom: string;
    status: string;
    decidedBy: string | null;
    decisionNote: string | null;
    mine: boolean;
};

type Advance = Decided & {
    amountMinor: number;
    recoveredMinor: number;
    reason: string;
    requestedBy: string | null;
    at?: string | null;
};

type Payment = Decided & {
    from: string;
    to: string;
    days: number;
    grossMinor: number;
    advanceMinor: number;
    otherMinor: number;
    netMinor: number;
    note: string | null;
    recordedBy: string | null;
};

type Props = {
    people: Person[];
    advances: Advance[];
    payments: Payment[];
    period: { from: string; to: string };
    positions: string[];
    currencies: string[];
    books: string;
    idempotencyKey: string;
    canPay: boolean;
    canApprove: boolean;
};

type Dialog =
    | { kind: 'terms'; person: Person }
    | { kind: 'advance' | 'pay'; person: Person | null }
    | { kind: 'refuse'; what: 'pay' | 'advance'; id: string; label: string };

const SELECT =
    'h-9 w-full rounded-md border border-input bg-white px-3 text-sm';

const TONES = {
    success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    warning: 'bg-amber-50 text-amber-800 ring-amber-200',
    danger: 'bg-red-50 text-red-700 ring-red-200',
    neutral: 'bg-slate-100 text-slate-600 ring-slate-200',
} as const;
const DOTS = {
    success: 'bg-emerald-500',
    warning: 'bg-amber-500',
    danger: 'bg-red-500',
    neutral: 'bg-slate-400',
} as const;

function Pill({
    tone,
    children,
}: {
    tone: keyof typeof TONES;
    children: ReactNode;
}) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
                TONES[tone],
            )}
        >
            <span
                aria-hidden
                className={cn('size-1.5 rounded-full', DOTS[tone])}
            />
            {children}
        </span>
    );
}

const STATUS: Record<string, { label: string; tone: keyof typeof TONES }> = {
    pending: { label: 'Waiting approval', tone: 'warning' },
    approved: { label: 'Paid', tone: 'success' },
    rejected: { label: 'Refused', tone: 'danger' },
};
const statusOf = (status: string) =>
    STATUS[status] ?? { label: status, tone: 'neutral' as const };

const initials = (name: string) =>
    name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');

const termsOf = (person: Person) =>
    person.basis === 'none' ||
    person.rateMinor === null ||
    person.currency === null
        ? null
        : `${formatMoney(person.rateMinor, person.currency)} ${person.basis === 'daily' ? 'a day' : 'a month'}`;

const paidFromLabel = (paidFrom: string) =>
    paidFrom === 'bank' ? 'By bank' : 'From the drawer';

function PaidFromIcon({ paidFrom }: { paidFrom: string }) {
    const Icon = paidFrom === 'bank' ? Landmark : Wallet;
    return (
        <span className="inline-flex items-center gap-1 text-xs text-slate-600">
            <Icon className="size-3.5" aria-hidden />
            {paidFromLabel(paidFrom)}
        </span>
    );
}

/** Totals per currency, books currency first. */
function totals(rows: { currency: string; minor: number }[], books: string) {
    const sums = rows.reduce<Record<string, number>>((acc, row) => {
        acc[row.currency] = (acc[row.currency] ?? 0) + row.minor;
        return acc;
    }, {});
    const codes = Object.keys(sums).sort((a, b) =>
        a === books ? -1 : b === books ? 1 : a.localeCompare(b),
    );
    return codes.length === 0
        ? formatMoney(0, books)
        : codes.map((code) => formatMoney(sums[code], code)).join(' · ');
}

/**
 * Staff pay at the station: pay terms per person, advances and pay that
 * someone records and another person approves (never the recorder or the
 * person paid), and the history of both.
 */
export default function StaffPay({
    people,
    advances: advanceRows,
    payments: paymentRows,
    period,
    positions,
    currencies,
    books,
    idempotencyKey,
    canPay,
    canApprove,
}: Props) {
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const [tab, setTab] = useState<'pay' | 'advances'>('pay');
    const close = () => setDialog(null);

    const pendingPay = paymentRows.filter((row) => row.status === 'pending');
    const pendingAdvances = advanceRows.filter(
        (row) => row.status === 'pending',
    );
    const waiting = pendingPay.length + pendingAdvances.length;
    const onTerms = people.filter((person) => termsOf(person) !== null);
    const owed = people.flatMap((person) => person.owed);
    const paidThisPeriod = paymentRows
        .filter((row) => row.status === 'approved' && row.to >= period.from)
        .map((row) => ({ currency: row.currency, minor: row.netMinor }));

    const actionsFor = (person: Person): RowAction[] => [
        ...(canPay
            ? [
                  {
                      label: 'Prepare pay',
                      icon: Banknote,
                      onSelect: () => setDialog({ kind: 'pay', person }),
                  },
                  {
                      label: 'Give advance',
                      icon: HandCoins,
                      onSelect: () => setDialog({ kind: 'advance', person }),
                  },
              ]
            : []),
        ...(canApprove
            ? [
                  {
                      label: 'Pay terms',
                      icon: Pencil,
                      onSelect: () => setDialog({ kind: 'terms', person }),
                  },
              ]
            : []),
    ];

    const decide = (
        what: 'pay' | 'advance',
        id: string,
        label: string,
        mine: boolean,
    ) =>
        canApprove && !mine ? (
            <div className="flex flex-wrap gap-1.5">
                <Form
                    {...(what === 'pay'
                        ? payments.approve.form(id)
                        : advances.approve.form(id))}
                    options={{ preserveScroll: true }}
                >
                    <Button type="submit" size="sm">
                        <CheckCheck className="size-3.5" aria-hidden />
                        Approve
                    </Button>
                </Form>
                <Button
                    size="sm"
                    variant="outline"
                    className="border-red-200 text-red-700 hover:bg-red-50"
                    onClick={() =>
                        setDialog({ kind: 'refuse', what, id, label })
                    }
                >
                    <X className="size-3.5" aria-hidden />
                    Refuse
                </Button>
            </div>
        ) : (
            <span className="text-xs text-muted-foreground">
                {mine
                    ? 'You recorded it: someone else approves'
                    : 'Waiting for an approver'}
            </span>
        );

    return (
        <>
            <Head title="Staff pay" />
            <PageHeader
                title="Staff pay"
                description="Pay and advances are recorded, then paid once someone else approves them. Advances still owed come off later pay in the same currency."
                actions={
                    canPay && people.length > 0 ? (
                        <div className="flex flex-wrap gap-2">
                            <Button
                                variant="outline"
                                onClick={() =>
                                    setDialog({ kind: 'advance', person: null })
                                }
                            >
                                <HandCoins className="size-4" aria-hidden />
                                Give advance
                            </Button>
                            <Button
                                onClick={() =>
                                    setDialog({ kind: 'pay', person: null })
                                }
                            >
                                <Banknote className="size-4" aria-hidden />
                                Prepare pay
                            </Button>
                        </div>
                    ) : undefined
                }
            />

            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="People"
                    value={people.length}
                    hint={`${onTerms.length} with pay terms`}
                    icon={Users}
                    accent="blue"
                />
                <StatCard
                    label="Waiting approval"
                    value={waiting}
                    hint={`${pendingPay.length} pay · ${pendingAdvances.length} advances`}
                    icon={Clock}
                    accent={waiting > 0 ? 'amber' : 'slate'}
                />
                <StatCard
                    label="Advances owed"
                    value={totals(owed, books)}
                    hint="Still to come off pay"
                    icon={HandCoins}
                    accent={owed.length > 0 ? 'violet' : 'slate'}
                />
                <StatCard
                    label="Paid this month"
                    value={totals(paidThisPeriod, books)}
                    hint="Approved net pay"
                    icon={Banknote}
                    accent="emerald"
                />
            </div>

            {waiting > 0 && (
                <Panel className="mt-4 border-amber-300">
                    <PanelHeader
                        title="Waiting for approval"
                        description="The person who recorded it and the person paid cannot approve."
                    />
                    <ul className="divide-y">
                        {pendingPay.map((row) => (
                            <li
                                key={row.id}
                                className="flex flex-wrap items-center gap-3 px-4 py-3"
                            >
                                <span className="flex size-10 items-center justify-center rounded-lg bg-emerald-100 text-emerald-800">
                                    <Banknote className="size-5" aria-hidden />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <p className="font-medium">
                                        Pay · {row.person}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {row.from} to {row.to} · {row.days} days
                                        · by {row.recordedBy ?? '—'}
                                    </p>
                                </div>
                                <div className="text-right">
                                    <p className="font-semibold tabular-nums">
                                        {formatMoney(
                                            row.netMinor,
                                            row.currency,
                                        )}
                                    </p>
                                    <PaidFromIcon paidFrom={row.paidFrom} />
                                </div>
                                {decide(
                                    'pay',
                                    row.id,
                                    `${row.person}: ${formatMoney(row.netMinor, row.currency)} net`,
                                    row.mine,
                                )}
                            </li>
                        ))}
                        {pendingAdvances.map((row) => (
                            <li
                                key={row.id}
                                className="flex flex-wrap items-center gap-3 px-4 py-3"
                            >
                                <span className="flex size-10 items-center justify-center rounded-lg bg-violet-100 text-violet-800">
                                    <HandCoins className="size-5" aria-hidden />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <p className="font-medium">
                                        Advance · {row.person}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {row.reason} · by{' '}
                                        {row.requestedBy ?? '—'}
                                    </p>
                                </div>
                                <div className="text-right">
                                    <p className="font-semibold tabular-nums">
                                        {formatMoney(
                                            row.amountMinor,
                                            row.currency,
                                        )}
                                    </p>
                                    <PaidFromIcon paidFrom={row.paidFrom} />
                                </div>
                                {decide(
                                    'advance',
                                    row.id,
                                    `${row.person}: ${formatMoney(row.amountMinor, row.currency)} advance`,
                                    row.mine,
                                )}
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}

            <Panel className="mt-4">
                <PanelHeader
                    title="People and pay terms"
                    description="Everyone placed at this station."
                />
                {people.length === 0 ? (
                    <div className="p-4">
                        <EmptyState icon={Users} title="Nobody here yet">
                            <p className="text-sm text-muted-foreground">
                                Place people at this station from the Staff page
                                first.
                            </p>
                        </EmptyState>
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b bg-slate-50 text-xs tracking-wide text-slate-600 uppercase">
                                <tr>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Person
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Pay terms
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Advance owed
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        <span className="sr-only">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {people.map((person) => {
                                    const rate = termsOf(person);
                                    const actions = actionsFor(person);
                                    return (
                                        <tr
                                            key={person.id}
                                            className="hover:bg-slate-50"
                                        >
                                            <td className="px-4 py-3">
                                                <div className="flex items-center gap-3">
                                                    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-blue-100 text-xs font-semibold text-blue-800">
                                                        {initials(person.name)}
                                                    </span>
                                                    <div className="min-w-0">
                                                        <p className="truncate font-medium">
                                                            {person.name}
                                                        </p>
                                                        <p className="text-xs text-muted-foreground capitalize">
                                                            {person.position.replace(
                                                                /_/g,
                                                                ' ',
                                                            )}
                                                        </p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">
                                                {rate ? (
                                                    <span className="font-medium tabular-nums">
                                                        {rate}
                                                    </span>
                                                ) : (
                                                    <Pill tone="neutral">
                                                        No pay terms
                                                    </Pill>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                {person.owed.length === 0 ? (
                                                    <span className="text-muted-foreground">
                                                        —
                                                    </span>
                                                ) : (
                                                    <div className="flex flex-wrap gap-1">
                                                        {person.owed.map(
                                                            (row) => (
                                                                <Pill
                                                                    key={
                                                                        row.currency
                                                                    }
                                                                    tone="warning"
                                                                >
                                                                    {formatMoney(
                                                                        row.minor,
                                                                        row.currency,
                                                                    )}
                                                                </Pill>
                                                            ),
                                                        )}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                {actions.length > 0 && (
                                                    <div className="flex justify-end">
                                                        <RowActions
                                                            actions={actions}
                                                            label={person.name}
                                                        />
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>

            <Panel className="mt-4">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3">
                    <h2 className="font-semibold">History</h2>
                    <div className="inline-flex rounded-lg bg-slate-100 p-1">
                        {(
                            [
                                ['pay', `Pay (${paymentRows.length})`],
                                [
                                    'advances',
                                    `Advances (${advanceRows.length})`,
                                ],
                            ] as const
                        ).map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setTab(key)}
                                className={cn(
                                    'rounded-md px-3 py-1.5 text-sm font-medium',
                                    tab === key
                                        ? 'bg-white text-slate-900 shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900',
                                )}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                </div>
                {tab === 'pay' ? (
                    paymentRows.length === 0 ? (
                        <p className="p-4 text-sm text-muted-foreground">
                            No pay recorded yet.
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-slate-50 text-xs tracking-wide text-slate-600 uppercase">
                                    <tr>
                                        <th className="px-4 py-2.5 font-semibold">
                                            Person
                                        </th>
                                        <th className="px-4 py-2.5 font-semibold">
                                            Period
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-semibold">
                                            Gross
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-semibold">
                                            Deducted
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-semibold">
                                            Net
                                        </th>
                                        <th className="px-4 py-2.5 font-semibold">
                                            Status
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {paymentRows.map((row) => {
                                        const status = statusOf(row.status);
                                        return (
                                            <tr key={row.id}>
                                                <td className="px-4 py-3">
                                                    <p className="font-medium">
                                                        {row.person}
                                                    </p>
                                                    <PaidFromIcon
                                                        paidFrom={row.paidFrom}
                                                    />
                                                </td>
                                                <td className="px-4 py-3 text-xs tabular-nums">
                                                    {row.from} → {row.to}
                                                    <p className="text-muted-foreground">
                                                        {row.days} days
                                                        {row.note
                                                            ? ` · ${row.note}`
                                                            : ''}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3 text-right tabular-nums">
                                                    {formatMoney(
                                                        row.grossMinor,
                                                        row.currency,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-right text-xs tabular-nums">
                                                    {row.advanceMinor > 0 && (
                                                        <p>
                                                            advance{' '}
                                                            {formatMoney(
                                                                row.advanceMinor,
                                                                row.currency,
                                                            )}
                                                        </p>
                                                    )}
                                                    {row.otherMinor > 0 && (
                                                        <p>
                                                            other{' '}
                                                            {formatMoney(
                                                                row.otherMinor,
                                                                row.currency,
                                                            )}
                                                        </p>
                                                    )}
                                                    {row.advanceMinor === 0 &&
                                                        row.otherMinor ===
                                                            0 && (
                                                            <span className="text-muted-foreground">
                                                                —
                                                            </span>
                                                        )}
                                                </td>
                                                <td className="px-4 py-3 text-right font-semibold tabular-nums">
                                                    {formatMoney(
                                                        row.netMinor,
                                                        row.currency,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <Pill tone={status.tone}>
                                                        {status.label}
                                                    </Pill>
                                                    <Who
                                                        by={row.recordedBy}
                                                        decided={row}
                                                    />
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )
                ) : advanceRows.length === 0 ? (
                    <p className="p-4 text-sm text-muted-foreground">
                        No advances yet.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b bg-slate-50 text-xs tracking-wide text-slate-600 uppercase">
                                <tr>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Person
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Reason
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold">
                                        Amount
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Recovered
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold">
                                        Status
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {advanceRows.map((row) => {
                                    const status = statusOf(row.status);
                                    const share =
                                        row.amountMinor > 0
                                            ? Math.min(
                                                  100,
                                                  Math.round(
                                                      (row.recoveredMinor /
                                                          row.amountMinor) *
                                                          100,
                                                  ),
                                              )
                                            : 0;
                                    return (
                                        <tr key={row.id}>
                                            <td className="px-4 py-3">
                                                <p className="font-medium">
                                                    {row.person}
                                                </p>
                                                <PaidFromIcon
                                                    paidFrom={row.paidFrom}
                                                />
                                            </td>
                                            <td className="px-4 py-3">
                                                {row.reason}
                                                {row.at && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {row.at.slice(0, 10)}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right font-semibold tabular-nums">
                                                {formatMoney(
                                                    row.amountMinor,
                                                    row.currency,
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                {row.status === 'approved' ? (
                                                    <div className="w-36">
                                                        <div className="h-1.5 overflow-hidden rounded-full bg-slate-200">
                                                            <div
                                                                className="h-full rounded-full bg-emerald-500"
                                                                style={{
                                                                    width: `${share}%`,
                                                                }}
                                                            />
                                                        </div>
                                                        <p className="mt-1 text-xs text-muted-foreground tabular-nums">
                                                            {formatMoney(
                                                                row.recoveredMinor,
                                                                row.currency,
                                                            )}{' '}
                                                            back
                                                        </p>
                                                    </div>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        —
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <Pill tone={status.tone}>
                                                    {status.label}
                                                </Pill>
                                                <Who
                                                    by={row.requestedBy}
                                                    decided={row}
                                                />
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>

            <Dialogs
                dialog={dialog}
                onClose={close}
                people={people}
                positions={positions}
                currencies={currencies}
                books={books}
                period={period}
                idempotencyKey={idempotencyKey}
            />
        </>
    );
}

function Who({ by, decided }: { by: string | null; decided: Decided }) {
    return (
        <p className="mt-1 text-xs text-muted-foreground">
            by {by ?? '—'}
            {decided.decidedBy ? ` · ${decided.decidedBy}` : ''}
            {decided.decisionNote ? ` (${decided.decisionNote})` : ''}
        </p>
    );
}

function Dialogs({
    dialog,
    onClose,
    people,
    positions,
    currencies,
    books,
    period,
    idempotencyKey,
}: {
    dialog: Dialog | null;
    onClose: () => void;
    people: Person[];
    positions: string[];
    currencies: string[];
    books: string;
    period: { from: string; to: string };
    idempotencyKey: string;
}) {
    const onOpenChange = (next: boolean) => !next && onClose();
    const person =
        dialog && 'person' in dialog ? (dialog.person ?? null) : null;

    const footer = (label: string, processing: boolean, danger = false) => (
        <div className="flex justify-end gap-2 border-t pt-4 sm:col-span-2">
            <Button type="button" variant="outline" onClick={onClose}>
                Cancel
            </Button>
            <Button
                type="submit"
                disabled={processing}
                variant={danger ? 'destructive' : 'default'}
            >
                {label}
            </Button>
        </div>
    );

    const who = (error?: string) =>
        person ? (
            <input type="hidden" name="attendant_id" value={person.id} />
        ) : (
            <Field
                id="attendant_id"
                label="Who"
                error={error}
                className="sm:col-span-2"
            >
                <select
                    id="attendant_id"
                    name="attendant_id"
                    required
                    className={SELECT}
                >
                    <option value="">Choose a person</option>
                    {people.map((row) => (
                        <option key={row.id} value={row.id}>
                            {row.name}
                        </option>
                    ))}
                </select>
            </Field>
        );

    const currency = (
        name: string,
        value: string,
        error?: string,
        label = 'Currency',
    ) => (
        <Field id={name} label={label} error={error}>
            <select
                id={name}
                name={name}
                defaultValue={value}
                className={SELECT}
            >
                {currencies.map((code) => (
                    <option key={code} value={code}>
                        {code}
                    </option>
                ))}
            </select>
        </Field>
    );

    const paidFrom = (error?: string) => (
        <Field id="paid_from" label="Paid" error={error}>
            <select id="paid_from" name="paid_from" className={SELECT}>
                <option value="drawer">From the drawer</option>
                <option value="bank">By bank</option>
            </select>
        </Field>
    );

    return (
        <>
            <AppDialog
                open={dialog?.kind === 'terms'}
                onOpenChange={onOpenChange}
                icon={Pencil}
                title="Pay terms"
                description={person?.name}
                maxWidth="lg"
            >
                {dialog?.kind === 'terms' && person && (
                    <Form
                        {...terms.form(person.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="position"
                                    label="Position"
                                    error={errors.position}
                                >
                                    <select
                                        id="position"
                                        name="position"
                                        defaultValue={person.position}
                                        className={cn(SELECT, 'capitalize')}
                                    >
                                        {positions.map((position) => (
                                            <option
                                                key={position}
                                                value={position}
                                            >
                                                {position.replace(/_/g, ' ')}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <Field
                                    id="pay_basis"
                                    label="How paid"
                                    error={errors.pay_basis}
                                >
                                    <select
                                        id="pay_basis"
                                        name="pay_basis"
                                        defaultValue={person.basis}
                                        className={SELECT}
                                    >
                                        <option value="none">
                                            Not paid here
                                        </option>
                                        <option value="monthly">Monthly</option>
                                        <option value="daily">Daily</option>
                                    </select>
                                </Field>
                                <Field
                                    id="pay_rate"
                                    label="Rate"
                                    hint={
                                        termsOf(person)
                                            ? `Now ${termsOf(person)}`
                                            : undefined
                                    }
                                    error={errors.pay_rate}
                                >
                                    <Input
                                        id="pay_rate"
                                        name="pay_rate"
                                        inputMode="decimal"
                                        defaultValue={
                                            person.rateMinor === null
                                                ? ''
                                                : toMajor(
                                                      person.rateMinor,
                                                      person.currency ?? books,
                                                  )
                                        }
                                    />
                                </Field>
                                {currency(
                                    'pay_currency',
                                    person.currency ?? books,
                                    errors.pay_currency,
                                )}
                                {footer('Save terms', processing)}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            <AppDialog
                open={dialog?.kind === 'advance'}
                onOpenChange={onOpenChange}
                icon={HandCoins}
                title="Give an advance"
                description={
                    person
                        ? `${person.name}. It is paid once someone else approves, then comes off later pay.`
                        : 'It is paid once someone else approves, then comes off later pay.'
                }
                maxWidth="lg"
            >
                {dialog?.kind === 'advance' && (
                    <Form
                        {...advances.store.form()}
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="idempotency_key"
                                    value={idempotencyKey}
                                />
                                {who(errors.attendant_id)}
                                <Field
                                    id="amount"
                                    label="Amount"
                                    error={errors.amount}
                                >
                                    <Input
                                        id="amount"
                                        name="amount"
                                        inputMode="decimal"
                                        required
                                    />
                                </Field>
                                {currency('currency', books, errors.currency)}
                                {paidFrom(errors.paid_from)}
                                <Field
                                    id="reason"
                                    label="Reason"
                                    error={errors.reason}
                                >
                                    <Input id="reason" name="reason" required />
                                </Field>
                                {footer('Record advance', processing)}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            <AppDialog
                open={dialog?.kind === 'pay'}
                onOpenChange={onOpenChange}
                icon={Banknote}
                title="Prepare pay"
                description={
                    person
                        ? `${person.name}${termsOf(person) ? ` · ${termsOf(person)}` : ''}. Advances still owed are taken off automatically.`
                        : 'Advances still owed are taken off automatically.'
                }
                maxWidth="xl"
            >
                {dialog?.kind === 'pay' && (
                    <Form
                        {...payments.store.form()}
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="idempotency_key"
                                    value={idempotencyKey}
                                />
                                {who(errors.attendant_id)}
                                <Field
                                    id="period_from"
                                    label="From"
                                    error={errors.period_from}
                                >
                                    <Input
                                        id="period_from"
                                        type="date"
                                        name="period_from"
                                        defaultValue={period.from}
                                        required
                                    />
                                </Field>
                                <Field
                                    id="period_to"
                                    label="To"
                                    error={errors.period_to}
                                >
                                    <Input
                                        id="period_to"
                                        type="date"
                                        name="period_to"
                                        defaultValue={period.to}
                                        required
                                    />
                                </Field>
                                <Field
                                    id="gross"
                                    label="Gross"
                                    hint="Blank: worked out from the pay terms and attendance."
                                    error={errors.gross}
                                >
                                    <Input
                                        id="gross"
                                        name="gross"
                                        inputMode="decimal"
                                    />
                                </Field>
                                <Field
                                    id="other"
                                    label="Other deductions"
                                    error={errors.other}
                                >
                                    <Input
                                        id="other"
                                        name="other"
                                        inputMode="decimal"
                                    />
                                </Field>
                                {paidFrom(errors.paid_from)}
                                <Field
                                    id="note"
                                    label="Note"
                                    error={errors.note}
                                >
                                    <Input id="note" name="note" />
                                </Field>
                                {errors.currency && (
                                    <p className="text-sm text-destructive sm:col-span-2">
                                        {errors.currency}
                                    </p>
                                )}
                                {footer('Prepare pay', processing)}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            <AppDialog
                open={dialog?.kind === 'refuse'}
                onOpenChange={onOpenChange}
                icon={X}
                tone="danger"
                title={
                    dialog?.kind === 'refuse' && dialog.what === 'pay'
                        ? 'Refuse the pay'
                        : 'Refuse the advance'
                }
                description={
                    dialog?.kind === 'refuse' ? dialog.label : undefined
                }
                maxWidth="md"
            >
                {dialog?.kind === 'refuse' && (
                    <Form
                        {...(dialog.what === 'pay'
                            ? payments.reject.form(dialog.id)
                            : advances.reject.form(dialog.id))}
                        options={{ preserveScroll: true }}
                        onSuccess={onClose}
                        className="grid gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="decision_note"
                                    label="Why"
                                    error={errors.decision_note}
                                >
                                    <Input
                                        id="decision_note"
                                        name="decision_note"
                                        required
                                    />
                                </Field>
                                {footer('Refuse', processing, true)}
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>
        </>
    );
}
