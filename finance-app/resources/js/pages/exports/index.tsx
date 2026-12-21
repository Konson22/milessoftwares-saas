import { Form, Head } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { download, full } from '@/routes/exports';

type Row = {
    id: string;
    name: string;
    kind: 'pdf' | 'full';
    status: 'queued' | 'running' | 'ready' | 'failed' | 'expired';
    rows: number | null;
    size: number | null;
    sha256: string | null;
    error: string | null;
    requestedAt: string;
    expiresAt: string | null;
};

const STATUS: Record<Row['status'], { label: string; tone: Tone }> = {
    queued: { label: 'Waiting', tone: 'warning' },
    running: { label: 'Building', tone: 'warning' },
    ready: { label: 'Ready', tone: 'success' },
    failed: { label: 'Failed', tone: 'danger' },
    expired: { label: 'Removed', tone: 'neutral' },
};

function size(bytes: number | null): string {
    if (bytes === null) {
        return '';
    }

    return bytes >= 1024 * 1024
        ? `${(bytes / 1024 / 1024).toFixed(1)} MB`
        : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

/**
 * Exports too big to wait for: long reports as PDF parts and the complete
 * export of the books. Each is kept for a week.
 */
export default function Exports({
    exports,
    canExportAll,
}: {
    exports: Row[];
    canExportAll: boolean;
}) {
    return (
        <>
            <Head title="Exports" />
            <PageHeader
                title="Exports"
                description="Large exports are prepared in the background and kept for a week, for you alone. A report with more rows than one PDF holds comes as a zip of PDF parts."
            />
            {canExportAll && (
                <Panel className="mb-3">
                    <PanelBody className="flex flex-wrap items-center justify-between gap-2">
                        <span className="text-sm">
                            The complete export of the books: every record type
                            as CSV, the documents and a manifest with checksums.
                        </span>
                        <Form {...full.form()} disableWhileProcessing>
                            <Button type="submit">
                                Prepare complete export
                            </Button>
                        </Form>
                    </PanelBody>
                </Panel>
            )}
            <Panel>
                {exports.length === 0 ? (
                    <EmptyState icon={Download} title="No exports yet">
                        Ask for a large PDF report or the complete export and it
                        appears here.
                    </EmptyState>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Export</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>Kept until</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {exports.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell>
                                        {row.name}
                                        <div className="text-xs text-muted-foreground">
                                            {row.kind === 'pdf'
                                                ? `PDF report, ${(row.rows ?? 0).toLocaleString()} rows`
                                                : 'Complete export'}
                                            {row.size !== null &&
                                                ` · ${size(row.size)}`}
                                            {row.sha256 &&
                                                ` · SHA-256 ${row.sha256.slice(0, 12)}…`}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={STATUS[row.status].tone}
                                        >
                                            {STATUS[row.status].label}
                                        </StatusBadge>
                                        {row.error && (
                                            <div className="text-xs text-destructive">
                                                {row.error}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell>{row.expiresAt}</TableCell>
                                    <TableCell className="text-right">
                                        {row.status === 'ready' && (
                                            <Button asChild size="sm">
                                                <a href={download.url(row.id)}>
                                                    Download
                                                </a>
                                            </Button>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </Panel>
        </>
    );
}
