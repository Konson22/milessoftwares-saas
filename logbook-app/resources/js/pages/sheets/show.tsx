import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Printer,
    Archive,
    ArrowRight,
    BookOpen,
    Boxes,
    CalendarDays,
    ClipboardCheck,
    Copy,
    FileText,
    History,
    ListChecks,
    NotebookPen,
    Pencil,
    RotateCcw,
    TriangleAlert,
    X,
} from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import { useState } from 'react';
import { Button } from '@miles/ui/components/ui/button';
import { ActionButton } from '@/components/actions';
import { EntriesTable } from '@/components/entries-table';
import { useConfirm } from '@/components/dialogs';
import { Check, SelectField, Status, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import type { EntryRow, Option } from '@/lib/logbook';
import { useCan } from '@/lib/access';
import { formatDateTime } from '@/lib/logbook';
import { create as newEntry, index as entries } from '@/routes/entries';
import { index as exceptionsIndex } from '@/routes/exceptions';
import { show as logbookShow } from '@/routes/logbooks';
import { show as resourceShow } from '@/routes/resources';
import { index as reportsIndex, paper } from '@/routes/reports';
import { index as reviewsIndex } from '@/routes/reviews';
import * as sheetResources from '@/routes/sheets/resources';
import { archive, duplicate, restore, template } from '@/routes/sheets';
import * as draft from '@/routes/sheets/draft';
import * as thresholdRoutes from '@/routes/sheets/thresholds';

/** ADR-0037 A13: the sheet's entries in Reports, filtered to it. */
const SHEET_VIEWS = [
    ['table', 'Table'],
    ['calendar', 'Calendar'],
    ['timeline', 'Timeline'],
    ['sessions', 'Sessions'],
    ['measurement', 'Measurement'],
] as const;

type Props = {
    sheet: {
        id: string;
        name: string;
        code: string;
        description: string | null;
        instructions: string | null;
        status: string;
        reviewRequired: boolean;
        version: number | null;
        hasDraft: boolean;
        logbook: { id: string; name: string; status: string };
    };
    entries: EntryRow[];
    versions: {
        id: string;
        version: number;
        status: string;
        fields: number;
        publishedAt: string | null;
    }[];
    fields: {
        name: string;
        label: string;
        type: string;
        required: boolean;
        unit: string | null;
        range: [string | number | null, string | number | null] | null;
    }[];
    stats: {
        total: number;
        lastWeek: number;
        awaiting: number;
        returned: number;
        lastEntryAt: string | null;
        openExceptions: number;
        seriousExceptions: number;
    };
    canWrite: boolean;
    canManage: boolean;
    logbooks: Option[];
    /** ADR-0030: how entries on this sheet are recorded. */
    recordingMode: 'on_demand' | 'scheduled' | 'event';
    /** ADR-0031: the field naming the asset, the assets linked, and those a manager may link. */
    assetField: { label: string; type: string | null } | null;
    assets: {
        id: string;
        label: string;
        type: string;
        status: string;
        location: string | null;
    }[];
    assetOptions: Option[];
    /** ADR-0037 A7: warning and critical bands per number field. */
    thresholds?: Threshold[];
    numberFields?: Option[];
    members?: Option[];
};

type Threshold = {
    id: string;
    field: string;
    fieldLabel: string;
    unit: string | null;
    resourceId: string | null;
    resourceType: string | null;
    scope: string;
    warnMin: string | null;
    warnMax: string | null;
    criticalMin: string | null;
    criticalMax: string | null;
    actOn: 'warning' | 'critical';
    restrict: 'none' | 'restricted' | 'out_of_service';
    maintenance: boolean;
    notify: string[];
    notifyNames: string[];
    active: boolean;
};

const RECORDING: Record<Props['recordingMode'], string> = {
    on_demand: 'Recorded on demand',
    scheduled: 'Recorded on a schedule',
    event: 'Recorded per activity',
};

const TONES = {
    neutral: { bg: '#eef0f2', fg: '#3d4651' },
    clear: { bg: '#e6f2e6', fg: '#0b650a' },
    watch: { bg: '#fcefdc', fg: '#8a4b00' },
    alert: { bg: '#fbe5e7', fg: '#a10d19' },
} as const;

/**
 * One log sheet: what it records, how busy it is, its latest entries and
 * the versions of its template.
 */
export default function SheetShow({
    sheet,
    entries: rows,
    versions,
    fields,
    stats,
    canWrite,
    canManage,
    logbooks,
    recordingMode,
    assetField,
    assets,
    assetOptions,
    thresholds = [],
    numberFields = [],
    members = [],
}: Props) {
    const [copying, setCopying] = useState(false);
    const archived = sheet.status === 'archived';
    const can = useCan();
    const canReport = can('logbook.reports.view');
    const canExport = can('logbook.reports.export');

    return (
        <>
            <Head title={sheet.name} />
            <PageHeader
                title={sheet.name}
                actions={
                    <>
                        {canManage && (
                            <Button asChild variant="outline">
                                <Link href={template(sheet.id)}>
                                    <Pencil />{' '}
                                    {sheet.hasDraft
                                        ? 'Continue the draft'
                                        : 'Edit template'}
                                </Link>
                            </Button>
                        )}
                        {canWrite && (
                            <Button asChild>
                                <Link
                                    href={newEntry({
                                        query: { sheet: sheet.id },
                                    })}
                                >
                                    <NotebookPen /> New entry
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />

            <div className="grid gap-5">
                {/* What this sheet is. */}
                <section className="flex flex-col gap-4 rounded-lg border bg-card p-5 shadow-[0_1px_2px_#e3e3e3] sm:flex-row sm:items-start">
                    <span className="grid h-14 min-w-16 shrink-0 place-items-center rounded-xl bg-[#16202c] px-3 font-mono text-base font-semibold text-white">
                        {sheet.code}
                    </span>
                    <div className="grid min-w-0 flex-1 gap-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <Status value={sheet.status} />
                            <Link
                                href={logbookShow(sheet.logbook.id)}
                                className="inline-flex items-center gap-1 rounded-full bg-[#f1f3f5] px-2 py-0.5 text-xs font-medium text-[#3d4651] hover:bg-[#e6e9ec]"
                            >
                                <BookOpen className="size-3" />
                                {sheet.logbook.name}
                            </Link>
                            <Chip>
                                {sheet.version
                                    ? `Version ${sheet.version}`
                                    : 'Not published'}
                            </Chip>
                            <Chip>
                                {sheet.reviewRequired
                                    ? 'Entries are reviewed'
                                    : 'No review step'}
                            </Chip>
                            <Chip>{RECORDING[recordingMode]}</Chip>
                            {sheet.hasDraft && canManage && (
                                <span className="rounded-full bg-[#fcefdc] px-2 py-0.5 text-xs font-semibold text-[#8a4b00]">
                                    Unpublished changes
                                </span>
                            )}
                        </div>
                        <p
                            className={`text-sm ${sheet.description ? '' : 'text-muted-foreground'}`}
                        >
                            {sheet.description ?? 'No description yet.'}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {stats.lastEntryAt
                                ? `Last entry ${formatDateTime(stats.lastEntryAt)}`
                                : 'Nothing written yet'}
                        </p>
                    </div>
                </section>

                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <Stat
                        icon={NotebookPen}
                        label="Entries"
                        value={stats.total}
                        tone="neutral"
                    />
                    <Stat
                        icon={CalendarDays}
                        label="In the last 7 days"
                        value={stats.lastWeek}
                        tone="neutral"
                    />
                    <Stat
                        icon={ClipboardCheck}
                        label="Waiting for review"
                        value={stats.awaiting}
                        note={
                            stats.returned > 0
                                ? `${stats.returned} returned for correction`
                                : undefined
                        }
                        tone={stats.awaiting > 0 ? 'watch' : 'clear'}
                        href={
                            sheet.reviewRequired
                                ? reviewsIndex().url
                                : undefined
                        }
                    />
                    <Stat
                        icon={TriangleAlert}
                        label="Open exceptions"
                        value={stats.openExceptions}
                        note={
                            stats.seriousExceptions > 0
                                ? `${stats.seriousExceptions} high or critical`
                                : undefined
                        }
                        tone={
                            stats.seriousExceptions > 0
                                ? 'alert'
                                : stats.openExceptions > 0
                                  ? 'watch'
                                  : 'clear'
                        }
                        href={exceptionsIndex().url}
                    />
                </div>

                {canReport && stats.total > 0 && (
                    <nav
                        className="flex flex-wrap items-center gap-1.5"
                        aria-label="Views of this sheet"
                    >
                        <span className="mr-1 text-sm text-muted-foreground">
                            View its entries:
                        </span>
                        {SHEET_VIEWS.map(([view, label]) => (
                            <Button
                                key={view}
                                asChild
                                size="sm"
                                variant="outline"
                            >
                                <Link
                                    href={reportsIndex({
                                        query: { sheet: sheet.id, view },
                                    })}
                                >
                                    {label}
                                </Link>
                            </Button>
                        ))}
                        {canExport && (
                            <Button asChild size="sm" variant="outline">
                                <a
                                    href={
                                        paper({ query: { sheet: sheet.id } })
                                            .url
                                    }
                                >
                                    <Printer /> Print
                                </a>
                            </Button>
                        )}
                    </nav>
                )}

                <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start">
                    <Card
                        title="Latest entries"
                        icon={NotebookPen}
                        actions={
                            stats.total > 0 && (
                                <Button asChild size="sm" variant="ghost">
                                    <Link
                                        href={entries({
                                            query: {
                                                scope: 'all',
                                                sheet: sheet.id,
                                            },
                                        })}
                                    >
                                        All {stats.total.toLocaleString()}{' '}
                                        <ArrowRight />
                                    </Link>
                                </Button>
                            )
                        }
                    >
                        {rows.length === 0 ? (
                            <div className="grid justify-items-center gap-3 px-6 py-12 text-center">
                                <span className="grid size-12 place-items-center rounded-xl bg-[#eef0f2] text-[#3d4651]">
                                    <NotebookPen className="size-6" />
                                </span>
                                <p className="text-sm font-semibold">
                                    No entries yet
                                </p>
                                <p className="max-w-sm text-sm text-muted-foreground">
                                    {sheet.version
                                        ? 'Submitted entries appear here.'
                                        : 'Publish the template so people can write entries.'}
                                </p>
                                {canWrite && (
                                    <Button asChild>
                                        <Link
                                            href={newEntry({
                                                query: { sheet: sheet.id },
                                            })}
                                        >
                                            <NotebookPen /> Write the first
                                            entry
                                        </Link>
                                    </Button>
                                )}
                                {!sheet.version && canManage && (
                                    <Button asChild>
                                        <Link href={template(sheet.id)}>
                                            <Pencil /> Build the template
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <EntriesTable entries={rows} />
                        )}
                    </Card>

                    <div className="grid content-start gap-5">
                        {sheet.instructions && (
                            <Card title="Instructions" icon={FileText}>
                                <p className="px-4 py-3 text-sm whitespace-pre-line">
                                    {sheet.instructions}
                                </p>
                            </Card>
                        )}

                        <Card
                            title="What it records"
                            icon={ListChecks}
                            count={fields.length}
                        >
                            {fields.length === 0 ? (
                                <p className="px-4 py-4 text-sm text-muted-foreground">
                                    No published fields yet.
                                </p>
                            ) : (
                                <ul className="max-h-[22rem] divide-y divide-[#f0f0f0] overflow-y-auto">
                                    {fields.map((f) => (
                                        <li
                                            key={f.name}
                                            className="grid gap-0.5 px-4 py-2"
                                        >
                                            <span className="flex items-baseline justify-between gap-2 text-sm">
                                                <span className="truncate font-medium">
                                                    {f.label}
                                                    {f.required && (
                                                        <span
                                                            className="ml-0.5 text-[#a10d19]"
                                                            title="Required"
                                                        >
                                                            *
                                                        </span>
                                                    )}
                                                </span>
                                                <span className="shrink-0 text-xs text-muted-foreground">
                                                    {f.type}
                                                    {f.unit && ` · ${f.unit}`}
                                                </span>
                                            </span>
                                            {f.range && (
                                                <span className="text-xs text-muted-foreground">
                                                    Normal range{' '}
                                                    {f.range[0] ?? '…'} –{' '}
                                                    {f.range[1] ?? '…'}
                                                </span>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {fields.some((f) => f.required) && (
                                <p className="border-t border-[#ebebeb] px-4 py-2 text-xs text-muted-foreground">
                                    <span className="text-[#a10d19]">*</span>{' '}
                                    required
                                </p>
                            )}
                        </Card>

                        <Card
                            title="Template versions"
                            icon={History}
                            count={versions.length}
                        >
                            <ol className="grid gap-0 px-4 py-3">
                                {versions.map((v, i) => (
                                    <li key={v.id} className="flex gap-3">
                                        <span className="flex flex-col items-center">
                                            <span
                                                className={`mt-1 size-2.5 shrink-0 rounded-full ${v.status === 'published' ? 'bg-[#0e8a6c]' : v.status === 'draft' ? 'bg-[#d97706]' : 'bg-[#b0b6bd]'}`}
                                                aria-hidden
                                            />
                                            {i < versions.length - 1 && (
                                                <span className="w-px flex-1 bg-[#e3e6e9]" />
                                            )}
                                        </span>
                                        <span className="flex min-w-0 flex-1 items-start justify-between gap-2 pb-3">
                                            <span className="grid">
                                                <span className="text-sm font-medium">
                                                    Version {v.version}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    {v.fields}{' '}
                                                    {v.fields === 1
                                                        ? 'field'
                                                        : 'fields'}
                                                    {v.publishedAt &&
                                                        ` · ${formatDateTime(v.publishedAt)}`}
                                                </span>
                                            </span>
                                            <Status value={v.status} />
                                        </span>
                                    </li>
                                ))}
                            </ol>
                            <p className="border-t border-[#ebebeb] px-4 py-2 text-xs text-muted-foreground">
                                Published versions never change; each entry
                                keeps the version it was written with.
                            </p>
                        </Card>

                        {assetField && (
                            <AssetsCard
                                sheetId={sheet.id}
                                field={assetField}
                                assets={assets}
                                options={assetOptions}
                                canManage={canManage}
                            />
                        )}

                        {(thresholds.length > 0 ||
                            (canManage && numberFields.length > 0)) && (
                            <ThresholdsCard
                                sheetId={sheet.id}
                                thresholds={thresholds}
                                fields={numberFields}
                                assets={assets.map((a) => ({
                                    value: a.id,
                                    label: a.label,
                                }))}
                                members={members}
                                canManage={canManage}
                                hasAsset={!!assetField}
                            />
                        )}

                        {canManage && (
                            <Card title="Manage">
                                <div className="grid gap-2 p-4">
                                    <Button
                                        variant={
                                            copying ? 'secondary' : 'outline'
                                        }
                                        className="justify-start"
                                        onClick={() => setCopying(!copying)}
                                        aria-expanded={copying}
                                    >
                                        <Copy /> Duplicate this log sheet
                                    </Button>
                                    {copying && (
                                        <DuplicateForm
                                            sheetId={sheet.id}
                                            logbookId={sheet.logbook.id}
                                            name={sheet.name}
                                            logbooks={logbooks}
                                            onCancel={() => setCopying(false)}
                                        />
                                    )}
                                    {sheet.hasDraft &&
                                        sheet.version !== null && (
                                            <ActionButton
                                                url={
                                                    draft.destroy(sheet.id).url
                                                }
                                                method="delete"
                                                label="Discard unpublished changes"
                                                variant="outline"
                                                confirm="Discard the unpublished changes to this template?"
                                            />
                                        )}
                                    {archived ? (
                                        <ActionButton
                                            url={restore(sheet.id).url}
                                            label="Restore log sheet"
                                            variant="outline"
                                        />
                                    ) : (
                                        <ActionButton
                                            url={archive(sheet.id).url}
                                            label="Archive log sheet"
                                            variant="outline"
                                            confirm="Archive this log sheet? Its entries are kept and stay readable; nobody can write new ones."
                                        />
                                    )}
                                    <p className="flex items-start gap-1.5 text-xs text-muted-foreground">
                                        {archived ? (
                                            <RotateCcw className="mt-0.5 size-3 shrink-0" />
                                        ) : (
                                            <Archive className="mt-0.5 size-3 shrink-0" />
                                        )}
                                        {archived
                                            ? 'Restoring lets people write entries again.'
                                            : 'Archiving keeps every entry readable but stops new ones.'}
                                    </p>
                                </div>
                            </Card>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}

/**
 * ADR-0031: the assets this sheet records. Linked: entries offer only
 * these. None linked: any active asset of the field's category.
 */
function AssetsCard({
    sheetId,
    field,
    assets,
    options,
    canManage,
}: {
    sheetId: string;
    field: { label: string; type: string | null };
    assets: Props['assets'];
    options: Option[];
    canManage: boolean;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const confirm = useConfirm();
    const [picked, setPicked] = useState<string[]>([]);
    const kind = field.type ? field.type.toLowerCase() : 'resource';

    return (
        <Card title="Assets" icon={Boxes} count={assets.length}>
            <p className="px-4 pt-3 text-xs text-muted-foreground">
                {`Named in "${field.label}". `}
                {assets.length === 0
                    ? `Not limited: any active ${kind} is offered.`
                    : 'Only these are offered on new entries.'}
            </p>
            {assets.length > 0 && (
                <ul className="divide-y divide-[#ebebeb] px-4 py-2">
                    {assets.map((a) => (
                        <li
                            key={a.id}
                            className="flex items-center justify-between gap-2 py-1.5 text-sm"
                        >
                            <span className="min-w-0">
                                <Link
                                    href={resourceShow(a.id)}
                                    className="font-medium hover:underline"
                                >
                                    {a.label}
                                </Link>
                                {a.location && (
                                    <span className="block text-xs text-muted-foreground">
                                        {a.location}
                                    </span>
                                )}
                            </span>
                            <span className="flex items-center gap-1">
                                {a.status !== 'active' && (
                                    <Status value={a.status} />
                                )}
                                {canManage && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        aria-label={`Unlink ${a.label}`}
                                        onClick={async () => {
                                            if (
                                                await confirm({
                                                    title: `Unlink ${a.label}?`,
                                                    message:
                                                        'Past entries keep naming it. New entries on this sheet will no longer offer it.',
                                                    confirmLabel: 'Unlink',
                                                })
                                            ) {
                                                router.delete(
                                                    sheetResources.destroy({
                                                        sheet: sheetId,
                                                        resource: a.id,
                                                    }).url,
                                                    { preserveScroll: true },
                                                );
                                            }
                                        }}
                                    >
                                        <X />
                                    </Button>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {(errors.link || errors.resource_ids) && (
                <p className="px-4 text-xs text-destructive">
                    {errors.link ?? errors.resource_ids}
                </p>
            )}
            {canManage && options.length > 0 && (
                <form
                    className="grid gap-2 border-t border-[#ebebeb] p-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.post(
                            sheetResources.store(sheetId).url,
                            { resource_ids: picked },
                            {
                                preserveScroll: true,
                                onSuccess: () => setPicked([]),
                            },
                        );
                    }}
                >
                    <p className="text-xs font-medium">Link assets</p>
                    <div className="grid max-h-48 gap-1 overflow-y-auto">
                        {options.map((o) => (
                            <Check
                                key={o.value}
                                label={o.label}
                                checked={picked.includes(o.value)}
                                onChange={(on) =>
                                    setPicked(
                                        on
                                            ? [...picked, o.value]
                                            : picked.filter(
                                                  (x) => x !== o.value,
                                              ),
                                    )
                                }
                            />
                        ))}
                    </div>
                    <Button
                        type="submit"
                        size="sm"
                        variant="outline"
                        disabled={picked.length === 0}
                    >
                        {picked.length === 0
                            ? 'Link assets'
                            : `Link ${picked.length} ${picked.length === 1 ? 'asset' : 'assets'}`}
                    </Button>
                </form>
            )}
        </Card>
    );
}

function Chip({ children }: { children: ReactNode }) {
    return (
        <span className="rounded-full bg-[#f1f3f5] px-2 py-0.5 text-xs font-medium text-[#3d4651]">
            {children}
        </span>
    );
}

function Stat({
    icon: Icon,
    label,
    value,
    note,
    tone,
    href,
}: {
    icon: ComponentType<{ className?: string }>;
    label: string;
    value: number;
    note?: string;
    tone: keyof typeof TONES;
    href?: string;
}) {
    const t = TONES[tone];
    const body = (
        <>
            <span
                className="grid size-10 shrink-0 place-items-center rounded-lg"
                style={{ backgroundColor: t.bg, color: t.fg }}
            >
                <Icon className="size-5" />
            </span>
            <span className="grid min-w-0 flex-1">
                <span className="truncate text-xs font-medium text-muted-foreground">
                    {label}
                </span>
                <span className="text-2xl leading-tight font-semibold tabular-nums">
                    {value.toLocaleString()}
                </span>
                {note && (
                    <span className="truncate text-xs text-muted-foreground">
                        {note}
                    </span>
                )}
            </span>
            {href && (
                <ArrowRight className="size-4 shrink-0 text-muted-foreground" />
            )}
        </>
    );
    const className =
        'flex items-center gap-3 rounded-lg border bg-card p-4 shadow-[0_1px_2px_#e3e3e3]';

    return href ? (
        <Link href={href} className={`${className} hover:border-[#b9c0c7]`}>
            {body}
        </Link>
    ) : (
        <div className={className}>{body}</div>
    );
}

const RESTRICT: Record<Threshold['restrict'], string> = {
    none: 'No restriction',
    restricted: 'Restrict its use',
    out_of_service: 'Take it out of service',
};

function band(min: string | null, max: string | null, unit: string | null) {
    const u = unit ? ` ${unit}` : '';
    if (min !== null && max !== null) return `${min}–${max}${u}`;
    if (min !== null) return `≥ ${min}${u}`;
    if (max !== null) return `≤ ${max}${u}`;
    return '—';
}

/**
 * ADR-0037 A7: warning and critical bands for the sheet's number fields,
 * per asset, type or the whole sheet, and what a reading in them sets off.
 */
function ThresholdsCard({
    sheetId,
    thresholds,
    fields,
    assets,
    members,
    canManage,
    hasAsset,
}: {
    sheetId: string;
    thresholds: Threshold[];
    fields: Option[];
    assets: Option[];
    members: Option[];
    canManage: boolean;
    hasAsset: boolean;
}) {
    const confirm = useConfirm();
    const [editing, setEditing] = useState<Threshold | 'new' | null>(null);

    return (
        <Card
            title="Thresholds"
            icon={TriangleAlert}
            count={thresholds.length}
            actions={
                canManage &&
                editing === null && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setEditing('new')}
                    >
                        Add
                    </Button>
                )
            }
        >
            <p className="px-4 pt-3 text-xs text-muted-foreground">
                A reading in the warning band raises an exception; past a
                critical limit, a critical one. The most specific threshold
                applies: the asset's, then its type's, then the sheet's.
            </p>
            {thresholds.length > 0 && (
                <ul className="divide-y divide-[#ebebeb] px-4 py-2">
                    {thresholds.map((t) => (
                        <li key={t.id} className="grid gap-0.5 py-2 text-sm">
                            <span className="flex items-center justify-between gap-2">
                                <span className="font-medium">
                                    {t.fieldLabel} · {t.scope}
                                    {!t.active && ' (off)'}
                                </span>
                                {canManage && (
                                    <span className="flex gap-1">
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            aria-label="Change threshold"
                                            onClick={() => setEditing(t)}
                                        >
                                            <Pencil />
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            aria-label="Remove threshold"
                                            onClick={async () => {
                                                if (
                                                    await confirm({
                                                        title: 'Remove this threshold?',
                                                        message:
                                                            'Exceptions it raised stay. New readings use the next threshold, or the field’s normal range.',
                                                        confirmLabel: 'Remove',
                                                    })
                                                ) {
                                                    router.delete(
                                                        thresholdRoutes.destroy(
                                                            {
                                                                sheet: sheetId,
                                                                threshold: t.id,
                                                            },
                                                        ).url,
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }
                                            }}
                                        >
                                            <X />
                                        </Button>
                                    </span>
                                )}
                            </span>
                            <span className="text-xs text-muted-foreground">
                                Normal {band(t.warnMin, t.warnMax, t.unit)} ·
                                critical outside{' '}
                                {band(t.criticalMin, t.criticalMax, t.unit)}
                            </span>
                            {(t.restrict !== 'none' ||
                                t.maintenance ||
                                t.notify.length > 0) && (
                                <span className="text-xs text-muted-foreground">
                                    {t.actOn === 'warning'
                                        ? 'From the warning band: '
                                        : 'Past a critical limit: '}
                                    {[
                                        t.restrict !== 'none' &&
                                            RESTRICT[t.restrict].toLowerCase(),
                                        t.maintenance && 'request maintenance',
                                        t.notify.length > 0 &&
                                            `tell ${t.notifyNames.join(', ')}`,
                                    ]
                                        .filter(Boolean)
                                        .join(', ')}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {canManage && editing !== null && (
                <ThresholdForm
                    key={editing === 'new' ? 'new' : editing.id}
                    sheetId={sheetId}
                    initial={editing === 'new' ? null : editing}
                    fields={fields}
                    assets={assets}
                    members={members}
                    hasAsset={hasAsset}
                    onDone={() => setEditing(null)}
                />
            )}
        </Card>
    );
}

function ThresholdForm({
    sheetId,
    initial,
    fields,
    assets,
    members,
    hasAsset,
    onDone,
}: {
    sheetId: string;
    initial: Threshold | null;
    fields: Option[];
    assets: Option[];
    members: Option[];
    hasAsset: boolean;
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        field: initial?.field ?? fields[0]?.value ?? '',
        resource_id: initial?.resourceId ?? '',
        resource_type: initial?.resourceType ?? '',
        warn_min: initial?.warnMin ?? '',
        warn_max: initial?.warnMax ?? '',
        critical_min: initial?.criticalMin ?? '',
        critical_max: initial?.criticalMax ?? '',
        act_on: initial?.actOn ?? 'critical',
        restrict: initial?.restrict ?? 'none',
        maintenance: initial?.maintenance ?? false,
        notify: initial?.notify ?? [],
        active: initial?.active ?? true,
    });
    const set = (patch: Partial<typeof data>) => setData({ ...data, ...patch });
    const blank = (v: string) => (v === '' ? null : v);

    return (
        <form
            className="grid gap-3 border-t border-[#ebebeb] p-4"
            onSubmit={(e) => {
                e.preventDefault();
                const body = {
                    ...data,
                    resource_id: blank(data.resource_id),
                    resource_type: data.resource_id
                        ? null
                        : blank(data.resource_type),
                    warn_min: blank(data.warn_min),
                    warn_max: blank(data.warn_max),
                    critical_min: blank(data.critical_min),
                    critical_max: blank(data.critical_max),
                };
                const options = { preserveScroll: true, onSuccess: onDone };
                if (initial) {
                    router.put(
                        thresholdRoutes.update({
                            sheet: sheetId,
                            threshold: initial.id,
                        }).url,
                        body,
                        options,
                    );
                } else {
                    router.post(
                        thresholdRoutes.store(sheetId).url,
                        body,
                        options,
                    );
                }
            }}
        >
            <SelectField
                label="Field"
                value={data.field}
                onChange={(field) => set({ field })}
                options={fields}
                error={errors.field}
            />
            {hasAsset && (
                <>
                    <SelectField
                        label="For asset"
                        value={data.resource_id}
                        onChange={(resource_id) => set({ resource_id })}
                        options={assets}
                        empty="Not one asset"
                        error={errors.resource_id}
                    />
                    {!data.resource_id && (
                        <TextField
                            label="Or assets of type or category"
                            value={data.resource_type}
                            onChange={(resource_type) => set({ resource_type })}
                            hint="Empty: every asset on this sheet."
                        />
                    )}
                </>
            )}
            <div className="grid grid-cols-2 gap-2">
                <TextField
                    label="Normal from"
                    value={data.warn_min}
                    onChange={(warn_min) => set({ warn_min })}
                    inputMode="decimal"
                    error={errors.warn_min}
                />
                <TextField
                    label="Normal to"
                    value={data.warn_max}
                    onChange={(warn_max) => set({ warn_max })}
                    inputMode="decimal"
                    error={errors.warn_max}
                />
                <TextField
                    label="Critical below"
                    value={data.critical_min}
                    onChange={(critical_min) => set({ critical_min })}
                    inputMode="decimal"
                    error={errors.critical_min}
                />
                <TextField
                    label="Critical above"
                    value={data.critical_max}
                    onChange={(critical_max) => set({ critical_max })}
                    inputMode="decimal"
                    error={errors.critical_max}
                />
            </div>
            <SelectField
                label="Act"
                value={data.act_on}
                onChange={(act_on) =>
                    set({ act_on: act_on as Threshold['actOn'] })
                }
                options={[
                    { value: 'critical', label: 'Past a critical limit' },
                    { value: 'warning', label: 'From the warning band' },
                ]}
            />
            {hasAsset && (
                <>
                    <SelectField
                        label="The asset"
                        value={data.restrict}
                        onChange={(restrict) =>
                            set({ restrict: restrict as Threshold['restrict'] })
                        }
                        options={Object.entries(RESTRICT).map(
                            ([value, label]) => ({ value, label }),
                        )}
                        error={errors.restrict}
                    />
                    <Check
                        label="Request maintenance, with the issue linked"
                        checked={data.maintenance}
                        onChange={(maintenance) => set({ maintenance })}
                    />
                    {errors.maintenance && (
                        <p className="text-xs text-destructive">
                            {errors.maintenance}
                        </p>
                    )}
                </>
            )}
            <fieldset className="grid gap-1">
                <legend className="mb-1 text-sm font-medium">Tell</legend>
                <div className="grid max-h-40 gap-1 overflow-y-auto">
                    {members.map((m) => (
                        <Check
                            key={m.value}
                            label={m.label}
                            checked={data.notify.includes(m.value)}
                            onChange={(on) =>
                                set({
                                    notify: on
                                        ? [...data.notify, m.value]
                                        : data.notify.filter(
                                              (x) => x !== m.value,
                                          ),
                                })
                            }
                        />
                    ))}
                </div>
                {errors.notify && (
                    <p className="text-xs text-destructive">{errors.notify}</p>
                )}
            </fieldset>
            <Check
                label="On"
                checked={data.active}
                onChange={(active) => set({ active })}
            />
            <div className="flex gap-2">
                <Button type="submit">{initial ? 'Save' : 'Add'}</Button>
                <Button type="button" variant="ghost" onClick={onDone}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}

function Card({
    title,
    icon: Icon,
    count,
    actions,
    children,
}: {
    title: string;
    icon?: ComponentType<{ className?: string }>;
    count?: number;
    actions?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="overflow-hidden rounded-lg border bg-card shadow-[0_1px_2px_#e3e3e3]">
            <header className="flex items-center justify-between gap-2 border-b border-[#ebebeb] px-4 py-3">
                <h2 className="flex items-center gap-2 text-sm font-semibold">
                    {Icon && <Icon className="size-4 text-muted-foreground" />}
                    {title}
                    {count !== undefined && (
                        <span className="font-normal text-muted-foreground tabular-nums">
                            {count}
                        </span>
                    )}
                </h2>
                {actions}
            </header>
            {children}
        </section>
    );
}

function DuplicateForm({
    sheetId,
    logbookId,
    name,
    logbooks,
    onCancel,
}: {
    sheetId: string;
    logbookId: string;
    name: string;
    logbooks: Option[];
    onCancel: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        name: `${name} (copy)`,
        code: '',
        logbook_id: logbookId,
    });

    return (
        <form
            className="grid gap-3 rounded-lg border border-[#e3e6e9] bg-[#f8f9fa] p-3"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(duplicate(sheetId).url, data);
            }}
        >
            <TextField
                label="Name"
                value={data.name}
                onChange={(v) => setData({ ...data, name: v })}
                error={errors.name}
            />
            <TextField
                label="Code"
                value={data.code}
                onChange={(v) => setData({ ...data, code: v.toUpperCase() })}
                error={errors.code}
                required
            />
            <SelectField
                label="Into logbook"
                value={data.logbook_id}
                onChange={(v) => setData({ ...data, logbook_id: v })}
                options={logbooks}
            />
            <div className="flex justify-end gap-2">
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={onCancel}
                >
                    <X /> Cancel
                </Button>
                <Button type="submit" size="sm">
                    <Copy /> Create the copy
                </Button>
            </div>
        </form>
    );
}
