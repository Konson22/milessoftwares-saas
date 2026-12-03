import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { Button } from '@miles/ui/components/ui/button';
import { SelectField, TextField } from '@/components/fields';

/** A specification field as the server keeps it (AssetTemplates::fieldsInput). */
export type SpecFieldDef = {
    name?: string;
    label: string;
    type: string;
    unit?: string;
    required?: boolean;
    choices?: string[];
    default?: string;
    min?: number;
    max?: number;
};

/** The editable form of a field: choices as text. */
export type SpecFieldRow = {
    label: string;
    type: string;
    unit: string;
    required: boolean;
    choices: string;
    default: string;
    min: string;
    max: string;
};

export const SPEC_TYPES = [
    { value: 'text', label: 'Text' },
    { value: 'textarea', label: 'Multiline text' },
    { value: 'integer', label: 'Whole number' },
    { value: 'decimal', label: 'Decimal number' },
    { value: 'number', label: 'Number (any)' },
    { value: 'date', label: 'Date' },
    { value: 'boolean', label: 'Yes / No' },
    { value: 'dropdown', label: 'Dropdown' },
    { value: 'multiselect', label: 'Multiple selection' },
    { value: 'url', label: 'Web address' },
];

export const toRows = (fields: SpecFieldDef[]): SpecFieldRow[] =>
    fields.map((f) => ({
        label: f.label,
        type: f.type,
        unit: f.unit ?? '',
        required: f.required ?? false,
        choices: (f.choices ?? []).join(', '),
        default: f.default ?? '',
        min: f.min !== undefined ? String(f.min) : '',
        max: f.max !== undefined ? String(f.max) : '',
    }));

const blank: SpecFieldRow = {
    label: '',
    type: 'text',
    unit: '',
    required: false,
    choices: '',
    default: '',
    min: '',
    max: '',
};

/**
 * Specification fields of a category or subcategory (ADR-0040 O2): type,
 * unit, choices, default, number limits, required, and the display order
 * (the order of the list).
 */
export function SpecFieldsEditor({
    rows,
    onChange,
    errors,
}: {
    rows: SpecFieldRow[];
    onChange: (rows: SpecFieldRow[]) => void;
    errors: Record<string, string>;
}) {
    const set = (i: number, patch: Partial<SpecFieldRow>) =>
        onChange(rows.map((r, j) => (j === i ? { ...r, ...patch } : r)));
    const move = (i: number, by: number) => {
        const next = [...rows];
        const [row] = next.splice(i, 1);
        next.splice(i + by, 0, row);
        onChange(next);
    };
    const numeric = (t: string) => ['integer', 'decimal', 'number'].includes(t);

    return (
        <div className="grid gap-3">
            {rows.length === 0 && (
                <p className="text-sm text-muted-foreground">No fields.</p>
            )}
            {rows.map((r, i) => (
                <div
                    key={i}
                    className="grid items-end gap-2 rounded-md border p-2 sm:grid-cols-6"
                >
                    <TextField
                        label="Label"
                        value={r.label}
                        onChange={(label) => set(i, { label })}
                        error={errors[`fields.${i}.label`]}
                    />
                    <SelectField
                        label="Type"
                        value={r.type}
                        onChange={(type) => set(i, { type })}
                        options={SPEC_TYPES}
                    />
                    <TextField
                        label="Unit"
                        value={r.unit}
                        onChange={(unit) => set(i, { unit })}
                    />
                    <TextField
                        label="Default"
                        value={r.default}
                        onChange={(value) => set(i, { default: value })}
                    />
                    {['dropdown', 'multiselect'].includes(r.type) ? (
                        <TextField
                            label="Choices (commas)"
                            value={r.choices}
                            onChange={(choices) => set(i, { choices })}
                            error={errors[`fields.${i}.choices`]}
                        />
                    ) : numeric(r.type) ? (
                        <div className="grid grid-cols-2 gap-2">
                            <TextField
                                label="Min"
                                inputMode="decimal"
                                value={r.min}
                                onChange={(min) => set(i, { min })}
                            />
                            <TextField
                                label="Max"
                                inputMode="decimal"
                                value={r.max}
                                onChange={(max) => set(i, { max })}
                                error={errors[`fields.${i}.max`]}
                            />
                        </div>
                    ) : (
                        <span />
                    )}
                    <div className="flex items-center gap-1">
                        <label className="mr-2 flex items-center gap-1 text-sm">
                            <input
                                type="checkbox"
                                checked={r.required}
                                onChange={(e) =>
                                    set(i, { required: e.target.checked })
                                }
                            />
                            Required
                        </label>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label="Move up"
                            disabled={i === 0}
                            onClick={() => move(i, -1)}
                        >
                            <ArrowUp className="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label="Move down"
                            disabled={i === rows.length - 1}
                            onClick={() => move(i, 1)}
                        >
                            <ArrowDown className="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label={`Remove ${r.label || 'field'}`}
                            onClick={() =>
                                onChange(rows.filter((_, j) => j !== i))
                            }
                        >
                            <Trash2 className="size-4" />
                        </Button>
                    </div>
                </div>
            ))}
            <div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => onChange([...rows, { ...blank }])}
                >
                    <Plus className="size-4" /> Add a field
                </Button>
            </div>
        </div>
    );
}
