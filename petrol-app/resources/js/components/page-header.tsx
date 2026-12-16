import type { ReactNode } from 'react';

/**
 * Petrol's page header: the title, a one-line description under it, and
 * the page's actions on the right (one primary at most). Same props as the
 * shared header, but the description is shown.
 */
export function PageHeader({
    title,
    description,
    badges,
    actions,
}: {
    title: ReactNode;
    description?: ReactNode;
    /** Shown next to the title (status and the like). */
    badges?: ReactNode;
    actions?: ReactNode;
}) {
    return (
        <div
            data-slot="page-header"
            className="mb-4 flex flex-wrap items-start justify-between gap-x-4 gap-y-2"
        >
            <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-2">
                    <h1 className="text-xl leading-7 font-semibold tracking-tight">
                        {title}
                    </h1>
                    {badges}
                </div>
                {description && (
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        {description}
                    </p>
                )}
            </div>
            {actions && (
                <div className="flex flex-wrap items-center gap-2 print:hidden">
                    {actions}
                </div>
            )}
        </div>
    );
}
