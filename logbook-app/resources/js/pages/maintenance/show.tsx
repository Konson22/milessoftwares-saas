import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import {
    Badge,
    Check,
    Detail,
    Errors,
    SelectField,
    TextArea,
    TextField,
} from '@/components/fields';
import type {
    MaintenanceLabels,
    MaintenanceRow,
} from '@/components/maintenance';
import { MaintenanceStatus } from '@/components/maintenance';
import { PageHeader } from '@/components/page-header';
import { History, Toggle, WorkFiles } from '@/components/work';
import type { Option } from '@/lib/logbook';
import { formatDateTime } from '@/lib/logbook';
import type { HistoryEvent, WorkFile } from '@/lib/work';
import { show as issueShow } from '@/routes/exceptions';
import {
    approve,
    assign,
    cancel,
    complete,
    index,
    reject,
    schedule,
    sendBack,
    start,
    verify,
} from '@/routes/maintenance';
import * as files from '@/routes/maintenance/files';
import { show as resourceShow } from '@/routes/resources';

type Props = {
    record: MaintenanceRow & {
        description: string | null;
        warrantyClaimReference: string | null;
        takeOutOfService: boolean;
        plannedFrom: string | null;
        plannedTo: string | null;
        blocksUse: boolean;
        requestedBy: string;
        decidedBy: string | null;
        decidedAt: string | null;
        decisionNote: string | null;
        startedAt: string | null;
        completedAt: string | null;
        completedBy: string | null;
        workDone: string | null;
        partsUsed: string | null;
        labourHours: string | null;
        cost: string | null;
        costCurrency: string | null;
        reading: string | null;
        readingMeasure: 'odometer' | 'hour_meter' | null;
        verifiedAt: string | null;
        verifiedBy: string | null;
        verificationNote: string | null;
        cancelledReason: string | null;
        plan: { title: string; every: string } | null;
        resourceId: string;
        assigneeId: string | null;
        availability: string;
        issues: {
            id: string;
            reference: string;
            title: string;
            severity: string;
            status: string;
        }[];
        files: WorkFile[];
    };
    history: HistoryEvent[];
    can: {
        decide: boolean;
        assign: boolean;
        schedule: boolean;
        start: boolean;
        complete: boolean;
        verify: boolean;
        sendBack: boolean;
        cancel: boolean;
        files: boolean;
    };
    members: Option[];
    currentReading: { odometer: number | null; hour_meter: number | null };
    labels: MaintenanceLabels;
};

const MEASURE = { odometer: 'km', hour_meter: 'h' } as const;

export default function MaintenanceShow({
    record: m,
    history,
    can,
    members,
    currentReading,
    labels,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const rev = { revision: m.revision };

    return (
        <>
            <Head title={m.reference} />
            <PageHeader
                title={`${m.reference} · ${m.title}`}
                description={
                    <Link href={index()} className="hover:underline">
                        Back to maintenance
                    </Link>
                }
                actions={
                    <div className="flex gap-2">
                        <Badge>{labels.kinds[m.kind]}</Badge>
                        <Badge
                            tone={
                                m.priority === 'urgent' || m.priority === 'high'
                                    ? 'danger'
                                    : 'neutral'
                            }
                        >
                            {labels.priorities[m.priority]}
                        </Badge>
                        <MaintenanceStatus
                            status={m.status}
                            labels={labels}
                            overdue={m.overdue}
                        />
                    </div>
                }
            />
            <div className="mb-4">
                <Errors
                    errors={Object.fromEntries(
                        Object.entries(errors).filter(([k]) =>
                            [
                                'maintenance',
                                'stale',
                                'decision_note',
                                'verification_note',
                                'assignee_id',
                            ].includes(k),
                        ),
                    )}
                />
            </div>
            <div className="grid gap-6 lg:grid-cols-3">
                <div className="grid content-start gap-6 lg:col-span-2">
                    <Panel>
                        <PanelHeader title="What is needed" />
                        <PanelBody className="grid gap-4">
                            {m.description && (
                                <p className="text-sm whitespace-pre-line">
                                    {m.description}
                                </p>
                            )}
                            <dl className="grid gap-3 sm:grid-cols-2">
                                <Detail label="Asset">
                                    <Link
                                        href={resourceShow(m.resourceId)}
                                        className="hover:underline"
                                    >
                                        {m.resource.label}
                                    </Link>{' '}
                                    · {m.availability}
                                </Detail>
                                <Detail label="Requested by">
                                    {m.requestedBy} ·{' '}
                                    {formatDateTime(m.createdAt)}
                                </Detail>
                                {m.plan && (
                                    <Detail label="Plan">
                                        {m.plan.title} · {m.plan.every}
                                    </Detail>
                                )}
                                <Detail label="Needed by">{m.dueOn}</Detail>
                                <Detail label="While it runs">
                                    {m.takeOutOfService
                                        ? 'Under maintenance, not available'
                                        : 'Stays available'}
                                </Detail>
                                {m.plannedFrom && (
                                    <Detail label="Planned downtime">
                                        {m.plannedFrom} to {m.plannedTo}
                                        {m.blocksUse
                                            ? ' · not bookable'
                                            : ' · bookings still allowed'}
                                    </Detail>
                                )}
                                {m.decidedBy && (
                                    <Detail label="Decided by">
                                        {m.decidedBy} ·{' '}
                                        {formatDateTime(m.decidedAt)}
                                        {m.decisionNote &&
                                            ` · ${m.decisionNote}`}
                                    </Detail>
                                )}
                                {m.cancelledReason && (
                                    <Detail label="Cancelled">
                                        {m.cancelledReason}
                                    </Detail>
                                )}
                            </dl>
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader title={`Issues (${m.issues.length})`} />
                        <PanelBody className="grid gap-2">
                            {m.issues.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    This record covers no reported issue.
                                </p>
                            ) : (
                                m.issues.map((issue) => (
                                    <Link
                                        key={issue.id}
                                        href={issueShow(issue.id)}
                                        className="flex items-center justify-between rounded-md border p-2 text-sm hover:bg-muted"
                                    >
                                        <span>
                                            {issue.reference} · {issue.title}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {issue.status}
                                        </span>
                                    </Link>
                                ))
                            )}
                            <p className="text-xs text-muted-foreground">
                                Verifying the work resolves the issues it
                                covers.
                            </p>
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader title="Work done" />
                        <PanelBody className="grid gap-4">
                            {m.workDone ? (
                                <dl className="grid gap-3 sm:grid-cols-2">
                                    <div className="sm:col-span-2">
                                        <Detail label="What was done">
                                            {m.workDone}
                                        </Detail>
                                    </div>
                                    <Detail label="Parts">{m.partsUsed}</Detail>
                                    <Detail label="Labour hours">
                                        {m.labourHours}
                                    </Detail>
                                    <Detail label="Cost">
                                        {m.cost &&
                                            `${m.cost} ${m.costCurrency}`}
                                    </Detail>
                                    <Detail label="Reading">
                                        {m.reading &&
                                            m.readingMeasure &&
                                            `${m.reading} ${MEASURE[m.readingMeasure]}`}
                                    </Detail>
                                    <Detail label="Completed by">
                                        {m.completedBy &&
                                            `${m.completedBy} · ${formatDateTime(m.completedAt)}`}
                                    </Detail>
                                    <Detail label="Verified by">
                                        {m.verifiedBy &&
                                            `${m.verifiedBy} · ${formatDateTime(m.verifiedAt)}`}
                                        {m.verificationNote &&
                                            ` · ${m.verificationNote}`}
                                    </Detail>
                                </dl>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    Nothing recorded yet.
                                </p>
                            )}
                            <WorkFiles
                                files={m.files}
                                kind="evidence"
                                label="Photos, job cards and receipts"
                                uploadUrl={files.store(m.id).url}
                                removeUrl={(id) => files.destroy(id).url}
                                canAdd={can.files}
                                canRemove={can.files}
                            />
                            <div className="flex flex-wrap gap-2">
                                {can.start && (
                                    <ActionButton
                                        url={start(m.id).url}
                                        label="Start work"
                                        variant="outline"
                                        data={rev}
                                    />
                                )}
                                {can.complete && (
                                    <Toggle label="Record the work done">
                                        {(done) => (
                                            <CompleteForm
                                                id={m.id}
                                                revision={m.revision}
                                                currentReading={currentReading}
                                                onDone={done}
                                            />
                                        )}
                                    </Toggle>
                                )}
                            </div>
                        </PanelBody>
                    </Panel>
                </div>

                <div className="grid content-start gap-6">
                    {(can.decide ||
                        can.assign ||
                        can.schedule ||
                        can.verify ||
                        can.sendBack ||
                        can.cancel) && (
                        <Panel>
                            <PanelHeader title="Follow up" />
                            <PanelBody className="grid gap-3">
                                {can.decide && (
                                    <div className="flex flex-wrap gap-2">
                                        <ActionButton
                                            url={approve(m.id).url}
                                            label="Approve"
                                            data={rev}
                                        />
                                        <ActionButton
                                            url={reject(m.id).url}
                                            label="Reject"
                                            reason="Why is it rejected?"
                                            variant="outline"
                                            data={rev}
                                        />
                                    </div>
                                )}
                                {m.status === 'requested' && !can.decide && (
                                    <p className="text-xs text-muted-foreground">
                                        A maintenance approver other than the
                                        requester decides.
                                    </p>
                                )}
                                {can.assign && (
                                    <AssignForm
                                        id={m.id}
                                        revision={m.revision}
                                        members={members}
                                        record={m}
                                    />
                                )}
                                {can.schedule && (
                                    <Toggle
                                        label={
                                            m.plannedFrom
                                                ? 'Change the planned downtime'
                                                : 'Plan the downtime'
                                        }
                                        variant="outline"
                                    >
                                        {(close) => (
                                            <ScheduleForm
                                                record={m}
                                                onDone={close}
                                            />
                                        )}
                                    </Toggle>
                                )}
                                {(can.verify || can.sendBack) && (
                                    <div className="flex flex-wrap gap-2">
                                        {can.verify && (
                                            <ActionButton
                                                url={verify(m.id).url}
                                                label="Verify the work"
                                                reason="What did you check? (optional)"
                                                reasonOptional
                                                data={rev}
                                            />
                                        )}
                                        {can.sendBack && (
                                            <ActionButton
                                                url={sendBack(m.id).url}
                                                label="Send back"
                                                reason="What is still wrong?"
                                                variant="outline"
                                                data={rev}
                                            />
                                        )}
                                    </div>
                                )}
                                {m.status === 'completed' && !can.verify && (
                                    <p className="text-xs text-muted-foreground">
                                        Someone other than whoever did the work
                                        verifies it.
                                    </p>
                                )}
                                {can.cancel && (
                                    <div>
                                        <ActionButton
                                            url={cancel(m.id).url}
                                            label="Cancel"
                                            reason="Why is it cancelled?"
                                            variant="outline"
                                            data={rev}
                                        />
                                    </div>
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

/**
 * When the work takes the asset (ADR-0036). Only downtime marked as
 * blocking stops bookings; bookings it falls on are listed after saving.
 */
function ScheduleForm({
    record,
    onDone,
}: {
    record: Props['record'];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [from, setFrom] = useState(
        record.plannedFrom?.replace(' ', 'T') ?? '',
    );
    const [to, setTo] = useState(record.plannedTo?.replace(' ', 'T') ?? '');
    const [blocks, setBlocks] = useState(
        record.plannedFrom ? record.blocksUse : true,
    );
    const send = (clear: boolean) =>
        router.post(
            schedule(record.id).url,
            {
                planned_from: clear ? null : from || null,
                planned_to: clear ? null : to || null,
                blocks_use: clear ? false : blocks,
                revision: record.revision,
            },
            { preserveScroll: true, onSuccess: onDone },
        );

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                send(false);
            }}
        >
            <TextField
                label="From"
                type="datetime-local"
                value={from}
                onChange={setFrom}
                error={errors.planned_from}
                required
            />
            <TextField
                label="To"
                type="datetime-local"
                value={to}
                onChange={setTo}
                error={errors.planned_to}
                required
            />
            <Check
                label="The asset cannot be booked, hired or sent on trips then"
                checked={blocks}
                onChange={setBlocks}
            />
            <p className="text-xs text-muted-foreground">
                Bookings already made for that time are not cancelled: you see
                them after saving, to move them.
            </p>
            <div className="flex flex-wrap gap-2">
                <Button type="submit">Save</Button>
                {record.plannedFrom && (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => send(true)}
                    >
                        Remove the plan
                    </Button>
                )}
                <Button type="button" variant="ghost" onClick={onDone}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}

function AssignForm({
    id,
    revision,
    members,
    record,
}: {
    id: string;
    revision: number;
    members: Option[];
    record: Props['record'];
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [assignee, setAssignee] = useState(record.assigneeId ?? '');
    const [provider, setProvider] = useState(record.provider ?? '');
    const [claim, setClaim] = useState(record.warrantyClaimReference ?? '');
    const [due, setDue] = useState(record.dueOn ?? '');

    return (
        <form
            className="grid gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    assign(id).url,
                    {
                        assignee_id: assignee || null,
                        provider: provider || null,
                        warranty_claim_reference: claim || null,
                        due_on: due || null,
                        revision,
                    },
                    { preserveScroll: true },
                );
            }}
        >
            <SelectField
                label="Done by"
                value={assignee}
                onChange={setAssignee}
                options={members}
                empty="Nobody here (outside provider)"
                error={errors.assignee_id}
            />
            <TextField
                label="Outside provider (optional)"
                value={provider}
                onChange={setProvider}
                placeholder="Workshop or dealer"
            />
            <TextField
                label="Warranty claim reference (optional)"
                value={claim}
                onChange={setClaim}
                placeholder="When the supplier repairs it under warranty"
            />
            <TextField
                label="Needed by"
                type="date"
                value={due}
                onChange={setDue}
            />
            <div>
                <Button
                    type="submit"
                    size="sm"
                    variant="outline"
                    disabled={assignee === '' && provider.trim() === ''}
                >
                    {record.status === 'assigned'
                        ? 'Change the work order'
                        : 'Issue the work order'}
                </Button>
            </div>
        </form>
    );
}

function CompleteForm({
    id,
    revision,
    currentReading,
    onDone,
}: {
    id: string;
    revision: number;
    currentReading: Props['currentReading'];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const measure: 'odometer' | 'hour_meter' | '' =
        currentReading.odometer !== null
            ? 'odometer'
            : currentReading.hour_meter !== null
              ? 'hour_meter'
              : '';
    const [data, setData] = useState({
        work_done: '',
        parts_used: '',
        labour_hours: '',
        cost: '',
        cost_currency: '',
        reading: '',
        reading_measure: measure as string,
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));
    const blank = (v: string) => (v === '' ? null : v);

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    complete(id).url,
                    {
                        work_done: data.work_done,
                        parts_used: blank(data.parts_used),
                        labour_hours: blank(data.labour_hours),
                        cost: blank(data.cost),
                        cost_currency: blank(data.cost_currency),
                        reading: blank(data.reading),
                        reading_measure: data.reading
                            ? blank(data.reading_measure)
                            : null,
                        revision,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <TextArea
                label="What was done"
                value={data.work_done}
                onChange={(work_done) => set({ work_done })}
                error={errors.work_done}
                className="sm:col-span-2"
                rows={3}
            />
            <TextArea
                label="Parts used"
                value={data.parts_used}
                onChange={(parts_used) => set({ parts_used })}
                className="sm:col-span-2"
                rows={2}
            />
            <TextField
                label="Labour hours"
                type="number"
                value={data.labour_hours}
                onChange={(labour_hours) => set({ labour_hours })}
                error={errors.labour_hours}
            />
            <div className="grid grid-cols-[1fr_6rem] gap-2">
                <TextField
                    label="Cost"
                    type="number"
                    value={data.cost}
                    onChange={(cost) => set({ cost })}
                    error={errors.cost}
                />
                <TextField
                    label="Currency"
                    value={data.cost_currency}
                    onChange={(cost_currency) =>
                        set({ cost_currency: cost_currency.toUpperCase() })
                    }
                    error={errors.cost_currency}
                    placeholder="SSP"
                />
            </div>
            <SelectField
                label="Meter"
                value={data.reading_measure}
                onChange={(reading_measure) => set({ reading_measure })}
                options={[
                    { value: 'odometer', label: 'Odometer (km)' },
                    { value: 'hour_meter', label: 'Hour meter (h)' },
                ]}
                empty="No reading"
            />
            <TextField
                label="Reading at the service"
                type="number"
                value={data.reading}
                onChange={(reading) => set({ reading })}
                error={errors.reading}
                hint={
                    data.reading_measure === 'odometer' &&
                    currentReading.odometer !== null
                        ? `Last recorded ${currentReading.odometer} km`
                        : data.reading_measure === 'hour_meter' &&
                            currentReading.hour_meter !== null
                          ? `Last recorded ${currentReading.hour_meter} h`
                          : undefined
                }
            />
            <p className="text-xs text-muted-foreground sm:col-span-2">
                The cost is kept in the currency it was paid in. Someone else
                verifies the work before the asset is back in use.
            </p>
            <div className="sm:col-span-2">
                <Button type="submit" disabled={data.work_done.trim() === ''}>
                    Work completed
                </Button>
            </div>
        </form>
    );
}
