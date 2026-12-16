import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import {
    Detail,
    Errors,
    SelectField,
    Status,
    TextArea,
    TextField,
} from '@/components/fields';
import {
    Due,
    History,
    TaskForm,
    TaskTable,
    Toggle,
    WorkFiles,
} from '@/components/work';
import type { Option } from '@/lib/logbook';
import { formatDateTime } from '@/lib/logbook';
import type {
    ExceptionRow,
    HistoryEvent,
    TaskOptions,
    TaskRow,
    WorkFile,
} from '@/lib/work';
import { show as entry } from '@/routes/entries';
import {
    assign,
    awaitingParts,
    clear,
    close,
    defer,
    duplicate,
    index,
    reopen,
    resolve,
    start,
} from '@/routes/exceptions';
import { show as maintenanceShow } from '@/routes/maintenance';
import { show as resourceShow } from '@/routes/resources';
import type { IssueLabels } from './index';
import { RequestMaintenanceForm } from '@/components/maintenance';
import * as files from '@/routes/exceptions/files';

type Props = {
    exception: ExceptionRow & {
        description: string | null;
        field: string | null;
        recordedValue: string | null;
        expected: string | null;
        resource: string | null;
        raisedBy: string;
        resolutionNotes: string | null;
        resolvedBy: string | null;
        closedAt: string | null;
        closedBy: string | null;
        entry: { id: string; reference: string; sheet: string } | null;
        files: WorkFile[];
        resourceId: string | null;
        impact: string | null;
        restriction: string;
        isRestricting: boolean;
        clearedAt: string | null;
        clearedBy: string | null;
        clearanceNote: string | null;
        deferredUntil: string | null;
        duplicateOf: { id: string; reference: string; title: string } | null;
        reportedAgain?: {
            id: string;
            reference: string | null;
            sheet: string;
            recorded: string | null;
            at: string | null;
        }[];
    };
    labels: IssueLabels;
    duplicateOptions: Option[];
    maintenance: {
        id: string;
        reference: string;
        title: string;
        status: string;
    }[];
    tasks: TaskRow[];
    history: HistoryEvent[];
    can: {
        manage: boolean;
        assign: boolean;
        work: boolean;
        start: boolean;
        close: boolean;
        reopen: boolean;
        task: boolean;
        awaitParts: boolean;
        defer: boolean;
        duplicate: boolean;
        clear: boolean;
        requestMaintenance: boolean;
    };
    members: Option[];
    taskOptions: TaskOptions | null;
};

export default function ExceptionPage({
    exception: x,
    tasks,
    history,
    can,
    members,
    taskOptions,
    labels,
    maintenance,
    duplicateOptions,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const rev = { revision: x.revision };

    return (
        <>
            <Head title={x.reference} />
            <PageHeader
                title={`${x.reference} · ${x.title}`}
                description={
                    <Link href={index()} className="hover:underline">
                        Back to exceptions
                    </Link>
                }
                actions={
                    <div className="flex gap-2">
                        <Status value={x.severity} />
                        <Status value={x.overdue ? 'overdue' : x.status} />
                    </div>
                }
            />
            <div className="mb-4">
                <Errors
                    errors={Object.fromEntries(
                        Object.entries(errors).filter(([k]) =>
                            [
                                'exception',
                                'stale',
                                'status',
                                'assignee_id',
                                'deferred_until',
                                'duplicate_of_id',
                                'clearance_note',
                            ].includes(k),
                        ),
                    )}
                />
            </div>
            {x.isRestricting && (
                <div className="mb-4 rounded-md border border-[#f3c2c2] bg-[#fdecec] p-3 text-sm text-[#8f1d1d]">
                    {x.restriction === 'out_of_service'
                        ? 'The asset is out of service because of this issue.'
                        : 'The asset is restricted because of this issue.'}{' '}
                    It returns to use when someone clears it after the fix.
                </div>
            )}
            {x.duplicateOf && (
                <div className="mb-4 rounded-md border p-3 text-sm">
                    Same problem as{' '}
                    <Link
                        href={`./${x.duplicateOf.id}`}
                        className="font-medium hover:underline"
                    >
                        {x.duplicateOf.reference} · {x.duplicateOf.title}
                    </Link>
                    .
                </div>
            )}
            <div className="grid gap-6 lg:grid-cols-3">
                <div className="grid content-start gap-6 lg:col-span-2">
                    <Panel>
                        <PanelHeader title="What happened" />
                        <PanelBody className="grid gap-4">
                            {x.description && (
                                <p className="text-sm whitespace-pre-line">
                                    {x.description}
                                </p>
                            )}
                            <dl className="grid gap-3 sm:grid-cols-2">
                                <Detail label="Raised by">
                                    {x.raisedBy} · {formatDateTime(x.createdAt)}
                                </Detail>
                                <Detail label="Entry">
                                    {x.entry && (
                                        <Link
                                            href={entry(x.entry.id)}
                                            className="hover:underline"
                                        >
                                            {x.entry.reference} ·{' '}
                                            {x.entry.sheet}
                                        </Link>
                                    )}
                                </Detail>
                                {(x.reportedAgain?.length ?? 0) > 0 && (
                                    <Detail label="Reported again">
                                        <ul className="grid gap-1">
                                            {x.reportedAgain!.map((r) => (
                                                <li key={r.id}>
                                                    <Link
                                                        href={entry(r.id)}
                                                        className="hover:underline"
                                                    >
                                                        {r.reference} ·{' '}
                                                        {r.sheet}
                                                    </Link>
                                                    {r.recorded && (
                                                        <span className="text-muted-foreground">
                                                            {' '}
                                                            ({r.recorded})
                                                        </span>
                                                    )}
                                                </li>
                                            ))}
                                        </ul>
                                    </Detail>
                                )}
                                <Detail label="Field">{x.field}</Detail>
                                <Detail label="Recorded">
                                    {x.recordedValue}
                                </Detail>
                                <Detail label="Expected">{x.expected}</Detail>
                                <Detail label="Asset">
                                    {x.resourceId && x.resource ? (
                                        <Link
                                            href={resourceShow(x.resourceId)}
                                            className="hover:underline"
                                        >
                                            {x.resource}
                                        </Link>
                                    ) : (
                                        x.resource
                                    )}
                                </Detail>
                                <Detail label="Category">
                                    {x.category
                                        ? labels.categories[x.category]
                                        : null}
                                </Detail>
                                <Detail label="Effect on the asset">
                                    {x.impact ? labels.impacts[x.impact] : null}
                                </Detail>
                                <Detail label="Safety restriction">
                                    {labels.restrictions[x.restriction]}
                                    {x.clearedAt &&
                                        ` · cleared by ${x.clearedBy}, ${formatDateTime(x.clearedAt)}`}
                                </Detail>
                                {x.deferredUntil && (
                                    <Detail label="Deferred until">
                                        {x.deferredUntil}
                                    </Detail>
                                )}
                                <Detail label="Logsheet">{x.logbook}</Detail>
                                <Detail label="Assigned to">
                                    {x.assignee?.name ?? 'Nobody yet'}
                                </Detail>
                                <Detail label="Due">
                                    {x.dueAt && (
                                        <Due at={x.dueAt} overdue={x.overdue} />
                                    )}
                                </Detail>
                            </dl>
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title={`Corrective tasks (${tasks.length})`}
                        />
                        {tasks.length > 0 && <TaskTable tasks={tasks} />}
                        {can.task && taskOptions && (
                            <PanelBody>
                                <Toggle
                                    label="Add a corrective task"
                                    variant="outline"
                                >
                                    {(done) => (
                                        <TaskForm
                                            options={taskOptions}
                                            onDone={done}
                                            initial={{
                                                exception_id: x.id,
                                                title: `Correct: ${x.title}`,
                                                priority:
                                                    x.severity === 'critical'
                                                        ? 'urgent'
                                                        : x.severity === 'high'
                                                          ? 'high'
                                                          : 'normal',
                                            }}
                                        />
                                    )}
                                </Toggle>
                            </PanelBody>
                        )}
                    </Panel>

                    <Panel>
                        <PanelHeader
                            title={`Maintenance (${maintenance.length})`}
                        />
                        <PanelBody className="grid gap-3">
                            {maintenance.length === 0 && (
                                <p className="text-sm text-muted-foreground">
                                    No maintenance covers this issue yet.
                                </p>
                            )}
                            {maintenance.map((m) => (
                                <Link
                                    key={m.id}
                                    href={maintenanceShow(m.id)}
                                    className="flex items-center justify-between rounded-md border p-2 text-sm hover:bg-muted"
                                >
                                    <span>
                                        {m.reference} · {m.title}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {m.status}
                                    </span>
                                </Link>
                            ))}
                            {can.requestMaintenance && x.resourceId && (
                                <div>
                                    <Toggle
                                        label="Request maintenance"
                                        variant="outline"
                                    >
                                        {(done) => (
                                            <RequestMaintenanceForm
                                                resourceId={x.resourceId!}
                                                issueIds={[x.id]}
                                                initialTitle={`Repair: ${x.title}`}
                                                outOfService={
                                                    x.restriction ===
                                                    'out_of_service'
                                                }
                                                onDone={done}
                                            />
                                        )}
                                    </Toggle>
                                </div>
                            )}
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader title="Resolution" />
                        <PanelBody className="grid gap-4">
                            {x.resolutionNotes && (
                                <dl className="grid gap-3 sm:grid-cols-2">
                                    <Detail label="Resolved by">
                                        {x.resolvedBy} ·{' '}
                                        {formatDateTime(x.resolvedAt)}
                                    </Detail>
                                    <Detail label="Closed by">
                                        {x.closedBy &&
                                            `${x.closedBy} · ${formatDateTime(x.closedAt)}`}
                                    </Detail>
                                    <div className="sm:col-span-2">
                                        <Detail label="What was done">
                                            {x.resolutionNotes}
                                        </Detail>
                                    </div>
                                </dl>
                            )}
                            <WorkFiles
                                files={x.files}
                                kind="evidence"
                                label="Evidence"
                                uploadUrl={files.store(x.id).url}
                                removeUrl={(id) => files.destroy(id).url}
                                canAdd={can.work}
                                canRemove={can.work}
                            />
                            {(can.start || can.awaitParts) && (
                                <div className="flex flex-wrap gap-2">
                                    {can.start && (
                                        <ActionButton
                                            url={start(x.id).url}
                                            label={
                                                x.status === 'open'
                                                    ? 'Start work'
                                                    : 'Resume work'
                                            }
                                            variant="outline"
                                            data={rev}
                                        />
                                    )}
                                    {can.awaitParts && (
                                        <ActionButton
                                            url={awaitingParts(x.id).url}
                                            label="Waiting for parts"
                                            reason="Which parts, and when are they expected?"
                                            reasonOptional
                                            variant="outline"
                                            data={rev}
                                        />
                                    )}
                                </div>
                            )}
                            {can.work && (
                                <ResolveForm id={x.id} revision={x.revision} />
                            )}
                        </PanelBody>
                    </Panel>
                </div>

                <div className="grid content-start gap-6">
                    {(x.isRestricting || x.clearanceNote) && (
                        <Panel>
                            <PanelHeader title="Safe to use again" />
                            <PanelBody className="grid gap-3 text-sm">
                                {x.clearanceNote ? (
                                    <Detail label={`Cleared by ${x.clearedBy}`}>
                                        {x.clearanceNote}
                                    </Detail>
                                ) : (
                                    <p className="text-muted-foreground">
                                        After the fix, someone checks the asset
                                        and clears it for use.
                                        {x.restriction === 'out_of_service' &&
                                            ' Not the person who resolved the issue.'}
                                    </p>
                                )}
                                {can.clear && (
                                    <div>
                                        <ActionButton
                                            url={clear(x.id).url}
                                            label="Clear for use"
                                            reason="What did you check?"
                                            data={rev}
                                        />
                                    </div>
                                )}
                            </PanelBody>
                        </Panel>
                    )}
                    {can.manage && (
                        <Panel>
                            <PanelHeader title="Follow up" />
                            <PanelBody className="grid gap-3">
                                {can.assign && (
                                    <AssignForm
                                        id={x.id}
                                        revision={x.revision}
                                        members={members}
                                        current={x.assignee?.id ?? ''}
                                    />
                                )}
                                <div className="flex flex-wrap gap-2">
                                    {can.close && (
                                        <ActionButton
                                            url={close(x.id).url}
                                            label="Close"
                                            data={rev}
                                        />
                                    )}
                                    {can.reopen && (
                                        <ActionButton
                                            url={reopen(x.id).url}
                                            label="Reopen"
                                            reason="Why reopen it?"
                                            variant="outline"
                                            data={rev}
                                        />
                                    )}
                                </div>
                                {can.defer && (
                                    <Toggle label="Defer" variant="outline">
                                        {(done) => (
                                            <DeferForm
                                                id={x.id}
                                                revision={x.revision}
                                                onDone={done}
                                            />
                                        )}
                                    </Toggle>
                                )}
                                {can.duplicate &&
                                    duplicateOptions.length > 0 && (
                                        <Toggle
                                            label="Same as another issue"
                                            variant="outline"
                                        >
                                            {(done) => (
                                                <DuplicateForm
                                                    id={x.id}
                                                    revision={x.revision}
                                                    options={duplicateOptions}
                                                    onDone={done}
                                                />
                                            )}
                                        </Toggle>
                                    )}
                                {x.status === 'resolved' && !can.close && (
                                    <p className="text-xs text-muted-foreground">
                                        Someone other than the person who
                                        resolved it closes it.
                                    </p>
                                )}
                            </PanelBody>
                        </Panel>
                    )}
                    <Panel>
                        <PanelHeader title="History" />
                        <History events={history} />
                    </Panel>
                </div>
            </div>
        </>
    );
}

function ResolveForm({ id, revision }: { id: string; revision: number }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [notes, setNotes] = useState('');

    return (
        <form
            className="grid gap-2 rounded-md border p-3"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    resolve(id).url,
                    { resolution_notes: notes, revision },
                    { preserveScroll: true },
                );
            }}
        >
            <TextArea
                label="What was done to resolve it"
                value={notes}
                onChange={setNotes}
                error={errors.resolution_notes}
                rows={3}
            />
            <div>
                <Button type="submit" size="sm" disabled={notes.trim() === ''}>
                    Mark resolved
                </Button>
            </div>
        </form>
    );
}

function AssignForm({
    id,
    revision,
    members,
    current,
}: {
    id: string;
    revision: number;
    members: Option[];
    current: string;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [assignee, setAssignee] = useState(current);
    const [due, setDue] = useState('');

    return (
        <form
            className="grid gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    assign(id).url,
                    { assignee_id: assignee, due_at: due || null, revision },
                    { preserveScroll: true },
                );
            }}
        >
            <SelectField
                label="Assign to"
                value={assignee}
                onChange={setAssignee}
                options={members}
                empty="Choose a person…"
                error={errors.assignee_id}
            />
            <TextField
                label="Due (optional)"
                type="datetime-local"
                value={due}
                onChange={setDue}
                error={errors.due_at}
            />
            <div>
                <Button
                    type="submit"
                    size="sm"
                    variant="outline"
                    disabled={assignee === ''}
                >
                    Assign
                </Button>
            </div>
        </form>
    );
}

function DeferForm({
    id,
    revision,
    onDone,
}: {
    id: string;
    revision: number;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [until, setUntil] = useState('');
    const [reason, setReason] = useState('');

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    defer(id).url,
                    { deferred_until: until, reason, revision },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <TextField
                label="Until"
                type="date"
                value={until}
                onChange={setUntil}
                error={errors.deferred_until}
            />
            <TextArea
                label="Why it can wait"
                value={reason}
                onChange={setReason}
                error={errors.reason}
                rows={3}
            />
            <div>
                <Button
                    type="submit"
                    disabled={until === '' || reason.trim() === ''}
                >
                    Defer
                </Button>
            </div>
        </form>
    );
}

function DuplicateForm({
    id,
    revision,
    options,
    onDone,
}: {
    id: string;
    revision: number;
    options: Option[];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [original, setOriginal] = useState('');

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    duplicate(id).url,
                    { duplicate_of_id: original, revision },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <SelectField
                label="The issue it repeats"
                value={original}
                onChange={setOriginal}
                options={options}
                empty="Choose an issue…"
                error={errors.duplicate_of_id}
            />
            <p className="text-xs text-muted-foreground">
                This issue is kept, linked to the other, and no longer counted
                or restricting the asset.
            </p>
            <div>
                <Button type="submit" disabled={original === ''}>
                    Mark as duplicate
                </Button>
            </div>
        </form>
    );
}
