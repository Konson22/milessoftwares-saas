import { useForm } from '@inertiajs/react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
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
    Check,
    Detail,
    SelectField,
    Status,
    TextArea,
    TextField,
} from '@/components/fields';
import type { Option } from '@/lib/procurement';
import { formatDateTime } from '@/lib/procurement';
import { fromAward as frameworkFromAward } from '@/routes/frameworks';
import {
    auction as scheduleAuction,
    pool as setPool,
    revisedOffers,
    update,
} from '@/routes/sourcing';
import { store as publishAddendum } from '@/routes/sourcing/addenda';
import { cancel as cancelAuction } from '@/routes/sourcing/auction';
import { answer, store as askQuestion } from '@/routes/sourcing/clarifications';
import { store as joinRequisition } from '@/routes/sourcing/requisitions';

export type Rounds = {
    visibility: string;
    round: number;
    questionsDueAt: string | null;
    poolId: string | null;
    pool: string | null;
    pools: Option[];
    sensitive: boolean;
    clarifications: {
        id: string;
        supplier: string | null;
        question: string;
        answer: string | null;
        shared: boolean;
        askedAt: string | null;
        answeredAt: string | null;
    }[];
    addenda: {
        number: number;
        title: string;
        body: string;
        previousDueAt: string | null;
        newDueAt: string | null;
        at: string | null;
    }[];
    revisions: {
        supplier: string;
        revision: number;
        round: number;
        sealed: boolean;
        at: string | null;
    }[];
    joinedRequisitions: { id: string; number: string; title: string }[];
    joinable: Option[];
    auction: {
        status: string;
        startsAt: string | null;
        endsAt: string | null;
        decrementBp: number;
        extensionMinutes: number;
        shows: string;
        bids: { supplier: string; total: string; at: string }[];
    } | null;
    canAuction: boolean;
};

type EventInfo = {
    id: string;
    status: string;
    title: string;
    description: string | null;
    deliveryLocation: string | null;
    quotesDueAt: string | null;
    requiredBy: string | null;
    pricesOpen: boolean;
};

/** "2026-12-15T10:00:00+02:00" → the value a datetime-local input takes. */
function local(value: string | null): string {
    return value ? value.slice(0, 16) : '';
}

/**
 * ADR-0044 on a sourcing event: publication and pool, joined demand,
 * questions and addenda, revised offers, the reverse auction, and an
 * agreement from the award.
 */
export function SourcingRounds({
    event,
    rounds,
    offers,
    award,
    canManage,
}: {
    event: EventInfo;
    rounds: Rounds;
    offers: Option[];
    award: { id: string; status: string } | null;
    canManage: boolean;
}) {
    const draft = event.status === 'draft';

    return (
        <>
            {draft && canManage && (
                <Publication event={event} rounds={rounds} />
            )}
            {(rounds.joinedRequisitions.length > 0 || (draft && canManage)) && (
                <Joined
                    eventId={event.id}
                    rounds={rounds}
                    canManage={canManage && draft}
                />
            )}
            {!draft && (
                <Questions
                    event={event}
                    rounds={rounds}
                    canManage={canManage}
                />
            )}
            {canManage &&
                ['closed', 'evaluation'].includes(event.status) &&
                event.pricesOpen &&
                offers.length > 0 && (
                    <RevisedOffers eventId={event.id} offers={offers} />
                )}
            {rounds.revisions.length > 0 && <Revisions rounds={rounds} />}
            {(rounds.auction || rounds.canAuction) && (
                <Auction
                    eventId={event.id}
                    rounds={rounds}
                    canManage={canManage}
                />
            )}
            {canManage && award?.status === 'approved' && (
                <FrameworkFromAward awardId={award.id} />
            )}
        </>
    );
}

function Publication({ event, rounds }: { event: EventInfo; rounds: Rounds }) {
    const form = useForm({
        title: event.title,
        description: event.description ?? '',
        delivery_location: event.deliveryLocation ?? '',
        quotes_due_at: local(event.quotesDueAt),
        required_by: event.requiredBy ?? '',
        visibility: rounds.visibility,
        questions_due_at: local(rounds.questionsDueAt),
    });
    const pool = useForm({ pool_id: rounds.poolId ?? '' });

    return (
        <Panel>
            <PanelHeader
                title="Publication"
                description="Invited suppliers only, or published to every supplier that may compete (through the supplier portal)."
            />
            <PanelBody className="grid gap-4">
                <form
                    className="grid gap-3 sm:grid-cols-3 sm:items-end"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put(update(event.id).url, {
                            preserveScroll: true,
                        });
                    }}
                >
                    <SelectField
                        label="Who may offer"
                        value={form.data.visibility}
                        onChange={(v) => form.setData('visibility', v)}
                        options={[
                            { value: 'invited', label: 'Invited suppliers' },
                            {
                                value: 'open',
                                label: 'Every supplier that may compete',
                            },
                        ]}
                        error={form.errors.visibility}
                    />
                    <TextField
                        label="Questions close (optional)"
                        type="datetime-local"
                        value={form.data.questions_due_at}
                        onChange={(v) => form.setData('questions_due_at', v)}
                        error={form.errors.questions_due_at}
                    />
                    <div>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            Save
                        </Button>
                    </div>
                </form>
                {rounds.pools.length > 0 && (
                    <form
                        className="grid gap-3 sm:grid-cols-3 sm:items-end"
                        onSubmit={(e) => {
                            e.preventDefault();
                            pool.put(setPool(event.id).url, {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <SelectField
                            label="Supplier pool"
                            value={pool.data.pool_id}
                            onChange={(v) => pool.setData('pool_id', v)}
                            options={rounds.pools}
                            empty="No pool"
                            hint="Its admitted members are invited at issue, and only they."
                            error={pool.errors.pool_id}
                        />
                        <div>
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={pool.processing}
                            >
                                Use
                            </Button>
                        </div>
                    </form>
                )}
                {rounds.pools.length === 0 && rounds.pool && (
                    <p className="text-sm">Pool: {rounds.pool}</p>
                )}
            </PanelBody>
        </Panel>
    );
}

function Joined({
    eventId,
    rounds,
    canManage,
}: {
    eventId: string;
    rounds: Rounds;
    canManage: boolean;
}) {
    const form = useForm({ requisition_id: '' });

    return (
        <Panel>
            <PanelHeader
                title="Requisitions bought together"
                description="Further approved requisitions joined to this event; their lines are items here, and the method's limits apply to the combined amount."
            />
            <PanelBody className="grid gap-3">
                {rounds.joinedRequisitions.map((r) => (
                    <p key={r.id} className="text-sm">
                        {r.number} · {r.title}
                    </p>
                ))}
                {canManage && rounds.joinable.length > 0 && (
                    <form
                        className="grid gap-3 sm:grid-cols-3 sm:items-end"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(joinRequisition(eventId).url, {
                                preserveScroll: true,
                                onSuccess: () => form.reset(),
                            });
                        }}
                    >
                        <SelectField
                            label="Join a requisition"
                            value={form.data.requisition_id}
                            onChange={(v) => form.setData('requisition_id', v)}
                            options={rounds.joinable}
                            empty="Choose"
                            error={form.errors.requisition_id}
                        />
                        <div>
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={
                                    form.processing ||
                                    form.data.requisition_id === ''
                                }
                            >
                                Join
                            </Button>
                        </div>
                    </form>
                )}
            </PanelBody>
        </Panel>
    );
}

function Questions({
    event,
    rounds,
    canManage,
}: {
    event: EventInfo;
    rounds: Rounds;
    canManage: boolean;
}) {
    const ask = useForm({ question: '' });
    const addendum = useForm({ title: '', body: '', new_due_at: '' });
    const open = event.status === 'issued';
    if (
        !open &&
        rounds.clarifications.length === 0 &&
        rounds.addenda.length === 0
    ) {
        return null;
    }

    return (
        <Panel>
            <PanelHeader
                title="Questions, answers and addenda"
                description={`Everything in writing; a shared answer reaches every invited supplier without naming who asked.${rounds.questionsDueAt ? ` Questions close ${formatDateTime(rounds.questionsDueAt)}.` : ''}`}
            />
            <PanelBody className="grid gap-4">
                {rounds.clarifications.map((c) => (
                    <div key={c.id} className="grid gap-1 border-b pb-3">
                        <p className="text-sm font-medium">{c.question}</p>
                        <p className="text-xs text-muted-foreground">
                            {c.supplier ?? 'The organization'} ·{' '}
                            {formatDateTime(c.askedAt)}
                        </p>
                        {c.answer ? (
                            <p className="text-sm">
                                {c.answer}
                                <span className="ml-2 text-xs text-muted-foreground">
                                    {c.shared
                                        ? 'shared with every bidder'
                                        : 'to the asker only'}
                                </span>
                            </p>
                        ) : (
                            canManage && (
                                <Answer
                                    eventId={event.id}
                                    id={c.id}
                                    fromSupplier={c.supplier !== null}
                                />
                            )
                        )}
                    </div>
                ))}
                {rounds.addenda.map((a) => (
                    <div key={a.number} className="grid gap-1 border-b pb-3">
                        <p className="text-sm font-medium">
                            Addendum {a.number}: {a.title}
                        </p>
                        <p className="text-sm whitespace-pre-line">{a.body}</p>
                        {a.newDueAt && (
                            <p className="text-xs text-muted-foreground">
                                Deadline moved from{' '}
                                {formatDateTime(a.previousDueAt)} to{' '}
                                {formatDateTime(a.newDueAt)}
                            </p>
                        )}
                    </div>
                ))}
                {open && canManage && (
                    <div className="grid gap-4 lg:grid-cols-2">
                        <form
                            className="grid gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                ask.post(askQuestion(event.id).url, {
                                    preserveScroll: true,
                                    onSuccess: () => ask.reset(),
                                });
                            }}
                        >
                            <TextArea
                                label="Clarify of your own accord (then answer it to publish)"
                                value={ask.data.question}
                                onChange={(v) => ask.setData('question', v)}
                                error={ask.errors.question}
                                rows={2}
                            />
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="outline"
                                    disabled={ask.processing}
                                >
                                    Add
                                </Button>
                            </div>
                        </form>
                        <form
                            className="grid gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                addendum.post(publishAddendum(event.id).url, {
                                    preserveScroll: true,
                                    onSuccess: () => addendum.reset(),
                                });
                            }}
                        >
                            <TextField
                                label="Addendum title"
                                value={addendum.data.title}
                                onChange={(v) => addendum.setData('title', v)}
                                error={addendum.errors.title}
                            />
                            <TextArea
                                label="What changes"
                                value={addendum.data.body}
                                onChange={(v) => addendum.setData('body', v)}
                                error={addendum.errors.body}
                                rows={2}
                            />
                            <TextField
                                label="New deadline (optional)"
                                type="datetime-local"
                                value={addendum.data.new_due_at}
                                onChange={(v) =>
                                    addendum.setData('new_due_at', v)
                                }
                                error={addendum.errors.new_due_at}
                            />
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={addendum.processing}
                                >
                                    Publish addendum
                                </Button>
                            </div>
                        </form>
                    </div>
                )}
            </PanelBody>
        </Panel>
    );
}

function Answer({
    eventId,
    id,
    fromSupplier,
}: {
    eventId: string;
    id: string;
    fromSupplier: boolean;
}) {
    const form = useForm({ answer: '', shared: true });

    return (
        <form
            className="grid gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(answer([eventId, id]).url, { preserveScroll: true });
            }}
        >
            <TextArea
                label="Answer"
                value={form.data.answer}
                onChange={(v) => form.setData('answer', v)}
                error={form.errors.answer}
                rows={2}
            />
            {fromSupplier && (
                <Check
                    label="Share with every bidder (recommended: same information for all)"
                    checked={form.data.shared}
                    onChange={(v) => form.setData('shared', v)}
                />
            )}
            <div>
                <Button type="submit" size="sm" disabled={form.processing}>
                    Send answer
                </Button>
            </div>
        </form>
    );
}

function RevisedOffers({
    eventId,
    offers,
}: {
    eventId: string;
    offers: Option[];
}) {
    const form = useForm({
        supplier_ids: [] as string[],
        quotes_due_at: '',
        reason: '',
    });

    return (
        <Panel>
            <PanelHeader
                title="Ask for revised offers"
                description="A new round for the bidders you choose, with a new deadline. Their earlier offers are kept."
            />
            <PanelBody>
                <form
                    className="grid gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(revisedOffers(eventId).url, {
                            preserveScroll: true,
                        });
                    }}
                >
                    <div className="grid gap-1">
                        {offers.map((o) => (
                            <Check
                                key={o.value}
                                label={o.label}
                                checked={form.data.supplier_ids.includes(
                                    o.value,
                                )}
                                onChange={(on) =>
                                    form.setData(
                                        'supplier_ids',
                                        on
                                            ? [
                                                  ...form.data.supplier_ids,
                                                  o.value,
                                              ]
                                            : form.data.supplier_ids.filter(
                                                  (id) => id !== o.value,
                                              ),
                                    )
                                }
                            />
                        ))}
                        {form.errors.supplier_ids && (
                            <p className="text-xs text-destructive">
                                {form.errors.supplier_ids}
                            </p>
                        )}
                    </div>
                    <div className="grid gap-3 sm:grid-cols-3">
                        <TextField
                            label="New deadline"
                            type="datetime-local"
                            value={form.data.quotes_due_at}
                            onChange={(v) => form.setData('quotes_due_at', v)}
                            error={form.errors.quotes_due_at}
                        />
                        <TextField
                            label="Reason"
                            value={form.data.reason}
                            onChange={(v) => form.setData('reason', v)}
                            error={form.errors.reason}
                            className="sm:col-span-2"
                        />
                    </div>
                    <div>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={
                                form.processing ||
                                form.data.supplier_ids.length === 0
                            }
                        >
                            Ask for revised offers
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}

function Revisions({ rounds }: { rounds: Rounds }) {
    return (
        <Panel>
            <PanelHeader
                title="Replaced offers"
                description="Every earlier version is kept; sealed ones stay encrypted."
            />
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Supplier</TableHead>
                        <TableHead>Version</TableHead>
                        <TableHead>Round</TableHead>
                        <TableHead>Replaced</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rounds.revisions.map((r, i) => (
                        <TableRow key={i}>
                            <TableCell>{r.supplier}</TableCell>
                            <TableCell>
                                {r.revision}
                                {r.sealed && (
                                    <span className="ml-2 text-xs text-muted-foreground">
                                        sealed
                                    </span>
                                )}
                            </TableCell>
                            <TableCell>{r.round}</TableCell>
                            <TableCell>{formatDateTime(r.at)}</TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </Panel>
    );
}

function Auction({
    eventId,
    rounds,
    canManage,
}: {
    eventId: string;
    rounds: Rounds;
    canManage: boolean;
}) {
    const form = useForm({
        starts_at: '',
        ends_at: '',
        decrement_bp: '50',
        extension_minutes: '2',
        shows: 'rank',
    });
    const auction = rounds.auction;
    const live = auction && ['scheduled', 'running'].includes(auction.status);

    return (
        <Panel>
            <PanelHeader
                title="Reverse auction"
                description="Price-only bidding among the compliant offers, after evaluation. Each supplier's final bid becomes a discount on its offer."
            />
            <PanelBody className="grid gap-4">
                {auction && (
                    <dl className="grid gap-4 sm:grid-cols-4">
                        <Detail label="Status">
                            <Status value={auction.status} />
                        </Detail>
                        <Detail label="Starts">
                            {formatDateTime(auction.startsAt)}
                        </Detail>
                        <Detail label="Ends">
                            {formatDateTime(auction.endsAt)}
                        </Detail>
                        <Detail label="Rules">
                            {(auction.decrementBp / 100).toFixed(2)}% steps, +
                            {auction.extensionMinutes} min, bidders see{' '}
                            {auction.shows === 'best'
                                ? 'rank and best price'
                                : 'their rank'}
                        </Detail>
                    </dl>
                )}
                {auction && auction.bids.length > 0 && (
                    <Table>
                        <TableBody>
                            {auction.bids.map((b, i) => (
                                <TableRow key={i}>
                                    <TableCell>{b.supplier}</TableCell>
                                    <TableCell className="tabular-nums">
                                        {b.total}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {b.at}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                {canManage && live && (
                    <div>
                        <ActionButton
                            url={cancelAuction(eventId).url}
                            label="Cancel auction"
                            reason="Why is it cancelled?"
                            variant="outline"
                        />
                    </div>
                )}
                {rounds.canAuction && (
                    <form
                        className="grid gap-3 sm:grid-cols-6 sm:items-end"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(scheduleAuction(eventId).url, {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <TextField
                            label="Starts"
                            type="datetime-local"
                            value={form.data.starts_at}
                            onChange={(v) => form.setData('starts_at', v)}
                            error={form.errors.starts_at}
                        />
                        <TextField
                            label="Ends"
                            type="datetime-local"
                            value={form.data.ends_at}
                            onChange={(v) => form.setData('ends_at', v)}
                        />
                        <TextField
                            label="Step (basis points)"
                            inputMode="numeric"
                            value={form.data.decrement_bp}
                            onChange={(v) => form.setData('decrement_bp', v)}
                            error={form.errors.decrement_bp}
                            hint="50 = 0.5%"
                        />
                        <TextField
                            label="Extension (minutes)"
                            inputMode="numeric"
                            value={form.data.extension_minutes}
                            onChange={(v) =>
                                form.setData('extension_minutes', v)
                            }
                        />
                        <SelectField
                            label="Bidders see"
                            value={form.data.shows}
                            onChange={(v) => form.setData('shows', v)}
                            options={[
                                { value: 'rank', label: 'Their rank' },
                                { value: 'best', label: 'Rank and best price' },
                            ]}
                        />
                        <div>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={form.processing}
                            >
                                Schedule
                            </Button>
                        </div>
                        {(form.errors as Record<string, string>).auction && (
                            <p className="text-xs text-destructive sm:col-span-6">
                                {
                                    (form.errors as Record<string, string>)
                                        .auction
                                }
                            </p>
                        )}
                    </form>
                )}
                {rounds.sensitive && (
                    <p className="text-sm text-muted-foreground">
                        This category is marked sensitive: no auctions.
                    </p>
                )}
            </PanelBody>
        </Panel>
    );
}

function FrameworkFromAward({ awardId }: { awardId: string }) {
    const form = useForm({
        starts_on: '',
        ends_on: '',
        ceiling: '',
        terms: '',
    });

    return (
        <Panel>
            <PanelHeader
                title="Framework agreement from this award"
                description="Keep the awarded prices for a period, and call off orders against them."
            />
            <PanelBody>
                <form
                    className="grid gap-3 sm:grid-cols-4 sm:items-end"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(frameworkFromAward(awardId).url);
                    }}
                >
                    <TextField
                        label="Starts"
                        type="date"
                        value={form.data.starts_on}
                        onChange={(v) => form.setData('starts_on', v)}
                        error={form.errors.starts_on}
                    />
                    <TextField
                        label="Ends"
                        type="date"
                        value={form.data.ends_on}
                        onChange={(v) => form.setData('ends_on', v)}
                        error={form.errors.ends_on}
                    />
                    <TextField
                        label="Ceiling (optional)"
                        inputMode="decimal"
                        value={form.data.ceiling}
                        onChange={(v) => form.setData('ceiling', v)}
                        error={form.errors.ceiling}
                    />
                    <div>
                        <Button
                            type="submit"
                            size="sm"
                            variant="outline"
                            disabled={form.processing}
                        >
                            Draft agreement
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}
