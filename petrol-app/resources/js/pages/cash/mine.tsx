import { Form, Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import type { AttendantCashRow, HandIn } from '@/lib/attendant-cash';
import { formatMoney } from '@/lib/money';
import { remit } from '@/routes/cash';

type Props = {
    shift: { id: string; number: string } | null;
    cashier: { id: string; name: string } | null;
    me: AttendantCashRow | null;
    handIns: HandIn[];
    idempotencyKey: string;
};

/** The attendant's bag. Attendants normally use the phone; this is the same on the web. */
export default function MyCash({
    shift,
    cashier,
    me,
    handIns,
    idempotencyKey,
}: Props) {
    return (
        <>
            <Head title="My cash" />
            <PageHeader
                title="My cash"
                description={
                    shift === null
                        ? 'No shift is open.'
                        : `Shift ${shift.number}. Cashier on duty: ${cashier?.name ?? 'nobody yet'}.`
                }
            />
            {me === null ? (
                <p className="text-sm text-muted-foreground">
                    You are not on a pump on this shift.
                </p>
            ) : (
                <>
                    {me.currencies.map((line) => (
                        <Panel key={line.currency} className="mb-4">
                            <PanelHeader
                                title={`${line.currency} in your bag`}
                            />
                            <PanelBody className="grid gap-2 text-sm">
                                <p className="text-2xl font-semibold">
                                    {formatMoney(line.heldMinor, line.currency)}
                                </p>
                                <p className="text-muted-foreground">
                                    Cash sold{' '}
                                    {formatMoney(
                                        line.cashSoldMinor,
                                        line.currency,
                                    )}{' '}
                                    · handed in{' '}
                                    {formatMoney(
                                        line.handedInMinor,
                                        line.currency,
                                    )}
                                    {line.pendingMinor > 0 &&
                                        ` · waiting to be counted ${formatMoney(line.pendingMinor, line.currency)}`}
                                </p>
                                {cashier && line.toHandInMinor > 0 && (
                                    <Form
                                        {...remit.form()}
                                        className="flex gap-2"
                                    >
                                        <input
                                            type="hidden"
                                            name="currency"
                                            value={line.currency}
                                        />
                                        <input
                                            type="hidden"
                                            name="idempotency_key"
                                            value={`${idempotencyKey}`}
                                        />
                                        <Input
                                            name="amount"
                                            inputMode="decimal"
                                            defaultValue={(
                                                line.toHandInMinor / 100
                                            ).toFixed(2)}
                                            aria-label="Amount to hand in"
                                        />
                                        <Button type="submit">
                                            Hand in to {cashier.name}
                                        </Button>
                                    </Form>
                                )}
                            </PanelBody>
                        </Panel>
                    ))}
                    <Panel>
                        <PanelHeader title="Hand-ins this shift" />
                        <PanelBody className="grid gap-1 text-sm">
                            {handIns.length === 0 && (
                                <p className="text-muted-foreground">
                                    None yet.
                                </p>
                            )}
                            {handIns.map((row) => (
                                <p key={row.id}>
                                    {formatMoney(
                                        row.declaredMinor,
                                        row.currency,
                                    )}{' '}
                                    to {row.cashier ?? 'cashier'} · {row.status}
                                    {row.countedMinor !== null &&
                                        row.countedMinor !==
                                            row.declaredMinor &&
                                        ` · counted ${formatMoney(row.countedMinor, row.currency)}`}
                                    {row.recordedByCashier &&
                                        (row.acknowledged ? (
                                            ' · you confirmed it'
                                        ) : (
                                            <Form
                                                action={`/petrol/cash/transfers/${row.id}/acknowledge`}
                                                method="post"
                                                className="inline"
                                            >
                                                {' · recorded by the cashier '}
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="outline"
                                                >
                                                    That is right
                                                </Button>
                                            </Form>
                                        ))}
                                </p>
                            ))}
                        </PanelBody>
                    </Panel>
                </>
            )}
        </>
    );
}
