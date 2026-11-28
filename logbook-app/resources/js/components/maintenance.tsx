import { Link, router, usePage } from '@inertiajs/react';
import { Wrench } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Badge,
    Check,
    SelectField,
    TextArea,
    TextField,
} from '@/components/fields';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import { show, store } from '@/routes/maintenance';
import * as plans from '@/routes/resources/maintenance-plans';

export type MaintenanceLabels = {
    statuses: Record<string, string>;
    kinds: Record<string, string>;
    priorities: Record<string, string>;
};

export type MaintenanceRow = {
    id: string;
    reference: string;
    title: string;
    kind: 'corrective' | 'preventive';
    priority: string;
    status: string;
    overdue: boolean;
    resource: { id: string; label: string };
    assignee: string | null;
    provider: string | null;
    dueOn: string | null;
    createdAt: string | null;
    revision: number;
};

export type PlanRow = {
    id: string;
    title: string;
    description: string | null;
    every: string;
    intervalDays: number | null;
    intervalUsage: string | null;
    usageMeasure: 'odometer' | 'hour_meter' | null;
    leadDays: number;
    leadUsage: string | null;
    priority: string;
    takeOutOfService: boolean;
    active: boolean;
    lastDoneOn: string | null;
    lastDoneReading: string | null;
    dueOn: string | null;
    dueReading: number | null;
    reading: number | null;
    due: boolean;
};

export type AssetMaintenance = {
    plans: PlanRow[];
    records: MaintenanceRow[];
    openIssues: (Option & { severity: string })[];
    can: { request: boolean; plan: boolean };
    measures: Record<string, string>;
    labels: MaintenanceLabels;
};

const TONE: Record<
    string,
    'neutral' | 'info' | 'success' | 'warning' | 'danger'
> = {
    requested: 'warning',
    approved: 'info',
    assigned: 'info',
    in_progress: 'info',
    completed: 'warning',
    verified: 'success',
    rejected: 'neutral',
    cancelled: 'neutral',
};

export function MaintenanceStatus({
    status,
    labels,
    overdue = false,
}: {
    status: string;
    labels: MaintenanceLabels;
    overdue?: boolean;
}) {
    if (overdue) {
        return <Badge tone="danger">Overdue</Badge>;
    }

    return (
        <Badge tone={TONE[status] ?? 'neutral'}>
            {labels.statuses[status] ?? status}
        </Badge>
    );
}

export function MaintenanceTable({
    rows,
    labels,
    showAsset = true,
}: {
    rows: MaintenanceRow[];
    labels: MaintenanceLabels;
    showAsset?: boolean;
}) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead className="border-b text-left text-xs text-muted-foreground">
                    <tr>
                        <th className="px-4 py-2 font-medium">Record</th>
                        {showAsset && (
                            <th className="px-4 py-2 font-medium">Asset</th>
                        )}
                        <th className="px-4 py-2 font-medium">Type</th>
                        <th className="px-4 py-2 font-medium">Priority</th>
                        <th className="px-4 py-2 font-medium">Done by</th>
                        <th className="px-4 py-2 font-medium">Due</th>
                        <th className="px-4 py-2 font-medium">Status</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((m) => (
                        <tr key={m.id} className="border-b last:border-0">
                            <td className="px-4 py-2">
                                <Link
                                    href={show(m.id)}
                                    className="font-medium hover:underline"
                                >
                                    {m.reference}
                                </Link>
                                <div className="text-muted-foreground">
                                    {m.title}
                                </div>
                            </td>
                            {showAsset && (
                                <td className="px-4 py-2">
                                    {m.resource.label}
                                </td>
                            )}
                            <td className="px-4 py-2">
                                {labels.kinds[m.kind]}
                            </td>
                            <td className="px-4 py-2">
                                {labels.priorities[m.priority]}
                            </td>
                            <td className="px-4 py-2">
                                {[m.assignee, m.provider]
                                    .filter(Boolean)
                                    .join(' · ') || '—'}
                            </td>
                            <td className="px-4 py-2 whitespace-nowrap">
                                {m.dueOn ?? '—'}
                            </td>
                            <td className="px-4 py-2">
                                <MaintenanceStatus
                                    status={m.status}
                                    labels={labels}
                                    overdue={m.overdue}
                                />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/** A maintenance request for one asset, covering some of its open issues. */
export function RequestMaintenanceForm({
    resourceId,
    resources,
    issues = [],
    issueIds = [],
    initialTitle = '',
    outOfService = false,
    onDone,
}: {
    resourceId?: string;
    resources?: Option[];
    issues?: Option[];
    issueIds?: string[];
    initialTitle?: string;
    outOfService?: boolean;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        resource_id: resourceId ?? '',
        title: initialTitle,
        description: '',
        priority: 'normal',
        due_on: '',
        take_out_of_service: outOfService,
        issue_ids: issueIds,
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    store().url,
                    { ...data, due_on: data.due_on || null },
                    { onSuccess: onDone },
                );
            }}
        >
            {resources && (
                <SelectField
                    label="Asset"
                    value={data.resource_id}
                    onChange={(resource_id) => set({ resource_id })}
                    options={resources}
                    empty="Choose an asset…"
                    error={errors.resource_id}
                    className="sm:col-span-2"
                />
            )}
            <TextField
                label="What needs doing"
                value={data.title}
                onChange={(title) => set({ title })}
                error={errors.title}
                className="sm:col-span-2"
                required
            />
            <TextArea
                label="Details"
                value={data.description}
                onChange={(description) => set({ description })}
                className="sm:col-span-2"
            />
            <SelectField
                label="Priority"
                value={data.priority}
                onChange={(priority) => set({ priority })}
                options={[
                    { value: 'low', label: 'Low' },
                    { value: 'normal', label: 'Normal' },
                    { value: 'high', label: 'High' },
                    { value: 'urgent', label: 'Urgent' },
                ]}
            />
            <TextField
                label="Needed by (optional)"
                type="date"
                value={data.due_on}
                onChange={(due_on) => set({ due_on })}
                error={errors.due_on}
            />
            {issues.length > 0 && (
                <div className="grid gap-2 sm:col-span-2">
                    <span className="text-sm font-medium">
                        Issues this covers
                    </span>
                    {issues.map((issue) => (
                        <Check
                            key={issue.value}
                            label={issue.label}
                            checked={data.issue_ids.includes(issue.value)}
                            onChange={(on) =>
                                set({
                                    issue_ids: on
                                        ? [...data.issue_ids, issue.value]
                                        : data.issue_ids.filter(
                                              (id) => id !== issue.value,
                                          ),
                                })
                            }
                        />
                    ))}
                    {errors.issue_ids && (
                        <p className="text-sm text-destructive">
                            {errors.issue_ids}
                        </p>
                    )}
                </div>
            )}
            <div className="sm:col-span-2">
                <Check
                    label="Under maintenance while the work runs (not available to use)"
                    checked={data.take_out_of_service}
                    onChange={(take_out_of_service) =>
                        set({ take_out_of_service })
                    }
                />
            </div>
            <p className="text-xs text-muted-foreground sm:col-span-2">
                A maintenance approver other than you approves it, then issues
                the work order.
            </p>
            <div className="sm:col-span-2">
                <Button type="submit">Request maintenance</Button>
            </div>
        </form>
    );
}

/** The asset page's Maintenance tab: plans and records. */
export function AssetMaintenancePanel({
    resourceId,
    data,
}: {
    resourceId: string;
    data: AssetMaintenance;
}) {
    return (
        <div className="grid gap-6">
            <Panel>
                <PanelHeader
                    title={`Preventive plans (${data.plans.length})`}
                    actions={
                        data.can.plan && (
                            <Toggle label="Add a plan" variant="outline">
                                {(done) => (
                                    <PlanForm
                                        resourceId={resourceId}
                                        measures={data.measures}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                        )
                    }
                />
                {data.plans.length === 0 ? (
                    <PanelBody>
                        <p className="text-sm text-muted-foreground">
                            No plan yet. A plan opens a maintenance record when
                            the service comes due, by date or by usage.
                        </p>
                    </PanelBody>
                ) : (
                    <PanelBody className="grid gap-3">
                        {data.plans.map((plan) => (
                            <div
                                key={plan.id}
                                className="flex flex-wrap items-start justify-between gap-3 rounded-md border p-3 text-sm"
                            >
                                <div className="grid gap-1">
                                    <div className="flex items-center gap-2 font-medium">
                                        {plan.title}
                                        {!plan.active && <Badge>Paused</Badge>}
                                        {plan.active && plan.due && (
                                            <Badge tone="warning">Due</Badge>
                                        )}
                                    </div>
                                    <div className="text-muted-foreground">
                                        {plan.every}
                                    </div>
                                    <div className="text-muted-foreground">
                                        Last done{' '}
                                        {plan.lastDoneOn ?? 'not recorded'}
                                        {plan.lastDoneReading !== null &&
                                            ` at ${plan.lastDoneReading}`}
                                        {plan.dueOn &&
                                            ` · next by ${plan.dueOn}`}
                                        {plan.dueReading !== null &&
                                            ` · next at ${plan.dueReading}${plan.reading !== null ? ` (now ${plan.reading})` : ''}`}
                                    </div>
                                </div>
                                {data.can.plan && (
                                    <Toggle label="Edit" variant="outline">
                                        {(done) => (
                                            <PlanForm
                                                resourceId={resourceId}
                                                measures={data.measures}
                                                plan={plan}
                                                onDone={done}
                                            />
                                        )}
                                    </Toggle>
                                )}
                            </div>
                        ))}
                    </PanelBody>
                )}
            </Panel>

            <Panel>
                <PanelHeader
                    title={`Maintenance records (${data.records.length})`}
                    actions={
                        data.can.request && (
                            <Toggle label="Request maintenance">
                                {(done) => (
                                    <RequestMaintenanceForm
                                        resourceId={resourceId}
                                        issues={data.openIssues}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                        )
                    }
                />
                {data.records.length === 0 ? (
                    <EmptyState icon={Wrench} title="No maintenance yet">
                        Requests, work orders and preventive services of this
                        asset show here.
                    </EmptyState>
                ) : (
                    <MaintenanceTable
                        rows={data.records}
                        labels={data.labels}
                        showAsset={false}
                    />
                )}
            </Panel>
        </div>
    );
}

function PlanForm({
    resourceId,
    measures,
    plan,
    onDone,
}: {
    resourceId: string;
    measures: Record<string, string>;
    plan?: PlanRow;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        title: plan?.title ?? '',
        description: plan?.description ?? '',
        interval_days: plan?.intervalDays?.toString() ?? '',
        interval_usage: plan?.intervalUsage ?? '',
        usage_measure: plan?.usageMeasure ?? '',
        lead_days: (plan?.leadDays ?? 7).toString(),
        lead_usage: plan?.leadUsage ?? '',
        last_done_on: plan?.lastDoneOn ?? '',
        last_done_reading: plan?.lastDoneReading ?? '',
        priority: plan?.priority ?? 'normal',
        take_out_of_service: plan?.takeOutOfService ?? false,
        active: plan?.active ?? true,
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));
    const blank = (v: string) => (v === '' ? null : v);

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                const payload = {
                    ...data,
                    interval_days: blank(data.interval_days),
                    interval_usage: blank(data.interval_usage),
                    usage_measure: blank(data.usage_measure),
                    lead_usage: blank(data.lead_usage),
                    last_done_on: blank(data.last_done_on),
                    last_done_reading: blank(data.last_done_reading),
                };
                if (plan) {
                    router.put(
                        plans.update({ resource: resourceId, plan: plan.id })
                            .url,
                        payload,
                        { preserveScroll: true, onSuccess: onDone },
                    );
                } else {
                    router.post(plans.store(resourceId).url, payload, {
                        preserveScroll: true,
                        onSuccess: onDone,
                    });
                }
            }}
        >
            <TextField
                label="Service"
                value={data.title}
                onChange={(title) => set({ title })}
                error={errors.title}
                className="sm:col-span-2"
                placeholder="Oil and filter change"
                required
            />
            <TextArea
                label="What the service includes"
                value={data.description}
                onChange={(description) => set({ description })}
                className="sm:col-span-2"
            />
            <TextField
                label="Every (days)"
                type="number"
                value={data.interval_days}
                onChange={(interval_days) => set({ interval_days })}
                error={errors.interval_days}
            />
            <TextField
                label="Open it this many days early"
                type="number"
                value={data.lead_days}
                onChange={(lead_days) => set({ lead_days })}
                error={errors.lead_days}
            />
            <SelectField
                label="Or by usage on"
                value={data.usage_measure}
                onChange={(usage_measure) => set({ usage_measure })}
                options={Object.entries(measures).map(([value, label]) => ({
                    value,
                    label,
                }))}
                empty="No usage interval"
                error={errors.usage_measure}
            />
            <TextField
                label="Every (usage)"
                type="number"
                value={data.interval_usage}
                onChange={(interval_usage) => set({ interval_usage })}
                error={errors.interval_usage}
            />
            <TextField
                label="Last done on"
                type="date"
                value={data.last_done_on}
                onChange={(last_done_on) => set({ last_done_on })}
                hint="Empty: today, for a new plan."
            />
            <TextField
                label="Reading at the last service"
                type="number"
                value={data.last_done_reading}
                onChange={(last_done_reading) => set({ last_done_reading })}
                hint="Empty: the meter as it reads now."
            />
            <SelectField
                label="Priority"
                value={data.priority}
                onChange={(priority) => set({ priority })}
                options={[
                    { value: 'low', label: 'Low' },
                    { value: 'normal', label: 'Normal' },
                    { value: 'high', label: 'High' },
                    { value: 'urgent', label: 'Urgent' },
                ]}
            />
            <div className="grid content-end gap-2">
                <Check
                    label="Under maintenance during the service"
                    checked={data.take_out_of_service}
                    onChange={(take_out_of_service) =>
                        set({ take_out_of_service })
                    }
                />
                {plan && (
                    <Check
                        label="Active"
                        checked={data.active}
                        onChange={(active) => set({ active })}
                    />
                )}
            </div>
            <p className="text-xs text-muted-foreground sm:col-span-2">
                The first limit reached opens one approved preventive record;
                the next cycle counts from when that work is verified.
            </p>
            <div className="sm:col-span-2">
                <Button type="submit">{plan ? 'Save plan' : 'Add plan'}</Button>
            </div>
        </form>
    );
}
