import { Form, Head, router } from '@inertiajs/react';
import {
    ArrowDownUp,
    ArrowRight,
    Calculator,
    CheckCheck,
    Coins,
    HandCoins,
    Landmark,
    Plus,
    Receipt,
    Scale,
    Send,
    Users,
    Vault,
    Wallet,
    X,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { CurrencySelect } from '@/components/currency-select';
import { AppDialog } from '@/components/dialogs';
import { Field } from '@/components/field';
import { RowActions, type RowAction } from '@/components/row-actions';
import { formatMoney, toMajor } from '@/lib/money';

type Transfer = {
    id: string;
    number: string;
    kind: string;
    status: string;
    currency: string;
    declaredMinor: number;
    countedMinor: number | null;
    source: string;
    destination: string;
    notes: string | null;
};

type MoneyLine = { currency: string; minor: number };

type SafeRow = {
    id: string;
    name: string;
    code: string;
    status: string;
    balanceMinor: number;
    balances?: MoneyLine[];
};

type Deposit = {
    id: string;
    number: string;
    status: string;
    currency: string;
    amountMinor: number;
    bank: string;
    bankName: string | null;
    confirmedMinor: number | null;
    slip: string | null;
    returnPending?: boolean;
};

type Props = {
    shift: {
        id: string;
        number: string;
        drawerMinor: number;
        openedBy: string;
        cashierId: string | null;
        drawers?: MoneyLine[];
    } | null;
    currency: string;
    pettyMinor: number;
    attendants: {
        id: string;
        name: string;
        heldMinor: number;
        pendingMinor: number;
        holdings?: {
            currency: string;
            heldMinor: number;
            pendingMinor: number;
        }[];
    }[];
    safes: SafeRow[];
    transfers: Transfer[];
    deposits: Deposit[];
    movements: {
        id: string;
        kind: string;
        amountMinor: number;
        currency: string;
        at: string;
        notes: string | null;
    }[];
    canManage: boolean;
    canSubmit: boolean;
    canConfirm: boolean;
    canReject: boolean;
    canTransfer: boolean;
    canSafes: boolean;
    canDeposit: boolean;
    canDepositConfirm: boolean;
    canReconcile: boolean;
    canAdjust: boolean;
    approvers: { id: string; name: string }[];
    currencies?: { code: string; name: string }[];
};

type Tab = 'holders' | 'handins' | 'payouts' | 'deposits' | 'movements';

type Dialog =
    | {
          kind:
              | 'remit'
              | 'safe'
              | 'toSafe'
              | 'between'
              | 'deposit'
              | 'payout'
              | 'adjust'
              | 'count';
      }
    | { kind: 'confirm' | 'reject'; transfer: Transfer }
    | { kind: 'bankConfirm' | 'bankReject'; deposit: Deposit };

const SELECT =
    'h-9 w-full rounded-md border border-input bg-white px-3 text-sm';

const TONES = {
    success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    info: 'bg-blue-50 text-blue-700 ring-blue-200',
    warning: 'bg-amber-50 text-amber-800 ring-amber-200',
    danger: 'bg-red-50 text-red-700 ring-red-200',
    neutral: 'bg-slate-100 text-slate-600 ring-slate-200',
} as const;
const DOTS = {
    success: 'bg-emerald-500',
    info: 'bg-blue-500',
    warning: 'bg-amber-500',
    danger: 'bg-red-500',
    neutral: 'bg-slate-400',
} as const;
type Tone = keyof typeof TONES;

function Pill({ tone, children }: { tone: Tone; children: ReactNode }) {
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

const TRANSFER_STATUS: Record<string, { label: string; tone: Tone }> = {
    pending: { label: 'Waiting', tone: 'warning' },
    confirmed: { label: 'Done', tone: 'success' },
    disputed: { label: 'Counted short', tone: 'danger' },
    rejected: { label: 'Refused', tone: 'neutral' },
    reversed: { label: 'Reversed', tone: 'neutral' },
};
const DEPOSIT_STATUS: Record<string, { label: string; tone: Tone }> = {
    draft: { label: 'Draft', tone: 'neutral' },
    prepared: { label: 'Ready to take', tone: 'info' },
    submitted: { label: 'At the bank', tone: 'warning' },
    confirmed: { label: 'Bank confirmed', tone: 'success' },
    rejected: { label: 'Came back', tone: 'danger' },
};
const KIND: Record<string, { label: string; icon: LucideIcon }> = {
    remittance: { label: 'Hand-in', icon: HandCoins },
    to_safe: { label: 'Drawer to safe', icon: Vault },
    between_safes: { label: 'Safe to safe', icon: ArrowDownUp },
    cashier_transfer: { label: 'Cashier to cashier', icon: Users },
    payout: { label: 'Payout', icon: Receipt },
    adjustment: { label: 'Drawer adjustment', icon: Scale },
};
const HOLDER: Record<string, string> = {
    attendant: 'Attendant',
    cashier: 'Drawer',
    safe: 'Safe',
    bank: 'Bank',
    payee: 'Payee',
};

const lookup = <T,>(map: Record<string, T>, key: string, fallback: T) =>
    map[key] ?? fallback;

const human = (text: string) => text.replace(/_/g, ' ');

/** Sums per currency, the books currency first. */
function sum(lines: MoneyLine[], books: string): MoneyLine[] {
    const totals = lines.reduce<Record<string, number>>((acc, line) => {
        acc[line.currency] = (acc[line.currency] ?? 0) + line.minor;
        return acc;
    }, {});
    const codes = Object.keys(totals).sort((a, b) =>
        a === books ? -1 : b === books ? 1 : a.localeCompare(b),
    );
    return codes.length === 0
        ? [{ currency: books, minor: 0 }]
        : codes.map((code) => ({ currency: code, minor: totals[code] }));
}

function Amounts({ lines, large }: { lines: MoneyLine[]; large?: boolean }) {
    return (
        <div className="grid gap-0.5">
            {lines.map((line, index) => (
                <p
                    key={line.currency}
                    className={cn(
                        'tabular-nums',
                        index === 0 && large
                            ? 'text-xl font-bold text-slate-900'
                            : 'text-sm font-medium text-slate-600',
                    )}
                >
                    {formatMoney(line.minor, line.currency)}
                </p>
            ))}
        </div>
    );
}

/** One stage of the cash's road: attendants → drawer → safes → bank. */
function Stage({
    icon: Icon,
    title,
    lines,
    note,
    tone,
}: {
    icon: LucideIcon;
    title: string;
    lines: MoneyLine[];
    note?: ReactNode;
    tone: 'amber' | 'blue' | 'violet' | 'emerald';
}) {
    const tones = {
        amber: 'bg-amber-100 text-amber-800',
        blue: 'bg-blue-100 text-blue-800',
        violet: 'bg-violet-100 text-violet-800',
        emerald: 'bg-emerald-100 text-emerald-800',
    } as const;
    const bars = {
        amber: 'bg-amber-500',
        blue: 'bg-blue-600',
        violet: 'bg-violet-600',
        emerald: 'bg-emerald-600',
    } as const;
    return (
        <div className="relative flex min-w-0 flex-1 flex-col overflow-hidden rounded-xl border bg-card shadow-sm">
            <div aria-hidden className={cn('h-1', bars[tone])} />
            <div className="flex items-start gap-3 p-4">
                <span
                    className={cn(
                        'flex size-10 shrink-0 items-center justify-center rounded-lg',
                        tones[tone],
                    )}
                >
                    <Icon className="size-5" aria-hidden />
                </span>
                <div className="min-w-0">
                    <p className="text-xs font-semibold tracking-wide text-slate-500 uppercase">
                        {title}
                    </p>
                    <div className="mt-1">
                        <Amounts lines={lines} large />
                    </div>
                    {note && (
                        <p className="mt-1 text-xs text-muted-foreground">
                            {note}
                        </p>
                    )}
                </div>
            </div>
        </div>
    );
}

const TABS: { key: Tab; label: string }[] = [
    { key: 'holders', label: 'Who holds cash' },
    { key: 'handins', label: 'Hand-ins and moves' },
    { key: 'payouts', label: 'Payouts and adjustments' },
    { key: 'deposits', label: 'Bank deposits' },
    { key: 'movements', label: 'Drawer movements' },
];

const tabFromHash = (): Tab | null => {
    if (typeof window === 'undefined') {
        return null;
    }
    const hash = window.location.hash.replace('#', '');
    if (hash === 'payouts' || hash === 'adjustments') {
        return 'payouts';
    }
    return TABS.some((tab) => tab.key === hash) ? (hash as Tab) : null;
};

/**
 * Cash at the station on its road: attendants hand in to the cashier's
 * drawer, the drawer goes to a safe, a safe goes to the bank. Every move
 * waits for the receiver to count it.
 */
export default function Cash(props: Props) {
    const { shift, attendants, safes, transfers, deposits } = props;
    const books = props.currency;
    const [dialog, setDialog] = useState<Dialog | null>(null);
    const [tab, setTab] = useState<Tab>(() => tabFromHash() ?? 'holders');
    const close = () => setDialog(null);

    useEffect(() => {
        const sync = () => {
            const next = tabFromHash();
            if (next) {
                setTab(next);
            }
        };
        window.addEventListener('hashchange', sync);
        const off = router.on('navigate', sync);
        return () => {
            window.removeEventListener('hashchange', sync);
            off();
        };
    }, []);

    const choose = (next: Tab) => {
        setTab(next);
        window.history.replaceState(window.history.state, '', `#${next}`);
    };

    const held = sum(
        attendants.flatMap((row) =>
            row.holdings?.length
                ? row.holdings.map((line) => ({
                      currency: line.currency,
                      minor: line.heldMinor,
                  }))
                : [{ currency: books, minor: row.heldMinor }],
        ),
        books,
    );
    const waitingCount = sum(
        attendants.flatMap((row) =>
            row.holdings?.length
                ? row.holdings.map((line) => ({
                      currency: line.currency,
                      minor: line.pendingMinor,
                  }))
                : [{ currency: books, minor: row.pendingMinor }],
        ),
        books,
    ).filter((line) => line.minor > 0);
    const drawer = shift
        ? sum(
              shift.drawers?.length
                  ? shift.drawers
                  : [{ currency: books, minor: shift.drawerMinor }],
              books,
          )
        : [{ currency: books, minor: 0 }];
    const inSafes = sum(
        safes.flatMap((safe) =>
            safe.balances?.length
                ? safe.balances
                : [{ currency: books, minor: safe.balanceMinor }],
        ),
        books,
    );
    const atBank = sum(
        deposits
            .filter((row) => row.status === 'submitted')
            .map((row) => ({ currency: row.currency, minor: row.amountMinor })),
        books,
    );
    const banked = deposits.filter((row) => row.status === 'confirmed').length;

    const pendingTransfers = transfers.filter(
        (row) => row.status === 'pending',
    );
    const depositsToAct = deposits.filter(
        (row) =>
            (row.status === 'prepared' && props.canDeposit) ||
            (row.status === 'submitted' && props.canDepositConfirm) ||
            (row.returnPending === true &&
                (props.canDeposit || props.canDepositConfirm)),
    );
    const canDecide = props.canConfirm || props.canReject;
    const toAct =
        (canDecide ? pendingTransfers.length : 0) + depositsToAct.length;

    const moves = transfers.filter((row) =>
        ['remittance', 'to_safe', 'between_safes', 'cashier_transfer'].includes(
            row.kind,
        ),
    );
    const payouts = transfers.filter((row) =>
        ['payout', 'adjustment'].includes(row.kind),
    );

    const withApprovers = shift !== null && props.approvers.length > 0;
    const actions: RowAction[] = [
        ...(props.canSubmit && shift && attendants.length > 0
            ? [
                  {
                      label: 'Record a hand-in',
                      icon: HandCoins,
                      onSelect: () => setDialog({ kind: 'remit' }),
                  },
              ]
            : []),
        ...(props.canTransfer && shift && safes.length > 0
            ? [
                  {
                      label: 'Drawer to safe',
                      icon: Vault,
                      onSelect: () => setDialog({ kind: 'toSafe' }),
                  },
              ]
            : []),
        ...(props.canDeposit && safes.length > 0
            ? [
                  {
                      label: 'Bank deposit',
                      icon: Landmark,
                      onSelect: () => setDialog({ kind: 'deposit' }),
                  },
              ]
            : []),
        ...(props.canTransfer && withApprovers
            ? [
                  {
                      label: 'Pay cash out',
                      icon: Receipt,
                      onSelect: () => setDialog({ kind: 'payout' }),
                  },
              ]
            : []),
        ...(props.canAdjust && withApprovers
            ? [
                  {
                      label: 'Adjust the drawer',
                      icon: Scale,
                      onSelect: () => setDialog({ kind: 'adjust' }),
                  },
              ]
            : []),
        ...(props.canReconcile &&
        (attendants.length > 0 || safes.length > 0 || shift)
            ? [
                  {
                      label: 'Count cash',
                      icon: Calculator,
                      onSelect: () => setDialog({ kind: 'count' }),
                  },
              ]
            : []),
        ...(props.canTransfer && safes.length > 1
            ? [
                  {
                      label: 'Safe to safe',
                      icon: ArrowDownUp,
                      onSelect: () => setDialog({ kind: 'between' }),
                  },
              ]
            : []),
        ...(props.canSafes
            ? [
                  {
                      label: 'Register a safe',
                      icon: Plus,
                      onSelect: () => setDialog({ kind: 'safe' }),
                  },
              ]
            : []),
    ];

    return (
        <>
            <Head title="Cash" />
            <PageHeader
                title="Cash"
                description={
                    shift
                        ? `Shift ${shift.number}. Cash goes from the attendants to the drawer, then a safe, then the bank; each move waits for the receiver to count it.`
                        : 'No shift is open. Safes and bank deposits still work.'
                }
                actions={
                    actions.length > 0 ? (
                        <RowActions actions={actions} inline={2} label="Cash" />
                    ) : undefined
                }
            />

            <div className="flex flex-col items-stretch gap-2 lg:flex-row lg:items-center">
                <Stage
                    icon={Users}
                    title="With attendants"
                    lines={held}
                    tone="amber"
                    note={
                        waitingCount.length > 0
                            ? `${waitingCount.map((line) => formatMoney(line.minor, line.currency)).join(' · ')} waiting to be counted`
                            : `${attendants.length} attendant${attendants.length === 1 ? '' : 's'}`
                    }
                />
                <ArrowRight
                    className="mx-auto size-5 shrink-0 rotate-90 text-slate-400 lg:rotate-0"
                    aria-hidden
                />
                <Stage
                    icon={Wallet}
                    title={shift ? `Drawer · ${shift.number}` : 'Drawer'}
                    lines={drawer}
                    tone="blue"
                    note={
                        props.pettyMinor !== 0
                            ? `Old petty box ${formatMoney(props.pettyMinor, books)} (closed)`
                            : undefined
                    }
                />
                <ArrowRight
                    className="mx-auto size-5 shrink-0 rotate-90 text-slate-400 lg:rotate-0"
                    aria-hidden
                />
                <Stage
                    icon={Vault}
                    title="In safes"
                    lines={inSafes}
                    tone="violet"
                    note={`${safes.length} safe${safes.length === 1 ? '' : 's'}`}
                />
                <ArrowRight
                    className="mx-auto size-5 shrink-0 rotate-90 text-slate-400 lg:rotate-0"
                    aria-hidden
                />
                <Stage
                    icon={Landmark}
                    title="At the bank"
                    lines={atBank}
                    tone="emerald"
                    note={`Waiting for the bank · ${banked} confirmed recently`}
                />
            </div>

            {toAct > 0 && (
                <Panel className="mt-4 border-amber-300">
                    <PanelHeader
                        title="Waiting for you"
                        description="Count what you received. What you count is what moves."
                    />
                    <ul className="divide-y">
                        {canDecide &&
                            pendingTransfers.map((row) => (
                                <TransferLine
                                    key={row.id}
                                    row={row}
                                    actions={
                                        <div className="flex flex-wrap gap-1.5">
                                            {props.canConfirm && (
                                                <Button
                                                    size="sm"
                                                    onClick={() =>
                                                        setDialog({
                                                            kind: 'confirm',
                                                            transfer: row,
                                                        })
                                                    }
                                                >
                                                    <CheckCheck
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                    {row.kind === 'payout' ||
                                                    row.kind === 'adjustment'
                                                        ? 'Approve'
                                                        : 'Count and accept'}
                                                </Button>
                                            )}
                                            {props.canReject && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="border-red-200 text-red-700 hover:bg-red-50"
                                                    onClick={() =>
                                                        setDialog({
                                                            kind: 'reject',
                                                            transfer: row,
                                                        })
                                                    }
                                                >
                                                    <X
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                    Refuse
                                                </Button>
                                            )}
                                        </div>
                                    }
                                />
                            ))}
                        {depositsToAct.map((row) => (
                            <DepositLine
                                key={row.id}
                                row={row}
                                actions={
                                    row.returnPending ? (
                                        <Form
                                            action={`/petrol/cash/deposits/${row.id}/returned`}
                                            method="post"
                                            options={{ preserveScroll: true }}
                                            className="flex flex-wrap items-center gap-1.5"
                                        >
                                            <Input
                                                name="counted"
                                                inputMode="decimal"
                                                required
                                                placeholder="Counted back"
                                                aria-label="Cash counted back into the safe"
                                                className="h-8 w-32"
                                            />
                                            <Button type="submit" size="sm">
                                                Counted into safe
                                            </Button>
                                        </Form>
                                    ) : row.status === 'prepared' ? (
                                        <Form
                                            action={`/petrol/cash/deposits/${row.id}/submit`}
                                            method="post"
                                            options={{ preserveScroll: true }}
                                        >
                                            <Button type="submit" size="sm">
                                                <Send
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                                Taken to the bank
                                            </Button>
                                        </Form>
                                    ) : (
                                        <div className="flex flex-wrap gap-1.5">
                                            <Button
                                                size="sm"
                                                onClick={() =>
                                                    setDialog({
                                                        kind: 'bankConfirm',
                                                        deposit: row,
                                                    })
                                                }
                                            >
                                                <CheckCheck
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                                Bank confirmed
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                className="border-red-200 text-red-700 hover:bg-red-50"
                                                onClick={() =>
                                                    setDialog({
                                                        kind: 'bankReject',
                                                        deposit: row,
                                                    })
                                                }
                                            >
                                                <X
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                                Came back
                                            </Button>
                                        </div>
                                    )
                                }
                            />
                        ))}
                    </ul>
                </Panel>
            )}

            <Panel className="mt-4">
                <div className="overflow-x-auto border-b">
                    <nav
                        className="flex min-w-max gap-1 px-3"
                        aria-label="Cash"
                    >
                        {TABS.map((item) => {
                            const count =
                                item.key === 'handins'
                                    ? moves.length
                                    : item.key === 'payouts'
                                      ? payouts.length
                                      : item.key === 'deposits'
                                        ? deposits.length
                                        : null;
                            return (
                                <button
                                    key={item.key}
                                    type="button"
                                    onClick={() => choose(item.key)}
                                    className={cn(
                                        '-mb-px flex items-center gap-2 border-b-2 px-3 py-3 text-sm font-medium whitespace-nowrap',
                                        tab === item.key
                                            ? 'border-primary text-primary'
                                            : 'border-transparent text-slate-600 hover:text-slate-900',
                                    )}
                                >
                                    {item.label}
                                    {count !== null && count > 0 && (
                                        <span className="rounded-full bg-slate-100 px-1.5 text-xs text-slate-600">
                                            {count}
                                        </span>
                                    )}
                                </button>
                            );
                        })}
                    </nav>
                </div>

                {tab === 'holders' && (
                    <div className="grid gap-4 p-4 lg:grid-cols-2">
                        <div>
                            <h3 className="mb-2 text-sm font-semibold">
                                Attendants
                            </h3>
                            {attendants.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No attendant holds cash.
                                </p>
                            ) : (
                                <ul className="divide-y rounded-lg border">
                                    {attendants.map((row) => {
                                        const lines = row.holdings?.length
                                            ? row.holdings
                                            : [
                                                  {
                                                      currency: books,
                                                      heldMinor: row.heldMinor,
                                                      pendingMinor:
                                                          row.pendingMinor,
                                                  },
                                              ];
                                        return (
                                            <li
                                                key={row.id}
                                                className="flex items-center gap-3 px-3 py-2.5"
                                            >
                                                <span className="flex size-8 items-center justify-center rounded-full bg-amber-100 text-xs font-semibold text-amber-900">
                                                    {row.name
                                                        .split(/\s+/)
                                                        .slice(0, 2)
                                                        .map((p) => p[0])
                                                        .join('')
                                                        .toUpperCase()}
                                                </span>
                                                <span className="min-w-0 flex-1 truncate font-medium">
                                                    {row.name}
                                                </span>
                                                <div className="text-right">
                                                    {lines.map((line) => (
                                                        <p
                                                            key={line.currency}
                                                            className="text-sm tabular-nums"
                                                        >
                                                            <span className="font-semibold">
                                                                {formatMoney(
                                                                    line.heldMinor,
                                                                    line.currency,
                                                                )}
                                                            </span>
                                                            {line.pendingMinor >
                                                                0 && (
                                                                <span className="ml-2 text-xs text-amber-700">
                                                                    +
                                                                    {formatMoney(
                                                                        line.pendingMinor,
                                                                        line.currency,
                                                                    )}{' '}
                                                                    to count
                                                                </span>
                                                            )}
                                                        </p>
                                                    ))}
                                                </div>
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </div>
                        <div>
                            <h3 className="mb-2 text-sm font-semibold">
                                Safes
                            </h3>
                            {safes.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No safe registered.
                                    {props.canSafes &&
                                        ' Register one to move drawer cash out of the till.'}
                                </p>
                            ) : (
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {safes.map((safe) => (
                                        <div
                                            key={safe.id}
                                            className="rounded-lg border p-3"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="flex items-center gap-2 font-medium">
                                                    <Vault
                                                        className="size-4 text-violet-700"
                                                        aria-hidden
                                                    />
                                                    {safe.name}
                                                </p>
                                                <Pill
                                                    tone={
                                                        safe.status === 'open'
                                                            ? 'success'
                                                            : 'neutral'
                                                    }
                                                >
                                                    {safe.code}
                                                </Pill>
                                            </div>
                                            <div className="mt-2">
                                                <Amounts
                                                    lines={sum(
                                                        safe.balances?.length
                                                            ? safe.balances
                                                            : [
                                                                  {
                                                                      currency:
                                                                          books,
                                                                      minor: safe.balanceMinor,
                                                                  },
                                                              ],
                                                        books,
                                                    )}
                                                    large
                                                />
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {tab === 'handins' && (
                    <History
                        rows={moves}
                        empty="No hand-ins or moves yet."
                        canReverse={props.canReject}
                    />
                )}

                {tab === 'payouts' && (
                    <>
                        {(props.canTransfer || props.canAdjust) && (
                            <div className="flex flex-wrap items-center gap-2 border-b bg-slate-50 px-4 py-3">
                                {props.canTransfer && (
                                    <Button
                                        size="sm"
                                        disabled={!withApprovers}
                                        onClick={() =>
                                            setDialog({ kind: 'payout' })
                                        }
                                    >
                                        <Receipt
                                            className="size-3.5"
                                            aria-hidden
                                        />
                                        Pay cash out
                                    </Button>
                                )}
                                {props.canAdjust && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={!withApprovers}
                                        onClick={() =>
                                            setDialog({ kind: 'adjust' })
                                        }
                                    >
                                        <Scale
                                            className="size-3.5"
                                            aria-hidden
                                        />
                                        Adjust the drawer
                                    </Button>
                                )}
                                <p className="text-xs text-muted-foreground">
                                    {withApprovers
                                        ? 'Nothing moves until the person you name approves it.'
                                        : shift
                                          ? 'Nobody else here can approve, so payouts and adjustments are off.'
                                          : 'Open a shift first.'}
                                </p>
                            </div>
                        )}
                        <History
                            rows={payouts}
                            empty="No payouts or adjustments yet."
                            canReverse={props.canReject}
                        />
                    </>
                )}

                {tab === 'deposits' &&
                    (deposits.length === 0 ? (
                        <p className="p-4 text-sm text-muted-foreground">
                            No bank deposits yet.
                        </p>
                    ) : (
                        <ul className="divide-y">
                            {deposits.map((row) => (
                                <DepositLine
                                    key={row.id}
                                    row={row}
                                    actions={
                                        row.status === 'confirmed' &&
                                        props.canDepositConfirm ? (
                                            <ReverseForm
                                                action={`/petrol/cash/deposits/${row.id}/reopen`}
                                                label="Undo confirmation"
                                            />
                                        ) : undefined
                                    }
                                />
                            ))}
                        </ul>
                    ))}

                {tab === 'movements' &&
                    (props.movements.length === 0 ? (
                        <p className="p-4 text-sm text-muted-foreground">
                            No drawer movements yet.
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b bg-slate-50 text-xs tracking-wide text-slate-600 uppercase">
                                    <tr>
                                        <th className="px-4 py-2.5 font-semibold">
                                            When
                                        </th>
                                        <th className="px-4 py-2.5 font-semibold">
                                            What
                                        </th>
                                        <th className="px-4 py-2.5 text-right font-semibold">
                                            Amount
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {props.movements.map((row) => (
                                        <tr key={row.id}>
                                            <td className="px-4 py-2.5 text-xs whitespace-nowrap text-muted-foreground tabular-nums">
                                                {row.at
                                                    ? new Date(
                                                          row.at,
                                                      ).toLocaleString([], {
                                                          day: '2-digit',
                                                          month: 'short',
                                                          hour: '2-digit',
                                                          minute: '2-digit',
                                                      })
                                                    : ''}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <span className="capitalize">
                                                    {human(row.kind)}
                                                </span>
                                                {row.notes && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {row.notes}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-4 py-2.5 text-right font-medium tabular-nums">
                                                {formatMoney(
                                                    row.amountMinor,
                                                    row.currency,
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ))}
            </Panel>

            <CashDialogs dialog={dialog} onClose={close} props={props} />
        </>
    );
}

function TransferLine({
    row,
    actions,
}: {
    row: Transfer;
    actions?: ReactNode;
}) {
    const kind = lookup(KIND, row.kind, {
        label: human(row.kind),
        icon: Coins,
    });
    const status = lookup(TRANSFER_STATUS, row.status, {
        label: row.status,
        tone: 'neutral' as Tone,
    });
    const Icon = kind.icon;
    const short =
        row.countedMinor !== null && row.countedMinor !== row.declaredMinor;
    return (
        <li className="flex flex-wrap items-center gap-3 px-4 py-3">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-700">
                <Icon className="size-5" aria-hidden />
            </span>
            <div className="min-w-0 flex-1">
                <p className="flex flex-wrap items-center gap-2 font-medium">
                    {kind.label}
                    <span className="text-xs font-normal text-muted-foreground">
                        {row.number}
                    </span>
                </p>
                <p className="text-xs text-muted-foreground">
                    {lookup(HOLDER, row.source, human(row.source))} →{' '}
                    {lookup(HOLDER, row.destination, human(row.destination))}
                    {row.notes ? ` · ${row.notes}` : ''}
                </p>
            </div>
            <div className="text-right">
                <p className="font-semibold tabular-nums">
                    {formatMoney(row.declaredMinor, row.currency)}
                </p>
                {row.countedMinor !== null && (
                    <p
                        className={cn(
                            'text-xs tabular-nums',
                            short ? 'text-red-700' : 'text-muted-foreground',
                        )}
                    >
                        counted {formatMoney(row.countedMinor, row.currency)}
                    </p>
                )}
            </div>
            {actions ?? <Pill tone={status.tone}>{status.label}</Pill>}
        </li>
    );
}

function DepositLine({ row, actions }: { row: Deposit; actions?: ReactNode }) {
    const status = lookup(DEPOSIT_STATUS, row.status, {
        label: row.status,
        tone: 'neutral' as Tone,
    });
    return (
        <li className="flex flex-wrap items-center gap-3 px-4 py-3">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-800">
                <Landmark className="size-5" aria-hidden />
            </span>
            <div className="min-w-0 flex-1">
                <p className="flex flex-wrap items-center gap-2 font-medium">
                    {row.bankName ?? 'Bank deposit'}
                    <span className="text-xs font-normal text-muted-foreground">
                        {row.number}
                    </span>
                </p>
                <p className="text-xs text-muted-foreground">
                    Account {row.bank}
                    {row.slip ? ` · slip ${row.slip}` : ''}
                </p>
            </div>
            <div className="text-right">
                <p className="font-semibold tabular-nums">
                    {formatMoney(row.amountMinor, row.currency)}
                </p>
                {row.confirmedMinor !== null && (
                    <p
                        className={cn(
                            'text-xs tabular-nums',
                            row.confirmedMinor !== row.amountMinor
                                ? 'text-red-700'
                                : 'text-muted-foreground',
                        )}
                    >
                        bank counted{' '}
                        {formatMoney(row.confirmedMinor, row.currency)}
                    </p>
                )}
            </div>
            {actions ?? <Pill tone={status.tone}>{status.label}</Pill>}
        </li>
    );
}

/** Undo a confirmed transfer or bank confirmation, with a reason (audit 2026-12-07, G13). */
function ReverseForm({ action, label }: { action: string; label: string }) {
    return (
        <Form
            action={action}
            method="post"
            options={{ preserveScroll: true }}
            className="flex flex-wrap items-center gap-1.5"
        >
            <Input
                name="reason"
                required
                placeholder="Why"
                aria-label="Reason"
                className="h-8 w-40"
            />
            <Button type="submit" size="sm" variant="outline">
                {label}
            </Button>
        </Form>
    );
}

function History({
    rows,
    empty,
    canReverse = false,
}: {
    rows: Transfer[];
    empty: string;
    canReverse?: boolean;
}) {
    return rows.length === 0 ? (
        <p className="p-4 text-sm text-muted-foreground">{empty}</p>
    ) : (
        <ul className="divide-y">
            {rows.map((row) => (
                <TransferLine
                    key={row.id}
                    row={row}
                    actions={
                        canReverse &&
                        (row.status === 'confirmed' ||
                            row.status === 'disputed') &&
                        row.kind !== 'adjustment' ? (
                            <ReverseForm
                                action={`/petrol/cash/transfers/${row.id}/reverse`}
                                label="Reverse"
                            />
                        ) : undefined
                    }
                />
            ))}
        </ul>
    );
}

/** Every cash form, one dialog each. */
function CashDialogs({
    dialog,
    onClose,
    props,
}: {
    dialog: Dialog | null;
    onClose: () => void;
    props: Props;
}) {
    const { shift, attendants, safes, approvers, currencies } = props;
    const books = props.currency;
    const is = (kind: Dialog['kind']) => dialog?.kind === kind;
    const onOpenChange = (next: boolean) => !next && onClose();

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

    const amount = (error?: string, id = 'amount', name = 'amount') => (
        <Field id={id} label="Amount" error={error}>
            <Input id={id} name={name} inputMode="decimal" required />
        </Field>
    );
    const currency = (id: string) => (
        <Field id={id} label="Currency">
            <CurrencySelect
                id={id}
                currencies={currencies}
                defaultValue={books}
            />
        </Field>
    );
    const safeSelect = (id: string, name: string, label: string) => (
        <Field id={id} label={label}>
            <select id={id} name={name} required className={SELECT}>
                {safes.map((safe) => (
                    <option key={safe.id} value={safe.id}>
                        {safe.name} ({safe.code})
                    </option>
                ))}
            </select>
        </Field>
    );
    const approver = (id: string) => (
        <Field
            id={id}
            label="Who approves"
            hint="Nothing moves until they approve."
        >
            <select id={id} name="approver_id" required className={SELECT}>
                {approvers.map((person) => (
                    <option key={person.id} value={person.id}>
                        {person.name}
                    </option>
                ))}
            </select>
        </Field>
    );

    const simple = (
        kind: Dialog['kind'],
        config: {
            title: string;
            icon: LucideIcon;
            description?: ReactNode;
            action: string | { action: string; method: 'post' };
            submit: string;
            width?: 'md' | 'lg' | 'xl';
            tone?: 'danger';
            body: (errors: Record<string, string | undefined>) => ReactNode;
        },
    ) => (
        <AppDialog
            open={is(kind)}
            onOpenChange={onOpenChange}
            icon={config.icon}
            tone={config.tone}
            title={config.title}
            description={config.description}
            maxWidth={config.width ?? 'lg'}
        >
            {is(kind) && (
                <Form
                    {...(typeof config.action === 'string'
                        ? { action: config.action, method: 'post' as const }
                        : config.action)}
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    className="grid gap-4 sm:grid-cols-2"
                >
                    {({ errors, processing }) => (
                        <>
                            {config.body(errors)}
                            {footer(
                                config.submit,
                                processing,
                                config.tone === 'danger',
                            )}
                        </>
                    )}
                </Form>
            )}
        </AppDialog>
    );

    const transfer = dialog && 'transfer' in dialog ? dialog.transfer : null;
    const deposit = dialog && 'deposit' in dialog ? dialog.deposit : null;

    return (
        <>
            {simple('remit', {
                title: 'Record a hand-in',
                icon: HandCoins,
                description:
                    'An attendant hands cash to the cashier on duty. It waits on the cash desk until the cashier counts it.',
                action: '/petrol/cash/remittances',
                submit: 'Record hand-in',
                body: (errors) => (
                    <>
                        <Field
                            id="attendant_id"
                            label="Attendant"
                            error={errors.attendant_id}
                            className="sm:col-span-2"
                        >
                            <select
                                id="attendant_id"
                                name="attendant_id"
                                required
                                className={SELECT}
                            >
                                {attendants.map((row) => (
                                    <option key={row.id} value={row.id}>
                                        {row.name}
                                    </option>
                                ))}
                            </select>
                        </Field>
                        {/* No cashier_id: the station gives it to the cashier on duty. */}
                        {amount(errors.amount, 'remit_amount')}
                        {currency('remit_currency')}
                        <label className="flex items-center gap-2 text-sm sm:col-span-2">
                            <input type="checkbox" name="settles" value="1" />
                            Foreign cash paying for fuel priced in the books
                            currency: count it toward that, at the station rate
                        </label>
                    </>
                ),
            })}

            {simple('safe', {
                title: 'Register a safe',
                icon: Vault,
                action: '/petrol/cash/safes',
                submit: 'Register safe',
                width: 'md',
                body: (errors) => (
                    <>
                        <Field id="safe_name" label="Name" error={errors.name}>
                            <Input
                                id="safe_name"
                                name="name"
                                placeholder="Office safe"
                                required
                            />
                        </Field>
                        <Field id="safe_code" label="Code" error={errors.code}>
                            <Input
                                id="safe_code"
                                name="code"
                                placeholder="S1"
                                required
                            />
                        </Field>
                    </>
                ),
            })}

            {simple('toSafe', {
                title: 'Move drawer cash to a safe',
                icon: Vault,
                description: 'The safe keeper counts it before it lands.',
                action: '/petrol/cash/safes/transfer',
                submit: 'Send to the safe',
                body: (errors) => (
                    <>
                        <div className="sm:col-span-2">
                            {safeSelect('safe_id', 'safe_id', 'Safe')}
                        </div>
                        {amount(errors.amount, 'safe_amount')}
                        {currency('safe_currency')}
                    </>
                ),
            })}

            {simple('between', {
                title: 'Move cash between safes',
                icon: ArrowDownUp,
                action: '/petrol/cash/safes/move',
                submit: 'Send',
                body: (errors) => (
                    <>
                        {safeSelect('source_safe_id', 'source_safe_id', 'From')}
                        {safeSelect(
                            'destination_safe_id',
                            'destination_safe_id',
                            'To',
                        )}
                        {amount(errors.amount, 'between_amount')}
                        {currency('between_currency')}
                    </>
                ),
            })}

            {simple('deposit', {
                title: 'Prepare a bank deposit',
                icon: Landmark,
                description:
                    'The cash leaves the safe when it is taken to the bank, and is banked when the bank confirms.',
                action: '/petrol/cash/deposits',
                submit: 'Prepare deposit',
                width: 'xl',
                body: (errors) => (
                    <>
                        {safeSelect('deposit_safe_id', 'safe_id', 'From safe')}
                        <Field
                            id="bank_name"
                            label="Bank"
                            error={errors.bank_name}
                        >
                            <Input id="bank_name" name="bank_name" />
                        </Field>
                        <Field
                            id="bank_reference"
                            label="Account reference"
                            error={errors.bank_reference}
                        >
                            <Input
                                id="bank_reference"
                                name="bank_reference"
                                required
                            />
                        </Field>
                        <Field
                            id="deposit_on"
                            label="Date"
                            error={errors.deposit_on}
                        >
                            <Input
                                id="deposit_on"
                                name="deposit_on"
                                type="date"
                                defaultValue={new Date()
                                    .toISOString()
                                    .slice(0, 10)}
                                required
                            />
                        </Field>
                        {amount(errors.amount, 'deposit_amount')}
                        {currency('deposit_currency')}
                        <Field
                            id="slip_reference"
                            label="Slip reference"
                            error={errors.slip_reference}
                            className="sm:col-span-2"
                        >
                            <Input id="slip_reference" name="slip_reference" />
                        </Field>
                    </>
                ),
            })}

            {simple('payout', {
                title: 'Pay cash out',
                icon: Receipt,
                description:
                    'The cash stays where it is until the approver approves; approval pays it once.',
                action: '/petrol/cash/payouts',
                submit: 'Submit payout',
                width: 'xl',
                body: (errors) => (
                    <>
                        <Field
                            id="payout_source"
                            label="Paid from"
                            error={errors.safe_id}
                        >
                            <select
                                id="payout_source"
                                name="safe_id"
                                className={SELECT}
                            >
                                <option value="">Cashier drawer</option>
                                {safes.map((safe) => (
                                    <option key={safe.id} value={safe.id}>
                                        Safe {safe.name} ({safe.code})
                                    </option>
                                ))}
                            </select>
                        </Field>
                        {approver('payout_approver')}
                        <Field
                            id="category"
                            label="Reason"
                            error={errors.category}
                        >
                            <select
                                id="category"
                                name="category"
                                required
                                className={SELECT}
                            >
                                <option>Station expense</option>
                                <option>Wages</option>
                                <option>Customer refund</option>
                                <option>Other</option>
                            </select>
                        </Field>
                        <Field id="payee" label="Paid to" error={errors.payee}>
                            <Input id="payee" name="payee" required />
                        </Field>
                        {amount(errors.amount, 'payout_amount')}
                        {currency('payout_currency')}
                        <Field
                            id="payout_description"
                            label="Description"
                            error={errors.description}
                        >
                            <Input id="payout_description" name="description" />
                        </Field>
                        <Field
                            id="receipt"
                            label="Receipt reference"
                            error={errors.receipt}
                        >
                            <Input id="receipt" name="receipt" />
                        </Field>
                        <Field
                            id="expense_id"
                            label="Existing expenditure"
                            hint="Leave blank unless it is already recorded as an expense."
                            error={errors.expense_id}
                            className="sm:col-span-2"
                        >
                            <Input id="expense_id" name="expense_id" />
                        </Field>
                    </>
                ),
            })}

            {simple('adjust', {
                title: 'Adjust the drawer',
                icon: Scale,
                description:
                    'The count stays on record. Approval changes the drawer once and keeps the explanation.',
                action: '/petrol/cash/adjustments',
                submit: 'Submit adjustment',
                width: 'xl',
                body: (errors) => (
                    <>
                        {approver('adjust_approver')}
                        <Field
                            id="adjust_type"
                            label="Type"
                            error={errors.type}
                        >
                            <select
                                id="adjust_type"
                                name="type"
                                required
                                className={SELECT}
                            >
                                <option value="opening float correction">
                                    Opening float correction
                                </option>
                                <option value="counting correction">
                                    Counting correction
                                </option>
                                <option value="verified shortage">
                                    Verified shortage
                                </option>
                                <option value="verified overage">
                                    Verified overage
                                </option>
                                <option value="other">Other</option>
                            </select>
                        </Field>
                        <Field
                            id="direction"
                            label="Direction"
                            error={errors.direction}
                        >
                            <select
                                id="direction"
                                name="direction"
                                required
                                className={SELECT}
                            >
                                <option value="out">Reduce the drawer</option>
                                <option value="in">Increase the drawer</option>
                            </select>
                        </Field>
                        <Field
                            id="adjust_reason"
                            label="Reason"
                            error={errors.reason}
                        >
                            <Input id="adjust_reason" name="reason" required />
                        </Field>
                        {amount(errors.amount, 'adjust_amount')}
                        {currency('adjust_currency')}
                    </>
                ),
            })}

            {simple('count', {
                title: 'Count cash',
                icon: Calculator,
                description:
                    'Records what is physically there against what the books expect.',
                action: '/petrol/cash/counts',
                submit: 'Record count',
                body: (errors) => (
                    <>
                        <Field
                            id="holder"
                            label="Who holds it"
                            error={errors.holder ?? errors.holder_type}
                            className="sm:col-span-2"
                        >
                            <select
                                id="holder"
                                name="holder"
                                required
                                className={SELECT}
                            >
                                {shift && (
                                    <option
                                        value={`cashier:${shift.cashierId ?? shift.openedBy}`}
                                    >
                                        Cashier drawer
                                    </option>
                                )}
                                {attendants.map((row) => (
                                    <option
                                        key={row.id}
                                        value={`attendant:${row.id}`}
                                    >
                                        {row.name}
                                    </option>
                                ))}
                                {safes.map((safe) => (
                                    <option
                                        key={safe.id}
                                        value={`safe:${safe.id}`}
                                    >
                                        Safe {safe.name} ({safe.code})
                                    </option>
                                ))}
                            </select>
                        </Field>
                        {amount(errors.counted, 'counted', 'counted')}
                        {currency('count_currency')}
                    </>
                ),
            })}

            {transfer &&
                simple('confirm', {
                    title:
                        transfer.kind === 'payout' ||
                        transfer.kind === 'adjustment'
                            ? `Approve ${lookup(KIND, transfer.kind, { label: 'it', icon: Coins }).label.toLowerCase()}`
                            : 'Count and accept',
                    icon: CheckCheck,
                    description: `${transfer.number} · ${formatMoney(transfer.declaredMinor, transfer.currency)} declared${transfer.notes ? ` · ${transfer.notes}` : ''}. Enter what you counted; a lower count is kept as counted short.`,
                    action: `/petrol/cash/transfers/${transfer.id}/confirm`,
                    submit: 'Accept',
                    width: 'md',
                    body: (errors) => (
                        <Field
                            id="confirm_counted"
                            label={`Counted (${transfer.currency})`}
                            error={errors.counted}
                            className="sm:col-span-2"
                        >
                            <Input
                                id="confirm_counted"
                                name="counted"
                                inputMode="decimal"
                                defaultValue={toMajor(
                                    transfer.declaredMinor,
                                    transfer.currency,
                                )}
                                required
                            />
                        </Field>
                    ),
                })}

            {transfer &&
                simple('reject', {
                    title: 'Refuse',
                    icon: X,
                    tone: 'danger',
                    description: `${transfer.number} · ${formatMoney(transfer.declaredMinor, transfer.currency)}. The cash stays with the sender.`,
                    action: `/petrol/cash/transfers/${transfer.id}/reject`,
                    submit: 'Refuse',
                    width: 'md',
                    body: (errors) => (
                        <Field
                            id="reject_notes"
                            label="Why"
                            error={errors.notes}
                            className="sm:col-span-2"
                        >
                            <Input id="reject_notes" name="notes" required />
                        </Field>
                    ),
                })}

            {deposit &&
                simple('bankConfirm', {
                    title: 'Bank confirmed',
                    icon: CheckCheck,
                    description: `${deposit.number} · ${formatMoney(deposit.amountMinor, deposit.currency)} sent.`,
                    action: `/petrol/cash/deposits/${deposit.id}/confirm`,
                    submit: 'Confirm',
                    width: 'md',
                    body: (errors) => (
                        <Field
                            id="bank_confirmed"
                            label="Amount the bank counted"
                            hint="Blank: the full amount."
                            error={errors.confirmed}
                            className="sm:col-span-2"
                        >
                            <Input
                                id="bank_confirmed"
                                name="confirmed"
                                inputMode="decimal"
                            />
                        </Field>
                    ),
                })}

            {deposit &&
                simple('bankReject', {
                    title: 'Deposit came back',
                    icon: X,
                    tone: 'danger',
                    description: `${deposit.number}. The cash goes back into the safe.`,
                    action: `/petrol/cash/deposits/${deposit.id}/reject`,
                    submit: 'Record it',
                    width: 'md',
                    body: (errors) => (
                        <Field
                            id="bank_notes"
                            label="Why"
                            error={errors.notes}
                            className="sm:col-span-2"
                        >
                            <Input id="bank_notes" name="notes" required />
                        </Field>
                    ),
                })}
        </>
    );
}
