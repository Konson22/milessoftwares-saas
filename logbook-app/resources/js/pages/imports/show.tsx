import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Badge, SelectField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import * as imports from '@/routes/imports';
import type { BatchRow } from './index';
import { STATUS_TONE } from './index';

type Field = { key: string; label: string; required: boolean; hint: string };

type Row = {
    id: string;
    line: number;
    values: Record<string, string>;
    status: string;
    errors: Record<string, string>;
    warnings: string[];
    result: string | null;
};

type Props = {
    batch: BatchRow;
    headers: string[];
    mapping: Record<string, string>;
    fields: Field[];
    rows: Row[];
};

const ROW_TONE: Record<string, 'success' | 'warning' | 'danger' | 'neutral'> = {
    valid: 'success',
    imported: 'success',
    error: 'danger',
    failed: 'danger',
    pending: 'neutral',
};

/** One import: map columns, check, preview, import, results. */
export default function ImportShow({
    batch,
    headers,
    mapping,
    fields,
    rows,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const [map, setMap] = useState<Record<string, string>>({ ...mapping });
    const open = batch.status === 'uploaded' || batch.status === 'validated';
    const mapped = fields.filter((f) => map[f.key]);

    return (
        <>
            <Head title={`Import ${batch.reference}`} />
            <PageHeader
                title={`${batch.reference} · ${batch.kindLabel}`}
                description={`${batch.file} · ${batch.total} rows · uploaded by ${batch.createdBy}`}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge tone={STATUS_TONE[batch.status]}>
                            {batch.statusLabel}
                        </Badge>
                        {batch.errors > 0 && (
                            <Button variant="outline" asChild>
                                <a href={imports.errors(batch.id).url}>
                                    Rows with errors (CSV)
                                </a>
                            </Button>
                        )}
                        {open && (
                            <ActionButton
                                url={imports.cancel(batch.id).url}
                                label="Cancel"
                                variant="outline"
                                confirm="Cancel this import? Nothing has been imported."
                            />
                        )}
                    </div>
                }
            />
            <div className="grid gap-4">
                {errors.batch && (
                    <p className="text-sm text-destructive">{errors.batch}</p>
                )}
                {open && (
                    <Panel>
                        <PanelHeader
                            title="1. Columns"
                            description="Which column of the file holds each field. Required fields need a column."
                        />
                        <PanelBody>
                            <form
                                className="grid gap-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    router.post(
                                        imports.check(batch.id).url,
                                        { mapping: map },
                                        { preserveScroll: true },
                                    );
                                }}
                            >
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    {fields.map((f) => (
                                        <SelectField
                                            key={f.key}
                                            label={
                                                f.required
                                                    ? `${f.label} (required)`
                                                    : f.label
                                            }
                                            value={map[f.key] ?? ''}
                                            onChange={(header) =>
                                                setMap((m) => ({
                                                    ...m,
                                                    [f.key]: header,
                                                }))
                                            }
                                            options={headers.map((h) => ({
                                                value: h,
                                                label: h,
                                            }))}
                                            empty="Not in the file"
                                            hint={f.hint || undefined}
                                            error={errors[`mapping.${f.key}`]}
                                        />
                                    ))}
                                </div>
                                {errors.mapping && (
                                    <p className="text-sm text-destructive">
                                        {errors.mapping}
                                    </p>
                                )}
                                <div>
                                    <Button type="submit">
                                        2. Check every row
                                    </Button>
                                </div>
                            </form>
                        </PanelBody>
                    </Panel>
                )}
                {batch.status !== 'uploaded' && (
                    <Panel>
                        <PanelHeader
                            title={
                                batch.status === 'executed'
                                    ? 'Results'
                                    : '3. Preview'
                            }
                            description={
                                batch.status === 'executed'
                                    ? `${batch.imported} imported by ${batch.executedBy}; rows with errors were left out.`
                                    : `${batch.valid} rows ready, ${batch.errors} with errors, ${batch.warnings} with warnings. Only the ready rows are imported.`
                            }
                        />
                        {batch.status === 'validated' && batch.valid > 0 && (
                            <PanelBody>
                                <ActionButton
                                    url={imports.execute(batch.id).url}
                                    label={`4. Import ${batch.valid} rows`}
                                    confirm={`Import ${batch.valid} rows now?${batch.errors > 0 ? ` ${batch.errors} rows with errors are left out.` : ''}`}
                                />
                            </PanelBody>
                        )}
                    </Panel>
                )}
                <Panel>
                    <PanelHeader
                        title="Rows"
                        description={
                            rows.length < batch.total
                                ? `The first ${rows.length} of ${batch.total}.`
                                : undefined
                        }
                    />
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="border-b text-left text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2">Line</th>
                                    <th className="px-3 py-2">Outcome</th>
                                    {(mapped.length > 0
                                        ? mapped
                                        : fields.slice(0, 4)
                                    ).map((f) => (
                                        <th key={f.key} className="px-3 py-2">
                                            {f.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {rows.map((r) => (
                                    <tr key={r.id} className="align-top">
                                        <td className="px-3 py-2 tabular-nums">
                                            {r.line}
                                        </td>
                                        <td className="px-3 py-2">
                                            <Badge tone={ROW_TONE[r.status]}>
                                                {r.status}
                                            </Badge>
                                            {r.result && (
                                                <div className="text-xs">
                                                    {r.result}
                                                </div>
                                            )}
                                            {Object.entries(r.errors).map(
                                                ([k, m]) => (
                                                    <div
                                                        key={k}
                                                        className="text-xs text-destructive"
                                                    >
                                                        {fields.find(
                                                            (f) => f.key === k,
                                                        )?.label ?? k}
                                                        : {m}
                                                    </div>
                                                ),
                                            )}
                                            {r.warnings.map((w) => (
                                                <div
                                                    key={w}
                                                    className="text-xs text-amber-700"
                                                >
                                                    {w}
                                                </div>
                                            ))}
                                        </td>
                                        {(mapped.length > 0
                                            ? mapped
                                            : fields.slice(0, 4)
                                        ).map((f) => (
                                            <td
                                                key={f.key}
                                                className="px-3 py-2"
                                            >
                                                {map[f.key]
                                                    ? r.values[map[f.key]]
                                                    : ''}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>
            </div>
        </>
    );
}
