import { router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { PanelToolbar } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';

/**
 * A filter bar that keeps its values in the query string: Apply visits the
 * page with them, Reset clears them.
 */
export function FilterBar<T extends Record<string, string>>({
    url,
    initial,
    children,
}: {
    url: string;
    initial: T;
    children: (
        values: T,
        set: (key: keyof T, value: string) => void,
    ) => ReactNode;
}) {
    const [values, setValues] = useState<T>(initial);
    const set = (key: keyof T, value: string) =>
        setValues((v) => ({ ...v, [key]: value }));
    const apply = (next: T) => {
        const params = Object.fromEntries(
            Object.entries(next).filter(
                ([, v]) => v !== '' && v !== undefined && v !== null,
            ),
        );
        router.get(url, params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    return (
        <PanelToolbar>
            <form
                className="flex w-full flex-wrap items-end gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    apply(values);
                }}
            >
                {children(values, set)}
                <Button type="submit" size="sm">
                    Apply
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={() => {
                        const cleared = Object.fromEntries(
                            Object.keys(values).map((k) => [k, '']),
                        ) as T;
                        setValues(cleared);
                        apply(cleared);
                    }}
                >
                    Reset
                </Button>
            </form>
        </PanelToolbar>
    );
}

export function FilterField({
    label,
    children,
    className,
}: {
    label: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <label
            className={`grid gap-0.5 text-xs text-muted-foreground ${className ?? ''}`}
        >
            {label}
            {children}
        </label>
    );
}
