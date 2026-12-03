import { Head, Link, router, usePage } from '@inertiajs/react';
import { ShieldAlert } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Pagination } from '@/components/entries-table';
import { Badge, SelectField, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Tabs, Toggle } from '@/components/work';
import type { Option, Paginated } from '@/lib/logbook';
import * as routes from '@/routes/policy-exceptions';
import { show as showAsset } from '@/routes/resources';

type Row = {
    id: string;
    reference: string;
    holder: string;
    holderType: string;
    category: string | null;
    asset: string | null;
    rule: string | null;
    ruleVersion: number | null;
    limit: number | null;
    justification: string;
    status: string;
    statusLabel: string;
    effectiveFrom: string;
    expiresOn: string;
    requestedBy: string | null;
    approver: string | null;
    decidedBy: string | null;
    decisionNote: string | null;
    revokeReason: string | null;
    inUse: boolean;
    can: { decide: boolean; revoke: boolean; cancel: boolean; close: boolean };
};

type Flagged = {
    id: string;
    assetId: string;
    asset: string;
    holder: string;
    reason: string | null;
    flaggedAt: string | null;
};

type Props = {
    tab: string;
    counts: Record<string, number>;
    exceptions: Paginated<Row>;
    flagged: Flagged[];
    options: {
        categories: Option[];
        members: Option[];
        people: Option[];
        assets: Option[];
    } | null;
    can: { request: boolean };
};

const TABS = [
    { value: 'pending', label: 'To decide' },
    { value: 'active', label: 'Approved' },
    { value: 'closed', label: 'Ended' },
    { value: 'any', label: 'All' },
];

const TONE: Record<
    string,
    'neutral' | 'info' | 'success' | 'warning' | 'danger'
> = {
    pending: 'warning',
    approved: 'info',
    active: 'success',
    rejected: 'danger',
    revoked: 'danger',
    expired: 'neutral',
    closed: 'neutral',
    cancelled: 'neutral',
};

/**
 * Policy exceptions (ADR-0039 phase A, brief §14): a justified, approved
 * permission to hold one more asset of a category than the rule allows,
 * until an expiry date. Nobody decides their own request.
 */
export default function PolicyExceptions({
    tab,
    counts,
    exceptions,
    flagged,
    options,
    can,
}: Props) {
    return (
        <>
            <Head title="Policy exceptions" />
            <PageHeader
                title="Policy exceptions"
                description="Approved permissions to go over an allocation rule by one asset, until an expiry date. An expired or revoked exception authorizes nothing new, and the asset held under it is flagged for resolution."
            />
            {flagged.length > 0 && (
                <Panel>
                    <PanelHeader title="Allocations to resolve" />
                    <PanelBody>
                        <ul className="grid gap-2 text-sm">
                            {flagged.map((f) => (
                                <li key={f.id}>
                                    <Link
                                        href={showAsset(f.assetId).url}
                                        className="font-medium underline-offset-2 hover:underline"
                                    >
                                        {f.asset}
                                    </Link>{' '}
                                    held by {f.holder}: {f.reason}
                                </li>
                            ))}
                        </ul>
                    </PanelBody>
                </Panel>
            )}
            {can.request && options && (
                <Panel>
                    <PanelHeader title="Ask for an exception" />
                    <PanelBody>
                        <Toggle label="New request">
                            {(done) => (
                                <RequestForm options={options} onDone={done} />
                            )}
                        </Toggle>
                    </PanelBody>
                </Panel>
            )}
            <Tabs
                items={TABS.map((t) => ({
                    label:
                        counts[t.value] !== undefined
                            ? `${t.label} (${counts[t.value]})`
                            : t.label,
                    href: routes.index({ query: { tab: t.value } }).url,
                    active: tab === t.value,
                }))}
            />
            <Panel>
                {exceptions.data.length === 0 ? (
                    <PanelBody>
                        <EmptyState
                            icon={ShieldAlert}
                            title="No policy exceptions here"
                        />
                    </PanelBody>
                ) : (
                    <ul className="divide-y">
                        {exceptions.data.map((e) => (
                            <ExceptionItem key={e.id} row={e} />
                        ))}
                    </ul>
                )}
                <Pagination page={exceptions} />
            </Panel>
        </>
    );
}

function ExceptionItem({ row }: { row: Row }) {
    return (
        <li className="grid gap-2 px-4 py-3 text-sm">
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">{row.reference}</span>
                <Badge tone={TONE[row.status] ?? 'neutral'}>
                    {row.statusLabel}
                </Badge>
                {row.inUse && <Badge tone="info">In use</Badge>}
            </div>
            <div>
                <span className="font-medium">{row.holder}</span> ·{' '}
                {row.category}
                {row.asset && <> · {row.asset}</>}
            </div>
            <div className="text-muted-foreground">
                Rule “{row.rule}” v{row.ruleVersion} (limit {row.limit}) ·{' '}
                {row.effectiveFrom} → {row.expiresOn} · asked by{' '}
                {row.requestedBy}
                {row.approver && <> · to be decided by {row.approver}</>}
                {row.decidedBy && <> · decided by {row.decidedBy}</>}
            </div>
            <p className="whitespace-pre-line">{row.justification}</p>
            {row.decisionNote && (
                <p className="text-muted-foreground">
                    Decision note: {row.decisionNote}
                </p>
            )}
            {row.revokeReason && (
                <p className="text-muted-foreground">
                    Revoked: {row.revokeReason}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                {row.can.decide && (
                    <>
                        <ActionButton
                            url={
                                routes.decide({
                                    exception: row.id,
                                    decision: 'approve',
                                }).url
                            }
                            label="Approve"
                            reason="Note (optional)"
                            reasonOptional
                        />
                        <ActionButton
                            url={
                                routes.decide({
                                    exception: row.id,
                                    decision: 'reject',
                                }).url
                            }
                            label="Reject"
                            reason="Why is it rejected?"
                            variant="outline"
                        />
                    </>
                )}
                {row.can.revoke && (
                    <ActionButton
                        url={routes.revoke(row.id).url}
                        label="Revoke"
                        reason="Why is it revoked?"
                        variant="outline"
                    />
                )}
                {row.can.close && !row.inUse && (
                    <ActionButton
                        url={routes.close(row.id).url}
                        label="Close"
                        variant="outline"
                        confirm="Close this exception? It will authorize nothing more."
                    />
                )}
                {row.can.cancel && (
                    <ActionButton
                        url={routes.cancel(row.id).url}
                        label="Withdraw"
                        variant="outline"
                        confirm="Withdraw this request?"
                    />
                )}
            </div>
        </li>
    );
}

function RequestForm({
    options,
    onDone,
}: {
    options: NonNullable<Props['options']>;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        holder_type: 'user',
        holder_id: '',
        category_id: '',
        log_resource_id: '',
        justification: '',
        effective_from: '',
        expires_on: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 md:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(routes.store().url, data, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            <SelectField
                label="For"
                value={data.holder_type}
                onChange={(holder_type) => set({ holder_type, holder_id: '' })}
                options={[
                    { value: 'user', label: 'A member' },
                    { value: 'person', label: 'A person without a login' },
                ]}
            />
            <SelectField
                label={data.holder_type === 'user' ? 'Member' : 'Person'}
                value={data.holder_id}
                onChange={(holder_id) => set({ holder_id })}
                options={
                    data.holder_type === 'user'
                        ? options.members
                        : options.people
                }
                empty="Choose…"
                error={errors.holder_id}
            />
            <SelectField
                label="Asset category"
                value={data.category_id}
                onChange={(category_id) => set({ category_id })}
                options={options.categories}
                empty="Choose…"
                hint="Or name the asset below: its category is used."
                error={errors.category_id}
            />
            <SelectField
                label="Asset (optional)"
                value={data.log_resource_id}
                onChange={(log_resource_id) => set({ log_resource_id })}
                options={options.assets}
                empty="Any asset of the category"
                error={errors.log_resource_id}
            />
            <TextField
                label="From"
                type="date"
                value={data.effective_from}
                onChange={(effective_from) => set({ effective_from })}
                hint="Today if left empty."
                error={errors.effective_from}
            />
            <TextField
                label="Expires on (or review date)"
                type="date"
                value={data.expires_on}
                onChange={(expires_on) => set({ expires_on })}
                error={errors.expires_on}
            />
            <TextArea
                label="Justification"
                value={data.justification}
                onChange={(justification) => set({ justification })}
                error={errors.justification}
                className="md:col-span-2"
            />
            <div className="md:col-span-2">
                <Button type="submit">Send for approval</Button>
            </div>
        </form>
    );
}
