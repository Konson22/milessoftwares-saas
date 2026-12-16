import { router, usePage } from '@inertiajs/react';
import { MapPin, Paperclip, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Label } from '@miles/ui/components/ui/label';
import type { FieldDef, FileRef, Option, ResourceOption } from '@/lib/logbook';
import { fileSize } from '@/lib/logbook';
import { calculate, evaluate, type LogicField } from '@/lib/form-logic';
import {
    destroy as destroyAttachment,
    show as showAttachment,
    store as storeAttachment,
} from '@/routes/attachments';
import { useConfirm } from '@/components/dialogs';

export type Values = Record<string, unknown>;

const inputClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring';

/**
 * Renders a template's fields as a form. Used for entries and for the
 * builder's preview, so the preview is exactly what contributors see. The
 * server checks every value again against the template version.
 */
export function EntryFields({
    fields,
    values,
    onChange,
    errors,
    members,
    resources = [],
    references = {},
    files,
    entryId,
    prefix = 'values.',
}: {
    fields: FieldDef[];
    values: Values;
    onChange: (name: string, value: unknown) => void;
    errors: Record<string, string>;
    members: Option[];
    /** Active resources, for resource fields. */
    resources?: ResourceOption[];
    /** ADR-0037: recent records per kind, offered to reference fields. */
    references?: Record<string, Option[]>;
    /** Live attachments per file field; undefined in the preview. */
    files?: Record<string, FileRef[]>;
    /** Saved entry id: files can be attached once the entry exists. */
    entryId?: string | null;
    /** Where this form's errors are keyed ("values.", or "values.table.0." for a row). */
    prefix?: string;
}) {
    // ADR-0037: the server's rules, sections and calculations, run as the form is filled.
    const logic = evaluate(fields as LogicField[], values);

    return (
        <div className="grid gap-5">
            {fields.map((field) => {
                // Hidden by its rules or section: not asked, and cleared on save.
                if (logic.visible[field.name] === false) {
                    return null;
                }
                const id = `field-${prefix}${field.name}`;
                const error = errors[`${prefix}${field.name}`];
                const warnings = logic.warnings[field.name] ?? [];

                if (field.type === 'section') {
                    return (
                        <div
                            key={field.name}
                            className="border-b pt-2 pb-1 first:pt-0"
                        >
                            <h3 className="text-base font-semibold">
                                {field.label}
                            </h3>
                            {field.help && (
                                <p className="text-sm text-muted-foreground">
                                    {field.help}
                                </p>
                            )}
                        </div>
                    );
                }

                return (
                    <div key={field.name} className="grid gap-1.5">
                        <Label htmlFor={id}>
                            {field.label}
                            {logic.required[field.name] && (
                                <span className="text-destructive"> *</span>
                            )}
                        </Label>
                        {field.type === 'calculated' ? (
                            <Calculated
                                field={field}
                                value={logic.values[field.name]}
                                error={logic.errors[field.name]}
                            />
                        ) : field.type === 'table' ? (
                            <TableControl
                                field={field}
                                value={values[field.name]}
                                onChange={(v) => onChange(field.name, v)}
                                errors={errors}
                                prefix={`${prefix}${field.name}.`}
                                members={members}
                            />
                        ) : (
                            <Control
                                id={id}
                                field={field}
                                value={values[field.name]}
                                onChange={(v) => onChange(field.name, v)}
                                members={members}
                                resources={resources}
                                references={references}
                                invalid={!!error}
                                files={files?.[field.name]}
                                entryId={entryId}
                            />
                        )}
                        {field.assigned_only && (
                            <p className="text-xs text-muted-foreground">
                                {(field.resource_ids ?? []).length === 0
                                    ? 'Nothing is assigned to you on this day. A manager assigns vehicles and other assets.'
                                    : 'Only what is assigned to you on this day.'}
                            </p>
                        )}
                        {field.help && (
                            <p className="text-xs text-muted-foreground">
                                {field.help}
                            </p>
                        )}
                        {warnings.map((w) => (
                            <p
                                key={w}
                                className="text-xs font-medium text-amber-800"
                            >
                                {w}
                            </p>
                        ))}
                        {error && (
                            <p className="text-xs text-destructive">{error}</p>
                        )}
                    </div>
                );
            })}
        </div>
    );
}

/** A calculated value: worked out as the form is filled, recomputed by the server on save. */
function Calculated({
    field,
    value,
    error,
}: {
    field: FieldDef;
    value: unknown;
    error?: string;
}) {
    return (
        <div className="flex max-w-xs items-center gap-2 rounded-md border bg-muted px-3 py-2 text-sm">
            <span className="font-medium tabular-nums">
                {value === undefined || value === null
                    ? error
                        ? error
                        : 'Fill in the fields it uses'
                    : String(value)}
            </span>
            {field.unit && value !== undefined && value !== null && (
                <span className="text-muted-foreground">{field.unit}</span>
            )}
        </div>
    );
}

type Row = Record<string, unknown> & { id: string };

function rowId(): string {
    return typeof crypto !== 'undefined' && 'randomUUID' in crypto
        ? crypto.randomUUID()
        : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

/**
 * Repeating rows (ADR-0037 A6): each row keeps its id, its columns' rules
 * and calculations run within the row, and number columns are totalled.
 */
function TableControl({
    field,
    value,
    onChange,
    errors,
    prefix,
    members,
}: {
    field: FieldDef;
    value: unknown;
    onChange: (rows: Row[]) => void;
    errors: Record<string, string>;
    prefix: string;
    members: Option[];
}) {
    const rows: Row[] = Array.isArray(value) ? (value as Row[]) : [];
    const columns = field.columns ?? [];
    const max = field.max_rows ?? 50;
    const set = (i: number, name: string, v: unknown) =>
        onChange(rows.map((r, k) => (k === i ? { ...r, [name]: v } : r)));
    const numeric = columns.filter((c) =>
        ['integer', 'decimal', 'rating', 'calculated'].includes(c.type),
    );
    const computed = evaluate([field as LogicField], { [field.name]: rows })
        .values[field.name] as Row[] | undefined;
    const totals = numeric.map((c) => {
        const at = (op: string) =>
            calculate(
                {
                    op,
                    column: { table: 't', column: c.name },
                    decimals: 2,
                },
                { t: computed ?? [] },
            )[0];
        return {
            column: c,
            sum: c.summable === false ? null : at('sum'),
            average: at('average'),
        };
    });

    return (
        <div className="grid gap-3">
            {rows.length === 0 && (
                <p className="text-sm text-muted-foreground">No rows yet.</p>
            )}
            {rows.map((row, i) => (
                <div key={row.id} className="rounded-md border p-3">
                    <div className="mb-2 flex items-center justify-between">
                        <span className="text-sm font-medium">Row {i + 1}</span>
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            aria-label={`Remove row ${i + 1}`}
                            onClick={() =>
                                onChange(rows.filter((_, k) => k !== i))
                            }
                        >
                            <Trash2 />
                        </Button>
                    </div>
                    <EntryFields
                        fields={columns}
                        values={row}
                        onChange={(name, v) => set(i, name, v)}
                        errors={errors}
                        members={members}
                        prefix={`${prefix}${i}.`}
                    />
                </div>
            ))}
            <div className="flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={rows.length >= max}
                    onClick={() => onChange([...rows, { id: rowId() }])}
                >
                    <Plus /> Add a row
                </Button>
                <span className="text-xs text-muted-foreground">
                    {rows.length} of at most {max}
                    {(field.min_rows ?? 0) > 0
                        ? `, at least ${field.min_rows}`
                        : ''}
                </span>
            </div>
            {rows.length > 0 && totals.length > 0 && (
                <dl className="grid gap-1 text-sm sm:grid-cols-2">
                    {totals.map((t) => (
                        <div key={t.column.name} className="flex gap-2">
                            <dt className="text-muted-foreground">
                                {t.column.label}:
                            </dt>
                            <dd className="tabular-nums">
                                {t.sum !== null && t.sum !== undefined
                                    ? `total ${t.sum}`
                                    : ''}
                                {t.sum !== null &&
                                t.sum !== undefined &&
                                t.average
                                    ? ' · '
                                    : ''}
                                {t.average ? `average ${t.average}` : '—'}
                                {t.column.unit ? ` ${t.column.unit}` : ''}
                            </dd>
                        </div>
                    ))}
                </dl>
            )}
        </div>
    );
}

function Control({
    id,
    field,
    value,
    onChange,
    members,
    resources,
    references = {},
    invalid,
    files,
    entryId,
}: {
    id: string;
    field: FieldDef;
    value: unknown;
    onChange: (value: unknown) => void;
    members: Option[];
    resources: ResourceOption[];
    references?: Record<string, Option[]>;
    invalid: boolean;
    files?: FileRef[];
    entryId?: string | null;
}) {
    const text =
        typeof value === 'string' || typeof value === 'number'
            ? String(value)
            : '';
    const common = {
        id,
        'aria-invalid': invalid || undefined,
    };

    switch (field.type) {
        case 'textarea':
            return (
                <textarea
                    data-slot="textarea"
                    {...common}
                    rows={4}
                    value={text}
                    placeholder={field.placeholder}
                    maxLength={field.max_length ?? 10000}
                    onChange={(e) => onChange(e.target.value)}
                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring"
                />
            );
        case 'integer':
        case 'decimal':
            return (
                <NumberInput
                    field={field}
                    text={text}
                    onChange={onChange}
                    common={common}
                />
            );
        case 'date':
        case 'time':
            return (
                <Input
                    {...common}
                    type={field.type}
                    value={text}
                    onChange={(e) => onChange(e.target.value)}
                    className="max-w-xs"
                />
            );
        case 'datetime':
            return (
                <Input
                    {...common}
                    type="datetime-local"
                    value={text.slice(0, 16)}
                    onChange={(e) => onChange(e.target.value)}
                    className="max-w-xs"
                />
            );
        case 'select_one':
            return (
                <select
                    data-slot="select"
                    {...common}
                    value={text}
                    onChange={(e) => onChange(e.target.value)}
                    className={`${inputClass} max-w-md`}
                >
                    <option value="">Choose…</option>
                    {(field.choices ?? []).map((c) => (
                        <option key={c.value} value={c.value}>
                            {c.label}
                        </option>
                    ))}
                </select>
            );
        case 'select_multiple': {
            const picked = Array.isArray(value) ? (value as string[]) : [];

            return (
                <div id={id} className="grid gap-1.5 sm:grid-cols-2">
                    {(field.choices ?? []).map((c) => (
                        <label
                            key={c.value}
                            className="flex items-center gap-2 text-sm"
                        >
                            <input
                                type="checkbox"
                                className="size-4"
                                checked={picked.includes(c.value)}
                                onChange={(e) =>
                                    onChange(
                                        e.target.checked
                                            ? [...picked, c.value]
                                            : picked.filter(
                                                  (v) => v !== c.value,
                                              ),
                                    )
                                }
                            />
                            {c.label}
                        </label>
                    ))}
                </div>
            );
        }
        case 'yes_no':
            return (
                <div id={id} role="radiogroup" className="flex gap-4 text-sm">
                    {[
                        [true, 'Yes'],
                        [false, 'No'],
                    ].map(([v, label]) => (
                        <label
                            key={String(v)}
                            className="flex items-center gap-2"
                        >
                            <input
                                type="radio"
                                name={id}
                                className="size-4"
                                checked={value === v}
                                onChange={() => onChange(v)}
                            />
                            {label as string}
                        </label>
                    ))}
                    {(value === true || value === false) && !field.required && (
                        <button
                            type="button"
                            className="text-xs text-muted-foreground underline"
                            onClick={() => onChange(null)}
                        >
                            Clear
                        </button>
                    )}
                </div>
            );
        case 'user':
            return (
                <select
                    data-slot="select"
                    {...common}
                    value={text}
                    onChange={(e) => onChange(e.target.value)}
                    className={`${inputClass} max-w-md`}
                >
                    <option value="">Choose a person…</option>
                    {members.map((m) => (
                        <option key={m.value} value={m.value}>
                            {m.label}
                        </option>
                    ))}
                </select>
            );
        case 'resource':
            return (
                <select
                    data-slot="select"
                    {...common}
                    value={text}
                    onChange={(e) => onChange(e.target.value)}
                    className={`${inputClass} max-w-md`}
                >
                    <option value="">Choose a resource…</option>
                    {resources
                        .filter(
                            (r) =>
                                resourceMatches(r, field.resource_type) &&
                                offered(field, r.value),
                        )
                        .map((r) => (
                            <option key={r.value} value={r.value}>
                                {r.label}
                            </option>
                        ))}
                    {/* A saved choice no longer offered stays visible, never swapped for another. */}
                    {text !== '' &&
                        !resources.some(
                            (r) => r.value === text && offered(field, r.value),
                        ) && (
                            <option value={text} disabled>
                                No longer offered: choose another
                            </option>
                        )}
                </select>
            );
        case 'reference': {
            const offered = references[field.refers_to ?? ''] ?? [];
            return (
                <>
                    <input
                        {...common}
                        type="text"
                        list={`${id}-options`}
                        value={text}
                        placeholder="Reference, such as CKO-2026-000012"
                        onChange={(e) => onChange(e.target.value.toUpperCase())}
                        className={`${inputClass} max-w-md`}
                    />
                    <datalist id={`${id}-options`}>
                        {offered.map((o) => (
                            <option key={o.value} value={o.value}>
                                {o.label}
                            </option>
                        ))}
                    </datalist>
                </>
            );
        }
        case 'checklist': {
            const marks =
                value && typeof value === 'object' && !Array.isArray(value)
                    ? (value as Record<string, string>)
                    : {};
            return (
                <div id={id} className="grid gap-1.5">
                    {(field.items ?? []).map((item) => (
                        <div
                            key={item.value}
                            className="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-1.5 text-sm"
                        >
                            <span>{item.label}</span>
                            <span className="flex gap-3">
                                {(
                                    [
                                        ['pass', 'Pass'],
                                        ['fail', 'Fail'],
                                        ['na', 'N/A'],
                                    ] as const
                                ).map(([state, label]) => (
                                    <label
                                        key={state}
                                        className="flex items-center gap-1"
                                    >
                                        <input
                                            type="radio"
                                            name={`${id}-${item.value}`}
                                            className="size-4"
                                            checked={
                                                marks[item.value] === state
                                            }
                                            onChange={() =>
                                                onChange({
                                                    ...marks,
                                                    [item.value]: state,
                                                })
                                            }
                                        />
                                        {label}
                                    </label>
                                ))}
                            </span>
                        </div>
                    ))}
                </div>
            );
        }
        case 'rating': {
            const scale = field.scale ?? 5;
            return (
                <div id={id} className="grid gap-1">
                    <div className="flex flex-wrap gap-1.5">
                        {Array.from({ length: scale }, (_, k) => k + 1).map(
                            (n) => (
                                <Button
                                    key={n}
                                    type="button"
                                    size="sm"
                                    variant={
                                        Number(value) === n
                                            ? 'default'
                                            : 'outline'
                                    }
                                    aria-pressed={Number(value) === n}
                                    onClick={() =>
                                        onChange(Number(value) === n ? null : n)
                                    }
                                >
                                    {n}
                                </Button>
                            ),
                        )}
                    </div>
                    {(field.low_label || field.high_label) && (
                        <p className="text-xs text-muted-foreground">
                            1 = {field.low_label ?? 'lowest'} · {scale} ={' '}
                            {field.high_label ?? 'highest'}
                        </p>
                    )}
                </div>
            );
        }
        case 'signature':
            return (
                <div className="grid max-w-md gap-1">
                    <Input
                        {...common}
                        type="text"
                        value={text}
                        placeholder="Type your full name to sign"
                        maxLength={120}
                        onChange={(e) => onChange(e.target.value)}
                        className="font-serif italic"
                    />
                    <p className="text-xs text-muted-foreground">
                        Your typed name is your signature on this entry.
                    </p>
                </div>
            );
        case 'location':
            return (
                <LocationControl id={id} value={value} onChange={onChange} />
            );
        case 'file':
            return (
                <FileControl
                    id={id}
                    field={field.name}
                    files={files}
                    entryId={entryId}
                />
            );
        default:
            return (
                <Input
                    {...common}
                    type="text"
                    value={text}
                    placeholder={field.placeholder}
                    maxLength={field.max_length ?? 1000}
                    onChange={(e) => onChange(e.target.value)}
                />
            );
    }
}

/** A GPS point from the browser, with its accuracy; never typed. */
function LocationControl({
    id,
    value,
    onChange,
}: {
    id: string;
    value: unknown;
    onChange: (value: unknown) => void;
}) {
    const [state, setState] = useState<string | null>(null);
    const point =
        value && typeof value === 'object'
            ? (value as { lat: number; lng: number; accuracy?: number })
            : null;

    return (
        <div id={id} className="grid gap-1 text-sm">
            {point && (
                <p className="tabular-nums">
                    {point.lat}, {point.lng}
                    {point.accuracy !== undefined && ` (±${point.accuracy} m)`}
                </p>
            )}
            <div className="flex gap-2">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => {
                        if (!('geolocation' in navigator)) {
                            setState('This browser cannot give a location.');
                            return;
                        }
                        setState('Finding your location…');
                        navigator.geolocation.getCurrentPosition(
                            (p) => {
                                setState(null);
                                onChange({
                                    lat: Number(p.coords.latitude.toFixed(6)),
                                    lng: Number(p.coords.longitude.toFixed(6)),
                                    accuracy: Math.round(p.coords.accuracy),
                                });
                            },
                            () =>
                                setState(
                                    'The location could not be found. Allow location access and try again.',
                                ),
                            { enableHighAccuracy: true, timeout: 20000 },
                        );
                    }}
                >
                    <MapPin /> {point ? 'Record again' : 'Record location'}
                </Button>
                {point && (
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => onChange(null)}
                    >
                        Clear
                    </Button>
                )}
            </div>
            {state && <p className="text-xs text-muted-foreground">{state}</p>}
        </div>
    );
}

/**
 * Files of one field: listed with download and remove, and uploaded one at
 * a time to the saved entry (stored privately on the server).
 */
function FileControl({
    id,
    field,
    files,
    entryId,
}: {
    id: string;
    field: string;
    files?: FileRef[];
    entryId?: string | null;
}) {
    const [busy, setBusy] = useState(false);
    const errors = usePage().props.errors as Record<string, string>;
    const ask = useConfirm();

    if (files === undefined) {
        return (
            <p className="text-sm text-muted-foreground">
                Photos and documents are attached here.
            </p>
        );
    }
    if (!entryId) {
        return (
            <p className="text-sm text-muted-foreground">
                Save the draft first, then attach photos or documents.
            </p>
        );
    }

    return (
        <div className="grid gap-2">
            {files.length > 0 && (
                <ul className="grid gap-1 text-sm">
                    {files.map((file) => (
                        <li key={file.id} className="flex items-center gap-2">
                            <Paperclip className="size-4 text-muted-foreground" />
                            <a
                                href={showAttachment(file.id).url}
                                className="hover:underline"
                            >
                                {file.name}
                            </a>
                            <span className="text-xs text-muted-foreground">
                                {fileSize(file.size)}
                            </span>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                aria-label={`Remove ${file.name}`}
                                disabled={busy}
                                onClick={async () => {
                                    if (
                                        !(await ask({
                                            title: `Remove ${file.name}?`,
                                            confirmLabel: 'Remove',
                                            destructive: true,
                                        }))
                                    ) {
                                        return;
                                    }
                                    setBusy(true);
                                    router.delete(
                                        destroyAttachment(file.id).url,
                                        {
                                            preserveScroll: true,
                                            preserveState: true,
                                            onFinish: () => setBusy(false),
                                        },
                                    );
                                }}
                            >
                                <Trash2 />
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
            <Input
                id={id}
                type="file"
                accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt"
                className="max-w-sm"
                disabled={busy}
                onChange={(e) => {
                    const file = e.target.files?.[0];
                    if (!file) {
                        return;
                    }
                    setBusy(true);
                    router.post(
                        storeAttachment(entryId).url,
                        { field, file },
                        {
                            forceFormData: true,
                            preserveScroll: true,
                            preserveState: true,
                            onFinish: () => {
                                setBusy(false);
                                e.target.value = '';
                            },
                        },
                    );
                }}
            />
            <p className="text-xs text-muted-foreground">
                Photos, PDF or office documents, up to 10 MB each.
                {busy && ' Uploading…'}
            </p>
            {errors.file && (
                <p className="text-xs text-destructive">{errors.file}</p>
            )}
        </div>
    );
}

/** The normal-range bounds of a number field, as numbers. */
function bounds(field: FieldDef): { low: number | null; high: number | null } {
    const num = (v: string | number | undefined) =>
        v === undefined || v === '' || Number.isNaN(Number(v))
            ? null
            : Number(v);

    return { low: num(field.expected_min), high: num(field.expected_max) };
}

/**
 * A number with its unit, and a warning (not an error) when the reading is
 * outside the normal range: it is still saved, and flagged for review.
 */
function NumberInput({
    field,
    text,
    onChange,
    common,
}: {
    field: FieldDef;
    text: string;
    onChange: (value: string) => void;
    common: Record<string, unknown>;
}) {
    const { low, high } = bounds(field);
    const value = text.trim() === '' ? null : Number(text);
    const out =
        value !== null &&
        !Number.isNaN(value) &&
        ((low !== null && value < low) || (high !== null && value > high));
    const unit = field.unit ? ` ${field.unit}` : '';
    const range =
        low !== null && high !== null
            ? `${low} to ${high}${unit}`
            : low !== null
              ? `at least ${low}${unit}`
              : high !== null
                ? `at most ${high}${unit}`
                : null;

    return (
        <div className="grid gap-1">
            <div className="flex max-w-xs items-center gap-2">
                <Input
                    {...common}
                    type="text"
                    inputMode={field.type === 'integer' ? 'numeric' : 'decimal'}
                    value={text}
                    placeholder={field.placeholder}
                    onChange={(e) => onChange(e.target.value)}
                    className={out ? 'border-amber-500' : undefined}
                />
                {field.unit && (
                    <span className="shrink-0 text-sm text-muted-foreground">
                        {field.unit}
                    </span>
                )}
            </div>
            {range && (
                <p
                    className={
                        out
                            ? 'text-xs font-medium text-amber-800'
                            : 'text-xs text-muted-foreground'
                    }
                >
                    {out
                        ? `Outside the normal range (${range}). It will be saved and flagged for the reviewer.`
                        : `Normal range: ${range}.`}
                </p>
            )}
        </div>
    );
}

/**
 * ADR-0031: a sheet with linked assets offers only those. ADR-0032: an
 * "assigned only" sheet offers only the author's assigned assets, and
 * nothing when none is assigned.
 */
function offered(field: FieldDef, id: string): boolean {
    if (field.assigned_only) {
        return (field.resource_ids ?? []).includes(id);
    }

    return (
        !field.resource_ids ||
        field.resource_ids.length === 0 ||
        field.resource_ids.includes(id)
    );
}

/** A resource field asks for a type, or for a whole category by its name. */
function resourceMatches(r: ResourceOption, wanted?: string): boolean {
    if (!wanted) {
        return true;
    }
    const w = wanted.trim().toLowerCase();

    return r.type.toLowerCase() === w || (r.category ?? '').toLowerCase() === w;
}
