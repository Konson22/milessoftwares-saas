import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    FileDown,
    Paperclip,
    Pencil,
    Route,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Detail, Errors, Status, TextArea } from '@/components/fields';
import type { Answer, EntryRow } from '@/lib/logbook';
import { action, fileSize, formatDateTime } from '@/lib/logbook';
import { show as attachment } from '@/routes/attachments';
import {
    correction,
    destroy,
    edit,
    pdf,
    show as entryPage,
} from '@/routes/entries';
import { decide } from '@/routes/reviews';
import { show as sheetShow } from '@/routes/sheets';
import type { EntryLocation } from '@/lib/tracks';
import {
    CalculationPanel,
    type Calculation,
} from '@/components/fuel-calculation';
import { show as trackPage } from '@/routes/tracks';
import { StopsTimeline, type StopRow } from '@/components/trip-stops';
import { SessionPanel, type Session } from '@/components/session-panel';
import { DaySummaryPanel, type DaySummary } from '@/components/day-summary';

type Props = {
    /** ADR-0032 §5: the points the trip stopped at. */
    stops: StopRow[];
    /** ADR-0032: the planned trip this entry records. */
    /** ADR-0037 A12: the record it was started from. */
    context?: { type: string; id: string; label: string } | null;
    dispatch: {
        day: string;
        time: string | null;
        destination: string | null;
        purpose: string | null;
        resource: string | null;
        status: string;
    } | null;
    entry: EntryRow & {
        version: number;
        latestVersion: number | null;
        revision: number;
        reviewedAt: string | null;
        reviewer: string | null;
        isMine: boolean;
        answers: Answer[];
        location: EntryLocation | null;
        track: string | null;
        shift?: string | null;
        activityStartedAt?: string | null;
        activityEndedAt?: string | null;
        activityEntry?: { id: string; label: string } | null;
        related?: {
            id: string;
            label: string;
            occurredAt: string;
            status: string;
        }[];
        calculation?: Calculation | null;
        day?: DaySummary | null;
        /** ADR-0037 A10. */
        session?: Session | null;
        heldBy?: string | null;
    };
    /** Who an open session may be handed to (its holder only). */
    receivers?: { value: string; label: string }[];
    /** ADR-0037 A11: corrections asked for after review. */
    corrections?: {
        id: string;
        revision: number;
        reason: string;
        by: string;
        at: string;
        correctedRevision: number | null;
    }[];
    revisions: {
        revision: number;
        version: number;
        submittedAt: string;
        submittedBy: string;
        occurredAt: string;
        answers: Answer[];
        changed: string[];
    }[];
    reviews: {
        id: string;
        revision: number;
        decision: 'reviewed' | 'returned';
        comment: string | null;
        reviewer: string;
        decidedAt: string;
    }[];
    history: { id: string; action: string; user: string | null; at: string }[];
    can: {
        edit: boolean;
        discard: boolean;
        review: boolean;
        requestCorrection?: boolean;
    };
};

export default function EntryShow({
    stops,
    dispatch,
    context = null,
    entry,
    revisions,
    reviews,
    history,
    can,
    receivers = [],
    corrections = [],
}: Props) {
    const [openRevision, setOpenRevision] = useState<number | null>(null);

    return (
        <>
            <Head title={entry.reference ?? 'Draft entry'} />
            <PageHeader
                title={`${entry.reference ?? 'Draft'} · ${entry.sheet.name}`}
                description={
                    <>
                        <Link
                            href={sheetShow(entry.sheet.id)}
                            className="hover:underline"
                        >
                            {entry.logbook} · {entry.sheet.code}
                        </Link>{' '}
                        · template version {entry.version}
                        {entry.latestVersion !== null &&
                            entry.latestVersion !== entry.version &&
                            ` (the sheet is now on version ${entry.latestVersion})`}
                    </>
                }
                badges={<Status value={entry.status} />}
                actions={
                    <>
                        {can.edit && (
                            <Button asChild>
                                <Link href={edit(entry.id)}>
                                    <Pencil />
                                    {entry.status === 'returned'
                                        ? 'Correct and resubmit'
                                        : 'Continue'}
                                </Link>
                            </Button>
                        )}
                        {entry.status !== 'draft' && (
                            <Button asChild variant="outline">
                                <a href={pdf(entry.id).url}>
                                    <FileDown /> PDF
                                </a>
                            </Button>
                        )}
                        {can.discard && (
                            <ActionButton
                                url={destroy(entry.id).url}
                                method="delete"
                                label="Discard draft"
                                variant="destructive"
                                confirm="Discard this draft and its files? This cannot be undone."
                            />
                        )}
                    </>
                }
            />

            <div className="grid gap-6 lg:grid-cols-3">
                <div className="grid content-start gap-6 lg:col-span-2">
                    {context && context.type !== 'trip' && (
                        <p className="text-sm text-muted-foreground">
                            Started from {context.label}.
                        </p>
                    )}
                    {dispatch && (
                        <div className="flex gap-3 rounded-md border border-sky-300 bg-sky-50 p-4 text-sm text-sky-900">
                            <Route className="size-5 shrink-0" />
                            <div>
                                <p className="font-medium">
                                    Planned trip: {dispatch.resource} on{' '}
                                    {dispatch.day}
                                    {dispatch.time
                                        ? ` at ${dispatch.time}`
                                        : ''}
                                </p>
                                <p className="mt-1 text-xs">
                                    {[dispatch.destination, dispatch.purpose]
                                        .filter(Boolean)
                                        .join(' · ') || 'No destination given.'}
                                </p>
                            </div>
                        </div>
                    )}
                    {entry.session && (
                        <SessionPanel
                            entryId={entry.id}
                            session={entry.session}
                            receivers={receivers}
                            numberFields={entry.answers
                                .filter((a) =>
                                    ['integer', 'decimal'].includes(a.type),
                                )
                                .map((a) => ({
                                    value: a.name,
                                    label: a.label,
                                }))}
                        />
                    )}
                    {corrections.length > 0 && (
                        <Panel>
                            <PanelHeader
                                title="Corrections"
                                description="Asked for after the entry was reviewed or finalized. Each correction is a new revision, reviewed again."
                            />
                            <PanelBody>
                                <ul className="grid gap-2 text-sm">
                                    {corrections.map((c) => (
                                        <li key={c.id}>
                                            <span className="font-medium">
                                                Revision {c.revision}
                                            </span>{' '}
                                            <span className="text-muted-foreground">
                                                · {c.by} ·{' '}
                                                {formatDateTime(c.at)}
                                            </span>
                                            <p>{c.reason}</p>
                                            <p className="text-xs text-muted-foreground">
                                                {c.correctedRevision
                                                    ? `Corrected in revision ${c.correctedRevision}.`
                                                    : 'Waiting for the correction.'}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            </PanelBody>
                        </Panel>
                    )}
                    {can.requestCorrection && (
                        <CorrectionForm entryId={entry.id} />
                    )}
                    {can.review && (
                        <ReviewForm
                            entryId={entry.id}
                            revision={entry.revision}
                        />
                    )}
                    <Panel>
                        <PanelHeader
                            title="Entry"
                            description={
                                entry.revision > 1
                                    ? `Revision ${entry.revision}: corrected after being returned.`
                                    : undefined
                            }
                        />
                        <PanelBody>
                            <dl className="mb-4 grid gap-4 border-b pb-4 sm:grid-cols-3">
                                <Detail label="Occurred">
                                    {formatDateTime(entry.occurredAt)}
                                </Detail>
                                <Detail label="Written by">
                                    {entry.creator}
                                    {entry.heldBy
                                        ? `, carried on by ${entry.heldBy}`
                                        : ''}
                                </Detail>
                                <Detail label="Submitted">
                                    {entry.submittedAt
                                        ? formatDateTime(entry.submittedAt)
                                        : 'Not yet'}
                                </Detail>
                                <Detail label="Review">
                                    {!entry.reviewRequired &&
                                    entry.status === 'finalized'
                                        ? 'Not required for this sheet'
                                        : entry.reviewer
                                          ? `Reviewed by ${entry.reviewer}, ${formatDateTime(entry.reviewedAt)}`
                                          : entry.status === 'draft'
                                            ? '—'
                                            : 'Not reviewed yet'}
                                </Detail>
                                {entry.activityEndedAt && (
                                    <Detail label="Activity">
                                        {formatDateTime(
                                            entry.activityStartedAt ??
                                                entry.occurredAt,
                                        )}{' '}
                                        to{' '}
                                        {formatDateTime(entry.activityEndedAt)}
                                    </Detail>
                                )}
                                {entry.activityEntry && (
                                    <Detail label="Part of">
                                        <Link
                                            href={entryPage(
                                                entry.activityEntry.id,
                                            )}
                                            className="text-primary hover:underline"
                                        >
                                            {entry.activityEntry.label}
                                        </Link>
                                    </Detail>
                                )}
                                {entry.shift && (
                                    <Detail label="Shift">{entry.shift}</Detail>
                                )}
                                {(entry.location || entry.track) && (
                                    <Detail label="Location">
                                        {entry.location ? (
                                            <>
                                                {entry.location.lat.toFixed(5)},{' '}
                                                {entry.location.lng.toFixed(5)}
                                                {entry.location.accuracy_m !==
                                                    null &&
                                                    ` (±${Math.round(entry.location.accuracy_m)} m)`}
                                                <span className="block text-xs text-muted-foreground">
                                                    Taken{' '}
                                                    {formatDateTime(
                                                        entry.location
                                                            .captured_at,
                                                    )}{' '}
                                                    by the{' '}
                                                    {entry.location.source ===
                                                    'browser'
                                                        ? 'browser'
                                                        : 'phone'}
                                                </span>
                                            </>
                                        ) : (
                                            'No location taken'
                                        )}
                                        {entry.track && (
                                            <Link
                                                href={trackPage(entry.track)}
                                                className="block text-xs hover:underline"
                                            >
                                                See the route it was written on
                                            </Link>
                                        )}
                                    </Detail>
                                )}
                            </dl>
                            <Answers answers={entry.answers} />
                        </PanelBody>
                    </Panel>

                    {stops.length > 0 && <StopsTimeline stops={stops} />}
                    {entry.calculation && (
                        <CalculationPanel calculation={entry.calculation} />
                    )}
                    {entry.day && <DaySummaryPanel day={entry.day} />}

                    {(entry.related?.length ?? 0) > 0 && (
                        <Panel>
                            <PanelHeader
                                title="Recorded during this activity"
                                description="Separate entries that belong to it."
                            />
                            <ul className="divide-y">
                                {entry.related!.map((r) => (
                                    <li
                                        key={r.id}
                                        className="flex items-center justify-between gap-2 px-4 py-2 text-sm"
                                    >
                                        <Link
                                            href={entryPage(r.id)}
                                            className="hover:underline"
                                        >
                                            {r.label}
                                        </Link>
                                        <span className="text-muted-foreground">
                                            {formatDateTime(r.occurredAt)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}

                    {revisions.length > 1 && (
                        <Panel>
                            <PanelHeader
                                title="Submitted revisions"
                                description="Every submission is kept exactly as it was sent."
                            />
                            <ul className="divide-y">
                                {revisions.map((r) => (
                                    <li key={r.revision} className="px-4 py-3">
                                        <button
                                            type="button"
                                            className="flex w-full items-center justify-between gap-2 text-left text-sm"
                                            aria-expanded={
                                                openRevision === r.revision
                                            }
                                            onClick={() =>
                                                setOpenRevision(
                                                    openRevision === r.revision
                                                        ? null
                                                        : r.revision,
                                                )
                                            }
                                        >
                                            <span>
                                                <strong>
                                                    Revision {r.revision}
                                                </strong>{' '}
                                                by {r.submittedBy},{' '}
                                                {formatDateTime(r.submittedAt)}
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                {r.changed.length > 0
                                                    ? `${r.changed.length} changed`
                                                    : 'first submission'}
                                            </span>
                                        </button>
                                        {openRevision === r.revision && (
                                            <div className="mt-3">
                                                <Answers
                                                    answers={r.answers}
                                                    changed={r.changed}
                                                />
                                            </div>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                </div>

                <div className="grid content-start gap-6">
                    <Panel>
                        <PanelHeader title="Reviews" />
                        <PanelBody>
                            {reviews.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {entry.reviewRequired ||
                                    entry.status === 'draft'
                                        ? 'No review decision yet.'
                                        : 'This sheet has no review step.'}
                                </p>
                            ) : (
                                <ul className="grid gap-3 text-sm">
                                    {reviews.map((r) => (
                                        <li key={r.id} className="grid gap-1">
                                            <span className="flex items-center gap-2">
                                                <Status value={r.decision} />
                                                <span className="text-xs text-muted-foreground">
                                                    revision {r.revision}
                                                </span>
                                            </span>
                                            <span>
                                                {r.reviewer},{' '}
                                                {formatDateTime(r.decidedAt)}
                                            </span>
                                            {r.comment && (
                                                <span className="whitespace-pre-line text-muted-foreground">
                                                    {r.comment}
                                                </span>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </PanelBody>
                    </Panel>
                    <Panel>
                        <PanelHeader title="History" />
                        <PanelBody>
                            <ol className="grid gap-2 text-sm">
                                {history.map((h) => (
                                    <li key={h.id}>
                                        <strong>
                                            {h.user ?? 'Miles Assets Management System'}
                                        </strong>{' '}
                                        {action(h.action)}
                                        <span className="block text-xs text-muted-foreground">
                                            {formatDateTime(h.at)}
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        </PanelBody>
                    </Panel>
                </div>
            </div>
        </>
    );
}

function Answers({
    answers,
    changed = [],
}: {
    answers: Answer[];
    changed?: string[];
}) {
    const flagged = answers.filter((a) => a.outOfRange !== null);

    return (
        <>
            {flagged.length > 0 && (
                <div
                    role="status"
                    className="mb-4 flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"
                >
                    <TriangleAlert
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden
                    />
                    <span>
                        {flagged.length === 1
                            ? '1 reading is outside its normal range.'
                            : `${flagged.length} readings are outside their normal range.`}{' '}
                        They are recorded as entered.
                    </span>
                </div>
            )}
            <dl className="grid gap-4 sm:grid-cols-2">
                {answers.map((a) =>
                    a.type === 'section' ? (
                        <div
                            key={a.name}
                            className="border-b pt-2 sm:col-span-2"
                        >
                            <h3 className="text-sm font-semibold">{a.label}</h3>
                            {a.help && (
                                <p className="text-xs text-muted-foreground">
                                    {a.help}
                                </p>
                            )}
                        </div>
                    ) : (
                        <div
                            key={a.name}
                            className={`grid gap-0.5 ${a.type === 'textarea' || a.type === 'file' || a.type === 'table' || a.type === 'checklist' ? 'sm:col-span-2' : ''}`}
                        >
                            <dt className="text-xs text-muted-foreground">
                                {a.label}
                                {changed.includes(a.name) && (
                                    <span className="ml-2 rounded bg-amber-100 px-1 text-amber-900">
                                        changed
                                    </span>
                                )}
                            </dt>
                            <dd className="text-sm whitespace-pre-line">
                                {a.table ? (
                                    <AnswerTable table={a.table} />
                                ) : a.type === 'file' ? (
                                    a.files.length === 0 ? (
                                        '—'
                                    ) : (
                                        <ul className="grid gap-1">
                                            {a.files.map((f) => (
                                                <li
                                                    key={f.id}
                                                    className="flex items-center gap-2"
                                                >
                                                    <Paperclip className="size-4 text-muted-foreground" />
                                                    <a
                                                        href={
                                                            attachment(f.id).url
                                                        }
                                                        className="hover:underline"
                                                    >
                                                        {f.name}
                                                    </a>
                                                    <span className="text-xs text-muted-foreground">
                                                        {fileSize(f.size)}
                                                    </span>
                                                    {f.mime?.startsWith(
                                                        'image/',
                                                    ) && (
                                                        <a
                                                            href={
                                                                attachment(
                                                                    f.id,
                                                                    {
                                                                        query: {
                                                                            inline: 1,
                                                                        },
                                                                    },
                                                                ).url
                                                            }
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="text-xs underline"
                                                        >
                                                            View
                                                        </a>
                                                    )}
                                                </li>
                                            ))}
                                        </ul>
                                    )
                                ) : a.text === null ? (
                                    '—'
                                ) : (
                                    <span className="inline-flex flex-wrap items-center gap-2">
                                        <span
                                            className={
                                                a.outOfRange
                                                    ? 'font-semibold text-amber-900'
                                                    : undefined
                                            }
                                        >
                                            {a.text}
                                            {a.unit ? ` ${a.unit}` : ''}
                                        </span>
                                        {a.outOfRange && (
                                            <span className="inline-flex items-center gap-1 rounded-sm border border-amber-300 bg-amber-50 px-1.5 text-xs font-medium text-amber-900">
                                                {a.outOfRange.direction ===
                                                'low'
                                                    ? 'Below range'
                                                    : 'Above range'}
                                                <span className="font-normal">
                                                    (normal {a.outOfRange.range}
                                                    )
                                                </span>
                                            </span>
                                        )}
                                    </span>
                                )}
                                {(a.warnings ?? []).map((w) => (
                                    <span
                                        key={w}
                                        className="mt-1 block text-xs font-medium text-amber-800"
                                    >
                                        {w}
                                    </span>
                                ))}
                            </dd>
                        </div>
                    ),
                )}
            </dl>
        </>
    );
}

/** A table answer (ADR-0037 A6): its rows, then totals and averages of number columns. */
function AnswerTable({ table }: { table: NonNullable<Answer['table']> }) {
    if (table.rows.length === 0) {
        return <>—</>;
    }
    const summed = table.columns.filter((c) => table.summary[c.name]);

    return (
        <div className="overflow-x-auto rounded-md border">
            <table className="w-full text-sm">
                <thead className="bg-muted text-left text-xs text-muted-foreground">
                    <tr>
                        {table.columns.map((c) => (
                            <th
                                key={c.name}
                                className="px-3 py-1.5 font-medium"
                            >
                                {c.label}
                                {c.unit ? ` (${c.unit})` : ''}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {table.rows.map((row) => (
                        <tr key={row.id}>
                            {row.cells.map((cell, k) => (
                                <td
                                    key={k}
                                    className="px-3 py-1.5 tabular-nums"
                                >
                                    {cell ?? '—'}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
                {summed.length > 0 && (
                    <tfoot className="border-t bg-muted text-xs">
                        <tr>
                            {table.columns.map((c) => {
                                const s = table.summary[c.name];
                                return (
                                    <td
                                        key={c.name}
                                        className="px-3 py-1.5 tabular-nums"
                                    >
                                        {s
                                            ? s.sum !== null
                                                ? `Total ${s.sum}`
                                                : s.average !== null
                                                  ? `Average ${s.average}`
                                                  : ''
                                            : ''}
                                    </td>
                                );
                            })}
                        </tr>
                    </tfoot>
                )}
            </table>
        </div>
    );
}

/** ADR-0037 A11: reopens a reviewed or finalized entry for correction, with the reason. */
function CorrectionForm({ entryId }: { entryId: string }) {
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const errors = usePage().props.errors as Record<string, string>;

    if (!open) {
        return (
            <div>
                <Button variant="outline" onClick={() => setOpen(true)}>
                    Request a correction
                </Button>
            </div>
        );
    }

    return (
        <Panel>
            <PanelHeader
                title="Request a correction"
                description="The entry goes back to its author as returned. Their correction is a new revision and is reviewed again; this revision stays as it is."
            />
            <PanelBody className="grid gap-3">
                <TextArea
                    label="What needs correcting"
                    value={reason}
                    onChange={setReason}
                    error={errors.reason}
                    rows={3}
                />
                <div className="flex gap-2">
                    <Button
                        disabled={busy || reason.trim().length < 3}
                        onClick={() => {
                            setBusy(true);
                            router.post(
                                correction(entryId).url,
                                { reason },
                                {
                                    preserveScroll: true,
                                    onFinish: () => setBusy(false),
                                },
                            );
                        }}
                    >
                        Send for correction
                    </Button>
                    <Button variant="ghost" onClick={() => setOpen(false)}>
                        Cancel
                    </Button>
                </div>
            </PanelBody>
        </Panel>
    );
}

function ReviewForm({
    entryId,
    revision,
}: {
    entryId: string;
    revision: number;
}) {
    const [comment, setComment] = useState('');
    const [busy, setBusy] = useState(false);
    const errors = usePage().props.errors as Record<string, string>;

    const send = (decision: 'reviewed' | 'returned') => {
        setBusy(true);
        router.post(
            decide(entryId).url,
            { decision, comment, revision },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <Panel className="border-primary">
            <PanelHeader
                title="Review"
                description={`Revision ${revision} waits on a reviewer. Check the answers and evidence below.`}
            />
            <PanelBody className="grid gap-3">
                <TextArea
                    label="Comment (needed to return)"
                    value={comment}
                    onChange={setComment}
                    error={errors.comment}
                    rows={3}
                />
                <Errors
                    errors={
                        errors.decision ? { decision: errors.decision } : {}
                    }
                />
                <div className="flex flex-wrap gap-2">
                    <Button disabled={busy} onClick={() => send('reviewed')}>
                        Mark reviewed
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy || comment.trim() === ''}
                        onClick={() => send('returned')}
                    >
                        Return for correction
                    </Button>
                </div>
            </PanelBody>
        </Panel>
    );
}
