import { Link } from '@inertiajs/react';
import { ArrowRight, Check } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { statusLabels } from '@/sites/public/components/catalog';
import type { CatalogEntry } from '@/sites/public/components/catalog';

/**
 * A rosette: a circle with 24 soft scallops round its edge, in a 100 × 100
 * box.
 */
const rosette = Array.from({ length: 480 }, (_, i) => {
    const a = (i / 480) * Math.PI * 2;
    const r = 47.5 + 2.5 * Math.cos(a * 24);

    return `${(50 + r * Math.sin(a)).toFixed(2)},${(50 - r * Math.cos(a)).toFixed(2)}`;
}).join(' ');

/**
 * The application's badge, in the manner of a promo seal: a navy rosette
 * (or a plain round seal, `round`) with a dashed inner ring and the icon,
 * crossed by a green ribbon that carries the name and folds back into
 * notched tails. Solid colours only. The badge turns a little and the
 * ribbon stays level when the card is hovered.
 */
function Badge({
    icon: Icon,
    label,
    round,
}: {
    icon: LucideIcon;
    label: string;
    round: boolean;
}) {
    // The tails: bands with a V notch cut into their outer ends.
    const tail = 'absolute top-[58%] h-9 w-9 bg-site-lime-deep';

    return (
        <span aria-hidden className="relative mx-auto block h-40 w-60">
            {/* The seal. */}
            <span className="absolute top-0 left-1/2 block size-36 -translate-x-1/2 group-hover:rotate-[-8deg] motion-safe:transition-transform motion-safe:duration-500">
                <svg
                    viewBox="0 0 100 100"
                    className="size-full drop-shadow-[0_8px_14px_rgb(0_15_56/0.3)]"
                >
                    {round ? (
                        <>
                            <circle
                                cx="50"
                                cy="50"
                                r="49"
                                className="fill-site-lime"
                            />
                            <circle
                                cx="50"
                                cy="50"
                                r="45"
                                className="fill-site-navy"
                            />
                        </>
                    ) : (
                        <polygon points={rosette} className="fill-site-navy" />
                    )}
                    <circle
                        cx="50"
                        cy="50"
                        r="37"
                        fill="none"
                        strokeWidth="1.25"
                        strokeDasharray="2.5 2.5"
                        className="stroke-site-highlight"
                    />
                </svg>
                <span className="absolute inset-x-0 top-[22%] flex justify-center text-white">
                    <Icon className="size-11" strokeWidth={1.6} />
                </span>
            </span>

            {/* The ribbon: tails, their folds, then the band on top. */}
            <span
                className={`${tail} left-0 [clip-path:polygon(0_0,100%_0,100%_100%,0_100%,35%_50%)]`}
            />
            <span
                className={`${tail} right-0 [clip-path:polygon(0_0,100%_0,65%_50%,100%_100%,0_100%)]`}
            />
            <span className="absolute top-[calc(58%+1.75rem)] left-7 block size-2 bg-site-lime-fold [clip-path:polygon(0_0,100%_0,100%_100%)]" />
            <span className="absolute top-[calc(58%+1.75rem)] right-7 block size-2 bg-site-lime-fold [clip-path:polygon(0_0,100%_0,0_100%)]" />
            <span className="absolute top-[calc(58%-0.5rem)] right-7 left-7 flex h-9 items-center justify-center bg-site-lime px-2 text-[0.8125rem] font-extrabold tracking-[0.08em] whitespace-nowrap text-site-navy uppercase shadow-[0_4px_8px_rgb(0_15_56/0.25)]">
                {label}
            </span>
        </span>
    );
}

/**
 * The short name for a badge's ribbon from a product's full name: "Pharmacy
 * ERP" reads "Pharmacy", "NGO Suite" reads "NGO".
 */
export function badgeLabel(name: string): string {
    return name.replace(/\s+(ERP|Suite)$/i, '');
}

/**
 * A promo-badge card, shared by the home page's suite, ERP and custom-work
 * bands: the badge, a name, a line on what it is, optional `points` as a
 * checklist, and a link. A release status other than available shows as a
 * navy tag in the corner.
 */
export default function BadgeCard({
    href,
    icon,
    label,
    title,
    body,
    status,
    points,
    round = false,
}: {
    href: string;
    icon: LucideIcon;
    /** The short name on the ribbon. */
    label: string;
    title: string;
    body: string;
    status?: CatalogEntry['status'];
    /** Short points, shown as a checklist under the line. */
    points?: string[];
    round?: boolean;
}) {
    return (
        <li>
            <Link
                href={href}
                className="group relative flex h-full flex-col items-center rounded-2xl border border-site-line bg-white px-6 pt-9 pb-7 text-center shadow-xs transition-[border-color,box-shadow,transform] duration-200 hover:-translate-y-1 hover:border-site-accent hover:shadow-lg focus-visible:border-site-accent"
            >
                {status && status !== 'available' && (
                    <span className="absolute top-4 right-4 rounded-full bg-site-accent px-2.5 py-1 text-xs font-semibold text-white">
                        {statusLabels[status]}
                    </span>
                )}
                <Badge icon={icon} label={label} round={round} />
                <span className="mt-4 block text-lg leading-snug font-semibold text-site-ink">
                    {title}
                </span>
                <span className="mt-2 block max-w-xs text-sm leading-relaxed text-site-muted">
                    {body}
                </span>
                {points && (
                    <span className="mt-5 flex w-full flex-col divide-y divide-site-line rounded-xl bg-site-wash px-4 text-left ring-1 ring-site-line">
                        {points.map((point) => (
                            <span
                                key={point}
                                className="flex items-center gap-3 py-3 text-sm font-medium text-site-body"
                            >
                                <span className="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-site-accent text-white">
                                    <Check
                                        className="size-3.5"
                                        strokeWidth={3}
                                        aria-hidden
                                    />
                                </span>
                                {point}
                            </span>
                        ))}
                    </span>
                )}
                <span className="mt-auto inline-flex items-center gap-1.5 pt-5 text-sm font-semibold text-site-accent">
                    Learn more
                    <span className="sr-only"> about {title}</span>
                    <ArrowRight
                        className="size-4 transition-transform group-hover:translate-x-1"
                        aria-hidden
                    />
                </span>
            </Link>
        </li>
    );
}
