import { Form, Head } from '@inertiajs/react';
import { Percent } from 'lucide-react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
import { Field } from '@/components/field';
import { PeriodFilter } from '@/components/period-filter';
import { ReportActions } from '@/components/report-actions';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import {
    Panel,
    PanelBody,
    PanelHeader,
    PanelToolbar,
} from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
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
import { index, store, update } from '@/routes/withholding';

type Rate = {
    id: string;
    code: string;
    name: string;
    label: string;
    rate: string;
    startsOn: string | null;
    endsOn: string | null;
    active: boolean;
};

type Props = {
    rates: Rate[];
    from: string;
    to: string;
    rows: {
        paymentId: string;
        number: string;
        paidOn: string;
        supplier: string;
        rate: string;
        grossMinor: number;
        withheldMinor: number;
        netMinor: number;
    }[];
    withheldMinor: number;
    owedMinor: number;
};

/**
 * Withholding tax: the rates deducted from supplier payments, and what was
 * withheld over a period and is owed to the tax authority.
 */
export default function WithholdingPage({
    rates,
    from,
    to,
    rows,
    withheldMinor,
    owedMinor,
}: Props) {
    const can = useCan();
    const manage = can('finance.tax.manage');

    return (
        <>
            <Head title="Withholding tax" />
            <PageHeader
                title="Withholding tax"
                description="Tax deducted from supplier payments and owed to the tax authority (account 2220). Pay the authority with a payment request against that account."
            />

            <Panel className="mb-3">
                <PanelHeader
                    title="Rates"
                    description="Set by your organization with the dates each applies. A rate does not change once added: add a new code for a new rate."
                />
                {rates.length === 0 ? (
                    <EmptyState icon={Percent} title="No rates yet">
                        Add the withholding rates your organization deducts.
                    </EmptyState>
                ) : (
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Code</TableHead>
                                    <TableHead>Name</TableHead>
                                    <TableHead className="text-right">
                                        Rate
                                    </TableHead>
                                    <TableHead>From</TableHead>
                                    <TableHead>To</TableHead>
                                    <TableHead>Status</TableHead>
                                    {manage && <TableHead />}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rates.map((rate) => (
                                    <RateRow
                                        key={rate.id}
                                        rate={rate}
                                        manage={manage}
                                    />
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
                {manage && (
                    <PanelBody>
                        <Form
                            {...store.form()}
                            resetOnSuccess
                            className="flex flex-wrap items-end gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <RateFields errors={errors} />
                                    <Button disabled={processing}>
                                        Add rate
                                    </Button>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                )}
            </Panel>

            <Panel>
                <PanelToolbar>
                    <PeriodFilter form={index.form()} from={from} to={to} />
                    <ReportActions
                        route={index}
                        query={{ from, to }}
                        exports={[{ key: '1', title: 'Withheld' }]}
                    />
                </PanelToolbar>
                <PanelHeader
                    title="Withheld"
                    description={`Owed to the tax authority on ${to}:`}
                    actions={<Amount minor={owedMinor} />}
                />
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Paid</TableHead>
                                <TableHead>Payment</TableHead>
                                <TableHead>Supplier</TableHead>
                                <TableHead>Rate</TableHead>
                                <TableHead className="text-right">
                                    Gross
                                </TableHead>
                                <TableHead className="text-right">
                                    Withheld
                                </TableHead>
                                <TableHead className="text-right">
                                    Paid to supplier
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.length === 0 && (
                                <TableEmpty colSpan={7}>
                                    Nothing withheld in this period.
                                </TableEmpty>
                            )}
                            {rows.map((row) => (
                                <TableRow key={row.paymentId}>
                                    <TableCell className="tabular-nums">
                                        {row.paidOn}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {row.number}
                                    </TableCell>
                                    <TableCell>{row.supplier}</TableCell>
                                    <TableCell>{row.rate}</TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.grossMinor} />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.withheldMinor} />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.netMinor} />
                                    </TableCell>
                                </TableRow>
                            ))}
                            {rows.length > 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="font-medium"
                                    >
                                        Total withheld
                                    </TableCell>
                                    <TableCell className="text-right font-medium">
                                        <Amount minor={withheldMinor} />
                                    </TableCell>
                                    <TableCell />
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </Panel>
        </>
    );
}

function RateFields({
    errors,
    rate,
}: {
    errors: Record<string, string>;
    rate?: Rate;
}) {
    const id = rate?.id ?? 'new';

    return (
        <>
            <Field id={`code-${id}`} label="Code" error={errors.code}>
                <Input
                    id={`code-${id}`}
                    name="code"
                    required
                    maxLength={16}
                    defaultValue={rate?.code}
                    className="w-28"
                />
            </Field>
            <Field id={`name-${id}`} label="Name" error={errors.name}>
                <Input
                    id={`name-${id}`}
                    name="name"
                    required
                    maxLength={255}
                    defaultValue={rate?.name}
                />
            </Field>
            {rate === undefined && (
                <Field id="rate-new" label="Rate (%)" error={errors.rate}>
                    <Input
                        id="rate-new"
                        name="rate"
                        type="number"
                        min="0"
                        max="100"
                        step="0.01"
                        required
                        className="w-24"
                    />
                </Field>
            )}
            <Field id={`from-${id}`} label="From" error={errors.starts_on}>
                <Input
                    id={`from-${id}`}
                    name="starts_on"
                    type="date"
                    defaultValue={rate?.startsOn ?? undefined}
                />
            </Field>
            <Field id={`to-${id}`} label="To" error={errors.ends_on}>
                <Input
                    id={`to-${id}`}
                    name="ends_on"
                    type="date"
                    defaultValue={rate?.endsOn ?? undefined}
                />
            </Field>
        </>
    );
}

function RateRow({ rate, manage }: { rate: Rate; manage: boolean }) {
    const [editing, setEditing] = useState(false);

    if (editing) {
        return (
            <TableRow>
                <TableCell colSpan={7}>
                    <Form
                        {...update.form(rate.id)}
                        onSuccess={() => setEditing(false)}
                        className="flex flex-wrap items-end gap-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <RateFields errors={errors} rate={rate} />
                                <input type="hidden" name="active" value="0" />
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="active"
                                        value="1"
                                        defaultChecked={rate.active}
                                    />
                                    Active
                                </label>
                                <Button disabled={processing}>Save</Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => setEditing(false)}
                                >
                                    Cancel
                                </Button>
                            </>
                        )}
                    </Form>
                </TableCell>
            </TableRow>
        );
    }

    return (
        <TableRow>
            <TableCell className="font-mono text-xs">{rate.code}</TableCell>
            <TableCell>{rate.name}</TableCell>
            <TableCell className="text-right tabular-nums">
                {rate.rate}%
            </TableCell>
            <TableCell className="tabular-nums">
                {rate.startsOn ?? '—'}
            </TableCell>
            <TableCell className="tabular-nums">{rate.endsOn ?? '—'}</TableCell>
            <TableCell>
                {rate.active ? (
                    <StatusBadge tone="success">Active</StatusBadge>
                ) : (
                    <StatusBadge tone="neutral">Inactive</StatusBadge>
                )}
            </TableCell>
            {manage && (
                <TableCell className="text-right">
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setEditing(true)}
                    >
                        Edit
                    </Button>
                </TableCell>
            )}
        </TableRow>
    );
}
