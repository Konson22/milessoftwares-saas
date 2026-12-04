import { Form, Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { formatMoney } from '@/lib/money';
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

const select = 'h-9 rounded-md border bg-background px-2 text-sm';

const paidFromLabel = (paidFrom: string) =>
    paidFrom === 'bank' ? 'by bank' : 'from the drawer';

const decidedLabel = (row: Decided) =>
    `${row.decidedBy ? ` · decided by ${row.decidedBy}` : ''}${row.decisionNote ? ` (${row.decisionNote})` : ''}`;

function PersonSelect({ people }: { people: Person[] }) {
    return (
        <select
            name="attendant_id"
            required
            aria-label="Person"
            className={select}
        >
            <option value="">Who</option>
            {people.map((person) => (
                <option key={person.id} value={person.id}>
                    {person.name}
                </option>
            ))}
        </select>
    );
}

function CurrencySelect({
    currencies,
    value,
    name = 'currency',
}: {
    currencies: string[];
    value: string;
    name?: string;
}) {
    return (
        <select
            name={name}
            defaultValue={value}
            aria-label="Currency"
            className={select}
        >
            {currencies.map((code) => (
                <option key={code} value={code}>
                    {code}
                </option>
            ))}
        </select>
    );
}

function PaidFrom() {
    return (
        <select name="paid_from" aria-label="Paid from" className={select}>
            <option value="drawer">From the drawer</option>
            <option value="bank">By bank</option>
        </select>
    );
}

type FormRoute = ReturnType<typeof advances.approve.form>;

/** Approve or refuse. The recorder and the person paid cannot decide. */
function Decide({
    approve,
    reject,
}: {
    approve: FormRoute;
    reject: FormRoute;
}) {
    return (
        <div className="flex flex-wrap gap-2">
            <Form {...approve}>
                <Button type="submit" size="sm">
                    Approve
                </Button>
            </Form>
            <Form {...reject} className="flex gap-2">
                <Input
                    name="decision_note"
                    placeholder="Why refused"
                    required
                    aria-label="Why refused"
                    className="h-8 w-44"
                />
                <Button type="submit" size="sm" variant="outline">
                    Refuse
                </Button>
            </Form>
        </div>
    );
}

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
    return (
        <>
            <Head title="Staff pay" />
            <PageHeader
                title="Staff pay"
                description="Pay and advances are recorded first and paid once someone else approves them. The person who recorded it and the person paid cannot approve. Advances are taken off later pay in the same currency."
            />

            <Panel className="mb-4">
                <PanelHeader title="People and pay terms" />
                <PanelBody>
                    {people.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            Nobody is placed at this station yet.
                        </p>
                    )}
                    {people.map((person) => (
                        <div
                            key={person.id}
                            className="flex flex-wrap items-center gap-3 border-b py-2"
                        >
                            <div className="w-56">
                                <p className="font-medium">{person.name}</p>
                                <p className="text-xs text-muted-foreground">
                                    {person.basis === 'none' ||
                                    person.rateMinor === null ||
                                    person.currency === null
                                        ? 'No pay terms'
                                        : `${formatMoney(person.rateMinor, person.currency)} ${person.basis === 'daily' ? 'a day' : 'a month'}`}
                                    {person.owed.map(
                                        (row) =>
                                            ` · owes ${formatMoney(row.minor, row.currency)}`,
                                    )}
                                </p>
                            </div>
                            {canApprove && (
                                <Form
                                    {...terms.form(person.id)}
                                    className="flex flex-wrap gap-2"
                                >
                                    <select
                                        name="position"
                                        defaultValue={person.position}
                                        aria-label="Position"
                                        className={select}
                                    >
                                        {positions.map((position) => (
                                            <option
                                                key={position}
                                                value={position}
                                            >
                                                {position}
                                            </option>
                                        ))}
                                    </select>
                                    <select
                                        name="pay_basis"
                                        defaultValue={person.basis}
                                        aria-label="How paid"
                                        className={select}
                                    >
                                        <option value="none">
                                            Not paid here
                                        </option>
                                        <option value="monthly">Monthly</option>
                                        <option value="daily">Daily</option>
                                    </select>
                                    <Input
                                        name="pay_rate"
                                        inputMode="decimal"
                                        placeholder="Rate"
                                        aria-label="Rate"
                                        className="w-28"
                                    />
                                    <CurrencySelect
                                        currencies={currencies}
                                        value={person.currency ?? books}
                                        name="pay_currency"
                                    />
                                    <Button type="submit" variant="outline">
                                        Save
                                    </Button>
                                </Form>
                            )}
                        </div>
                    ))}
                </PanelBody>
            </Panel>

            {canPay && people.length > 0 && (
                <div className="mb-4 grid gap-4 lg:grid-cols-2">
                    <Panel>
                        <PanelHeader title="Give an advance" />
                        <PanelBody>
                            <Form
                                {...advances.store.form()}
                                resetOnSuccess
                                className="flex flex-wrap gap-2"
                            >
                                <input
                                    type="hidden"
                                    name="idempotency_key"
                                    value={idempotencyKey}
                                />
                                <PersonSelect people={people} />
                                <Input
                                    name="amount"
                                    inputMode="decimal"
                                    placeholder="Amount"
                                    required
                                    aria-label="Amount"
                                    className="w-28"
                                />
                                <CurrencySelect
                                    currencies={currencies}
                                    value={books}
                                />
                                <PaidFrom />
                                <Input
                                    name="reason"
                                    placeholder="Reason"
                                    required
                                    aria-label="Reason"
                                    className="w-56"
                                />
                                <Button type="submit">Record advance</Button>
                            </Form>
                        </PanelBody>
                    </Panel>
                    <Panel>
                        <PanelHeader title="Prepare pay" />
                        <PanelBody>
                            <Form
                                {...payments.store.form()}
                                resetOnSuccess
                                className="flex flex-wrap gap-2"
                            >
                                <input
                                    type="hidden"
                                    name="idempotency_key"
                                    value={idempotencyKey}
                                />
                                <PersonSelect people={people} />
                                <Input
                                    type="date"
                                    name="period_from"
                                    defaultValue={period.from}
                                    required
                                    aria-label="From"
                                    className="w-40"
                                />
                                <Input
                                    type="date"
                                    name="period_to"
                                    defaultValue={period.to}
                                    required
                                    aria-label="To"
                                    className="w-40"
                                />
                                <Input
                                    name="gross"
                                    inputMode="decimal"
                                    placeholder="Gross (blank = from terms)"
                                    aria-label="Gross"
                                    className="w-52"
                                />
                                <Input
                                    name="other"
                                    inputMode="decimal"
                                    placeholder="Other deductions"
                                    aria-label="Other deductions"
                                    className="w-40"
                                />
                                <PaidFrom />
                                <Input
                                    name="note"
                                    placeholder="Note"
                                    aria-label="Note"
                                    className="w-56"
                                />
                                <Button type="submit">Prepare pay</Button>
                            </Form>
                            <p className="mt-2 text-xs text-muted-foreground">
                                Advances still owed are taken off automatically.
                            </p>
                        </PanelBody>
                    </Panel>
                </div>
            )}

            <Panel className="mb-4">
                <PanelHeader title="Pay" />
                <PanelBody>
                    {paymentRows.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No pay recorded yet.
                        </p>
                    ) : (
                        paymentRows.map((row) => (
                            <div
                                key={row.id}
                                className="flex flex-wrap items-center justify-between gap-3 border-b py-2"
                            >
                                <div>
                                    <p className="font-medium">
                                        {row.person} ·{' '}
                                        {formatMoney(
                                            row.netMinor,
                                            row.currency,
                                        )}{' '}
                                        net
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {`${row.from} to ${row.to} · ${row.days} days · gross ${formatMoney(row.grossMinor, row.currency)}`}
                                        {row.advanceMinor > 0 &&
                                            ` · advance ${formatMoney(row.advanceMinor, row.currency)}`}
                                        {row.otherMinor > 0 &&
                                            ` · other ${formatMoney(row.otherMinor, row.currency)}`}
                                        {` · ${paidFromLabel(row.paidFrom)} · by ${row.recordedBy ?? '—'}`}
                                        {decidedLabel(row)}
                                    </p>
                                </div>
                                {row.status === 'pending' &&
                                canApprove &&
                                !row.mine ? (
                                    <Decide
                                        approve={payments.approve.form(row.id)}
                                        reject={payments.reject.form(row.id)}
                                    />
                                ) : (
                                    <StatusBadge>{row.status}</StatusBadge>
                                )}
                            </div>
                        ))
                    )}
                </PanelBody>
            </Panel>

            <Panel>
                <PanelHeader title="Advances" />
                <PanelBody>
                    {advanceRows.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No advances yet.
                        </p>
                    ) : (
                        advanceRows.map((row) => (
                            <div
                                key={row.id}
                                className="flex flex-wrap items-center justify-between gap-3 border-b py-2"
                            >
                                <div>
                                    <p className="font-medium">
                                        {row.person} ·{' '}
                                        {formatMoney(
                                            row.amountMinor,
                                            row.currency,
                                        )}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {`${row.reason} · ${paidFromLabel(row.paidFrom)} · recovered ${formatMoney(row.recoveredMinor, row.currency)} · by ${row.requestedBy ?? '—'}`}
                                        {decidedLabel(row)}
                                    </p>
                                </div>
                                {row.status === 'pending' &&
                                canApprove &&
                                !row.mine ? (
                                    <Decide
                                        approve={advances.approve.form(row.id)}
                                        reject={advances.reject.form(row.id)}
                                    />
                                ) : (
                                    <StatusBadge>{row.status}</StatusBadge>
                                )}
                            </div>
                        ))
                    )}
                </PanelBody>
            </Panel>
        </>
    );
}
