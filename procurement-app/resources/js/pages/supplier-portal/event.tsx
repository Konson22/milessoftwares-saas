import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { ActionButton } from '@/components/actions';
import {
    Detail,
    Errors,
    SelectField,
    Status,
    TextArea,
    TextField,
} from '@/components/fields';
import { formatDateTime, quantity } from '@/lib/procurement';
import { files } from '@/routes/supplier';
import { bids, questions, quotation as submit } from '@/routes/supplier/events';
import {
    files as quotationFiles,
    withdraw,
} from '@/routes/supplier/events/quotation';

type Item = {
    id: string;
    line_no: number;
    kind: string;
    description: string;
    specification: string | null;
    quantity: string;
    unit: string | null;
};

type Props = {
    event: {
        id: string;
        number: string;
        title: string;
        description: string | null;
        method: string;
        status: string;
        round: number;
        deliveryLocation: string | null;
        requiredBy: string | null;
        quotesDueAt: string | null;
        questionsDueAt: string | null;
        sealed: boolean;
        invited: boolean;
        open: boolean;
        canAsk: boolean;
    };
    items: Item[];
    addenda: {
        number: number;
        title: string;
        body: string;
        newDueAt: string | null;
        at: string | null;
    }[];
    clarifications: {
        question: string;
        answer: string | null;
        mine: boolean;
        shared: boolean;
        answeredAt: string | null;
    }[];
    quotation: {
        id: string;
        status: string;
        revision: number;
        currency: string;
        receivedAt: string | null;
        sealed: boolean;
        total: string | null;
        files: { id: string; name: string }[];
    } | null;
    currencies: string[];
    auction: {
        status: string;
        startsAt: string;
        endsAt: string;
        decrementBp: number;
        current: string | null;
        currency: string | null;
        rank: number | null;
        bidders: number;
        best: string | null;
    } | null;
};

/**
 * One competition, as the supplier sees it (ADR-0044): the solicitation and
 * its addenda, questions and answers, its own offer (sealed offers stay
 * unreadable until the opening, even here), and the live auction.
 */
export default function SupplierEvent({
    event,
    items,
    addenda,
    clarifications,
    quotation,
    currencies,
    auction,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;

    return (
        <>
            <Head title={event.number} />
            <PageHeader
                title={`${event.number} · ${event.title}`}
                description={`${event.method}${event.round > 1 ? ` · revised offers, round ${event.round}` : ''}`}
            />
            <div className="grid gap-6">
                <Panel>
                    <PanelBody>
                        <dl className="grid gap-4 sm:grid-cols-4">
                            <Detail label="Status">
                                <Status value={event.status} />
                            </Detail>
                            <Detail label="Offers due (server time)">
                                {formatDateTime(event.quotesDueAt)}
                            </Detail>
                            <Detail label="Questions until">
                                {event.questionsDueAt
                                    ? formatDateTime(event.questionsDueAt)
                                    : 'Until offers are due'}
                            </Detail>
                            <Detail label="Delivery">
                                {[event.deliveryLocation, event.requiredBy]
                                    .filter(Boolean)
                                    .join(', by ') || '—'}
                            </Detail>
                        </dl>
                        {event.description && (
                            <p className="mt-4 text-sm whitespace-pre-line">
                                {event.description}
                            </p>
                        )}
                        {event.sealed && (
                            <p className="mt-4 text-sm text-muted-foreground">
                                Sealed: offers are stored encrypted and read by
                                nobody, you included, until the opening after
                                the deadline.
                            </p>
                        )}
                    </PanelBody>
                </Panel>

                {auction && <Auction eventId={event.id} auction={auction} />}

                {addenda.length > 0 && (
                    <Panel>
                        <PanelHeader title="Addenda" />
                        <PanelBody className="grid gap-4">
                            {addenda.map((a) => (
                                <div key={a.number} className="grid gap-1">
                                    <p className="text-sm font-medium">
                                        {a.number}. {a.title}
                                    </p>
                                    <p className="text-sm whitespace-pre-line">
                                        {a.body}
                                    </p>
                                    {a.newDueAt && (
                                        <p className="text-xs text-muted-foreground">
                                            New deadline:{' '}
                                            {formatDateTime(a.newDueAt)}
                                        </p>
                                    )}
                                </div>
                            ))}
                        </PanelBody>
                    </Panel>
                )}

                <Panel>
                    <PanelHeader title="Questions and answers" />
                    <PanelBody className="grid gap-4">
                        {clarifications.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                None yet.
                            </p>
                        )}
                        {clarifications.map((c, i) => (
                            <div key={i} className="grid gap-1 border-b pb-3">
                                <p className="text-sm font-medium">
                                    {c.question}
                                </p>
                                <p className="text-sm">
                                    {c.answer ?? 'Not answered yet.'}
                                </p>
                                {c.mine && (
                                    <p className="text-xs text-muted-foreground">
                                        Your question
                                        {c.answer && !c.shared
                                            ? ', answered to you only'
                                            : ''}
                                    </p>
                                )}
                            </div>
                        ))}
                        {event.canAsk && <Ask eventId={event.id} />}
                    </PanelBody>
                </Panel>

                {quotation && (
                    <Panel>
                        <PanelHeader
                            title="Your offer"
                            description={`Version ${quotation.revision}, received ${formatDateTime(quotation.receivedAt)}`}
                        />
                        <PanelBody className="grid gap-3">
                            <div className="flex flex-wrap items-center gap-3 text-sm">
                                <Status value={quotation.status} />
                                {quotation.sealed
                                    ? 'Sealed until the opening.'
                                    : quotation.total}
                            </div>
                            {quotation.files.length > 0 && (
                                <ul className="text-sm">
                                    {quotation.files.map((f) => (
                                        <li key={f.id}>
                                            <a
                                                href={files(f.id).url}
                                                className="hover:underline"
                                            >
                                                {f.name}
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {event.open && quotation.status === 'received' && (
                                <div className="flex flex-wrap gap-2">
                                    <FileUpload eventId={event.id} />
                                    <ActionButton
                                        url={withdraw(event.id).url}
                                        label="Withdraw offer"
                                        reason="Why do you withdraw it?"
                                        variant="outline"
                                    />
                                </div>
                            )}
                        </PanelBody>
                    </Panel>
                )}

                {event.open ? (
                    <Offer
                        eventId={event.id}
                        items={items}
                        currencies={currencies}
                        replacing={quotation !== null}
                    />
                ) : (
                    <Panel>
                        <PanelHeader title="Items" />
                        <ItemsTable items={items} />
                    </Panel>
                )}
                <Errors errors={errors} />
            </div>
        </>
    );
}

function ItemsTable({ items }: { items: Item[] }) {
    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>#</TableHead>
                    <TableHead>Item</TableHead>
                    <TableHead className="text-right">Quantity</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {items.map((i) => (
                    <TableRow key={i.id}>
                        <TableCell>{i.line_no}</TableCell>
                        <TableCell>
                            {i.description}
                            {i.specification && (
                                <p className="text-xs whitespace-pre-line text-muted-foreground">
                                    {i.specification}
                                </p>
                            )}
                        </TableCell>
                        <TableCell className="text-right tabular-nums">
                            {quantity(i.quantity)} {i.unit}
                        </TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

function Offer({
    eventId,
    items,
    currencies,
    replacing,
}: {
    eventId: string;
    items: Item[];
    currencies: string[];
    replacing: boolean;
}) {
    const form = useForm({
        currency: currencies[0] ?? '',
        reference: '',
        lines: items.map((i) => ({
            sourcing_item_id: i.id,
            unit_price: '',
            note: '',
        })),
        discount: '',
        tax: '',
        delivery: '',
        delivery_days: '',
        warranty: '',
        payment_terms: '',
        valid_until: '',
    });
    const errors = form.errors as Record<string, string>;

    return (
        <Panel>
            <PanelHeader
                title={replacing ? 'Replace your offer' : 'Make an offer'}
                description="Until the deadline you may replace it; every version is kept."
            />
            <PanelBody>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(submit(eventId).url, {
                            preserveScroll: true,
                        });
                    }}
                >
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Item</TableHead>
                                <TableHead className="text-right">
                                    Quantity
                                </TableHead>
                                <TableHead className="w-40">
                                    Unit price
                                </TableHead>
                                <TableHead>Note</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {items.map((item, index) => (
                                <TableRow key={item.id}>
                                    <TableCell>
                                        {item.description}
                                        {item.specification && (
                                            <p className="text-xs whitespace-pre-line text-muted-foreground">
                                                {item.specification}
                                            </p>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {quantity(item.quantity)} {item.unit}
                                    </TableCell>
                                    <TableCell>
                                        <Input
                                            inputMode="decimal"
                                            aria-label={`Unit price, ${item.description}`}
                                            value={
                                                form.data.lines[index]
                                                    .unit_price
                                            }
                                            aria-invalid={
                                                errors[
                                                    `lines.${item.id}.unit_price`
                                                ]
                                                    ? true
                                                    : undefined
                                            }
                                            onChange={(e) => {
                                                const lines = [
                                                    ...form.data.lines,
                                                ];
                                                lines[index] = {
                                                    ...lines[index],
                                                    unit_price: e.target.value,
                                                };
                                                form.setData('lines', lines);
                                            }}
                                        />
                                    </TableCell>
                                    <TableCell>
                                        <Input
                                            aria-label={`Note, ${item.description}`}
                                            value={form.data.lines[index].note}
                                            onChange={(e) => {
                                                const lines = [
                                                    ...form.data.lines,
                                                ];
                                                lines[index] = {
                                                    ...lines[index],
                                                    note: e.target.value,
                                                };
                                                form.setData('lines', lines);
                                            }}
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                    <div className="grid gap-3 sm:grid-cols-4">
                        <SelectField
                            label="Currency"
                            value={form.data.currency}
                            onChange={(v) => form.setData('currency', v)}
                            options={currencies.map((c) => ({
                                value: c,
                                label: c,
                            }))}
                            error={errors.currency}
                        />
                        <TextField
                            label="Discount"
                            inputMode="decimal"
                            value={form.data.discount}
                            onChange={(v) => form.setData('discount', v)}
                            error={errors.discount}
                        />
                        <TextField
                            label="Tax"
                            inputMode="decimal"
                            value={form.data.tax}
                            onChange={(v) => form.setData('tax', v)}
                        />
                        <TextField
                            label="Delivery charge"
                            inputMode="decimal"
                            value={form.data.delivery}
                            onChange={(v) => form.setData('delivery', v)}
                        />
                        <TextField
                            label="Delivery (days)"
                            inputMode="numeric"
                            value={form.data.delivery_days}
                            onChange={(v) => form.setData('delivery_days', v)}
                            error={errors.delivery_days}
                        />
                        <TextField
                            label="Valid until"
                            type="date"
                            value={form.data.valid_until}
                            onChange={(v) => form.setData('valid_until', v)}
                            error={errors.valid_until}
                        />
                        <TextField
                            label="Warranty"
                            value={form.data.warranty}
                            onChange={(v) => form.setData('warranty', v)}
                        />
                        <TextField
                            label="Your reference"
                            value={form.data.reference}
                            onChange={(v) => form.setData('reference', v)}
                        />
                    </div>
                    <TextField
                        label="Payment terms"
                        value={form.data.payment_terms}
                        onChange={(v) => form.setData('payment_terms', v)}
                    />
                    <div>
                        <Button type="submit" disabled={form.processing}>
                            {replacing ? 'Replace offer' : 'Send offer'}
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}

function Ask({ eventId }: { eventId: string }) {
    const form = useForm({ question: '' });

    return (
        <form
            className="grid gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(questions(eventId).url, {
                    preserveScroll: true,
                    onSuccess: () => form.reset(),
                });
            }}
        >
            <TextArea
                label="Ask a question (the answer may be shared with every bidder, without your name)"
                value={form.data.question}
                onChange={(v) => form.setData('question', v)}
                error={form.errors.question}
                rows={2}
            />
            <div>
                <Button
                    type="submit"
                    size="sm"
                    variant="outline"
                    disabled={
                        form.processing || form.data.question.trim() === ''
                    }
                >
                    Send question
                </Button>
            </div>
        </form>
    );
}

function FileUpload({ eventId }: { eventId: string }) {
    const form = useForm<{ file: File | null }>({ file: null });

    return (
        <form
            className="flex items-center gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(quotationFiles(eventId).url, {
                    preserveScroll: true,
                    forceFormData: true,
                    onSuccess: () => form.reset(),
                });
            }}
        >
            <input
                type="file"
                aria-label="Attach a file to your offer"
                className="text-sm"
                onChange={(e) =>
                    form.setData('file', e.target.files?.[0] ?? null)
                }
            />
            <Button
                type="submit"
                size="sm"
                variant="outline"
                disabled={form.processing || form.data.file === null}
            >
                Attach
            </Button>
        </form>
    );
}

function Auction({
    eventId,
    auction,
}: {
    eventId: string;
    auction: NonNullable<Props['auction']>;
}) {
    const form = useForm({ total: '' });
    const live = auction.status === 'running' || auction.status === 'scheduled';

    // The board refreshes while the auction is on; the server is the clock.
    useEffect(() => {
        if (!live) {
            return;
        }
        const timer = window.setInterval(
            () => router.reload({ only: ['auction', 'quotation'] }),
            10000,
        );

        return () => window.clearInterval(timer);
    }, [live]);

    return (
        <Panel>
            <PanelHeader
                title="Online auction"
                description={`Each bid at least ${(auction.decrementBp / 100).toFixed(2)}% under your last price. Bids in the last minutes extend the end.`}
            />
            <PanelBody className="grid gap-4">
                <dl className="grid gap-4 sm:grid-cols-4">
                    <Detail label="Status">
                        <Status value={auction.status} />
                    </Detail>
                    <Detail label="Ends (server time)">
                        {formatDateTime(auction.endsAt)}
                    </Detail>
                    <Detail label="Your price">
                        {auction.current
                            ? `${auction.currency} ${auction.current}`
                            : '—'}
                    </Detail>
                    <Detail label="Your rank">
                        {auction.rank
                            ? `${auction.rank} of ${auction.bidders}`
                            : '—'}
                    </Detail>
                    {auction.best && (
                        <Detail label="Best price">{auction.best}</Detail>
                    )}
                </dl>
                {auction.status === 'running' && (
                    <form
                        className="flex flex-wrap items-end gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(bids(eventId).url, {
                                preserveScroll: true,
                                onSuccess: () => form.reset(),
                            });
                        }}
                    >
                        <TextField
                            label={`New total (${auction.currency})`}
                            inputMode="decimal"
                            value={form.data.total}
                            onChange={(v) => form.setData('total', v)}
                            error={form.errors.total}
                        />
                        <Button type="submit" disabled={form.processing}>
                            Bid
                        </Button>
                    </form>
                )}
            </PanelBody>
        </Panel>
    );
}
