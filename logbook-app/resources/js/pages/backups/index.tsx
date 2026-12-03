import { Head } from '@inertiajs/react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { Badge } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import * as backups from '@/routes/backups';

type BackupRow = {
    id: string;
    reference: string;
    trigger: string;
    status: string;
    size: number | null;
    files: number;
    rows: number | null;
    error: string | null;
    startedAt: string;
    finishedAt: string | null;
    verification: string | null;
    verifiedAt: string | null;
    restoreSeconds: number | null;
    problems: string[];
    by: string;
};

type Props = {
    backups: { data: BackupRow[] };
    settings: {
        enabled: boolean;
        time: string;
        retentionDays: number;
        keep: number;
        ownKey: boolean;
    };
    canManage: boolean;
};

const size = (bytes: number | null) =>
    bytes === null
        ? '—'
        : bytes > 1_048_576
          ? `${(bytes / 1_048_576).toFixed(1)} MB`
          : `${Math.max(1, Math.round(bytes / 1024))} KB`;

const when = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString() : '—';

/**
 * Backups (ADR-0039 E2, RFP brief §30): each one encrypted, each provable
 * by restoring it into an isolated database. A backup is only trusted once
 * its restoration has been verified.
 */
export default function Backups({ backups: list, settings, canManage }: Props) {
    return (
        <>
            <Head title="Backups" />
            <PageHeader
                title="Backups"
                description="Encrypted copies of this organization's records, documents and history. Verify a backup to prove it restores: it is rebuilt in an isolated database and every record and document is compared."
                actions={
                    canManage ? (
                        <ActionButton
                            url={backups.store().url}
                            label="Back up now"
                            confirm="Make a backup of this organization now?"
                        />
                    ) : undefined
                }
            />
            <div className="grid gap-4">
                <Panel>
                    <PanelHeader title="Schedule and retention" />
                    <PanelBody className="grid gap-1 text-sm">
                        <p>
                            {settings.enabled
                                ? `Every day at ${settings.time} (server time).`
                                : 'Scheduled backups are off: back up by hand.'}{' '}
                            Kept {settings.retentionDays} days; the newest{' '}
                            {settings.keep} are always kept.
                        </p>
                        {!settings.ownKey && (
                            <p className="text-amber-700">
                                No separate backup key is set: backups are
                                encrypted with a key derived from the
                                application key. Set LOGBOOK_BACKUP_KEY and keep
                                a copy away from the server.
                            </p>
                        )}
                    </PanelBody>
                </Panel>
                <Panel>
                    <PanelHeader title="History" />
                    <PanelBody className="p-0">
                        {list.data.length === 0 ? (
                            <p className="p-4 text-sm text-muted-foreground">
                                No backups yet.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {list.data.map((b) => (
                                    <li
                                        key={b.id}
                                        className="grid gap-1 px-4 py-3"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="font-medium">
                                                    {b.reference}
                                                </span>
                                                <Badge
                                                    tone={
                                                        b.status === 'succeeded'
                                                            ? 'success'
                                                            : b.status ===
                                                                'failed'
                                                              ? 'danger'
                                                              : 'neutral'
                                                    }
                                                >
                                                    {b.status}
                                                </Badge>
                                                {b.verification && (
                                                    <Badge
                                                        tone={
                                                            b.verification ===
                                                            'passed'
                                                                ? 'success'
                                                                : 'danger'
                                                        }
                                                    >
                                                        restore {b.verification}
                                                    </Badge>
                                                )}
                                            </div>
                                            {canManage &&
                                                b.status === 'succeeded' && (
                                                    <div className="flex gap-2">
                                                        <ActionButton
                                                            url={
                                                                backups.verify(
                                                                    b.id,
                                                                ).url
                                                            }
                                                            label="Verify by restoring"
                                                            variant="outline"
                                                        />
                                                        <Button
                                                            variant="outline"
                                                            asChild
                                                        >
                                                            <a
                                                                href={
                                                                    backups.download(
                                                                        b.id,
                                                                    ).url
                                                                }
                                                            >
                                                                Download
                                                            </a>
                                                        </Button>
                                                    </div>
                                                )}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {when(b.startedAt)} · {b.by} ·{' '}
                                            {size(b.size)} · {b.rows ?? '—'}{' '}
                                            records · {b.files} documents
                                            {b.verifiedAt &&
                                                ` · verified ${when(b.verifiedAt)} in ${b.restoreSeconds}s`}
                                        </div>
                                        {b.error && (
                                            <div className="text-xs text-destructive">
                                                {b.error}
                                            </div>
                                        )}
                                        {b.problems.map((p) => (
                                            <div
                                                key={p}
                                                className="text-xs text-destructive"
                                            >
                                                {p}
                                            </div>
                                        ))}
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
