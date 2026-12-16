import { Plus, Trash2 } from 'lucide-react';
import { Button } from '@miles/ui/components/ui/button';
import { Check, SelectField, TextField } from '@/components/fields';
import type { LogicCalc, LogicCondition, LogicRule } from '@/lib/form-logic';
import type { FieldDef } from '@/lib/logbook';

/*
 * ADR-0037 builder editors: rules (show, require, warn when conditions on
 * fields above hold) and calculated fields (a structured operation, never
 * typed code). The server checks both again when the sheet is published.
 */

const OPS: { value: string; label: string }[] = [
    { value: 'eq', label: 'is' },
    { value: 'neq', label: 'is not' },
    { value: 'gt', label: 'is more than' },
    { value: 'gte', label: 'is at least' },
    { value: 'lt', label: 'is less than' },
    { value: 'lte', label: 'is at most' },
    { value: 'between', label: 'is between' },
    { value: 'in', label: 'is one of' },
    { value: 'contains', label: 'contains' },
    { value: 'empty', label: 'is empty' },
    { value: 'not_empty', label: 'is answered' },
];

const ORDERED = [
    'integer',
    'decimal',
    'rating',
    'calculated',
    'date',
    'time',
    'datetime',
];
const PRESENCE_ONLY = [
    'file',
    'user',
    'resource',
    'checklist',
    'signature',
    'location',
    'table',
];
const CHOICE = ['yes_no', 'select_one', 'select_multiple'];

/** The comparisons that make sense for a field's type (the server refuses the rest). */
function opsFor(type: string) {
    if (PRESENCE_ONLY.includes(type)) {
        return OPS.filter((o) => ['empty', 'not_empty'].includes(o.value));
    }
    return OPS.filter((o) => {
        if (['gt', 'gte', 'lt', 'lte', 'between'].includes(o.value)) {
            return ORDERED.includes(type);
        }
        if (o.value === 'contains') {
            return ['text', 'textarea', 'select_multiple'].includes(type);
        }
        return true;
    });
}

function answersOf(field: FieldDef | undefined) {
    if (!field) return [];
    if (field.type === 'yes_no')
        return [
            { value: 'yes', label: 'Yes' },
            { value: 'no', label: 'No' },
        ];
    return field.choices ?? [];
}

const ACTIONS = [
    { value: 'show', label: 'Show this field only when' },
    { value: 'require', label: 'Make it required when' },
    { value: 'warn', label: 'Warn when' },
];

export function RulesEditor({
    rules,
    earlier,
    errors,
    at,
    onChange,
}: {
    rules: LogicRule[];
    /** Fields above this one (sections left out): what conditions may name. */
    earlier: FieldDef[];
    errors: Record<string, string>;
    at: string;
    onChange: (rules: LogicRule[] | undefined) => void;
}) {
    if (earlier.length === 0) {
        return null;
    }
    const set = (i: number, rule: LogicRule) =>
        onChange(rules.map((r, k) => (k === i ? rule : r)));
    const blank = (): LogicCondition => ({
        field: earlier[earlier.length - 1].name,
        op: 'not_empty',
    });

    return (
        <fieldset className="grid gap-3 rounded-md border p-3 sm:col-span-2">
            <legend className="px-1 text-sm font-medium">Rules</legend>
            {rules.map((rule, i) => {
                const join = rule.when.any ? 'any' : 'all';
                const conditions = rule.when[join] ?? [];
                const setConditions = (next: LogicCondition[]) =>
                    set(i, { ...rule, when: { [join]: next } });
                const where = `${at}.rules.${i}`;

                return (
                    <div key={i} className="grid gap-2 rounded-md border p-3">
                        <div className="flex flex-wrap items-end gap-2">
                            <SelectField
                                label="Then"
                                value={rule.then}
                                onChange={(then) =>
                                    set(i, {
                                        ...rule,
                                        then: then as LogicRule['then'],
                                    })
                                }
                                options={ACTIONS}
                                className="w-64"
                            />
                            <SelectField
                                label="Conditions"
                                value={join}
                                onChange={(j) =>
                                    set(i, {
                                        ...rule,
                                        when: { [j]: conditions },
                                    })
                                }
                                options={[
                                    { value: 'all', label: 'All of them hold' },
                                    {
                                        value: 'any',
                                        label: 'Any of them holds',
                                    },
                                ]}
                                className="w-48"
                            />
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                aria-label={`Remove rule ${i + 1}`}
                                onClick={() => {
                                    const next = rules.filter(
                                        (_, k) => k !== i,
                                    );
                                    onChange(
                                        next.length > 0 ? next : undefined,
                                    );
                                }}
                            >
                                <Trash2 />
                            </Button>
                        </div>
                        {conditions.map((c, k) => (
                            <ConditionRow
                                key={k}
                                condition={c}
                                earlier={earlier}
                                error={errors[`${where}.when.${k}`]}
                                onChange={(next) =>
                                    setConditions(
                                        conditions.map((x, n) =>
                                            n === k ? next : x,
                                        ),
                                    )
                                }
                                onRemove={() =>
                                    setConditions(
                                        conditions.filter((_, n) => n !== k),
                                    )
                                }
                            />
                        ))}
                        <div>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    setConditions([...conditions, blank()])
                                }
                            >
                                <Plus /> Add a condition
                            </Button>
                        </div>
                        {rule.then === 'warn' && (
                            <TextField
                                label="Warning shown"
                                value={rule.message ?? ''}
                                onChange={(message) =>
                                    set(i, { ...rule, message })
                                }
                                error={errors[`${where}.message`]}
                                placeholder="e.g. Over 12 hours: check the hour meter."
                            />
                        )}
                        {errors[where] && (
                            <p className="text-xs text-destructive">
                                {errors[where]}
                            </p>
                        )}
                    </div>
                );
            })}
            <div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() =>
                        onChange([
                            ...rules,
                            { when: { all: [blank()] }, then: 'show' },
                        ])
                    }
                >
                    <Plus /> Add a rule
                </Button>
            </div>
            <p className="text-xs text-muted-foreground">
                Rules read fields above this one. A hidden field is not asked,
                not required and raises nothing; its answer is cleared on save.
                A warning does not stop the entry.
            </p>
        </fieldset>
    );
}

function ConditionRow({
    condition,
    earlier,
    error,
    onChange,
    onRemove,
}: {
    condition: LogicCondition;
    earlier: FieldDef[];
    error?: string;
    onChange: (c: LogicCondition) => void;
    onRemove: () => void;
}) {
    const field = earlier.find((f) => f.name === condition.field);
    const type = field?.type ?? 'text';
    const ops = opsFor(type);
    const choices = answersOf(field);
    const isChoice = CHOICE.includes(type);
    const needsValue = !['empty', 'not_empty'].includes(condition.op);
    const listed = Array.isArray(condition.value)
        ? (condition.value as string[])
        : [];

    return (
        <div className="grid gap-1">
            <div className="flex flex-wrap items-end gap-2">
                <SelectField
                    label="Field"
                    value={condition.field}
                    onChange={(name) => {
                        const next = earlier.find((f) => f.name === name);
                        onChange({
                            field: name,
                            op: opsFor(next?.type ?? 'text')[0].value,
                        });
                    }}
                    options={earlier.map((f) => ({
                        value: f.name,
                        label: f.label || f.name,
                    }))}
                    className="w-56"
                />
                <SelectField
                    label="Is"
                    value={
                        ops.some((o) => o.value === condition.op)
                            ? condition.op
                            : ops[0].value
                    }
                    onChange={(op) =>
                        onChange({
                            field: condition.field,
                            op,
                            ...(op === 'in' ? { value: [] } : {}),
                        })
                    }
                    options={ops}
                    className="w-40"
                />
                {needsValue &&
                    condition.op !== 'in' &&
                    (isChoice ? (
                        <SelectField
                            label="Answer"
                            value={String(condition.value ?? '')}
                            onChange={(value) =>
                                onChange({ ...condition, value })
                            }
                            options={choices}
                            empty="Choose"
                            className="w-44"
                        />
                    ) : (
                        <TextField
                            label="Value"
                            value={String(condition.value ?? '')}
                            onChange={(value) =>
                                onChange({ ...condition, value })
                            }
                            className="w-32"
                            inputMode={
                                ORDERED.slice(0, 4).includes(type)
                                    ? 'decimal'
                                    : undefined
                            }
                            placeholder={
                                type === 'time'
                                    ? 'HH:MM'
                                    : type === 'date'
                                      ? 'YYYY-MM-DD'
                                      : undefined
                            }
                        />
                    ))}
                {condition.op === 'between' && (
                    <TextField
                        label="and"
                        value={String(condition.value2 ?? '')}
                        onChange={(value2) =>
                            onChange({ ...condition, value2 })
                        }
                        className="w-32"
                    />
                )}
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    aria-label="Remove condition"
                    onClick={onRemove}
                >
                    <Trash2 />
                </Button>
            </div>
            {condition.op === 'in' && (
                <div className="flex flex-wrap gap-3">
                    {choices.length > 0 ? (
                        choices.map((c) => (
                            <Check
                                key={c.value}
                                label={c.label}
                                checked={listed.includes(c.value)}
                                onChange={(on) =>
                                    onChange({
                                        ...condition,
                                        value: on
                                            ? [...listed, c.value]
                                            : listed.filter(
                                                  (v) => v !== c.value,
                                              ),
                                    })
                                }
                            />
                        ))
                    ) : (
                        <TextField
                            label="Values, separated by commas"
                            value={listed.join(', ')}
                            onChange={(v) =>
                                onChange({
                                    ...condition,
                                    value: v
                                        .split(',')
                                        .map((x) => x.trim())
                                        .filter((x) => x !== ''),
                                })
                            }
                            className="w-72"
                        />
                    )}
                </div>
            )}
            {error && <p className="text-xs text-destructive">{error}</p>}
        </div>
    );
}

const CALCS = [
    { value: 'difference', label: 'Difference (first minus second)' },
    { value: 'sum', label: 'Sum' },
    { value: 'average', label: 'Average' },
    { value: 'min', label: 'Lowest' },
    { value: 'max', label: 'Highest' },
    { value: 'count', label: 'Count of answers' },
    { value: 'product', label: 'Product (multiply)' },
    { value: 'ratio', label: 'Ratio (first ÷ second)' },
    { value: 'percentage', label: 'Percentage (first ÷ second × 100)' },
    { value: 'duration', label: 'Duration between two times' },
];
const TWO = ['difference', 'ratio', 'percentage', 'duration'];
const OVER_COLUMN = ['sum', 'average', 'min', 'max', 'count'];
const NUMBERS = ['integer', 'decimal', 'rating', 'calculated'];
const TIMES = ['date', 'time', 'datetime'];

export function CalcEditor({
    calc,
    earlier,
    inRow,
    error,
    onChange,
}: {
    calc: LogicCalc | undefined;
    /** Fields above (or, in a table, the columns before this one). */
    earlier: FieldDef[];
    inRow: boolean;
    error?: string;
    onChange: (calc: LogicCalc) => void;
}) {
    const value: LogicCalc = calc ?? {
        op: 'difference',
        fields: [],
        decimals: 2,
    };
    const op = value.op;
    const usesColumn = !!value.column;
    const tables = inRow ? [] : earlier.filter((f) => f.type === 'table');
    const inputs = earlier.filter((f) =>
        op === 'duration'
            ? TIMES.includes(f.type)
            : op === 'count'
              ? f.type !== 'table'
              : NUMBERS.includes(f.type),
    );
    const picked = value.fields ?? [];
    const table = tables.find((t) => t.name === value.column?.table);

    return (
        <fieldset className="grid gap-3 rounded-md border p-3 sm:col-span-2">
            <legend className="px-1 text-sm font-medium">Calculation</legend>
            <div className="flex flex-wrap items-end gap-2">
                <SelectField
                    label="Operation"
                    value={op}
                    onChange={(next) =>
                        onChange({
                            op: next,
                            decimals: value.decimals ?? 2,
                            ...(usesColumn && OVER_COLUMN.includes(next)
                                ? { column: value.column }
                                : { fields: [] }),
                        })
                    }
                    options={CALCS}
                    className="w-72"
                />
                <TextField
                    label="Decimal places"
                    value={String(value.decimals ?? 2)}
                    onChange={(d) =>
                        onChange({
                            ...value,
                            decimals: Math.max(0, Math.min(6, Number(d) || 0)),
                        })
                    }
                    inputMode="numeric"
                    className="w-32"
                />
                {op === 'duration' && (
                    <SelectField
                        label="In"
                        value={value.unit ?? 'hours'}
                        onChange={(unit) => onChange({ ...value, unit })}
                        options={[
                            { value: 'minutes', label: 'Minutes' },
                            { value: 'hours', label: 'Hours' },
                            { value: 'days', label: 'Days' },
                        ]}
                        className="w-32"
                    />
                )}
            </div>
            {tables.length > 0 && OVER_COLUMN.includes(op) && (
                <Check
                    label="Over a column of a table above"
                    checked={usesColumn}
                    onChange={(on) =>
                        onChange(
                            on
                                ? {
                                      op,
                                      decimals: value.decimals,
                                      column: {
                                          table: tables[0].name,
                                          column:
                                              tables[0].columns?.[0]?.name ??
                                              '',
                                      },
                                  }
                                : { op, decimals: value.decimals, fields: [] },
                        )
                    }
                />
            )}
            {usesColumn ? (
                <div className="flex flex-wrap gap-2">
                    <SelectField
                        label="Table"
                        value={value.column?.table ?? ''}
                        onChange={(t) =>
                            onChange({
                                ...value,
                                column: {
                                    table: t,
                                    column:
                                        tables.find((x) => x.name === t)
                                            ?.columns?.[0]?.name ?? '',
                                },
                            })
                        }
                        options={tables.map((t) => ({
                            value: t.name,
                            label: t.label || t.name,
                        }))}
                        className="w-56"
                    />
                    <SelectField
                        label="Column"
                        value={value.column?.column ?? ''}
                        onChange={(c) =>
                            onChange({
                                ...value,
                                column: {
                                    table: value.column?.table ?? '',
                                    column: c,
                                },
                            })
                        }
                        options={(table?.columns ?? [])
                            .filter(
                                (c) =>
                                    op === 'count' || NUMBERS.includes(c.type),
                            )
                            .map((c) => ({
                                value: c.name,
                                label: c.label || c.name,
                            }))}
                        className="w-56"
                    />
                </div>
            ) : inputs.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {inRow
                        ? 'Add the columns it uses before this one.'
                        : 'Add the fields it uses above this one.'}
                </p>
            ) : TWO.includes(op) ? (
                <div className="flex flex-wrap gap-2">
                    {[0, 1].map((k) => (
                        <SelectField
                            key={k}
                            label={
                                op === 'duration'
                                    ? k === 0
                                        ? 'From'
                                        : 'To'
                                    : k === 0
                                      ? 'First'
                                      : 'Second'
                            }
                            value={picked[k] ?? ''}
                            onChange={(name) => {
                                const next = [picked[0] ?? '', picked[1] ?? ''];
                                next[k] = name;
                                onChange({ ...value, fields: next });
                            }}
                            options={inputs.map((f) => ({
                                value: f.name,
                                label: f.label || f.name,
                            }))}
                            empty="Choose"
                            className="w-56"
                        />
                    ))}
                </div>
            ) : (
                <div className="flex flex-wrap gap-3">
                    {inputs.map((f) => (
                        <Check
                            key={f.name}
                            label={f.label || f.name}
                            checked={picked.includes(f.name)}
                            onChange={(on) =>
                                onChange({
                                    ...value,
                                    fields: on
                                        ? [...picked, f.name]
                                        : picked.filter((n) => n !== f.name),
                                })
                            }
                        />
                    ))}
                </div>
            )}
            <p className="text-xs text-muted-foreground">
                Worked out as the entry is filled and again by the server when
                it is saved. A missing answer gives no result, never zero.
            </p>
            {error && <p className="text-xs text-destructive">{error}</p>}
        </fieldset>
    );
}
