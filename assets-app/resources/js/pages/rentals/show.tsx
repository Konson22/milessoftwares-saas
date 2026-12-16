import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Detail, TextArea, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { PartyRow, RentalLabels, RentalRow } from '@/components/rentals';
import { RentalStatus } from '@/components/rentals';
import { History, Toggle, WorkFiles } from '@/components/work';
import type { HistoryEvent, WorkFile } from '@/lib/work';
import type { RentalIssue, RentalItemRow } from '@/components/rental-items';
import { RentalItemsPanel, RentalWorkPanel } from '@/components/rental-items';
import type { ContextEntry } from '@/components/rental-items';
import {
    cancel,
    close as closeRoute,
    edit,
    extend,
    index,
    reserve,
} from '@/routes/rentals';
import * as files from '@/routes/rentals/files';

type Props = {
    agreement: RentalRow & {
        terms: string | null;
        maintenanceBy: string;
        maintenanceNote: string | null;
        pickupLocation: string | null;
        returnLocation: string | null;
        department: string | null;
        createdBy: string;
        reservedBy: string | null;
        cancelledReason: string | null;
        endsAtInput: string;
        revision: number;
        party: PartyRow;
    };
    items: RentalItemRow[];
    issues: RentalIssue[];
    itemEntries?: Record<string, ContextEntry[]>;
    canRecord?: boolean;
    maintenance: {
        id: string;
        reference: string;
        title: string;
        status: string;
        asset: string;
    }[];
    conditions: Record<string, string>;
    severities: Record<string, string>;
    restrictions: Record<string, string>;
    me: string | null;
    closedBy: string | null;
    closingNote: string | null;
    extensions: {
        id: string;
        from: string;
        to: string;
        reason: string;
        by: string;
        at: string | null;
    }[];
    files: WorkFile[];
    history: HistoryEvent[];
    labels: RentalLabels;
    can: {
        edit: boolean;
        reserve: boolean;
        cancel: boolean;
        extend: boolean;
        files: boolean;
        handover: boolean;
        return: boolean;
        report: boolean;
        verify: boolean;
        close: boolean;
    };
};

function ExtendForm({
    id,
    current,
    onDone,
}: {
    id: string;
    current: string;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({ new_ends_at: current, reason: '' });

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(extend(id).url, data, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            <TextField
                label="New agreed return"
                type="datetime-local"
                value={data.new_ends_at}
                onChange={(new_ends_at) =>
                    setData((d) => ({ ...d, new_ends_at }))
                }
                error={errors.new_ends_at}
            />
            <TextArea
                label="Why"
                value={data.reason}
                onChange={(reason) => setData((d) => ({ ...d, reason }))}
                error={errors.reason}
            />
            <p className="text-xs text-muted-foreground">
                Refused if an asset is booked on another agreement in the added
                time. The earlier date stays in the extension history.
            </p>
            <div>
                <Button type="submit">Extend</Button>
            </div>
        </form>
    );
}

/** One rental agreement (ADR-0035 R1). */
export default function RentalShow({
    agreement: a,
    items,
    itemEntries = {},
    canRecord = false,
    extensions,
    files: fileRows,
    history,
    labels,
    can,
    issues,
    maintenance,
    conditions,
    severities,
    restrictions,
    me,
    closedBy,
    closingNote,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;

    return (
        <>
            <Head title={a.reference} />
            <PageHeader
                title={`${a.reference} · ${a.party.name}`}
                description={
                    <>
                        <Link href={index()} className="hover:underline">
                            Rentals & hire
                        </Link>{' '}
                        · {labels.directions[a.direction]} · {a.startsAt} to{' '}
                        {a.endsAt}
                    </>
                }
                badges={<RentalStatus row={a} labels={labels} />}
                actions={
                    <div className="flex flex-wrap gap-2">
                        {can.close && (
                            <ActionButton
                                url={closeRoute(a.id).url}
                                label="Close agreement"
                                reason="Closing note (optional)"
                                reasonOptional
                            />
                        )}
                        {can.reserve && (
                            <ActionButton
                                url={reserve(a.id).url}
                                label="Reserve"
                            />
                        )}
                        {can.extend && (
                            <Toggle label="Extend" variant="outline">
                                {(done) => (
                                    <ExtendForm
                                        id={a.id}
                                        current={a.endsAtInput}
                                        onDone={done}
                                    />
                                )}
                            </Toggle>
                        )}
                        {can.edit && (
                            <Button asChild variant="outline">
                                <Link href={edit(a.id)}>Change</Link>
                            </Button>
                        )}
                        {can.cancel && (
                            <ActionButton
                                url={cancel(a.id).url}
                                label="Cancel"
                                reason="Why is it cancelled?"
                                variant="outline"
                            />
                        )}
                    </div>
                }
            />
            {errors.agreement && (
                <p className="mb-4 text-sm text-destructive">
                    {errors.agreement}
                </p>
            )}
            {errors.resource_ids && (
                <p className="mb-4 text-sm text-destructive">
                    {errors.resource_ids}
                </p>
            )}

            <div className="grid gap-6 lg:grid-cols-3">
                <div className="grid content-start gap-6 lg:col-span-2">
                    <RentalItemsPanel
                        rental={a.id}
                        rows={items}
                        can={can}
                        me={me}
                        options={{ conditions, severities, restrictions }}
                        entries={itemEntries}
                        canRecord={canRecord}
                    />
                    <RentalWorkPanel
                        issues={issues}
                        maintenance={maintenance}
                        maintenanceBy={labels.maintenanceBy[a.maintenanceBy]}
                    />

                    <Panel>
                        <PanelHeader title="Terms" />
                        <PanelBody className="grid gap-3 text-sm">
                            <p className="whitespace-pre-line">
                                {a.terms ?? 'No terms written.'}
                            </p>
                            <p>
                                <span className="font-medium">
                                    Maintained by:
                                </span>{' '}
                                {labels.maintenanceBy[a.maintenanceBy]}
                                {a.maintenanceNote && ` · ${a.maintenanceNote}`}
                            </p>
                        </PanelBody>
                    </Panel>

                    <Panel>
                        <PanelHeader title="Contract and documents" />
                        <PanelBody className="grid gap-4">
                            <WorkFiles
                                files={fileRows}
                                uploadUrl={files.store(a.id).url}
                                removeUrl={(id) => files.destroy(id).url}
                                kind="document"
                                canAdd={can.files}
                                canRemove={can.files}
                                label="Documents"
                            />
                            <WorkFiles
                                files={fileRows}
                                uploadUrl={files.store(a.id).url}
                                removeUrl={(id) => files.destroy(id).url}
                                kind="photo"
                                canAdd={can.files}
                                canRemove={can.files}
                                label="Photos"
                            />
                            {!can.files && fileRows.length === 0 && (
                                <p className="text-sm text-muted-foreground">
                                    No documents.
                                </p>
                            )}
                        </PanelBody>
                    </Panel>

                    {extensions.length > 0 && (
                        <Panel>
                            <PanelHeader
                                title={`Extensions (${extensions.length})`}
                            />
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <tbody>
                                        {extensions.map((e) => (
                                            <tr
                                                key={e.id}
                                                className="border-b last:border-0"
                                            >
                                                <td className="px-4 py-2 whitespace-nowrap">
                                                    {e.from} → {e.to}
                                                </td>
                                                <td className="px-4 py-2">
                                                    {e.reason}
                                                </td>
                                                <td className="px-4 py-2 text-muted-foreground">
                                                    {e.by}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </Panel>
                    )}

                    <History events={history} />
                </div>

                <div className="grid content-start gap-6">
                    <Panel>
                        <PanelHeader
                            title={
                                a.direction === 'outbound'
                                    ? 'Customer'
                                    : 'Provider'
                            }
                        />
                        <PanelBody className="grid gap-2 text-sm">
                            <p className="font-medium">{a.party.name}</p>
                            {[
                                a.party.contactPerson,
                                a.party.phone,
                                a.party.email,
                                a.party.address,
                            ]
                                .filter(Boolean)
                                .map((line) => (
                                    <p key={line}>{line}</p>
                                ))}
                        </PanelBody>
                    </Panel>
                    <Panel>
                        <PanelHeader title="Details" />
                        <PanelBody>
                            <dl className="grid gap-3">
                                <Detail label="Handed over at">
                                    {a.pickupLocation ?? '—'}
                                </Detail>
                                <Detail label="Returned to">
                                    {a.returnLocation ?? '—'}
                                </Detail>
                                <Detail label="Responsible">
                                    {a.responsible ?? '—'}
                                </Detail>
                                <Detail label="Department">
                                    {a.department ?? '—'}
                                </Detail>
                                <Detail label="Drafted by">
                                    {a.createdBy}
                                </Detail>
                                {a.reservedBy && (
                                    <Detail label="Reserved by">
                                        {a.reservedBy}
                                    </Detail>
                                )}
                                {closedBy && (
                                    <Detail label="Closed by">
                                        {closedBy}
                                        {closingNote && ` · ${closingNote}`}
                                    </Detail>
                                )}
                                {a.cancelledReason && (
                                    <Detail label="Cancelled">
                                        {a.cancelledReason}
                                    </Detail>
                                )}
                            </dl>
                        </PanelBody>
                    </Panel>
                </div>
            </div>
        </>
    );
}
