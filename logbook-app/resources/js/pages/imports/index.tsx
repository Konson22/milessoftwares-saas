import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import * as imports from '@/routes/imports';

export type BatchRow = {
    id: string;
    reference: string;
    kind: string;
    kindLabel: string;
    status: string;
    statusLabel: string;
    file: string;
    total: number;
    valid: number;
    errors: number;
    warnings: number;
    imported: number;
    createdBy: string;
    createdAt: string | null;
    executedBy: string | null;
    executedAt: string | null;
};

type Props = {
    kinds: { value: string; label: string }[];
    batches: { data: BatchRow[] };
    maxRows: number;
};

export const STATUS_TONE: Record<
    string,
    'success' | 'warning' | 'neutral' | 'info'
> = {
    uploaded: 'info',
    validated: 'warning',
    executed: 'success',
    cancelled: 'neutral',
};

/**
 * Import (ADR-0039 E1, RFP brief §26): upload a CSV or Excel file, map its
 * columns, check every row, preview, then import. Nothing is written until
 * the import is confirmed.
 */
export default function Imports({ kinds, batches, maxRows }: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const [kind, setKind] = useState(kinds[0]?.value ?? '');
    const [file, setFile] = useState<File | null>(null);

    return (
        <>
            <Head title="Import" />
            <PageHeader
                title="Import"
                description={`Bring in assets, staff, offices and stores, and initial custody from CSV or Excel (up to ${maxRows} rows a file). Every row is checked by the same rules as the screens before anything is saved; existing records are never overwritten.`}
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <Panel>
                    <PanelHeader title="New import" />
                    <PanelBody>
                        <form
                            className="grid gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                if (file) {
                                    router.post(
                                        imports.store().url,
                                        { kind, file },
                                        { forceFormData: true },
                                    );
                                }
                            }}
                        >
                            <SelectField
                                label="What"
                                value={kind}
                                onChange={setKind}
                                options={kinds}
                                error={errors.kind}
                            />
                            <label className="grid gap-1 text-sm">
                                <span className="font-medium">File</span>
                                <input
                                    type="file"
                                    accept=".csv,.xlsx,text/csv"
                                    onChange={(e) =>
                                        setFile(e.target.files?.[0] ?? null)
                                    }
                                />
                                {errors.file && (
                                    <span className="text-destructive">
                                        {errors.file}
                                    </span>
                                )}
                            </label>
                            <div className="flex flex-wrap gap-2">
                                <Button type="submit" disabled={!file}>
                                    Upload
                                </Button>
                                {kind && (
                                    <Button variant="outline" asChild>
                                        <a href={imports.template(kind).url}>
                                            Download the template
                                        </a>
                                    </Button>
                                )}
                            </div>
                        </form>
                    </PanelBody>
                </Panel>
                <Panel className="lg:col-span-2">
                    <PanelHeader title="Import history" />
                    <PanelBody className="p-0">
                        {batches.data.length === 0 ? (
                            <p className="p-4 text-sm text-muted-foreground">
                                No imports yet.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {batches.data.map((b) => (
                                    <li
                                        key={b.id}
                                        className="flex flex-wrap items-center justify-between gap-2 px-4 py-2"
                                    >
                                        <div>
                                            <Link
                                                href={imports.show(b.id).url}
                                                className="font-medium hover:underline"
                                            >
                                                {b.reference} · {b.kindLabel}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                {b.file} · {b.total} rows ·{' '}
                                                {b.createdBy}
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-2 text-xs">
                                            {b.status === 'executed' && (
                                                <span>
                                                    {b.imported} imported
                                                </span>
                                            )}
                                            {b.errors > 0 && (
                                                <span>{b.errors} errors</span>
                                            )}
                                            <Badge tone={STATUS_TONE[b.status]}>
                                                {b.statusLabel}
                                            </Badge>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </PanelBody>
                </Panel>
            </div>
        </>
    );
}
