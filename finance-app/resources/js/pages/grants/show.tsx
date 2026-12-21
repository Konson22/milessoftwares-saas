import { Form, Head, Link } from '@inertiajs/react';
import { Lock, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
import { Field, Select } from '@/components/field';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { AttachmentsPanel } from '@/components/attachments';
import type { Attachment } from '@/components/attachments';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { useCan } from '@/lib/access';
import { useAmountStep } from '@/lib/format';
import { index as layouts } from '@/routes/grants/layouts';
import { close, receive, refund, report, schedule } from '@/routes/grants';
import { show as journalRoute } from '@/routes/journals';
import { RECOGNITION, type GrantRow } from './index';

type Bank = { id: string; label: string; currency: string | null };

type Instalment = {
    id: string;
    dueOn: string;
    amountMinor: number;
    note: string | null;
    receivedMinor: number;
    status: 'received' | 'part' | 'due' | 'overdue';
};

type Props = {
    attachments: Attachment[];
    canAttach: boolean;
    grant: GrantRow & { closedAt: string | null; closeNote: string | null };
    receipts: {
        id: string;
        receivedOn: string;
        amountMinor: number;
        currency: string | null;
        currencyAmountMinor: number | null;
        rate: string | null;
        grantAmountMinor: number | null;
        reference: string | null;
        journalId: string;
    }[];
    instalments: Instalment[];
    recognitions: {
        id: string;
        asOf: string;
        amountMinor: number;
        journalId: string;
    }[];
    banks: Bank[];
    today: string;
};

const INSTALMENT: Record<Instalment['status'], { label: string; tone: Tone }> =
    {
        received: { label: 'Received', tone: 'success' },
        part: { label: 'Part received', tone: 'warning' },
        due: { label: 'Due', tone: 'neutral' },
        overdue: { label: 'Overdue', tone: 'danger' },
    };

/**
 * One grant: where it stands, the donor's schedule, money received or
 * refunded, income recognised, and closing it once settled.
 */
export default function ShowGrant({
    attachments,
    canAttach,
    grant,
    receipts,
    instalments,
    recognitions,
    banks,
    today,
}: Props) {
    const can = useCan();
    const manage = can('finance.grants.manage') && grant.closedAt === null;
    const figures: [string, number | null, string?][] = [
        ['Agreed', grant.agreementMinor],
        ['Received', grant.receivedMinor, 'Less refunds'],
        ['Spent', grant.spentMinor, 'Expenses tagged with the grant'],
        ['Earned', grant.recognisedMinor, 'Grant income recognised'],
        ['Deferred', grant.deferredMinor, 'Received, not yet earned'],
        ['Due from donor', grant.accruedMinor, 'Earned ahead of payments'],
        [
            'Unspent, restricted',
            grant.restrictedMinor,
            'Received and not yet spent',
        ],
        ['Left to spend', grant.remainingMinor, 'Agreed less spent'],
    ];

    return (
        <>
            <Head title={`Grant ${grant.code}`} />
            <PageHeader
                title={`${grant.code} · ${grant.title}`}
                description={`${grant.donor}${grant.startsOn ? ` · ${grant.startsOn}` : ''}${grant.endsOn ? ` to ${grant.endsOn}` : ''} · Income earned ${RECOGNITION[grant.recognition].toLowerCase()}`}
                badges={
                    grant.closedAt && (
                        <StatusBadge tone="neutral">Closed</StatusBadge>
                    )
                }
                actions={
                    <div className="flex gap-2">
                        <Button variant="outline" asChild>
                            <Link href={report(grant.id)}>Donor report</Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={layouts(grant.id)}>Donor layouts</Link>
                        </Button>
                    </div>
                }
            />

            {grant.closedAt && (
                <p className="mb-3 rounded-md border px-3 py-2 text-sm text-muted-foreground">
                    Closed {new Date(grant.closedAt).toLocaleDateString()}
                    {grant.closeNote && `: ${grant.closeNote}`}. Its code takes
                    no new entries.
                </p>
            )}

            <Panel className="mb-3">
                <dl className="grid grid-cols-2 gap-px bg-border sm:grid-cols-4">
                    {figures.map(([label, minor, hint]) => (
                        <div key={label} className="bg-card px-4 py-3">
                            <dt className="text-xs text-muted-foreground">
                                {label}
                            </dt>
                            <dd className="text-lg font-semibold">
                                {minor === null ? (
                                    <span className="text-muted-foreground">
                                        Needs a rate
                                    </span>
                                ) : (
                                    <Amount minor={minor} />
                                )}
                            </dd>
                            {hint && (
                                <p className="text-xs text-muted-foreground">
                                    {hint}
                                </p>
                            )}
                        </div>
                    ))}
                </dl>
                {grant.inGrant && grant.currency && (
                    <PanelBody className="border-t text-sm">
                        In {grant.currency}: agreed{' '}
                        <Amount
                            minor={grant.inGrant.agreementMinor}
                            currency={grant.currency}
                        />
                        , received{' '}
                        <Amount
                            minor={grant.inGrant.receivedMinor}
                            currency={grant.currency}
                        />
                        {grant.inGrant.spentMinor !== null && (
                            <>
                                , spent{' '}
                                <Amount
                                    minor={grant.inGrant.spentMinor}
                                    currency={grant.currency}
                                />
                            </>
                        )}
                        {grant.inGrant.remainingMinor !== null && (
                            <>
                                , left to spend{' '}
                                <Amount
                                    minor={grant.inGrant.remainingMinor}
                                    currency={grant.currency}
                                />
                            </>
                        )}
                        .{' '}
                        <span className="text-muted-foreground">
                            {grant.rate
                                ? `Grant rate ${grant.rate}: the average of money received (the day's rate until money arrives).`
                                : `No ${grant.currency} rate yet: add one under Currencies or record money received.`}
                        </span>
                    </PanelBody>
                )}
            </Panel>

            <div className="mb-3 grid gap-3 lg:grid-cols-2">
                <Panel>
                    <PanelHeader title="Money received and refunded" />
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Date</TableHead>
                                <TableHead>Reference</TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {receipts.length === 0 ? (
                                <TableEmpty colSpan={3}>
                                    Nothing received yet.
                                </TableEmpty>
                            ) : (
                                receipts.map((receipt) => (
                                    <TableRow key={receipt.id}>
                                        <TableCell>
                                            <Link
                                                href={journalRoute(
                                                    receipt.journalId,
                                                )}
                                                className="hover:underline"
                                            >
                                                {receipt.receivedOn}
                                            </Link>
                                            {receipt.amountMinor < 0 && (
                                                <div className="text-xs text-muted-foreground">
                                                    Refund
                                                </div>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-muted-foreground">
                                            {receipt.reference}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={receipt.amountMinor}
                                            />
                                            {receipt.currency &&
                                                receipt.currencyAmountMinor !==
                                                    null && (
                                                    <div className="text-xs text-muted-foreground">
                                                        <Amount
                                                            minor={
                                                                receipt.currencyAmountMinor
                                                            }
                                                            currency={
                                                                receipt.currency
                                                            }
                                                        />{' '}
                                                        at {receipt.rate}
                                                    </div>
                                                )}
                                            {grant.currency &&
                                                receipt.currency === null &&
                                                receipt.grantAmountMinor !==
                                                    null && (
                                                    <div className="text-xs text-muted-foreground">
                                                        <Amount
                                                            minor={
                                                                receipt.grantAmountMinor
                                                            }
                                                            currency={
                                                                grant.currency
                                                            }
                                                        />{' '}
                                                        at {receipt.rate}
                                                    </div>
                                                )}
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                    {manage && (
                        <PanelBody className="border-t">
                            <MoneyForm
                                grantId={grant.id}
                                grantCurrency={grant.currency}
                                banks={banks}
                                today={today}
                            />
                        </PanelBody>
                    )}
                </Panel>

                <Panel>
                    <PanelHeader
                        title="Income recognised"
                        description="Each recognition run earns what was spent since the last one."
                    />
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Up to</TableHead>
                                <TableHead className="text-right">
                                    Earned
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {recognitions.length === 0 ? (
                                <TableEmpty colSpan={2}>
                                    {grant.recognition === 'on_receipt'
                                        ? 'Earned when received: no recognition runs.'
                                        : 'No recognition run yet.'}
                                </TableEmpty>
                            ) : (
                                recognitions.map((recognition) => (
                                    <TableRow key={recognition.id}>
                                        <TableCell>
                                            <Link
                                                href={journalRoute(
                                                    recognition.journalId,
                                                )}
                                                className="hover:underline"
                                            >
                                                {recognition.asOf}
                                            </Link>
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={recognition.amountMinor}
                                            />
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                </Panel>
            </div>

            <Schedule
                grantId={grant.id}
                currency={grant.currency}
                instalments={instalments}
                manage={manage}
            />

            {manage && (
                <Panel className="mt-3">
                    <PanelHeader
                        title="Close the grant"
                        description="Once it is settled: income recognised up to today, nothing deferred or due from the donor, and unspent money refunded. Its code then takes no new entries."
                    />
                    <PanelBody>
                        <Form
                            {...close.form(grant.id)}
                            className="flex flex-wrap items-end gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <Field
                                        id="close-note"
                                        label="Note"
                                        error={errors.note ?? errors.grant}
                                        className="min-w-64 flex-1"
                                    >
                                        <Input
                                            id="close-note"
                                            name="note"
                                            required
                                            maxLength={500}
                                            placeholder="Final report accepted on…"
                                        />
                                    </Field>
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        <Lock className="size-4" aria-hidden />
                                        Close grant
                                    </Button>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            <div className="mt-3">
                <AttachmentsPanel
                    subjects="grants"
                    id={grant.id}
                    attachments={attachments}
                    canAttach={canAttach}
                />
            </div>
        </>
    );
}

/**
 * Money in from the donor, or unspent money back to them.
 */
function MoneyForm({
    grantId,
    grantCurrency,
    banks,
    today,
}: {
    grantId: string;
    grantCurrency: string | null;
    banks: Bank[];
    today: string;
}) {
    const [mode, setMode] = useState<'receive' | 'refund'>('receive');
    const [accountId, setAccountId] = useState('');
    // A grant in another currency takes money through an account in it or in the books' currency.
    const usable = grantCurrency
        ? banks.filter(
              (bank) =>
                  bank.currency === null || bank.currency === grantCurrency,
          )
        : banks;
    const currency =
        grantCurrency ?? usable.find((bank) => bank.id === accountId)?.currency;
    const step = useAmountStep(currency ?? null);

    return (
        <Form
            {...(mode === 'receive'
                ? receive.form(grantId)
                : refund.form(grantId))}
            resetOnSuccess
            className="grid gap-3 sm:grid-cols-2"
        >
            {({ processing, errors }) => (
                <>
                    <div className="flex gap-1 sm:col-span-2">
                        <Button
                            type="button"
                            size="sm"
                            variant={mode === 'receive' ? 'default' : 'outline'}
                            onClick={() => setMode('receive')}
                        >
                            Money received
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={mode === 'refund' ? 'default' : 'outline'}
                            onClick={() => setMode('refund')}
                        >
                            Refund to donor
                        </Button>
                    </div>
                    {errors.grant && (
                        <p className="text-sm text-destructive sm:col-span-2">
                            {errors.grant}
                        </p>
                    )}
                    <Field
                        id="received_on"
                        label={mode === 'receive' ? 'Received on' : 'Paid on'}
                        error={errors.received_on}
                    >
                        <Input
                            id="received_on"
                            name="received_on"
                            type="date"
                            defaultValue={today}
                            required
                        />
                    </Field>
                    <Field
                        id="account_id"
                        label={mode === 'receive' ? 'Into' : 'From'}
                        error={errors.account_id}
                    >
                        <Select
                            id="account_id"
                            name="account_id"
                            required
                            value={accountId}
                            onChange={(event) =>
                                setAccountId(event.target.value)
                            }
                        >
                            <option value="">Choose an account…</option>
                            {usable.map((bank) => (
                                <option key={bank.id} value={bank.id}>
                                    {bank.label}
                                    {bank.currency && ` (${bank.currency})`}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field
                        id="amount"
                        label={currency ? `Amount in ${currency}` : 'Amount'}
                        error={errors.amount}
                    >
                        <Input
                            id="amount"
                            name="amount"
                            type="number"
                            min="0"
                            step={step}
                            required
                        />
                    </Field>
                    {currency ? (
                        <Field
                            id="rate"
                            label="Rate"
                            error={errors.rate}
                            hint="Blank for the rate on the date."
                        >
                            <Input id="rate" name="rate" inputMode="decimal" />
                        </Field>
                    ) : (
                        <div />
                    )}
                    <Field
                        id="reference"
                        label="Reference"
                        error={errors.reference}
                    >
                        <Input id="reference" name="reference" maxLength={64} />
                    </Field>
                    <div className="self-end">
                        <Button type="submit" disabled={processing}>
                            {mode === 'receive'
                                ? 'Record money received'
                                : 'Record refund'}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

/**
 * The payments the donor is due to make, set against what came in.
 */
function Schedule({
    grantId,
    currency,
    instalments,
    manage,
}: {
    grantId: string;
    currency: string | null;
    instalments: Instalment[];
    manage: boolean;
}) {
    const step = useAmountStep(currency);
    const [editing, setEditing] = useState(false);
    const [rows, setRows] = useState(() =>
        instalments.map((row, index) => ({
            key: index,
            dueOn: row.dueOn,
            amount: (row.amountMinor / (step === '1' ? 1 : 100)).toFixed(
                step === '1' ? 0 : 2,
            ),
            note: row.note ?? '',
        })),
    );
    const [nextKey, setNextKey] = useState(instalments.length);

    return (
        <Panel>
            <PanelHeader
                title="Payment schedule"
                description={`What the donor is due to pay, and when${currency ? ` (in ${currency})` : ''}. Money received is set against it in date order.`}
            />
            {!editing ? (
                <>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Due</TableHead>
                                <TableHead>Note</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead className="text-right">
                                    Received
                                </TableHead>
                                <TableHead className="text-right">
                                    Amount
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {instalments.length === 0 ? (
                                <TableEmpty colSpan={5}>
                                    No schedule set.
                                </TableEmpty>
                            ) : (
                                instalments.map((row) => (
                                    <TableRow key={row.id}>
                                        <TableCell>{row.dueOn}</TableCell>
                                        <TableCell className="text-muted-foreground">
                                            {row.note}
                                        </TableCell>
                                        <TableCell>
                                            <StatusBadge
                                                tone={
                                                    INSTALMENT[row.status].tone
                                                }
                                            >
                                                {INSTALMENT[row.status].label}
                                            </StatusBadge>
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={row.receivedMinor}
                                                currency={currency}
                                                blankZero
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={row.amountMinor}
                                                currency={currency}
                                            />
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                    {manage && (
                        <PanelBody className="border-t">
                            <Button
                                variant="outline"
                                onClick={() => setEditing(true)}
                            >
                                Change schedule
                            </Button>
                        </PanelBody>
                    )}
                </>
            ) : (
                <PanelBody>
                    <Form
                        {...schedule.form(grantId)}
                        onSuccess={() => setEditing(false)}
                        className="grid gap-2"
                    >
                        {({ processing, errors }) => (
                            <>
                                {rows.map((row, index) => (
                                    <div
                                        key={row.key}
                                        className="flex flex-wrap items-end gap-2"
                                    >
                                        <Input
                                            type="date"
                                            name={`instalments[${index}][due_on]`}
                                            defaultValue={row.dueOn}
                                            required
                                            aria-label={`Instalment ${index + 1} due`}
                                            className="w-40"
                                        />
                                        <Input
                                            type="number"
                                            min="0"
                                            step={step}
                                            name={`instalments[${index}][amount]`}
                                            defaultValue={row.amount}
                                            required
                                            aria-label={`Instalment ${index + 1} amount`}
                                            className="w-36"
                                        />
                                        <Input
                                            name={`instalments[${index}][note]`}
                                            defaultValue={row.note}
                                            maxLength={200}
                                            placeholder="Note"
                                            aria-label={`Instalment ${index + 1} note`}
                                            className="min-w-48 flex-1"
                                        />
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Remove instalment ${index + 1}`}
                                            onClick={() =>
                                                setRows((current) =>
                                                    current.filter(
                                                        (other) =>
                                                            other.key !==
                                                            row.key,
                                                    ),
                                                )
                                            }
                                        >
                                            <Trash2
                                                className="size-4"
                                                aria-hidden
                                            />
                                        </Button>
                                    </div>
                                ))}
                                {Object.entries(errors)
                                    .slice(0, 1)
                                    .map(([key, message]) => (
                                        <p
                                            key={key}
                                            className="text-sm text-destructive"
                                        >
                                            {message}
                                        </p>
                                    ))}
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => {
                                            setRows((current) => [
                                                ...current,
                                                {
                                                    key: nextKey,
                                                    dueOn: '',
                                                    amount: '',
                                                    note: '',
                                                },
                                            ]);
                                            setNextKey((key) => key + 1);
                                        }}
                                    >
                                        <Plus className="size-4" aria-hidden />
                                        Add instalment
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        Save schedule
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setEditing(false)}
                                    >
                                        Cancel
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </PanelBody>
            )}
        </Panel>
    );
}
