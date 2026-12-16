import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextArea } from '@/components/fields';
import { WorkFiles } from '@/components/work';
import type { WorkFile } from '@/lib/work';
import { operationalStatus } from '@/routes/resources';
import * as files from '@/routes/resources/files';

export type OperationalStatus =
    | 'available'
    | 'restricted'
    | 'under_maintenance'
    | 'out_of_service'
    | 'inactive';

export type AssetAvailability = {
    operationalStatus: OperationalStatus;
    operationalNote: string | null;
    operationalChangedAt: string | null;
    department: string | null;
    acquiredOn: string | null;
};

const TONE: Record<
    OperationalStatus,
    'success' | 'warning' | 'danger' | 'neutral'
> = {
    available: 'success',
    restricted: 'warning',
    under_maintenance: 'warning',
    out_of_service: 'danger',
    inactive: 'neutral',
};

/** The asset's operational status as a badge (ADR-0033 §2.6). */
export function OperationalBadge({
    status,
    labels,
}: {
    status: OperationalStatus;
    labels: Record<string, string>;
}) {
    return <Badge tone={TONE[status]}>{labels[status] ?? status}</Badge>;
}

/**
 * Whether the asset may be used, why not, and who owns it. Asset managers
 * change the status; every change, with its reason, is in the history.
 */
export function AvailabilityPanel({
    resourceId,
    asset,
    labels,
    canManage,
}: {
    resourceId: string;
    asset: AssetAvailability;
    labels: Record<string, string>;
    canManage: boolean;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [status, setStatus] = useState<string>(asset.operationalStatus);
    const [note, setNote] = useState(asset.operationalNote ?? '');
    const [busy, setBusy] = useState(false);
    const changed =
        status !== asset.operationalStatus ||
        note !== (asset.operationalNote ?? '');

    return (
        <Panel className="mb-4">
            <PanelHeader
                title="Availability"
                actions={
                    <OperationalBadge
                        status={asset.operationalStatus}
                        labels={labels}
                    />
                }
            />
            <PanelBody className="grid gap-4">
                <dl className="grid gap-3 text-sm sm:grid-cols-3">
                    <div>
                        <dt className="text-muted-foreground">Department</dt>
                        <dd>{asset.department ?? 'None'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Acquired on</dt>
                        <dd>{asset.acquiredOn ?? 'Not recorded'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            Status changed
                        </dt>
                        <dd>{asset.operationalChangedAt ?? 'Never'}</dd>
                    </div>
                    {asset.operationalNote && (
                        <div className="sm:col-span-3">
                            <dt className="text-muted-foreground">Why</dt>
                            <dd>{asset.operationalNote}</dd>
                        </div>
                    )}
                </dl>
                {canManage && (
                    <form
                        className="grid gap-3 sm:grid-cols-[14rem_minmax(0,1fr)_auto] sm:items-end"
                        onSubmit={(e) => {
                            e.preventDefault();
                            router.put(
                                operationalStatus(resourceId).url,
                                {
                                    operational_status: status,
                                    operational_note: note || null,
                                },
                                {
                                    preserveScroll: true,
                                    onStart: () => setBusy(true),
                                    onFinish: () => setBusy(false),
                                },
                            );
                        }}
                    >
                        <SelectField
                            label="Change status"
                            value={status}
                            onChange={setStatus}
                            options={Object.entries(labels).map(
                                ([value, label]) => ({ value, label }),
                            )}
                            error={errors.operational_status}
                        />
                        <TextArea
                            label={
                                status === 'available'
                                    ? 'Note (optional)'
                                    : 'Why (required)'
                            }
                            value={note}
                            onChange={setNote}
                            error={errors.operational_note}
                            rows={1}
                        />
                        <Button type="submit" disabled={!changed || busy}>
                            Save
                        </Button>
                    </form>
                )}
            </PanelBody>
        </Panel>
    );
}

/** Photos and documents of an asset (registration, insurance, manuals). */
export function AssetFilesPanel({
    files: list,
    canManage,
    resourceId,
}: {
    files: WorkFile[];
    canManage: boolean;
    resourceId: string;
}) {
    return (
        <Panel>
            <PanelHeader
                title="Photos and documents"
                description="Kept privately and shown only to people who can see this asset."
            />
            <PanelBody className="grid gap-6 sm:grid-cols-2">
                {(['photo', 'document'] as const).map((kind) => (
                    <div key={kind}>
                        <WorkFiles
                            files={list}
                            kind={kind}
                            label={kind === 'photo' ? 'Photos' : 'Documents'}
                            uploadUrl={files.store(resourceId).url}
                            removeUrl={(id) => files.destroy(id).url}
                            canAdd={canManage}
                            canRemove={canManage}
                        />
                        {!canManage && !list.some((f) => f.kind === kind) && (
                            <p className="text-sm text-muted-foreground">
                                {kind === 'photo'
                                    ? 'No photos.'
                                    : 'No documents.'}
                            </p>
                        )}
                    </div>
                ))}
            </PanelBody>
        </Panel>
    );
}
