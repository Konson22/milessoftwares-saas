import type { ReactNode } from 'react';
import { cn } from '@miles/ui/lib/utils';

/**
 * One group of related fields inside a form panel: the title and a short
 * note on the left (on wide screens), the fields on the right. Sections are
 * separated by a line, not wrapped in cards of their own.
 */
export function FormSection({
    title,
    description,
    className,
    children,
}: {
    title: string;
    description?: ReactNode;
    /** Layout of the fields, e.g. "sm:grid-cols-2 lg:grid-cols-3". */
    className?: string;
    children: ReactNode;
}) {
    return (
        <section className="grid gap-x-8 gap-y-3 border-b px-4 py-4 last:border-b-0 lg:grid-cols-[13rem_minmax(0,1fr)]">
            <div>
                <h2 className="text-sm font-semibold">{title}</h2>
                {description && (
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        {description}
                    </p>
                )}
            </div>
            <div className={cn('grid content-start gap-3', className)}>
                {children}
            </div>
        </section>
    );
}

/**
 * The bar at the foot of a form: secondary actions first, the primary one
 * last. It stays in view while a long form scrolls.
 */
export function FormActions({
    children,
    note,
}: {
    children: ReactNode;
    /** Left side: what saving does, or a form-wide error. */
    note?: ReactNode;
}) {
    return (
        <div className="sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-2 border-t bg-card px-4 py-3">
            <div className="min-w-0 text-xs text-muted-foreground">{note}</div>
            <div className="flex flex-wrap items-center gap-2">{children}</div>
        </div>
    );
}
