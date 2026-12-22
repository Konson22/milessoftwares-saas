import { Form, Head, Link } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import {
    Panel,
    PanelBody,
    PanelHeader,
    PanelToolbar,
} from '@miles/ui/components/panel';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Amount } from '@/components/amount';
import { PeriodFilter } from '@/components/period-filter';
import { ReportActions } from '@/components/report-actions';
import { Field, Select } from '@/components/field';
import { blocking, destroy, store } from '@/routes/grants/eligibility';
import { report, show } from '@/routes/grants';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import type { GrantRow } from './index';

type Props = {
    grant: Pick<GrantRow, 'id' | 'code' | 'title' | 'donor'> & {
        blockIneligible: boolean;
    };
    from: string;
    to: string;
    books: string;
    rows: {
        code: string;
        name: string;
        periodMinor: number;
        toDateMinor: number;
        periodInGrantMinor: number | null;
        toDateInGrantMinor: number | null;
    }[];
    position: Pick<
        GrantRow,
        'currency' | 'rate' | 'agreementMinor' | 'remainingMinor' | 'inGrant'
    >;
    periodMinor: number;
    toDateMinor: number;
    periodInGrantMinor: number | null;
    toDateInGrantMinor: number | null;
    receivedInPeriodMinor: number;
    receivedInPeriodInGrantMinor: number | null;
    /** Spending charged to the grant with no document attached. */
    unsupported: {
        journalId: string;
        number: string;
        date: string;
        memo: string;
        account: string;
        amountMinor: number;
    }[];
    ineligible: {
        journalId: string;
        number: string;
        date: string;
        memo: string | null;
        account: string;
        amountMinor: number;
        reasons: string[];
    }[];
    rules: {
        id: string;
        kind: 'account' | 'max_line' | 'document_over';
        account: string | null;
        amountMinor: number | null;
        note: string | null;
    }[];
    expenseAccounts: { id: string; label: string }[];
    canManage: boolean;
};

/**
 * The donor's financial report: spending tagged with the grant by expense
 * account, for the period and to its end, in the books' currency and (for a
 * grant in another currency) in the grant's at its rate.
 */
export default function GrantReport({
    grant,
    from,
    to,
    books,
    rows,
    position,
    periodMinor,
    toDateMinor,
    periodInGrantMinor,
    toDateInGrantMinor,
    receivedInPeriodMinor,
    receivedInPeriodInGrantMinor,
    unsupported,
    ineligible,
    rules,
    expenseAccounts,
    canManage,
}: Props) {
    const currency = position.currency;
    const inGrant = currency !== null && position.rate !== null;
    const columns = inGrant ? 5 : 3;

    return (
        <>
            <Head title={`Donor report ${grant.code}`} />
            <PageHeader
                title={`Donor report · ${grant.code}`}
                description={`${grant.title} · ${grant.donor} · ${from} to ${to}`}
                actions={
                    <Link
                        href={show(grant.id)}
                        className="text-sm text-primary hover:underline print:hidden"
                    >
                        Back to the grant
                    </Link>
                }
            />
            <Panel className="mb-3">
                <PanelToolbar>
                    <PeriodFilter
                        form={report.form(grant.id)}
                        from={from}
                        to={to}
                    />
                    <ReportActions
                        route={(options) => report(grant.id, options)}
                        query={{ from, to }}
                        exports={[{ key: '1', title: 'Spending' }]}
                    />
                </PanelToolbar>
                <PanelHeader
                    title="Spending by account"
                    description={
                        inGrant
                            ? `In ${books} as booked, and in ${currency} at the grant's rate ${position.rate} on ${to}.`
                            : `In ${books}.`
                    }
                />
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Account</TableHead>
                                <TableHead className="text-right">
                                    Period
                                </TableHead>
                                <TableHead className="text-right">
                                    To date
                                </TableHead>
                                {inGrant && (
                                    <>
                                        <TableHead className="text-right">
                                            Period ({currency})
                                        </TableHead>
                                        <TableHead className="text-right">
                                            To date ({currency})
                                        </TableHead>
                                    </>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.length === 0 ? (
                                <TableEmpty colSpan={columns}>
                                    No spending tagged with this grant.
                                </TableEmpty>
                            ) : (
                                rows.map((row) => (
                                    <TableRow key={row.code}>
                                        <TableCell>
                                            <span className="font-mono text-xs">
                                                {row.code}
                                            </span>{' '}
                                            {row.name}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={row.periodMinor}
                                                blankZero
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={row.toDateMinor} />
                                        </TableCell>
                                        {inGrant && (
                                            <>
                                                <TableCell className="text-right">
                                                    <Amount
                                                        minor={
                                                            row.periodInGrantMinor ??
                                                            0
                                                        }
                                                        currency={currency}
                                                        blankZero
                                                    />
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    <Amount
                                                        minor={
                                                            row.toDateInGrantMinor ??
                                                            0
                                                        }
                                                        currency={currency}
                                                    />
                                                </TableCell>
                                            </>
                                        )}
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                        <TableFooter>
                            <TableRow>
                                <TableCell className="font-semibold">
                                    Total spent
                                </TableCell>
                                <TableCell className="text-right font-semibold">
                                    <Amount minor={periodMinor} />
                                </TableCell>
                                <TableCell className="text-right font-semibold">
                                    <Amount minor={toDateMinor} />
                                </TableCell>
                                {inGrant && (
                                    <>
                                        <TableCell className="text-right font-semibold">
                                            <Amount
                                                minor={periodInGrantMinor ?? 0}
                                                currency={currency}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right font-semibold">
                                            <Amount
                                                minor={toDateInGrantMinor ?? 0}
                                                currency={currency}
                                            />
                                        </TableCell>
                                    </>
                                )}
                            </TableRow>
                        </TableFooter>
                    </Table>
                </div>
                <PanelBody className="grid gap-1 border-t text-sm sm:grid-cols-3">
                    <div>
                        <span className="text-muted-foreground">
                            Received in the period:{' '}
                        </span>
                        <Amount minor={receivedInPeriodMinor} />
                        {currency && receivedInPeriodInGrantMinor !== null && (
                            <>
                                {' '}
                                (
                                <Amount
                                    minor={receivedInPeriodInGrantMinor}
                                    currency={currency}
                                />
                                )
                            </>
                        )}
                    </div>
                    <div>
                        <span className="text-muted-foreground">Agreed: </span>
                        {position.inGrant && currency ? (
                            <Amount
                                minor={position.inGrant.agreementMinor}
                                currency={currency}
                            />
                        ) : (
                            <Amount minor={position.agreementMinor ?? 0} />
                        )}
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            Left to spend:{' '}
                        </span>
                        {position.inGrant && currency ? (
                            position.inGrant.remainingMinor === null ? (
                                'needs a rate'
                            ) : (
                                <Amount
                                    minor={position.inGrant.remainingMinor}
                                    currency={currency}
                                />
                            )
                        ) : (
                            <Amount minor={position.remainingMinor ?? 0} />
                        )}
                    </div>
                </PanelBody>
            </Panel>
            <Panel className="mt-3">
                <PanelHeader
                    title="Spending without a supporting document"
                    description="Lines charged to this grant whose entry, bill or payment request has no document attached. Check them before the report goes to the donor."
                />
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Entry</TableHead>
                            <TableHead>Date</TableHead>
                            <TableHead>Account</TableHead>
                            <TableHead>Description</TableHead>
                            <TableHead className="text-right">Amount</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {unsupported.length === 0 ? (
                            <TableEmpty colSpan={5}>
                                Every line in the period has a document.
                            </TableEmpty>
                        ) : (
                            unsupported.map((line) => (
                                <TableRow
                                    key={`${line.journalId}-${line.account}-${line.amountMinor}`}
                                >
                                    <TableCell className="font-mono text-xs">
                                        {line.number}
                                    </TableCell>
                                    <TableCell>{line.date}</TableCell>
                                    <TableCell>{line.account}</TableCell>
                                    <TableCell>{line.memo}</TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={line.amountMinor} />
                                    </TableCell>
                                </TableRow>
                            ))
                        )}
                    </TableBody>
                </Table>
            </Panel>
            <Panel className="mt-3">
                <PanelHeader
                    title="Donor eligibility"
                    description="Rules the donor sets on this grant's spending, and the lines in the period that break them. Spending dated outside the grant period is always flagged. Entries made by hand that break a rule can also be refused (not the document rule, and not entries coming from other apps)."
                />
                <PanelBody className="grid gap-2 text-sm">
                    {canManage && (
                        <Form
                            {...blocking.form(grant.id)}
                            className="flex items-center gap-2"
                        >
                            {({ processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="block"
                                        value={
                                            grant.blockIneligible ? '0' : '1'
                                        }
                                    />
                                    <span>
                                        {grant.blockIneligible
                                            ? 'Spending that breaks a rule is refused.'
                                            : 'Spending that breaks a rule is flagged only.'}
                                    </span>
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        size="sm"
                                        disabled={processing}
                                    >
                                        {grant.blockIneligible
                                            ? 'Flag only'
                                            : 'Refuse'}
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                    {rules.length === 0 && (
                        <p className="text-muted-foreground">No rules yet.</p>
                    )}
                    {rules.map((rule) => (
                        <div
                            key={rule.id}
                            className="flex items-center justify-between gap-2"
                        >
                            <span>
                                {rule.kind === 'account' &&
                                    `Does not fund ${rule.account}`}
                                {rule.kind === 'max_line' && (
                                    <>
                                        No single line above{' '}
                                        <Amount minor={rule.amountMinor ?? 0} />
                                    </>
                                )}
                                {rule.kind === 'document_over' && (
                                    <>
                                        A document for lines above{' '}
                                        <Amount minor={rule.amountMinor ?? 0} />
                                    </>
                                )}
                                {rule.note ? ` · ${rule.note}` : ''}
                            </span>
                            {canManage && (
                                <Form {...destroy.form(rule.id)}>
                                    {({ processing }) => (
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            size="sm"
                                            disabled={processing}
                                        >
                                            Remove
                                        </Button>
                                    )}
                                </Form>
                            )}
                        </div>
                    ))}
                    {canManage && (
                        <Form
                            {...store.form(grant.id)}
                            className="flex flex-wrap items-end gap-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <Field id="kind" label="Rule">
                                        <Select
                                            id="kind"
                                            name="kind"
                                            defaultValue="account"
                                        >
                                            <option value="account">
                                                Account not funded
                                            </option>
                                            <option value="max_line">
                                                Ceiling on one line
                                            </option>
                                            <option value="document_over">
                                                Document above an amount
                                            </option>
                                        </Select>
                                    </Field>
                                    <Field
                                        id="account_id"
                                        label="Account"
                                        error={errors.account_id}
                                    >
                                        <Select
                                            id="account_id"
                                            name="account_id"
                                        >
                                            <option value="">Not needed</option>
                                            {expenseAccounts.map((account) => (
                                                <option
                                                    key={account.id}
                                                    value={account.id}
                                                >
                                                    {account.label}
                                                </option>
                                            ))}
                                        </Select>
                                    </Field>
                                    <Field
                                        id="amount"
                                        label={`Amount (${books})`}
                                        error={errors.amount}
                                    >
                                        <Input
                                            id="amount"
                                            name="amount"
                                            inputMode="decimal"
                                        />
                                    </Field>
                                    <Field id="note" label="Note">
                                        <Input
                                            id="note"
                                            name="note"
                                            maxLength={200}
                                        />
                                    </Field>
                                    <Button type="submit" disabled={processing}>
                                        Add rule
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                </PanelBody>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Entry</TableHead>
                            <TableHead>Date</TableHead>
                            <TableHead>Account</TableHead>
                            <TableHead>Why</TableHead>
                            <TableHead className="text-right">Amount</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {ineligible.length === 0 ? (
                            <TableEmpty colSpan={5}>
                                No line in the period breaks a rule.
                            </TableEmpty>
                        ) : (
                            ineligible.map((line) => (
                                <TableRow
                                    key={`${line.journalId}-${line.account}-${line.amountMinor}`}
                                >
                                    <TableCell className="font-mono text-xs">
                                        {line.number}
                                    </TableCell>
                                    <TableCell>{line.date}</TableCell>
                                    <TableCell>{line.account}</TableCell>
                                    <TableCell>
                                        {line.reasons.join('; ')}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={line.amountMinor} />
                                    </TableCell>
                                </TableRow>
                            ))
                        )}
                    </TableBody>
                </Table>
            </Panel>
        </>
    );
}
