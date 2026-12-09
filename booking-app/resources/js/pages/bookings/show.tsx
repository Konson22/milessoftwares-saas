import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Lock,
    Pencil,
    Repeat,
} from 'lucide-react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    ApproveButton,
    CancelButton,
    RejectButton,
} from '@/components/booking-actions';
import { useConfirm } from '@/components/dialogs';
import {
    BookingStatusBadge,
    DataTable,
    DefinitionList,
    ErrorList,
    Notice,
} from '@/components/ui';
import { Changes } from '@/components/changes';
import { humanAction } from '@/lib/format';
import type {
    BookingRow,
    BookingStatus,
    LineApproval,
    ResourceKind,
} from '@/types';
import { appUrl } from '@/lib/url';

type Detail = BookingRow & {
    createdBy: string;
    updatedAt: string;
    remarks: string | null;
    lines: {
        id: number;
        resourceId: number;
        name: string;
        type: string;
        kind: ResourceKind;
        quantity: number;
        pooled: boolean;
        seats: number | null;
        approval: LineApproval | null;
        approvalLabel: string | null;
        decidedBy: string | null;
        decidedAt: string | null;
        canDecide: boolean;
    }[];
    decidedBy: string | null;
    decidedAt: string | null;
    decisionReason: string | null;
    cancelledBy: string | null;
    cancelledAt: string | null;
    cancellationReason: string | null;
    completedAt: string | null;
    series: {
        id: number;
        reference: string;
        rule: string;
        isException: boolean;
    } | null;
};

type Props = {
    booking: Detail;
    history: {
        from: BookingStatus | null;
        to: BookingStatus;
        by: string;
        method: string | null;
        reason: string | null;
        at: string;
    }[];
    audit:
        | {
              id: number;
              action: string;
              user: string;
              at: string;
              old: Record<string, unknown> | null;
              new: Record<string, unknown> | null;
              ip: string | null;
          }[]
        | null;
    occurrences: BookingRow[] | null;
    conflicts: BookingRow[];
    competing: BookingRow[];
    can: {
        update: boolean;
        cancel: boolean;
        cancelNeedsReason: boolean;
        decide: boolean;
        complete: boolean;
    };
};

export default function BookingShow({
    booking: b,
    history,
    audit,
    occurrences,
    conflicts,
    competing,
    can,
}: Props) {
    const { errors } = usePage().props;
    const confirm = useConfirm();

    const complete = async () => {
        if (
            await confirm({
                title: 'Mark meeting completed?',
                message:
                    'Use this once the meeting has taken place. Completion is recorded in the history.',
                confirmLabel: 'Mark completed',
            })
        ) {
            router.post(
                appUrl(`/bookings/${b.id}/complete`),
                {},
                { preserveScroll: true },
            );
        }
    };

    return (
        <>
            <Head title={b.reference ?? 'Booking'} />
            <PageHeader
                title={b.title}
                badges={
                    <>
                        <BookingStatusBadge status={b.status} />
                        <span className="text-sm text-muted-foreground">
                            {b.reference}
                        </span>
                        {b.isConfidential && (
                            <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                                <Lock className="size-3.5" /> Confidential
                            </span>
                        )}
                    </>
                }
                actions={
                    <>
                        {can.decide && (
                            <ApproveButton
                                id={b.id}
                                reference={b.reference}
                                size="default"
                            />
                        )}
                        {can.decide && (
                            <RejectButton
                                id={b.id}
                                reference={b.reference}
                                size="default"
                            />
                        )}
                        {can.update && (
                            <Link
                                href={appUrl(`/bookings/${b.id}/edit`)}
                                className="inline-flex h-8 items-center gap-1.5 border bg-white px-3 text-sm hover:bg-accent"
                            >
                                <Pencil className="size-4" /> Modify
                            </Link>
                        )}
                        {can.complete && (
                            <Button variant="outline" onClick={complete}>
                                <CheckCircle2 className="size-4" /> Mark
                                completed
                            </Button>
                        )}
                        {can.cancel && (
                            <CancelButton
                                id={b.id}
                                reference={b.reference}
                                needsReason={can.cancelNeedsReason}
                                recurring={b.isRecurring}
                            />
                        )}
                    </>
                }
            />

            {errors.booking && (
                <div className="mb-3">
                    <ErrorList messages={[errors.booking]} />
                </div>
            )}

            {b.status === 'pending' && (
                <div className="mb-3">
                    <Notice tone="warning">
                        This request is <strong>pending</strong>: nothing is
                        reserved until every resource that needs approval is
                        approved by its manager.
                        {competing.length > 0 &&
                            ` ${competing.length} other pending request(s) ask for an overlapping time; only one can be approved.`}
                    </Notice>
                </div>
            )}
            {conflicts.length > 0 && (
                <div className="mb-3 border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900">
                    <p className="flex items-center gap-2 font-medium">
                        <AlertTriangle className="size-4" /> An approved booking
                        now overlaps this request; it cannot be approved as it
                        stands.
                    </p>
                    <ul className="mt-1 list-disc pl-6">
                        {conflicts.map((c) => (
                            <li key={c.id}>
                                {c.reference ?? ''} {c.title}, {c.dateLabel}{' '}
                                {c.start}–{c.end} ({c.resourceLabel})
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <div className="grid gap-3 xl:grid-cols-3">
                <div className="grid content-start gap-3 xl:col-span-2">
                    <Panel>
                        <PanelHeader title="Booking details" />
                        <PanelBody>
                            <DefinitionList
                                items={[
                                    [
                                        'When',
                                        b.multiDay
                                            ? `${b.dateLabel} ${b.start} – ${b.endDateLabel} ${b.end}`
                                            : `${b.dateLabel}, ${b.start} – ${b.end}`,
                                    ],
                                    ['Participants', b.participants],
                                    ['Organizer', b.organizer?.name],
                                    ['Department', b.department?.name],
                                    ['Purpose', b.purpose],
                                    ['Remarks', b.remarks],
                                    [
                                        'Created',
                                        `${b.createdAt} by ${b.createdBy}`,
                                    ],
                                    ['Last updated', b.updatedAt],
                                ]}
                            />
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title="What is booked"
                            description="Each resource is approved by its own managers"
                        />
                        <DataTable>
                            <thead>
                                <tr>
                                    <th>Resource</th>
                                    <th>Type</th>
                                    <th className="text-right">Units</th>
                                    <th>Approval</th>
                                    <th>Decided</th>
                                </tr>
                            </thead>
                            <tbody>
                                {b.lines.map((l) => (
                                    <tr
                                        key={l.id}
                                        className={
                                            l.canDecide ? 'bg-amber-50' : ''
                                        }
                                    >
                                        <td>
                                            <Link
                                                href={appUrl(
                                                    `/resources/${l.resourceId}`,
                                                )}
                                                className="text-primary hover:underline"
                                            >
                                                {l.name}
                                            </Link>
                                            {l.seats !== null &&
                                                b.participants !== null &&
                                                b.participants > l.seats && (
                                                    <p className="text-xs text-red-700">
                                                        Seats {l.seats}, fewer
                                                        than the participants
                                                    </p>
                                                )}
                                        </td>
                                        <td>{l.type}</td>
                                        <td className="text-right tabular-nums">
                                            {l.pooled ? l.quantity : '—'}
                                        </td>
                                        <td>
                                            {l.canDecide
                                                ? 'Yours to decide'
                                                : (l.approvalLabel ?? '—')}
                                        </td>
                                        <td className="text-xs whitespace-nowrap">
                                            {l.decidedAt
                                                ? `${l.decidedAt}${l.decidedBy ? ` by ${l.decidedBy}` : ''}`
                                                : '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </DataTable>
                    </Panel>

                    {occurrences && b.series && (
                        <Panel>
                            <PanelHeader
                                title={
                                    <span className="inline-flex items-center gap-2">
                                        <Repeat className="size-4" /> Recurring
                                        series {b.series.reference}
                                    </span>
                                }
                                description={`${b.series.rule} · ${occurrences.length} occurrences${b.series.isException ? ' · this occurrence was changed on its own' : ''}`}
                            />
                            <DataTable>
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Time</th>
                                        <th>Resources</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {occurrences.map((o) => (
                                        <tr
                                            key={o.id}
                                            className={
                                                o.id === b.id
                                                    ? 'bg-blue-50'
                                                    : ''
                                            }
                                        >
                                            <td>
                                                <Link
                                                    href={appUrl(
                                                        `/bookings/${o.id}`,
                                                    )}
                                                    className="hover:underline"
                                                >
                                                    {o.dateLabel}
                                                </Link>
                                            </td>
                                            <td className="tabular-nums">
                                                {o.start}–{o.end}
                                            </td>
                                            <td>{o.resourceLabel}</td>
                                            <td>
                                                <BookingStatusBadge
                                                    status={o.status}
                                                />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </DataTable>
                        </Panel>
                    )}

                    {audit && (
                        <Panel>
                            <PanelHeader
                                title="Audit trail"
                                description="Every recorded change to this booking"
                                actions={
                                    <Link
                                        href={appUrl(
                                            `/audit?type=booking&entity=${b.id}`,
                                        )}
                                        className="text-xs text-primary hover:underline"
                                    >
                                        Open in audit trail
                                    </Link>
                                }
                            />
                            <DataTable>
                                <thead>
                                    <tr>
                                        <th>When</th>
                                        <th>Who</th>
                                        <th>Action</th>
                                        <th>Changes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {audit.map((a) => (
                                        <tr key={a.id}>
                                            <td className="whitespace-nowrap">
                                                {a.at}
                                            </td>
                                            <td>{a.user}</td>
                                            <td>{humanAction(a.action)}</td>
                                            <td className="text-xs">
                                                <Changes
                                                    old={a.old}
                                                    next={a.new}
                                                />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </DataTable>
                        </Panel>
                    )}
                </div>

                <div className="grid content-start gap-3">
                    <Panel>
                        <PanelHeader title="Decision" />
                        <PanelBody className="text-sm">
                            <DefinitionList
                                items={[
                                    [
                                        'Status',
                                        <BookingStatusBadge
                                            key="s"
                                            status={b.status}
                                        />,
                                    ],
                                    [
                                        'Approval',
                                        b.approvalMethod === 'automatic'
                                            ? 'Automatic (resource policy)'
                                            : b.approvalMethod === 'manual'
                                              ? 'By a resource manager'
                                              : 'Not decided',
                                    ],
                                    ...(b.decidedAt
                                        ? ([
                                              [
                                                  'Decided',
                                                  `${b.decidedAt}${b.decidedBy ? ` by ${b.decidedBy}` : ''}`,
                                              ],
                                          ] as [string, string][])
                                        : []),
                                    ...(b.decisionReason
                                        ? ([
                                              [
                                                  b.status === 'rejected'
                                                      ? 'Rejection reason'
                                                      : 'Note',
                                                  b.decisionReason,
                                              ],
                                          ] as [string, string][])
                                        : []),
                                    ...(b.cancelledAt
                                        ? ([
                                              [
                                                  'Cancelled',
                                                  `${b.cancelledAt} by ${b.cancelledBy}`,
                                              ],
                                              [
                                                  'Cancellation reason',
                                                  b.cancellationReason ?? '—',
                                              ],
                                          ] as [string, string][])
                                        : []),
                                    ...(b.completedAt
                                        ? ([['Completed', b.completedAt]] as [
                                              string,
                                              string,
                                          ][])
                                        : []),
                                ]}
                            />
                        </PanelBody>
                    </Panel>
                    <Panel>
                        <PanelHeader title="Status history" />
                        <ol className="divide-y text-sm">
                            {history.map((h, i) => (
                                <li key={i} className="px-3 py-2">
                                    <div className="flex items-center gap-2">
                                        {h.from && (
                                            <>
                                                <BookingStatusBadge
                                                    status={h.from}
                                                />
                                                <span aria-hidden>→</span>
                                            </>
                                        )}
                                        <BookingStatusBadge status={h.to} />
                                    </div>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {h.at} · {h.by}
                                        {h.method && ` · ${h.method}`}
                                    </p>
                                    {h.reason && (
                                        <p className="mt-0.5 text-xs">
                                            {h.reason}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ol>
                    </Panel>
                </div>
            </div>
        </>
    );
}
