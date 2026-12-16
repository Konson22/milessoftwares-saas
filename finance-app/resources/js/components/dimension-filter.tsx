import { Select } from '@/components/field';
import type { DimensionOptions } from '@/components/lines-editor';

export type DimensionFilterProps = {
    /** kind => chosen value id, or "none" for lines without one. */
    dimensionFilter: Record<string, string>;
    dimensionOptions: DimensionOptions;
};

/**
 * One select per dimension in use for a statement's filter (?cost_centre=,
 * ?project=, ...; "none" for lines without one). A dimension shows once it
 * has values.
 */
export function DimensionFilter({
    dimensionFilter,
    dimensionOptions,
}: DimensionFilterProps) {
    return dimensionOptions.map(
        (dimension) =>
            dimension.options.length > 0 && (
                <label
                    key={dimension.kind}
                    className="grid gap-1 text-xs font-medium text-muted-foreground"
                >
                    {dimension.label}
                    <Select
                        name={dimension.kind}
                        defaultValue={dimensionFilter[dimension.kind] ?? ''}
                        className="w-48"
                    >
                        <option value="">All</option>
                        <option value="none">
                            No {dimension.label.toLowerCase()}
                        </option>
                        {dimension.options.map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.label}
                            </option>
                        ))}
                    </Select>
                </label>
            ),
    );
}

/** The chosen filter, in words, for a statement's heading. */
export function dimensionFilterLabel({
    dimensionFilter,
    dimensionOptions,
}: DimensionFilterProps): string | null {
    const parts = dimensionOptions
        .map((dimension) => {
            const value = dimensionFilter[dimension.kind];

            if (value === undefined) {
                return null;
            }

            return value === 'none'
                ? `no ${dimension.label.toLowerCase()}`
                : (dimension.options.find((option) => option.id === value)
                      ?.label ?? null);
        })
        .filter((part): part is string => part !== null);

    return parts.length === 0 ? null : parts.join(', ');
}
