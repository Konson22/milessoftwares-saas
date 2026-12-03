import { Head, Link, router } from '@inertiajs/react';
import { History } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Pagination } from '@/components/entries-table';
import { Badge, SelectField, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { Paginated } from '@/lib/logbook';
import * as routes from '@/routes/movements';
import { show as showAsset } from '@/routes/resources';

type Movement = {
    id: string;
    kind: string;
    kindLabel: string;
    asset: { id: string; label: string };
    fromHolder: string | null;
    toHolder: string | null;
    fromLocation: string | null;
    toLocation: string | null;
    occurredAt: string;
    reason: string | null;
    initiatedBy: string | null;
    approvedBy: string | null;
    executedBy: string | null;
    source: string | null;
    corrects: string | null;
    fromSide: string | null;
    toSide: string | null;
    fromCustodian: string | null;
    toCustodian: string | null;
    fromBranch: string | null;
    toBranch: string | null;
    condition: string | null;
    receivedBy: string | null;
};

type Filters = {
    asset: string | null;
    search: string | null;
    kind: string | null;
    from: string | null;
    to: string | null;
    from_side: string | null;
    to_side: string | null;
    branch: string | null;
};

type Props = {
    filters: Filters;
    kinds: Record<string, string>;
    sides: Record<string, string>;
    branches: { value: string; label: string }[];
    movements: Paginated<Movement>;
    can: { correct: boolean; export: boolean };
};

/**
 * The asset movement history (ADR-0039 phase B1, brief §17): every change
 * of custody or location, permanent. Mistakes get a correction row.
 */
export default function Movements({
    filters,
    kinds,
    sides,
    branches,
    movements,
    can,
}: Props) {
    const [f, setF] = useState({
        search: filters.search ?? '',
        kind: filters.kind ?? '',
        from: filters.from ?? '',
        to: filters.to ?? '',
        from_side: filters.from_side ?? '',
        to_side: filters.to_side ?? '',
        branch: filters.branch ?? '',
    });
    const sideOptions = Object.entries(sides).map(([value, label]) => ({
        value,
        label,
    }));
    /** "Office · Finance Manager · Juba" under a holder. */
    const detail = (
        side: string | null,
        custodian: string | null,
        branch: string | null,
        holder: string | null,
    ) =>
        [
            side && sides[side],
            custodian && custodian !== holder && `accountable ${custodian}`,
            branch,
        ]
            .filter(Boolean)
            .join(' · ');
    const query = Object.fromEntries(
        Object.entries({ ...f, asset: filters.asset ?? '' }).filter(
            ([, v]) => v !== '',
        ),
    );

    return (
        <>
            <Head title="Movement history" />
            <PageHeader
                title="Movement history"
                description="Every change of an asset's custodian or location: who asked, who approved, who did it and why. Nothing here is edited; a mistake is answered by a correction."
            />
            <Panel>
                <PanelBody>
                    <form
                        className="grid gap-3 md:grid-cols-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            router.get(routes.index().url, query, {
                                preserveState: true,
                            });
                        }}
                    >
                        <TextField
                            label="Asset, serial, holder or reference"
                            value={f.search}
                            onChange={(search) =>
                                setF((x) => ({ ...x, search }))
                            }
                        />
                        <SelectField
                            label="Movement"
                            value={f.kind}
                            onChange={(kind) => setF((x) => ({ ...x, kind }))}
                            options={Object.entries(kinds).map(
                                ([value, label]) => ({ value, label }),
                            )}
                            empty="Any"
                        />
                        <SelectField
                            label="From (assignment)"
                            value={f.from_side}
                            onChange={(from_side) =>
                                setF((x) => ({ ...x, from_side }))
                            }
                            options={sideOptions}
                            empty="Any"
                        />
                        <SelectField
                            label="To (assignment)"
                            value={f.to_side}
                            onChange={(to_side) =>
                                setF((x) => ({ ...x, to_side }))
                            }
                            options={sideOptions}
                            empty="Any"
                        />
                        {branches.length > 1 && (
                            <SelectField
                                label="Branch (either side)"
                                value={f.branch}
                                onChange={(branch) =>
                                    setF((x) => ({ ...x, branch }))
                                }
                                options={branches}
                                empty="Any"
                            />
                        )}
                        <TextField
                            label="From"
                            type="date"
                            value={f.from}
                            onChange={(from) => setF((x) => ({ ...x, from }))}
                        />
                        <TextField
                            label="To"
                            type="date"
                            value={f.to}
                            onChange={(to) => setF((x) => ({ ...x, to }))}
                        />
                        <div className="flex items-end gap-2">
                            <Button type="submit">Search</Button>
                            {can.export && (
                                <Button variant="outline" asChild>
                                    <a
                                        href={
                                            routes.exportMethod({ query }).url
                                        }
                                    >
                                        CSV
                                    </a>
                                </Button>
                            )}
                        </div>
                    </form>
                </PanelBody>
            </Panel>
            <Panel>
                {movements.data.length === 0 ? (
                    <PanelBody>
                        <EmptyState icon={History} title="No movements found" />
                    </PanelBody>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="border-b text-left text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        When
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Asset
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Movement
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        From
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        To
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        People
                                    </th>
                                    <th className="px-4 py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {movements.data.map((m) => (
                                    <tr
                                        key={m.id}
                                        className="border-b align-top last:border-0"
                                    >
                                        <td className="px-4 py-2 whitespace-nowrap">
                                            {new Date(
                                                m.occurredAt,
                                            ).toLocaleString()}
                                        </td>
                                        <td className="px-4 py-2">
                                            <Link
                                                href={showAsset(m.asset.id).url}
                                                className="underline-offset-2 hover:underline"
                                            >
                                                {m.asset.label}
                                            </Link>
                                        </td>
                                        <td className="px-4 py-2">
                                            <Badge
                                                tone={
                                                    m.kind === 'correction'
                                                        ? 'warning'
                                                        : 'neutral'
                                                }
                                            >
                                                {m.kindLabel}
                                            </Badge>
                                            {m.source && (
                                                <div className="text-xs text-muted-foreground">
                                                    {m.source}
                                                </div>
                                            )}
                                            {m.reason && (
                                                <div className="text-xs">
                                                    {m.reason}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-2">
                                            {m.fromHolder ?? '—'}
                                            <div className="text-xs text-muted-foreground">
                                                {m.fromLocation}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {detail(
                                                    m.fromSide,
                                                    m.fromCustodian,
                                                    m.fromBranch !== m.toBranch
                                                        ? m.fromBranch
                                                        : null,
                                                    m.fromHolder,
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2">
                                            {m.toHolder ?? '—'}
                                            <div className="text-xs text-muted-foreground">
                                                {m.toLocation ??
                                                    (m.kind ===
                                                    'transfer_dispatch'
                                                        ? 'In transit'
                                                        : '')}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {detail(
                                                    m.toSide,
                                                    m.toCustodian,
                                                    m.fromBranch !== m.toBranch
                                                        ? m.toBranch
                                                        : null,
                                                    m.toHolder,
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2 text-xs">
                                            {m.initiatedBy && (
                                                <div>
                                                    Asked: {m.initiatedBy}
                                                </div>
                                            )}
                                            {m.approvedBy && (
                                                <div>
                                                    Approved: {m.approvedBy}
                                                </div>
                                            )}
                                            {m.executedBy && (
                                                <div>Done: {m.executedBy}</div>
                                            )}
                                            {m.receivedBy && (
                                                <div>
                                                    Received: {m.receivedBy}
                                                </div>
                                            )}
                                            {m.condition && (
                                                <div>
                                                    Condition: {m.condition}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-2">
                                            {can.correct &&
                                                m.kind !== 'correction' && (
                                                    <ActionButton
                                                        url={
                                                            routes.correct(m.id)
                                                                .url
                                                        }
                                                        label="Correct"
                                                        reason="What was wrong, and what is right?"
                                                        variant="outline"
                                                    />
                                                )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination page={movements} />
            </Panel>
        </>
    );
}
