import { Form, Head, Link } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import type { AttendantCashRow, HandIn } from '@/lib/attendant-cash';
import { formatMoney } from '@/lib/money';
import { confirm, records, reject } from '@/routes/cash';
import { take } from '@/routes/cash/desk';

type Props = {
    shift: { id: string; number: string } | null;
    cashier: { id: string; name: string; since: string | null } | null;
    isCashier: boolean;
    drawers: { currency: string; minor: number }[];
    attendants: AttendantCashRow[];
    waiting: HandIn[];
    counted: HandIn[];
    canCount: boolean;
    canReject: boolean;
};

const time = (iso: string | null) =>
    iso
        ? new Date(iso).toLocaleTimeString([], {
              hour: '2-digit',
              minute: '2-digit',
          })
        : '';

export default function CashDesk({
    shift,
    cashier,
    isCashier,
    drawers,
    attendants,
    waiting,
    counted,
    canCount,
    canReject,
}: Props) {
    if (shift === null) {
        return (
            <>
                <Head title="Cash desk" />
                <PageHeader
                    title="Cash desk"
                    description="No shift is open. Open a shift first. Past hand-ins are in the hand-in records."
                    actions={
                        <Button variant="outline" asChild>
                            <Link href={records.url()}>Hand-in records</Link>
                        </Button>
                    }
                />
            </>
        );
    }

    return (
        <>
            <Head title="Cash desk" />
            <PageHeader
                title="Cash desk"
                description={`Shift ${shift.number}. Attendants sell and keep the cash in their bag, hand it in here when it is full, and hand in the rest at the end of the shift. Count every hand-in: what you count is what enters the drawer.`}
                actions={
                    <Button variant="outline" asChild>
                        <Link href={records.url()}>Hand-in records</Link>
                    </Button>
                }
            />

            <Panel className="mb-4">
                <PanelBody className="flex flex-wrap items-center gap-3 text-sm">
                    <span>
                        Cashier on duty:{' '}
                        <span className="font-semibold">
                            {cashier?.name ?? 'nobody'}
                        </span>
                        {cashier?.since && ` since ${time(cashier.since)}`}
                    </span>
                    {!isCashier && canCount && (
                        <Form {...take.form()}>
                            <Button type="submit" variant="outline">
                                I am the cashier now
                            </Button>
                        </Form>
                    )}
                    <span className="ml-auto flex flex-wrap gap-4">
                        {drawers.map((row) => (
                            <span key={row.currency}>
                                Drawer {row.currency}:{' '}
                                <span className="font-semibold">
                                    {formatMoney(row.minor, row.currency)}
                                </span>
                            </span>
                        ))}
                    </span>
                </PanelBody>
            </Panel>

            <Panel className="mb-4">
                <PanelHeader
                    title={`Waiting to be counted (${waiting.length})`}
                />
                <PanelBody className="grid gap-3 text-sm">
                    {waiting.length === 0 && (
                        <p className="text-muted-foreground">
                            Nothing waiting.
                        </p>
                    )}
                    {waiting.map((row) => (
                        <div
                            key={row.id}
                            className="flex flex-wrap items-center gap-3 border-b pb-3"
                        >
                            <div className="min-w-48">
                                <p className="font-medium">{row.attendant}</p>
                                <p className="text-muted-foreground">
                                    Says{' '}
                                    {formatMoney(
                                        row.declaredMinor,
                                        row.currency,
                                    )}{' '}
                                    · {time(row.at)} · to{' '}
                                    {row.cashier ?? 'cashier'}
                                </p>
                            </div>
                            {canCount && (
                                <Form
                                    {...confirm.form(row.id)}
                                    className="flex gap-2"
                                >
                                    <Input
                                        name="counted"
                                        inputMode="decimal"
                                        placeholder={`Counted ${row.currency}`}
                                        aria-label="Counted amount"
                                        required
                                        className="w-36"
                                    />
                                    <Button type="submit">Counted</Button>
                                </Form>
                            )}
                            {canReject && (
                                <Form
                                    {...reject.form(row.id)}
                                    className="flex gap-2"
                                >
                                    <Input
                                        name="notes"
                                        placeholder="Why it is refused"
                                        aria-label="Refusal note"
                                        required
                                    />
                                    <Button type="submit" variant="outline">
                                        Refuse
                                    </Button>
                                </Form>
                            )}
                        </div>
                    ))}
                    <p className="text-muted-foreground">
                        Only the cashier the attendant handed to can count it. A
                        count below what the attendant said is kept as a
                        difference to explain, not as a finding against them.
                    </p>
                </PanelBody>
            </Panel>

            <Panel className="mb-4">
                <PanelHeader title="Attendants' bags" />
                <PanelBody className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="text-left text-muted-foreground">
                            <tr>
                                <th className="py-1 pr-3">Attendant</th>
                                <th className="py-1 pr-3">Currency</th>
                                <th className="py-1 pr-3 text-right">
                                    Cash sold
                                </th>
                                <th className="py-1 pr-3 text-right">
                                    Handed in
                                </th>
                                <th className="py-1 pr-3 text-right">
                                    Waiting
                                </th>
                                <th className="py-1 pr-3 text-right">In bag</th>
                                <th className="py-1 pr-3 text-right">
                                    Short at count
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {attendants.flatMap((row) =>
                                (row.currencies.length === 0
                                    ? [null]
                                    : row.currencies
                                ).map((line, index) => (
                                    <tr
                                        key={`${row.attendantId}-${line?.currency ?? 'none'}`}
                                        className="border-t"
                                    >
                                        <td className="py-1 pr-3">
                                            {index === 0 && (
                                                <span className="flex items-center gap-2">
                                                    {row.name}
                                                    {!row.onPump && (
                                                        <StatusBadge>
                                                            off pump
                                                        </StatusBadge>
                                                    )}
                                                </span>
                                            )}
                                        </td>
                                        {line === null ? (
                                            <td
                                                colSpan={6}
                                                className="py-1 text-muted-foreground"
                                            >
                                                No cash sales yet.
                                            </td>
                                        ) : (
                                            <>
                                                <td className="py-1 pr-3">
                                                    {line.currency}
                                                </td>
                                                <td className="py-1 pr-3 text-right">
                                                    {formatMoney(
                                                        line.cashSoldMinor,
                                                        line.currency,
                                                    )}
                                                </td>
                                                <td className="py-1 pr-3 text-right">
                                                    {formatMoney(
                                                        line.handedInMinor,
                                                        line.currency,
                                                    )}
                                                </td>
                                                <td className="py-1 pr-3 text-right">
                                                    {formatMoney(
                                                        line.pendingMinor,
                                                        line.currency,
                                                    )}
                                                </td>
                                                <td className="py-1 pr-3 text-right">
                                                    <span className="inline-flex items-center gap-2">
                                                        {formatMoney(
                                                            line.heldMinor,
                                                            line.currency,
                                                        )}
                                                        {line.overLimit && (
                                                            <StatusBadge tone="warning">
                                                                bag full
                                                            </StatusBadge>
                                                        )}
                                                    </span>
                                                </td>
                                                <td className="py-1 pr-3 text-right">
                                                    {line.shortMinor > 0
                                                        ? formatMoney(
                                                              line.shortMinor,
                                                              line.currency,
                                                          )
                                                        : '—'}
                                                </td>
                                            </>
                                        )}
                                    </tr>
                                )),
                            )}
                        </tbody>
                    </table>
                    {attendants.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            No attendant is on this shift yet.
                        </p>
                    )}
                </PanelBody>
            </Panel>

            <Panel>
                <PanelHeader title="Counted this shift" />
                <PanelBody className="grid gap-1 text-sm">
                    {counted.length === 0 && (
                        <p className="text-muted-foreground">None yet.</p>
                    )}
                    {counted.map((row) => (
                        <p key={row.id}>
                            {time(row.countedAt ?? row.at)} · {row.attendant} ·
                            said {formatMoney(row.declaredMinor, row.currency)}
                            {row.countedMinor !== null &&
                                ` · counted ${formatMoney(row.countedMinor, row.currency)}`}{' '}
                            · {row.status}
                            {row.cashier && ` · ${row.cashier}`}
                        </p>
                    ))}
                </PanelBody>
            </Panel>
        </>
    );
}
