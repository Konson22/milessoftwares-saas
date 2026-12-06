import { Form, Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge, type Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Field } from '@/components/field';
import { useMoney } from '@/lib/use-money';
import { approve, reject } from '@/routes/reversals';
import { receipt as saleReceipt, voidMethod } from '@/routes/sales';
import { pdf as saleReceiptPdf } from '@/routes/sales/receipt';

type Reversal = {
    id: string;
    type: string;
    reason: string;
    status: string;
    restoresStock: boolean;
    requestedBy: string | null;
    requestedAt: string | null;
    decidedBy: string | null;
    decisionNote: string | null;
};

type Props = {
    sale: {
        id: string;
        number: string;
        status: string;
        product: string;
        nozzle: string;
        attendant: string;
        vehiclePlate?: string | null;
        driverName?: string | null;
        litres: string;
        totalMinor: number;
        priceMinor: number;
        costMinor: number;
        voidReason: string | null;
        payments: {
            method: string;
            kind: string;
            amountMinor: number;
            reference: string | null;
        }[];
    };
    recorded: {
        soldAt: string | null;
        source: string;
        receivedAt: string | null;
        deviceTime: string | null;
        clockFlag: boolean;
    };
    reversals: Reversal[];
    canVoid: boolean;
    canDecide: boolean;
};

const TYPES: Record<string, { label: string; help: string }> = {
    not_dispensed: {
        label: 'Not dispensed',
        help: 'Recorded, but the nozzle was never used for it. Stock comes back.',
    },
    duplicate: {
        label: 'Recorded twice',
        help: 'The same fill entered twice. Stock comes back.',
    },
    fuel_returned: {
        label: 'Fuel put back in the tank',
        help: 'Dispensed, then returned to the tank. Stock comes back.',
    },
    refund: {
        label: 'Refund',
        help: 'Dispensed and the money given back. Stock stays down; the cost becomes a stock loss.',
    },
    correction: {
        label: 'Recorded wrongly',
        help: 'Dispensed, recorded with the wrong details. Stock stays down; record the right sale again.',
    },
};

const STATUS: Record<string, Tone> = {
    pending: 'warning',
    approved: 'danger',
    rejected: 'neutral',
};

export default function SaleShow({
    sale,
    recorded,
    reversals,
    canVoid,
    canDecide,
}: Props) {
    const money = useMoney();

    return (
        <>
            <Head title={sale.number} />
            <PageHeader
                title={sale.number}
                description={`${sale.litres} L ${sale.product} at ${sale.nozzle}, sold by ${sale.attendant}.`}
                actions={
                    <div className="flex gap-2">
                        <Button variant="outline" asChild>
                            <a
                                href={saleReceipt.url(sale.id)}
                                target="_blank"
                                rel="noreferrer"
                            >
                                Print receipt
                            </a>
                        </Button>
                        <Button variant="outline" asChild>
                            <a href={saleReceiptPdf.url(sale.id)}>PDF</a>
                        </Button>
                    </div>
                }
            />
            <Panel className="mb-4">
                <PanelBody className="grid gap-3 text-sm">
                    <p>
                        {money(sale.totalMinor)} · cost {money(sale.costMinor)}
                    </p>
                    <StatusBadge
                        tone={sale.status === 'posted' ? 'success' : 'danger'}
                    >
                        {sale.status === 'posted' ? 'Posted' : 'Cancelled'}
                    </StatusBadge>
                    {(sale.vehiclePlate || sale.driverName) && (
                        <p>
                            {sale.vehiclePlate && (
                                <>
                                    Vehicle <strong>{sale.vehiclePlate}</strong>
                                </>
                            )}
                            {sale.vehiclePlate && sale.driverName && ' · '}
                            {sale.driverName && <>Driver {sale.driverName}</>}
                        </p>
                    )}
                    <ul>
                        {sale.payments.map((payment, index) => (
                            <li key={`${payment.kind}-${index}`}>
                                {payment.kind}: {money(payment.amountMinor)}
                            </li>
                        ))}
                    </ul>
                    {recorded.soldAt && (
                        <p className="text-muted-foreground">
                            Sold {new Date(recorded.soldAt).toLocaleString()}
                            {recorded.source === 'offline' &&
                                recorded.receivedAt &&
                                ` · queued on a phone, reached the station ${new Date(recorded.receivedAt).toLocaleString()}`}
                            {recorded.clockFlag &&
                                ' · the phone clock was ahead, so the station time was used'}
                        </p>
                    )}
                    {sale.voidReason && <p>{sale.voidReason}</p>}
                </PanelBody>
            </Panel>

            {reversals.length > 0 && (
                <Panel className="mb-4">
                    <PanelHeader title="Cancellation requests" />
                    <PanelBody className="grid gap-3 text-sm">
                        {reversals.map((row) => (
                            <div key={row.id} className="border-b pb-3">
                                <div className="flex flex-wrap items-center gap-2">
                                    <StatusBadge
                                        tone={STATUS[row.status] ?? 'neutral'}
                                    >
                                        {row.status}
                                    </StatusBadge>
                                    <span className="font-medium">
                                        {TYPES[row.type]?.label ?? row.type}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {row.restoresStock
                                            ? 'Stock comes back'
                                            : 'Stock stays down'}
                                    </span>
                                </div>
                                <p className="mt-1">{row.reason}</p>
                                <p className="text-muted-foreground">
                                    Asked by {row.requestedBy ?? 'someone'}
                                    {row.decidedBy &&
                                        ` · decided by ${row.decidedBy}`}
                                    {row.decisionNote &&
                                        `: ${row.decisionNote}`}
                                </p>
                                {canDecide && row.status === 'pending' && (
                                    <div className="mt-2 flex flex-wrap gap-2">
                                        <Form
                                            {...approve.form(row.id)}
                                            className="flex gap-2"
                                        >
                                            <Input
                                                name="decision_note"
                                                placeholder="Note (optional)"
                                                aria-label="Approval note"
                                            />
                                            <Button type="submit">
                                                Cancel the sale
                                            </Button>
                                        </Form>
                                        <Form
                                            {...reject.form(row.id)}
                                            className="flex gap-2"
                                        >
                                            <Input
                                                name="decision_note"
                                                placeholder="Why the sale stands"
                                                aria-label="Refusal note"
                                                required
                                            />
                                            <Button
                                                type="submit"
                                                variant="outline"
                                            >
                                                Keep the sale
                                            </Button>
                                        </Form>
                                    </div>
                                )}
                            </div>
                        ))}
                        <p className="text-muted-foreground">
                            The person who asked and the person who sold cannot
                            decide.
                        </p>
                    </PanelBody>
                </Panel>
            )}

            {canVoid && (
                <Panel>
                    <PanelHeader title="Ask to cancel this sale" />
                    <PanelBody>
                        <Form
                            {...voidMethod.form(sale.id)}
                            className="grid gap-3 text-sm md:grid-cols-2"
                        >
                            <Field id="type" label="What happened to the fuel">
                                <select
                                    id="type"
                                    name="type"
                                    className="w-full rounded-md border px-3 py-2 text-sm"
                                    required
                                    defaultValue=""
                                >
                                    <option value="" disabled>
                                        Choose
                                    </option>
                                    {Object.entries(TYPES).map(
                                        ([value, type]) => (
                                            <option key={value} value={value}>
                                                {type.label}
                                            </option>
                                        ),
                                    )}
                                </select>
                            </Field>
                            <Field id="reason" label="Reason">
                                <Input id="reason" name="reason" required />
                            </Field>
                            <ul className="text-muted-foreground md:col-span-2">
                                {Object.values(TYPES).map((type) => (
                                    <li key={type.label}>
                                        <span className="font-medium text-foreground">
                                            {type.label}:
                                        </span>{' '}
                                        {type.help}
                                    </li>
                                ))}
                            </ul>
                            <p className="text-muted-foreground md:col-span-2">
                                The sale stays posted until a supervisor
                                decides. A sale paid with more than one
                                non-credit method cannot be cancelled here.
                            </p>
                            <div>
                                <Button type="submit" variant="outline">
                                    Ask to cancel
                                </Button>
                            </div>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
        </>
    );
}
