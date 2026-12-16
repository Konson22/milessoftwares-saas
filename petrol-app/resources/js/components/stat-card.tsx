import { Link } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@miles/ui/lib/utils';

type Accent = 'blue' | 'emerald' | 'amber' | 'red' | 'violet' | 'slate';

/** The icon's colour only; the card itself stays white. */
const ACCENTS: Record<Accent, string> = {
    blue: 'text-[var(--status-info)]',
    emerald: 'text-[var(--status-success)]',
    amber: 'text-[var(--status-warning)]',
    red: 'text-[var(--status-danger)]',
    violet: 'text-primary',
    slate: 'text-muted-foreground',
};

/**
 * One figure at a glance: a small label, the value, an optional line under
 * it, and a small icon. The whole card links on when given a link. Same
 * props as the shared StatCard.
 */
export function StatCard({
    label,
    value,
    hint,
    icon: Icon,
    accent = 'slate',
    href,
    className,
    children,
}: {
    label: string;
    value: ReactNode;
    hint?: ReactNode;
    icon?: LucideIcon;
    accent?: Accent;
    href?: NonNullable<InertiaLinkProps['href']>;
    className?: string;
    /** Below the figure: a sparkline or a meter. */
    children?: ReactNode;
}) {
    const body = (
        <>
            <div className="flex items-center justify-between gap-3">
                <p className="truncate text-xs font-medium text-muted-foreground">
                    {label}
                </p>
                {Icon && (
                    <Icon
                        className={cn('size-4 shrink-0', ACCENTS[accent])}
                        aria-hidden
                    />
                )}
            </div>
            <div className="mt-1 text-2xl leading-8 font-semibold tracking-tight tabular-nums">
                {value}
            </div>
            {hint && (
                <div className="mt-0.5 text-xs text-muted-foreground">
                    {hint}
                </div>
            )}
            {children && <div className="mt-auto">{children}</div>}
        </>
    );
    const base = cn(
        'flex flex-col border bg-card px-4 py-3',
        className,
    );

    return href ? (
        <Link
            href={href}
            data-slot="stat-card"
            className={cn(
                base,
                'transition-colors hover:border-[var(--input)] hover:bg-[var(--muted)] focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
            )}
        >
            {body}
        </Link>
    ) : (
        <div data-slot="stat-card" className={base}>
            {body}
        </div>
    );
}
