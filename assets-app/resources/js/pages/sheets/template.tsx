import type { RequestPayload } from '@inertiajs/core';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    Copy,
    Eye,
    Pencil,
    Plus,
    Trash2,
    MapPin,
    CalendarClock,
    Fuel,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { PageHeader } from '@/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import type { Values } from '@/components/entry-fields';
import type { LocationSettings } from '@/lib/tracks';
import { EntryFields } from '@/components/entry-fields';
import {
    Check,
    Errors,
    Field,
    SelectField,
    TextArea,
    TextField,
} from '@/components/fields';
import type {
    FieldDef,
    FieldType,
    Option,
    ResourceOption,
} from '@/lib/logbook';
import {
    action,
    CONDITIONAL_TYPES,
    formatDateTime,
    nameFor,
} from '@/lib/logbook';
import { index as schedulesIndex } from '@/routes/schedules';
import { publish, show, update } from '@/routes/sheets';
import * as draft from '@/routes/sheets/draft';
import { useConfirm } from '@/components/dialogs';
import { CalcEditor, RulesEditor } from '@/components/sheet-logic-editors';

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
        categoryId: string | null;
        effectiveFrom: string | null;
        effectiveTo: string | null;
    };
    /** ADR-0037: logbook categories. */
    categories: { value: string; label: string }[];
    fields: FieldDef[];
    draftVersion: number | null;
    publishedVersion: number | null;
    types: { value: FieldType; label: string; settings: string[] }[];
    members: Option[];
    resources: ResourceOption[];
    /** GPS (ADR-0028): part of the draft, published with it. Null: no location. */
    location: LocationSettings | null;
    /** How the sheet is recorded (ADR-0030): part of the draft too. */
    recording: {
        mode: RecordingMode;
        shifts: ShiftSetting;
        activity: ActivitySettings | null;
        /** ADR-0031: the resource field naming the entry's asset. */
        subject: string | null;
        /** ADR-0032: only the people the asset is assigned to record it. */
        assignedOnly: boolean;
        /** Brief §45 D: entries keep a snapshot of the asset's day. */
        daySummary?: boolean;
        /** ADR-0032 §5: whether trips record their stops (event sheets only). */
        stops: StopsSetting;
        liveSchedules: boolean;
    };
    history: {
        id: string;
        action: string;
        user: string | null;
        details: Record<string, unknown> | null;
        at: string;
    }[];
};

/** A field in the editor: `key` keeps React rows stable while names change. */
type Row = FieldDef & { key: string; named: boolean };

let counter = 0;
const newKey = () => `row-${++counter}`;

/**
 * The template builder. Fields are a list: add, edit, reorder, remove.
 * Saving keeps a draft; publishing makes an immutable version that new
 * entries use. The preview is the real entry form.
 */
export default function Template({
    sheet,
    fields: initial,
    draftVersion,
    publishedVersion,
    types,
    members,
    resources,
    history,
    location: initialLocation,
    recording: initialRecording,
    categories,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const ask = useConfirm();
    const [rows, setRows] = useState<Row[]>(() =>
        initial.map((f) => ({ ...f, key: newKey(), named: true })),
    );
    const [open, setOpen] = useState<string | null>(null);
    const [tab, setTab] = useState<'fields' | 'preview' | 'settings'>('fields');
    const [busy, setBusy] = useState(false);
    const [dirty, setDirty] = useState(false);
    const [location, setLocation] = useState<LocationForm>(() => ({
        mode: initialLocation?.mode ?? 'off',
        required: initialLocation?.required ?? false,
        resource_required: initialLocation?.resource_required ?? false,
        accuracy_m: initialLocation?.accuracy_m
            ? String(initialLocation.accuracy_m)
            : '',
    }));
    const [recording, setRecording] = useState<RecordingMode>(
        initialRecording.mode,
    );
    const [activity, setActivity] = useState<ActivitySettings>(
        () => initialRecording.activity ?? NO_ACTIVITY,
    );
    const activityData = activity.measure === '' ? null : activity;
    const [shifts, setShifts] = useState<ShiftSetting>(
        initialRecording.shifts ?? 'off',
    );
    const [subject, setSubject] = useState(initialRecording.subject ?? '');
    const [stops, setStops] = useState<StopsSetting>(
        initialRecording.stops ?? 'off',
    );
    const [assignedOnly, setAssignedOnly] = useState(
        initialRecording.assignedOnly ?? false,
    );
    const [daySummary, setDaySummary] = useState(
        initialRecording.daySummary ?? false,
    );
    const [preview, setPreview] = useState<Values>({});
    const publishedNames = useMemo(
        () => new Set(publishedVersion ? initial.map((f) => f.name) : []),
        [initial, publishedVersion],
    );

    const typeLabel = (t: FieldType) =>
        types.find((x) => x.value === t)?.label ?? t;
    const settingsOf = (t: FieldType) =>
        types.find((x) => x.value === t)?.settings ?? [];

    const change = (next: Row[]) => {
        setRows(next);
        setDirty(true);
    };
    const patch = (key: string, values: Partial<Row>) =>
        change(rows.map((r) => (r.key === key ? { ...r, ...values } : r)));
    const move = (index: number, by: number) => {
        const next = [...rows];
        const [row] = next.splice(index, 1);
        next.splice(index + by, 0, row);
        change(next);
    };
    const add = (type: FieldType) => {
        const row: Row = {
            key: newKey(),
            named: false,
            name: '',
            label: '',
            type,
            required: false,
            ...(type === 'select_one' || type === 'select_multiple'
                ? { choices: [{ value: 'option_1', label: 'Option 1' }] }
                : {}),
            ...STARTING[type],
        };
        change([...rows, row]);
        setOpen(row.key);
        setTab('fields');
    };
    /**
     * An inspection item (ADR-0034 §17): Good, Fair, Defective or N/A.
     * A Defective answer opens an issue on the asset; a later Good never
     * closes one.
     */
    const addCondition = () => {
        const row = {
            key: newKey(),
            named: false,
            name: '',
            label: '',
            type: 'select_one',
            required: true,
            choices: [
                { value: 'good', label: 'Good' },
                { value: 'fair', label: 'Fair' },
                { value: 'defective', label: 'Defective' },
                { value: 'na', label: 'Not applicable' },
            ],
            exception_values: ['defective'],
            exception_severity: 'medium',
        } as Row;
        change([...rows, row]);
        setOpen(row.key);
        setTab('fields');
    };

    const payload = () =>
        rows.map(({ key: _key, named: _named, ...field }) => {
            void _key;
            void _named;
            const settings = settingsOf(field.type);
            const out: Record<string, unknown> = {
                name: field.name || nameFor(field.label),
                label: field.label,
                type: field.type,
                required: field.required,
            };
            if (field.help) out.help = field.help;
            for (const s of settings) {
                const v = (field as Record<string, unknown>)[s];
                if (v !== undefined && v !== '' && v !== null) out[s] = v;
            }
            // Conditions are not type settings: sent for every field.
            if (field.show_if) out.show_if = field.show_if;
            if (field.rules && field.rules.length > 0) out.rules = field.rules;
            if (field.type === 'table') {
                out.columns = (field.columns ?? []).map((c) => {
                    const col = { ...c } as Record<string, unknown>;
                    delete col.named;
                    if (!col.name) col.name = nameFor(String(col.label ?? ''));
                    return col;
                });
            }

            return out;
        });

    const save = async (andPublish: boolean) => {
        if (
            andPublish &&
            !(await ask({
                title: `Publish version ${(publishedVersion ?? 0) + 1}?`,
                message:
                    'New entries use it at once. It cannot be changed afterwards; earlier entries keep their own version.',
                confirmLabel: 'Publish',
            }))
        ) {
            return;
        }
        setBusy(true);
        const options = {
            preserveScroll: true,
            onSuccess: () => setDirty(false),
            onFinish: () => setBusy(false),
        };
        if (andPublish) {
            router.post(
                publish(sheet.id).url,
                {
                    fields: payload(),
                    location,
                    recording: {
                        mode: recording,
                        shifts,
                        activity: activityData,
                        subject: subject || null,
                        assigned_only: assignedOnly,
                        day_summary: daySummary,
                        stops: recording === 'event' ? stops : 'off',
                    },
                } as RequestPayload,
                options,
            );
        } else {
            router.put(
                draft.save(sheet.id).url,
                {
                    fields: payload(),
                    location,
                    recording: {
                        mode: recording,
                        shifts,
                        activity: activityData,
                        subject: subject || null,
                        assigned_only: assignedOnly,
                        day_summary: daySummary,
                        stops: recording === 'event' ? stops : 'off',
                    },
                } as RequestPayload,
                options,
            );
        }
    };

    const fieldErrors = (index: number) =>
        Object.entries(errors)
            .filter(
                ([k]) =>
                    k === `fields.${index}` || k.startsWith(`fields.${index}.`),
            )
            .map(([, v]) => v);

    const previewFields = payload() as FieldDef[];
    const editable =
        sheet.status !== 'archived' && sheet.logbook.status === 'active';

    return (
        <>
            <Head title={`Template · ${sheet.name}`} />
            <PageHeader
                title={`${sheet.name} template`}
                description={
                    <>
                        <Link href={show(sheet.id)} className="hover:underline">
                            {sheet.logbook.name} · {sheet.code}
                        </Link>{' '}
                        ·{' '}
                        {publishedVersion
                            ? `published version ${publishedVersion}`
                            : 'never published'}
                        {draftVersion &&
                            ` · editing draft version ${draftVersion}`}
                    </>
                }
                actions={
                    editable && (
                        <>
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => save(false)}
                            >
                                Save draft
                            </Button>
                            <Button
                                disabled={busy || rows.length === 0}
                                onClick={() => save(true)}
                            >
                                Publish version {(publishedVersion ?? 0) + 1}
                            </Button>
                        </>
                    )
                }
            />

            {!editable && (
                <p className="mb-4 rounded-md border bg-muted px-3 py-2 text-sm">
                    This sheet or its logsheet is archived. Restore it to change
                    the template.
                </p>
            )}
            {dirty && (
                <p className="mb-4 text-sm text-amber-700" role="status">
                    Unsaved changes. Save the draft or publish to keep them.
                </p>
            )}
            <Errors
                errors={Object.fromEntries(
                    Object.entries(errors).filter(
                        ([k]) =>
                            !/^fields\.\d/.test(k) &&
                            ![
                                'name',
                                'code',
                                'description',
                                'instructions',
                            ].includes(k),
                    ),
                )}
            />

            <div className="mt-2 mb-4 flex gap-1" role="tablist">
                {(['fields', 'preview', 'settings'] as const).map((t) => (
                    <button
                        key={t}
                        role="tab"
                        aria-selected={tab === t}
                        onClick={() => setTab(t)}
                        className={`rounded-md px-3 py-1.5 text-sm font-medium ${tab === t ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'}`}
                    >
                        {t === 'fields'
                            ? `Fields (${rows.length})`
                            : t === 'preview'
                              ? 'Preview'
                              : 'Sheet settings'}
                    </button>
                ))}
            </div>

            {tab === 'fields' && (
                <div className="grid gap-6 lg:grid-cols-3">
                    <div className="grid content-start gap-3 lg:col-span-2">
                        {rows.length === 0 && (
                            <Panel>
                                <PanelBody className="text-sm text-muted-foreground">
                                    No fields yet. Add the first one from the
                                    list.
                                </PanelBody>
                            </Panel>
                        )}
                        {rows.map((row, index) => {
                            const problems = fieldErrors(index);
                            const isOpen = open === row.key;

                            return (
                                <Panel
                                    key={row.key}
                                    className={
                                        problems.length > 0
                                            ? 'border-destructive'
                                            : undefined
                                    }
                                >
                                    <div className="flex items-center gap-2 px-4 py-3">
                                        <span className="w-6 text-xs text-muted-foreground tabular-nums">
                                            {index + 1}
                                        </span>
                                        <button
                                            type="button"
                                            className="grid flex-1 text-left"
                                            aria-expanded={isOpen}
                                            onClick={() =>
                                                setOpen(isOpen ? null : row.key)
                                            }
                                        >
                                            <span className="text-sm font-medium">
                                                {row.label || 'Untitled field'}
                                                {row.required && (
                                                    <span className="text-destructive">
                                                        {' '}
                                                        *
                                                    </span>
                                                )}
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                {typeLabel(row.type)} ·{' '}
                                                {row.name ||
                                                    nameFor(
                                                        row.label || 'field',
                                                    )}
                                            </span>
                                        </button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            aria-label="Move up"
                                            disabled={index === 0 || !editable}
                                            onClick={() => move(index, -1)}
                                        >
                                            <ArrowUp />
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            aria-label="Move down"
                                            disabled={
                                                index === rows.length - 1 ||
                                                !editable
                                            }
                                            onClick={() => move(index, 1)}
                                        >
                                            <ArrowDown />
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            aria-label="Edit"
                                            onClick={() =>
                                                setOpen(isOpen ? null : row.key)
                                            }
                                        >
                                            <Pencil />
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            aria-label="Duplicate"
                                            disabled={!editable}
                                            onClick={() => {
                                                const copy = {
                                                    ...row,
                                                    key: newKey(),
                                                    named: false,
                                                    name: '',
                                                    label: `${row.label} (copy)`,
                                                };
                                                const next = [...rows];
                                                next.splice(index + 1, 0, copy);
                                                change(next);
                                                setOpen(copy.key);
                                            }}
                                        >
                                            <Copy />
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            aria-label="Remove"
                                            disabled={!editable}
                                            onClick={async () => {
                                                const warn = publishedNames.has(
                                                    row.name,
                                                )
                                                    ? ' Entries already written keep their answer to it; new entries will not have it.'
                                                    : '';
                                                if (
                                                    await ask({
                                                        title: `Remove “${row.label || 'this field'}” from the draft?`,
                                                        message:
                                                            warn.trim() ||
                                                            undefined,
                                                        confirmLabel: 'Remove',
                                                        destructive: true,
                                                    })
                                                ) {
                                                    change(
                                                        rows.filter(
                                                            (r) =>
                                                                r.key !==
                                                                row.key,
                                                        ),
                                                    );
                                                }
                                            }}
                                        >
                                            <Trash2 />
                                        </Button>
                                    </div>
                                    {problems.length > 0 && !isOpen && (
                                        <p className="px-4 pb-3 text-xs text-destructive">
                                            {problems[0]}
                                        </p>
                                    )}
                                    {isOpen && (
                                        <PanelBody className="border-t">
                                            <FieldEditor
                                                row={row}
                                                at={`fields.${index}`}
                                                settings={settingsOf(row.type)}
                                                settingsOf={settingsOf}
                                                types={types}
                                                earlier={rows.slice(0, index)}
                                                errors={errors}
                                                locked={publishedNames.has(
                                                    row.name,
                                                )}
                                                onChange={(values) =>
                                                    patch(row.key, values)
                                                }
                                            />
                                        </PanelBody>
                                    )}
                                </Panel>
                            );
                        })}
                    </div>
                    <div className="grid content-start gap-6">
                        <RecordingPanel
                            value={recording}
                            shifts={shifts}
                            liveSchedules={initialRecording.liveSchedules}
                            editable={editable}
                            error={
                                errors['recording.mode'] ??
                                errors['recording.shifts'] ??
                                errors['recording.stops']
                            }
                            stops={stops}
                            onStops={(next) => {
                                setStops(next);
                                setDirty(true);
                            }}
                            onChange={(next) => {
                                setRecording(next);
                                setDirty(true);
                            }}
                            onShifts={(next) => {
                                setShifts(next);
                                setDirty(true);
                            }}
                        />
                        <SubjectPanel
                            value={subject}
                            fields={rows}
                            editable={editable}
                            error={
                                errors['recording.subject'] ??
                                errors['recording.assigned_only']
                            }
                            onChange={(next) => {
                                setSubject(next);
                                setDirty(true);
                            }}
                            assignedOnly={assignedOnly}
                            onAssignedOnly={(next) => {
                                setAssignedOnly(next);
                                setDirty(true);
                            }}
                            daySummary={daySummary}
                            onDaySummary={(next) => {
                                setDaySummary(next);
                                setDirty(true);
                            }}
                        />
                        <ActivityPanel
                            value={activity}
                            mode={recording}
                            fields={rows}
                            editable={editable}
                            error={errors['recording.activity']}
                            onChange={(next) => {
                                setActivity(next);
                                setDirty(true);
                            }}
                        />
                        <LocationPanel
                            value={location}
                            editable={editable}
                            errors={errors}
                            onChange={(next) => {
                                setLocation(next);
                                setDirty(true);
                            }}
                        />
                        {editable && (
                            <Panel>
                                <PanelHeader title="Add a field" />
                                <PanelBody className="grid grid-cols-2 gap-2">
                                    {types.map((t) => (
                                        <Button
                                            key={t.value}
                                            size="sm"
                                            variant="outline"
                                            className="justify-start"
                                            onClick={() => add(t.value)}
                                        >
                                            <Plus /> {t.label}
                                        </Button>
                                    ))}
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        className="col-span-2 justify-start"
                                        onClick={addCondition}
                                    >
                                        <Plus /> Inspection item (Good · Fair ·
                                        Defective · N/A)
                                    </Button>
                                </PanelBody>
                            </Panel>
                        )}
                        <Panel>
                            <PanelHeader title="Template history" />
                            <PanelBody>
                                {history.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        Nothing yet.
                                    </p>
                                ) : (
                                    <ol className="grid gap-2 text-sm">
                                        {history.map((h) => (
                                            <li key={h.id}>
                                                <strong>{h.user}</strong>{' '}
                                                {action(h.action)}
                                                {typeof h.details?.version ===
                                                    'number' &&
                                                    ` (v${h.details.version})`}
                                                <span className="block text-xs text-muted-foreground">
                                                    {formatDateTime(h.at)}
                                                </span>
                                            </li>
                                        ))}
                                    </ol>
                                )}
                            </PanelBody>
                        </Panel>
                    </div>
                </div>
            )}

            {tab === 'preview' && (
                <Panel className="max-w-3xl">
                    <PanelHeader
                        title={
                            <span className="flex items-center gap-2">
                                <Eye className="size-4" /> What contributors
                                will see
                            </span>
                        }
                        description="Try the form here; nothing is saved."
                    />
                    <PanelBody className="grid gap-5">
                        {sheet.instructions && (
                            <p className="rounded-md bg-muted p-3 text-sm whitespace-pre-line">
                                {sheet.instructions}
                            </p>
                        )}
                        <Field label="When did this happen?">
                            <Input type="datetime-local" className="max-w-xs" />
                        </Field>
                        <EntryFields
                            fields={previewFields}
                            values={preview}
                            onChange={(name, value) =>
                                setPreview((v) => ({ ...v, [name]: value }))
                            }
                            errors={{}}
                            members={members}
                            resources={resources}
                        />
                    </PanelBody>
                </Panel>
            )}

            {tab === 'settings' && (
                <SheetSettings sheet={sheet} categories={categories} />
            )}
        </>
    );
}

function FieldEditor({
    row,
    at,
    settings,
    settingsOf,
    types,
    earlier,
    errors,
    locked,
    inRow = false,
    onChange,
}: {
    row: EditableField;
    /** Where its errors are keyed: "fields.3", or "fields.3.columns.1" for a column. */
    at: string;
    settings: string[];
    settingsOf: (t: FieldType) => string[];
    types: Props['types'];
    /** The fields above this one: what its condition may name. */
    earlier: FieldDef[];
    errors: Record<string, string>;
    locked: boolean;
    /** A table's column: fewer types, and rules read the row. */
    inRow?: boolean;
    onChange: (values: Partial<Row>) => void;
}) {
    const e = (key: string) => errors[`${at}.${key}`];
    const numeric = ['integer', 'decimal', 'calculated'].includes(row.type);
    const answered = !['section', 'calculated'].includes(row.type);
    // What rules and calculations may read: fields above, sections left out.
    const readable = earlier.filter((f) => f.type !== 'section');
    const typeOptions = inRow
        ? types.filter((t) => COLUMN_TYPES.includes(t.value))
        : types;

    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <TextField
                label="Label"
                value={row.label}
                onChange={(label) =>
                    onChange({
                        label,
                        ...(row.named ? {} : { name: nameFor(label) }),
                    })
                }
                error={e('label')}
                required
            />
            <TextField
                label="Identifier"
                value={row.name}
                onChange={(name) =>
                    onChange({
                        name: name.toLowerCase().replace(/[^a-z0-9_]/g, '_'),
                        named: true,
                    })
                }
                error={e('name')}
                hint={
                    locked
                        ? 'Used by entries already written: keep it to keep their answers together in reports.'
                        : 'Stable name used in exports and reports.'
                }
            />
            <SelectField
                label="Type"
                value={row.type}
                onChange={(type) =>
                    onChange({
                        type: type as FieldType,
                        ...STARTING[type as FieldType],
                    })
                }
                options={typeOptions}
                error={e('type')}
            />
            <div className="flex items-end pb-2">
                {answered && (
                    <Check
                        label="Required"
                        checked={row.required}
                        onChange={(required) => onChange({ required })}
                    />
                )}
            </div>
            <TextArea
                label={
                    row.type === 'section'
                        ? 'Text under the heading'
                        : 'Help text'
                }
                value={row.help ?? ''}
                onChange={(help) => onChange({ help })}
                error={e('help')}
                rows={2}
                className="sm:col-span-2"
            />
            {settings.includes('placeholder') && (
                <TextField
                    label="Placeholder"
                    value={row.placeholder ?? ''}
                    onChange={(placeholder) => onChange({ placeholder })}
                />
            )}
            {settings.includes('max_length') && (
                <TextField
                    label="Maximum length"
                    value={row.max_length?.toString() ?? ''}
                    onChange={(v) =>
                        onChange({
                            max_length: v === '' ? undefined : Number(v),
                        })
                    }
                    error={e('max_length')}
                    inputMode="numeric"
                />
            )}
            {numeric && (
                <>
                    <TextField
                        label="Unit (e.g. °C, bar, litres)"
                        value={row.unit ?? ''}
                        onChange={(unit) => onChange({ unit })}
                        error={e('unit')}
                    />
                    <SelectField
                        label="In reports"
                        value={
                            row.summable === undefined
                                ? ''
                                : row.summable
                                  ? 'yes'
                                  : 'no'
                        }
                        onChange={(v) =>
                            onChange({
                                summable: v === '' ? undefined : v === 'yes',
                            })
                        }
                        options={[
                            {
                                value: 'yes',
                                label: 'Readings add up (litres, hours)',
                            },
                            {
                                value: 'no',
                                label: 'Never totalled (temperature, level)',
                            },
                        ]}
                        empty="Decide by the unit"
                        hint="Reports always show the average, lowest and highest; a total only for readings that add up."
                    />
                    <TextField
                        label="Normal range: from"
                        value={row.expected_min?.toString() ?? ''}
                        onChange={(expected_min) => onChange({ expected_min })}
                        error={e('expected_min')}
                        inputMode="decimal"
                    />
                    <TextField
                        label="Normal range: to"
                        value={row.expected_max?.toString() ?? ''}
                        onChange={(expected_max) => onChange({ expected_max })}
                        error={e('expected_max')}
                        inputMode="decimal"
                    />
                    <p className="-mt-2 text-xs text-muted-foreground sm:col-span-2">
                        A reading outside the normal range is still saved, and
                        is flagged for the reviewer. The limits below refuse a
                        value outright: use them only for impossible values.
                    </p>
                    {settings.includes('min') && (
                        <>
                            <TextField
                                label="Hard minimum"
                                value={row.min?.toString() ?? ''}
                                onChange={(min) => onChange({ min })}
                                error={e('min')}
                                inputMode="decimal"
                            />
                            <TextField
                                label="Hard maximum"
                                value={row.max?.toString() ?? ''}
                                onChange={(max) => onChange({ max })}
                                error={e('max')}
                                inputMode="decimal"
                            />
                        </>
                    )}
                </>
            )}
            {settings.includes('choices') && (
                <ChoicesEditor
                    choices={row.choices ?? []}
                    error={
                        e('choices') ??
                        Object.entries(errors).find(([k]) =>
                            k.startsWith(`${at}.choices.`),
                        )?.[1]
                    }
                    onChange={(choices) => onChange({ choices })}
                />
            )}
            {settings.includes('default') && (
                <DefaultEditor
                    row={row}
                    error={e('default')}
                    onChange={(value) => onChange({ default: value })}
                />
            )}
            {settings.includes('refers_to') && (
                <SelectField
                    label="Refers to"
                    value={row.refers_to ?? ''}
                    onChange={(v) =>
                        onChange({
                            refers_to: (v ||
                                undefined) as FieldDef['refers_to'],
                        })
                    }
                    options={[
                        { value: 'rental', label: 'Rental agreement' },
                        { value: 'booking', label: 'Booking' },
                        { value: 'checkout', label: 'Check-out' },
                        { value: 'entry', label: 'Logsheet entry' },
                        { value: 'task', label: 'Task' },
                    ]}
                    empty="Choose…"
                    error={e('refers_to')}
                    hint="People type or pick its reference; it must exist here. Started from a check-out or rental, it is filled in."
                />
            )}
            {settings.includes('resource_type') && (
                <TextField
                    label="Resource type or category (optional)"
                    value={row.resource_type ?? ''}
                    onChange={(resource_type) =>
                        onChange({ resource_type: resource_type || undefined })
                    }
                    error={e('resource_type')}
                    hint="Only resources of this type or category are offered, such as Car or Vehicles."
                />
            )}
            {settings.includes('items') && (
                <ChoicesEditor
                    legend="Checklist items"
                    addLabel="Add item"
                    choices={row.items ?? []}
                    error={
                        e('items') ??
                        Object.entries(errors).find(([k]) =>
                            k.startsWith(`${at}.items.`),
                        )?.[1]
                    }
                    onChange={(items) => onChange({ items })}
                />
            )}
            {settings.includes('scale') && (
                <>
                    <TextField
                        label="Scale (3 to 10)"
                        value={String(row.scale ?? 5)}
                        onChange={(v) => onChange({ scale: Number(v) || 5 })}
                        error={e('scale')}
                        inputMode="numeric"
                    />
                    <div className="grid grid-cols-2 gap-2">
                        <TextField
                            label="Word for 1"
                            value={row.low_label ?? ''}
                            onChange={(low_label) =>
                                onChange({ low_label: low_label || undefined })
                            }
                            placeholder="Poor"
                        />
                        <TextField
                            label="Word for the top"
                            value={row.high_label ?? ''}
                            onChange={(high_label) =>
                                onChange({
                                    high_label: high_label || undefined,
                                })
                            }
                            placeholder="Excellent"
                        />
                    </div>
                </>
            )}
            {row.type === 'calculated' && (
                <CalcEditor
                    calc={row.calc}
                    earlier={readable}
                    inRow={inRow}
                    error={e('calc')}
                    onChange={(calc) => onChange({ calc })}
                />
            )}
            {row.type === 'table' && (
                <ColumnsEditor
                    row={row}
                    at={at}
                    types={types}
                    settingsOf={settingsOf}
                    errors={errors}
                    locked={locked}
                    onChange={onChange}
                />
            )}
            <ExceptionRule
                row={row}
                settings={settings}
                error={e}
                onChange={onChange}
            />
            <RulesEditor
                rules={row.rules ?? []}
                earlier={readable}
                errors={errors}
                at={at}
                onChange={(rules) => onChange({ rules })}
            />
            {/* Conditions from before rules (ADR-0026): kept editable until removed. */}
            {row.show_if && (
                <ConditionEditor
                    row={row}
                    earlier={earlier}
                    error={e('show_if')}
                    onChange={onChange}
                />
            )}
        </div>
    );
}

type EditableField = FieldDef & { named?: boolean };

/** Types a table's column may take: the server's Fields::COLUMN_TYPES. */
const COLUMN_TYPES: string[] = [
    'text',
    'integer',
    'decimal',
    'date',
    'time',
    'datetime',
    'select_one',
    'yes_no',
    'rating',
    'calculated',
];

/** What a new field of a type starts with. */
const STARTING: Partial<Record<FieldType, Partial<FieldDef>>> = {
    checklist: { items: [{ value: 'item_1', label: 'Item 1' }] },
    rating: { scale: 5 },
    calculated: {
        calc: { op: 'difference', fields: [], decimals: 2 },
        required: false,
    },
    section: { required: false },
    table: {
        columns: [
            { name: 'item', label: 'Item', type: 'text', required: true },
        ],
        min_rows: 0,
        max_rows: 50,
    },
};

/** A table's columns (ADR-0037 A6), each edited like a field. */
function ColumnsEditor({
    row,
    at,
    types,
    settingsOf,
    errors,
    locked,
    onChange,
}: {
    row: EditableField;
    at: string;
    types: Props['types'];
    settingsOf: (t: FieldType) => string[];
    errors: Record<string, string>;
    locked: boolean;
    onChange: (values: Partial<Row>) => void;
}) {
    const [open, setOpen] = useState<number | null>(null);
    const columns = (row.columns ?? []) as EditableField[];
    const set = (next: EditableField[]) => onChange({ columns: next });

    return (
        <fieldset className="grid gap-2 rounded-md border p-3 sm:col-span-2">
            <legend className="px-1 text-sm font-medium">Columns</legend>
            {columns.map((c, k) => {
                const where = `${at}.columns.${k}`;
                const bad = Object.keys(errors).some((key) =>
                    key.startsWith(`${where}.`),
                );
                return (
                    <div key={k} className="rounded-md border">
                        <div className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                            <button
                                type="button"
                                className="text-left font-medium hover:underline"
                                onClick={() => setOpen(open === k ? null : k)}
                            >
                                {c.label || 'Untitled column'}{' '}
                                <span className="font-normal text-muted-foreground">
                                    ·{' '}
                                    {types.find((t) => t.value === c.type)
                                        ?.label ?? c.type}
                                </span>
                                {bad && (
                                    <span className="ml-2 text-xs text-destructive">
                                        needs attention
                                    </span>
                                )}
                            </button>
                            <span className="flex gap-1">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    disabled={k === 0}
                                    aria-label="Move column up"
                                    onClick={() => {
                                        const next = [...columns];
                                        [next[k - 1], next[k]] = [
                                            next[k],
                                            next[k - 1],
                                        ];
                                        set(next);
                                    }}
                                >
                                    <ArrowUp />
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    aria-label="Remove column"
                                    onClick={() =>
                                        set(columns.filter((_, n) => n !== k))
                                    }
                                >
                                    <Trash2 />
                                </Button>
                            </span>
                        </div>
                        {open === k && (
                            <div className="border-t p-3">
                                <FieldEditor
                                    row={c}
                                    at={where}
                                    settings={settingsOf(c.type)}
                                    settingsOf={settingsOf}
                                    types={types}
                                    earlier={columns.slice(0, k)}
                                    errors={errors}
                                    locked={locked}
                                    inRow
                                    onChange={(values) =>
                                        set(
                                            columns.map((x, n) =>
                                                n === k
                                                    ? {
                                                          ...x,
                                                          ...values,
                                                          ...(values.label !==
                                                              undefined &&
                                                          !x.named &&
                                                          values.name ===
                                                              undefined
                                                              ? {
                                                                    name: nameFor(
                                                                        values.label,
                                                                    ),
                                                                }
                                                              : {}),
                                                      }
                                                    : x,
                                            ),
                                        )
                                    }
                                />
                            </div>
                        )}
                    </div>
                );
            })}
            <div className="flex flex-wrap items-end gap-3">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => {
                        set([
                            ...columns,
                            {
                                name: '',
                                label: '',
                                type: 'text',
                                required: false,
                            },
                        ]);
                        setOpen(columns.length);
                    }}
                >
                    <Plus /> Add a column
                </Button>
                <TextField
                    label="Rows at least"
                    value={String(row.min_rows ?? 0)}
                    onChange={(v) => onChange({ min_rows: Number(v) || 0 })}
                    inputMode="numeric"
                    className="w-28"
                />
                <TextField
                    label="At most"
                    value={String(row.max_rows ?? 50)}
                    onChange={(v) => onChange({ max_rows: Number(v) || 1 })}
                    inputMode="numeric"
                    className="w-28"
                    error={e(errors, at, 'max_rows')}
                />
            </div>
            {e(errors, at, 'columns') && (
                <p className="text-xs text-destructive">
                    {e(errors, at, 'columns')}
                </p>
            )}
            <p className="text-xs text-muted-foreground">
                For lines that belong to this entry (deliveries, items checked).
                Something with its own approval or follow-up is not a row.
            </p>
        </fieldset>
    );
}

function e(errors: Record<string, string>, at: string, key: string) {
    return errors[`${at}.${key}`];
}

const SEVERITY_OPTIONS = [
    { value: 'low', label: 'Low' },
    { value: 'medium', label: 'Medium' },
    { value: 'high', label: 'High' },
    { value: 'critical', label: 'Critical' },
];

const YES_NO = [
    { value: 'yes', label: 'Yes' },
    { value: 'no', label: 'No' },
];

/** When an answer opens an exception for follow-up (ADR-0026 §2.7). */
function ExceptionRule({
    row,
    settings,
    error,
    onChange,
}: {
    row: EditableField;
    settings: string[];
    error: (key: string) => string | undefined;
    onChange: (values: Partial<Row>) => void;
}) {
    const byRange = settings.includes('raise_exception');
    const byAnswer = settings.includes('exception_values');
    if (!byRange && !byAnswer) {
        return null;
    }
    const answers = row.type === 'yes_no' ? YES_NO : (row.choices ?? []);
    const picked = row.exception_values ?? [];
    const active = byRange ? row.raise_exception === true : picked.length > 0;
    const message = error('raise_exception') ?? error('exception_values');

    return (
        <fieldset className="grid gap-2 rounded-md border p-3 sm:col-span-2">
            <legend className="px-1 text-sm font-medium">Exceptions</legend>
            {byRange && (
                <Check
                    label={
                        row.type === 'checklist'
                            ? 'Open an exception when an item fails'
                            : 'Open an exception when a reading is outside the normal range'
                    }
                    checked={row.raise_exception === true}
                    onChange={(raise_exception) =>
                        onChange({
                            raise_exception: raise_exception || undefined,
                        })
                    }
                />
            )}
            {byAnswer && (
                <div className="grid gap-1.5">
                    <p className="text-sm">
                        Open an exception when the answer is:
                    </p>
                    <div className="flex flex-wrap gap-4">
                        {answers.map((a) => (
                            <Check
                                key={a.value}
                                label={a.label}
                                checked={picked.includes(a.value)}
                                onChange={(on) => {
                                    const next = on
                                        ? [...picked, a.value]
                                        : picked.filter((v) => v !== a.value);
                                    onChange({
                                        exception_values:
                                            next.length > 0 ? next : undefined,
                                    });
                                }}
                            />
                        ))}
                    </div>
                </div>
            )}
            {active && (
                <SelectField
                    label="Severity"
                    value={row.exception_severity ?? 'medium'}
                    onChange={(v) =>
                        onChange({
                            exception_severity: v as Row['exception_severity'],
                        })
                    }
                    options={SEVERITY_OPTIONS}
                    className="max-w-xs"
                />
            )}
            {active && settings.includes('exception_restriction') && (
                <SelectField
                    label="And the asset"
                    value={row.exception_restriction ?? ''}
                    onChange={(v) =>
                        onChange({
                            exception_restriction:
                                v === ''
                                    ? undefined
                                    : (v as Row['exception_restriction']),
                        })
                    }
                    options={[
                        {
                            value: 'restricted',
                            label: 'Restricted use until cleared',
                        },
                        {
                            value: 'out_of_service',
                            label: 'Out of service until cleared',
                        },
                    ]}
                    empty="Stays in use"
                    hint="A safety check: the asset named on the entry is taken out of use at once, until someone clears the issue."
                    className="max-w-md"
                />
            )}
            {message && <p className="text-xs text-destructive">{message}</p>}
        </fieldset>
    );
}

/** Show this field only for some answers of a yes/no or choice field above it. */
function ConditionEditor({
    row,
    earlier,
    error,
    onChange,
}: {
    row: EditableField;
    earlier: FieldDef[];
    error?: string;
    onChange: (values: Partial<Row>) => void;
}) {
    const parents = earlier.filter((f) => CONDITIONAL_TYPES.includes(f.type));
    if (parents.length === 0 && !row.show_if) {
        return null;
    }
    const parent = parents.find((f) => f.name === row.show_if?.field);
    const answers = parent
        ? parent.type === 'yes_no'
            ? YES_NO
            : (parent.choices ?? [])
        : [];
    const picked = row.show_if?.in ?? [];

    return (
        <fieldset className="grid gap-2 rounded-md border p-3 sm:col-span-2">
            <legend className="px-1 text-sm font-medium">
                Show this field
            </legend>
            <SelectField
                label="Only when"
                value={row.show_if?.field ?? ''}
                onChange={(field) =>
                    onChange({
                        show_if: field === '' ? undefined : { field, in: [] },
                    })
                }
                options={parents.map((f) => ({
                    value: f.name,
                    label: f.label,
                }))}
                empty="Always"
                className="max-w-md"
            />
            {parent && (
                <div className="flex flex-wrap gap-4">
                    <span className="text-sm text-muted-foreground">is</span>
                    {answers.map((a) => (
                        <Check
                            key={a.value}
                            label={a.label}
                            checked={picked.includes(a.value)}
                            onChange={(on) =>
                                onChange({
                                    show_if: {
                                        field: parent.name,
                                        in: on
                                            ? [...picked, a.value]
                                            : picked.filter(
                                                  (v) => v !== a.value,
                                              ),
                                    },
                                })
                            }
                        />
                    ))}
                </div>
            )}
            <p className="text-xs text-muted-foreground">
                A hidden field is not asked, and any answer it had is cleared
                when the entry is saved.
            </p>
            {error && <p className="text-xs text-destructive">{error}</p>}
        </fieldset>
    );
}

function ChoicesEditor({
    choices,
    error,
    onChange,
    legend = 'Choices',
    addLabel = 'Add choice',
}: {
    choices: { value: string; label: string }[];
    error?: string;
    onChange: (choices: { value: string; label: string }[]) => void;
    legend?: string;
    addLabel?: string;
}) {
    return (
        <fieldset className="grid gap-2 sm:col-span-2">
            <legend className="mb-1 text-sm font-medium">{legend}</legend>
            {choices.map((c, i) => (
                <div key={i} className="flex gap-2">
                    <Input
                        aria-label={`Choice ${i + 1}`}
                        value={c.label}
                        onChange={(e) => {
                            const next = [...choices];
                            next[i] = {
                                label: e.target.value,
                                value: nameFor(e.target.value),
                            };
                            onChange(next);
                        }}
                    />
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        aria-label={`Remove choice ${i + 1}`}
                        onClick={() =>
                            onChange(choices.filter((_, j) => j !== i))
                        }
                    >
                        <Trash2 />
                    </Button>
                </div>
            ))}
            <div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() =>
                        onChange([
                            ...choices,
                            {
                                value: `option_${choices.length + 1}`,
                                label: `Option ${choices.length + 1}`,
                            },
                        ])
                    }
                >
                    <Plus /> {addLabel}
                </Button>
            </div>
            {error && <p className="text-xs text-destructive">{error}</p>}
        </fieldset>
    );
}

function DefaultEditor({
    row,
    error,
    onChange,
}: {
    row: EditableField;
    error?: string;
    onChange: (value: string | boolean | undefined) => void;
}) {
    if (row.type === 'yes_no') {
        return (
            <SelectField
                label="Default"
                value={
                    row.default === true
                        ? 'yes'
                        : row.default === false
                          ? 'no'
                          : ''
                }
                onChange={(v) => onChange(v === '' ? undefined : v === 'yes')}
                options={[
                    { value: 'yes', label: 'Yes' },
                    { value: 'no', label: 'No' },
                ]}
                empty="None"
                error={error}
            />
        );
    }
    if (row.type === 'select_one') {
        return (
            <SelectField
                label="Default"
                value={String(row.default ?? '')}
                onChange={(v) => onChange(v === '' ? undefined : v)}
                options={row.choices ?? []}
                empty="None"
                error={error}
            />
        );
    }

    return (
        <TextField
            label="Default value"
            value={String(row.default ?? '')}
            onChange={(v) => onChange(v === '' ? undefined : v)}
            error={error}
        />
    );
}

function SheetSettings({
    sheet,
    categories,
}: {
    sheet: Props['sheet'];
    categories: Props['categories'];
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        name: sheet.name,
        code: sheet.code,
        description: sheet.description ?? '',
        instructions: sheet.instructions ?? '',
        review_required: sheet.reviewRequired,
        category_id: sheet.categoryId ?? '',
        effective_from: sheet.effectiveFrom ?? '',
        effective_to: sheet.effectiveTo ?? '',
    });
    const [busy, setBusy] = useState(false);

    return (
        <Panel className="max-w-3xl">
            <PanelBody>
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        setBusy(true);
                        router.put(
                            update(sheet.id).url,
                            {
                                ...data,
                                category_id: data.category_id || null,
                                effective_from: data.effective_from || null,
                                effective_to: data.effective_to || null,
                            },
                            {
                                preserveScroll: true,
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    <div className="grid gap-4 sm:grid-cols-3">
                        <TextField
                            className="sm:col-span-2"
                            label="Name"
                            value={data.name}
                            onChange={(name) => setData({ ...data, name })}
                            error={errors.name}
                            required
                        />
                        <TextField
                            label="Code"
                            value={data.code}
                            onChange={(code) =>
                                setData({ ...data, code: code.toUpperCase() })
                            }
                            error={errors.code}
                            hint="Existing references keep their code."
                            required
                        />
                    </div>
                    <TextArea
                        label="Description"
                        value={data.description}
                        onChange={(description) =>
                            setData({ ...data, description })
                        }
                        error={errors.description}
                        rows={2}
                    />
                    <div className="grid gap-4 sm:grid-cols-3">
                        <SelectField
                            label="Category"
                            value={data.category_id}
                            onChange={(category_id) =>
                                setData({ ...data, category_id })
                            }
                            options={categories}
                            empty="No category"
                            error={errors.category_id}
                        />
                        <TextField
                            label="In effect from (optional)"
                            type="date"
                            value={data.effective_from}
                            onChange={(effective_from) =>
                                setData({ ...data, effective_from })
                            }
                            error={errors.effective_from}
                        />
                        <TextField
                            label="Until (optional)"
                            type="date"
                            value={data.effective_to}
                            onChange={(effective_to) =>
                                setData({ ...data, effective_to })
                            }
                            error={errors.effective_to}
                            hint="Outside these days the sheet takes no entries and expects none."
                        />
                    </div>
                    <TextArea
                        label="Instructions for contributors"
                        value={data.instructions}
                        onChange={(instructions) =>
                            setData({ ...data, instructions })
                        }
                        error={errors.instructions}
                        rows={4}
                    />
                    <div className="grid gap-1">
                        <Check
                            label="Entries are reviewed by a supervisor"
                            checked={data.review_required}
                            onChange={(review_required) =>
                                setData({ ...data, review_required })
                            }
                        />
                        <p className="text-xs text-muted-foreground">
                            Applies to entries submitted from now on. Without
                            review, entries are recorded on submission and never
                            shown as reviewed.
                        </p>
                    </div>
                    <div>
                        <Button type="submit" disabled={busy}>
                            Save settings
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}

type RecordingMode = 'on_demand' | 'scheduled' | 'event';

type ShiftSetting = 'off' | 'optional' | 'required';

/** ADR-0030 §4.7: what an entry's activity measures, for the fuel estimate. */
type ActivitySettings = {
    resource_field: string;
    measure: '' | 'odometer' | 'hour_meter' | 'duration';
    start_field: string | null;
    end_field: string | null;
    actual_field: string | null;
    refill_field: string | null;
};

const NO_ACTIVITY: ActivitySettings = {
    resource_field: '',
    measure: '',
    start_field: null,
    end_field: null,
    actual_field: null,
    refill_field: null,
};

function ActivityPanel({
    value,
    mode,
    fields,
    editable,
    error,
    onChange,
}: {
    value: ActivitySettings;
    mode: RecordingMode;
    fields: { name: string; label: string; type: string }[];
    editable: boolean;
    error?: string;
    onChange: (value: ActivitySettings) => void;
}) {
    const set = (patch: Partial<ActivitySettings>) =>
        onChange({ ...value, ...patch });
    const named = fields.filter((f) => f.name !== '');
    const option = (f: { name: string; label: string }) => ({
        value: f.name,
        label: f.label || f.name,
    });
    const resources = named.filter((f) => f.type === 'resource').map(option);
    const numbers = named
        .filter((f) => f.type === 'integer' || f.type === 'decimal')
        .map(option);
    const pick = (key: keyof ActivitySettings) => (next: string) =>
        set({ [key]: next === '' ? null : next } as Partial<ActivitySettings>);

    return (
        <Panel>
            <PanelHeader
                title={
                    <span className="flex items-center gap-2">
                        <Fuel className="size-4" /> Fuel estimate
                    </span>
                }
                description="Optional. Estimates fuel from the resource's rate in force when the activity started. Saved with the draft."
            />
            <PanelBody className="grid gap-3">
                <SelectField
                    label="Measured by"
                    value={value.measure}
                    onChange={(measure) =>
                        set({ measure: measure as ActivitySettings['measure'] })
                    }
                    options={[
                        { value: 'odometer', label: 'Odometer (km)' },
                        { value: 'hour_meter', label: 'Hour meter (h)' },
                        ...(mode === 'event'
                            ? [
                                  {
                                      value: 'duration',
                                      label: 'Start and end times (h)',
                                  },
                              ]
                            : []),
                    ]}
                    empty="No fuel estimate"
                    error={error}
                />
                {value.measure !== '' && (
                    <>
                        <SelectField
                            label="Resource field"
                            value={value.resource_field}
                            onChange={(resource_field) =>
                                set({ resource_field })
                            }
                            options={resources}
                            empty={
                                resources.length === 0
                                    ? 'Add a Resource field first'
                                    : 'Choose…'
                            }
                        />
                        {value.measure !== 'duration' && (
                            <>
                                <SelectField
                                    label="Start reading"
                                    value={value.start_field ?? ''}
                                    onChange={pick('start_field')}
                                    options={numbers}
                                    empty="Choose a number field…"
                                />
                                <SelectField
                                    label="End reading"
                                    value={value.end_field ?? ''}
                                    onChange={pick('end_field')}
                                    options={numbers}
                                    empty="Choose a number field…"
                                />
                            </>
                        )}
                        <SelectField
                            label="Fuel measured (litres, optional)"
                            value={value.actual_field ?? ''}
                            onChange={pick('actual_field')}
                            options={numbers}
                            empty="Not recorded"
                            hint="The fuel actually used, from a flow meter or a dip. Compared with the estimate."
                        />
                        <SelectField
                            label="Refill (litres, optional)"
                            value={value.refill_field ?? ''}
                            onChange={pick('refill_field')}
                            options={numbers}
                            empty="Not recorded"
                            hint="Shown beside the estimate; never taken as the fuel used."
                        />
                    </>
                )}
                {!editable && (
                    <p className="text-xs text-muted-foreground">
                        This sheet cannot be changed now.
                    </p>
                )}
            </PanelBody>
        </Panel>
    );
}

const RECORDING_HELP: Record<RecordingMode, string> = {
    on_demand:
        'People write an entry whenever they need to. No schedule, shift, trip or GPS is needed.',
    scheduled:
        'Entries are expected at set times. The times, who is responsible and the late window are set in Schedules; Logsheet only lists what is due, never writes an entry itself.',
    event: 'Each entry records one activity, such as a trip, a breakdown or a maintenance job. It is never scheduled.',
};

/**
 * How entries on this sheet are recorded (ADR-0030). Part of the
 * version: earlier entries keep the mode they were written under.
 */
/**
 * ADR-0031: the resource field that names the entry's asset. Entries,
 * schedules and asset reports follow it. Empty: the fuel activity's
 * resource field, else the only resource field.
 */
function SubjectPanel({
    value,
    fields,
    editable,
    error,
    onChange,
    assignedOnly,
    onAssignedOnly,
    daySummary,
    onDaySummary,
}: {
    value: string;
    fields: Row[];
    editable: boolean;
    error?: string;
    onChange: (value: string) => void;
    assignedOnly: boolean;
    onAssignedOnly: (value: boolean) => void;
    daySummary: boolean;
    onDaySummary: (value: boolean) => void;
}) {
    const resourceFields = fields.filter((f) => f.type === 'resource');
    if (resourceFields.length === 0) {
        return null;
    }

    return (
        <Panel>
            <PanelHeader
                title="Main asset"
                description="The resource field each entry is about. Linked assets, per-asset schedules and asset reports use it."
            />
            <PanelBody>
                <SelectField
                    label="Entries are about"
                    value={value}
                    onChange={onChange}
                    options={resourceFields.map((f) => ({
                        value: f.name || nameFor(f.label),
                        label: f.label || '(no label yet)',
                    }))}
                    empty={
                        resourceFields.length === 1
                            ? `Automatic (${resourceFields[0].label})`
                            : 'Automatic'
                    }
                    error={error}
                    disabled={!editable}
                />
                <div className="mt-3 grid gap-1">
                    {editable ? (
                        <Check
                            label="Only people the asset is assigned to can record it"
                            checked={assignedOnly}
                            onChange={onAssignedOnly}
                        />
                    ) : (
                        <p className="text-sm">
                            {assignedOnly
                                ? 'Only people the asset is assigned to can record it.'
                                : 'Anyone who writes on this sheet can choose the asset.'}
                        </p>
                    )}
                    <p className="text-xs text-muted-foreground">
                        Managers assign vehicles and other assets on the asset's
                        page. A driver then sees only the vehicles assigned to
                        them that day.
                    </p>
                    {editable ? (
                        <Check
                            label="Add the asset's day to each entry: trips, kilometres, fuel and open issues"
                            checked={daySummary}
                            onChange={onDaySummary}
                        />
                    ) : (
                        daySummary && (
                            <p className="text-sm">
                                Each entry shows the asset's day: trips,
                                kilometres, fuel and open issues.
                            </p>
                        )
                    )}
                    <p className="text-xs text-muted-foreground">
                        For daily reports: read from the trips and fuel already
                        recorded for the asset that day. Nothing is recorded
                        twice.
                    </p>
                </div>
            </PanelBody>
        </Panel>
    );
}

type StopsSetting = 'off' | 'optional' | 'required';

function RecordingPanel({
    value,
    shifts,
    liveSchedules,
    editable,
    error,
    onChange,
    onShifts,
    stops,
    onStops,
}: {
    stops: StopsSetting;
    onStops: (value: StopsSetting) => void;
    value: RecordingMode;
    shifts: ShiftSetting;
    liveSchedules: boolean;
    editable: boolean;
    error?: string;
    onChange: (value: RecordingMode) => void;
    onShifts: (value: ShiftSetting) => void;
}) {
    return (
        <Panel>
            <PanelHeader
                title={
                    <span className="flex items-center gap-2">
                        <CalendarClock className="size-4" /> Recording
                    </span>
                }
                description="Saved with the draft and published with it."
            />
            <PanelBody className="grid gap-3">
                <SelectField
                    label="Entries are recorded"
                    value={value}
                    onChange={(mode) => onChange(mode as RecordingMode)}
                    options={[
                        { value: 'on_demand', label: 'On demand (default)' },
                        { value: 'scheduled', label: 'On a schedule' },
                        { value: 'event', label: 'Per activity (event-based)' },
                    ]}
                    error={error}
                />
                <p className="text-xs text-muted-foreground">
                    {RECORDING_HELP[value]}
                </p>
                {value !== 'scheduled' && liveSchedules && (
                    <p className="rounded-md bg-[#fcefdc] px-3 py-2 text-xs text-[#8a4b00]">
                        This sheet still has schedules. End them in Schedules
                        before publishing it as{' '}
                        {value === 'event' ? 'event-based' : 'on demand'}.
                    </p>
                )}
                <SelectField
                    label="Entries name the shift"
                    value={shifts}
                    onChange={(next) => onShifts(next as ShiftSetting)}
                    options={[
                        { value: 'off', label: 'No (default)' },
                        { value: 'optional', label: 'When known' },
                        { value: 'required', label: 'Always' },
                    ]}
                    hint="Shifts are kept in Shifts. The one the entry falls in is suggested."
                />
                {value === 'event' && (
                    <SelectField
                        label="Trips record their stops"
                        value={stops}
                        onChange={(next) => onStops(next as StopsSetting)}
                        options={[
                            { value: 'off', label: 'No (default)' },
                            { value: 'optional', label: 'When there are any' },
                            { value: 'required', label: 'At least one stop' },
                        ]}
                        hint="Each stop: place, arrival and departure, odometer, purpose and an optional location, checked against the trip's start, end and readings."
                    />
                )}
                {value === 'scheduled' && (
                    <Link
                        href={schedulesIndex()}
                        className="text-xs font-medium text-primary hover:underline"
                    >
                        Set the times in Schedules
                    </Link>
                )}
                {!editable && (
                    <p className="text-xs text-muted-foreground">
                        This sheet cannot be changed now.
                    </p>
                )}
            </PanelBody>
        </Panel>
    );
}

type LocationForm = {
    mode: 'off' | 'entry' | 'route';
    required: boolean;
    resource_required: boolean;
    accuracy_m: string;
};

/**
 * GPS for this sheet (ADR-0028). Off by default. Choosing routes starts
 * nothing on anyone's phone: each person starts their own recording.
 */
function LocationPanel({
    value,
    editable,
    errors,
    onChange,
}: {
    value: LocationForm;
    editable: boolean;
    errors: Record<string, string>;
    onChange: (value: LocationForm) => void;
}) {
    const set = (patch: Partial<LocationForm>) =>
        onChange({ ...value, ...patch });

    return (
        <Panel>
            <PanelHeader
                title={
                    <span className="flex items-center gap-2">
                        <MapPin className="size-4" /> Location (GPS)
                    </span>
                }
                description="Saved with the draft and published with it."
            />
            <PanelBody className="grid gap-3">
                <SelectField
                    label="Take location"
                    value={value.mode}
                    onChange={(mode) =>
                        set({ mode: mode as LocationForm['mode'] })
                    }
                    options={[
                        { value: 'off', label: 'No (default)' },
                        { value: 'entry', label: 'Where each entry is made' },
                        { value: 'route', label: 'Record a route (trips)' },
                    ]}
                    error={errors['location.mode']}
                />
                {value.mode !== 'off' && (
                    <>
                        <Check
                            label={
                                value.mode === 'route'
                                    ? 'Each entry needs a location or a route'
                                    : 'Each entry needs a location'
                            }
                            checked={value.required}
                            onChange={(required) => set({ required })}
                        />
                        {value.mode === 'route' && (
                            <Check
                                label="A route needs its vehicle or resource"
                                checked={value.resource_required}
                                onChange={(resource_required) =>
                                    set({ resource_required })
                                }
                            />
                        )}
                        <TextField
                            label="Accuracy guidance, metres (optional)"
                            type="number"
                            value={value.accuracy_m}
                            onChange={(accuracy_m) => set({ accuracy_m })}
                            error={errors['location.accuracy_m']}
                        />
                        <p className="text-xs text-muted-foreground">
                            {value.mode === 'route'
                                ? 'People start, pause and end each trip themselves on the phone app; nothing is recorded until they do, and they see while it is on. Entries written during a trip are linked to it.'
                                : 'The phone or browser asks before taking the location, and the person sees it on the entry. No location is ever made up.'}
                        </p>
                    </>
                )}
                {!editable && (
                    <p className="text-xs text-muted-foreground">
                        This sheet cannot be changed now.
                    </p>
                )}
            </PanelBody>
        </Panel>
    );
}
