import { Link } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@miles/ui/lib/utils';

type Accent = 'blue' | 'emerald' | 'amber' | 'red' | 'violet' | 'slate';

// Each figure is a solid colour with white text (all 5:1 or better); the
// icon sits on a lighter solid square of the same colour.
const TONES: Record<Accent, { card: string; tile: string }> = {
    blue: { card: 'bg-[#1d5fe0]', tile: 'bg-[#4a80e8]' },
    emerald: { card: 'bg-[#15803d]', tile: 'bg-[#3d9a5f]' },
    amber: { card: 'bg-[#c2410c]', tile: 'bg-[#cf6532]' },
    red: { card: 'bg-[#b91c1c]', tile: 'bg-[#c74545]' },
    violet: { card: 'bg-[#6d28d9]', tile: 'bg-[#8b53e2]' },
    slate: { card: 'bg-[#0e7490]', tile: 'bg-[#3a8da6]' },
};

/**
 * One dashboard figure: label, value and what it compares to. The lead
 * figure is larger and takes two columns.
 */
export function Figure({
    label,
    value,
    hint,
    icon: Icon,
    accent = 'slate',
    href,
    lead = false,
}: {
    label: string;
    value: ReactNode;
    hint?: ReactNode;
    icon?: LucideIcon;
    accent?: Accent;
    href?: NonNullable<InertiaLinkProps['href']>;
    lead?: boolean;
}) {
    const tone = TONES[lead ? 'blue' : accent];
    const className = cn(
        'block rounded-xl p-4 text-white',
        tone.card,
        lead && 'sm:col-span-2',
        href &&
            'transition-[filter] hover:brightness-95 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none',
    );
    const body = (
        <div className="flex items-center gap-3">
            {Icon && (
                <span
                    className={cn(
                        'grid size-11 shrink-0 place-items-center rounded-xl',
                        tone.tile,
                    )}
                >
                    <Icon className="size-5" strokeWidth={1.75} aria-hidden />
                </span>
            )}
            <div className="min-w-0">
                <p className="truncate text-sm">{label}</p>
                <div
                    className={cn(
                        'font-semibold tracking-tight tabular-nums',
                        lead ? 'text-3xl' : 'text-xl',
                    )}
                >
                    {value}
                </div>
                {hint && <div className="mt-0.5 text-xs">{hint}</div>}
            </div>
        </div>
    );

    return href ? (
        <Link href={href} data-slot="stat-card" className={className}>
            {body}
        </Link>
    ) : (
        <div data-slot="stat-card" className={className}>
            {body}
        </div>
    );
}
