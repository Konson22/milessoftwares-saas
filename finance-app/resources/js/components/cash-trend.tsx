import { useMoney } from '@/lib/format';

type Point = { month: string; label: string; closingMinor: number };

const W = 760;
const H = 300;
const PAD = { top: 28, bottom: 32, left: 56, right: 8 };

const compact = new Intl.NumberFormat('en', {
    notation: 'compact',
    maximumFractionDigits: 1,
});

/** A round step (1, 2, 5 times a power of ten) at or above `value`. */
function niceCeil(value: number): number {
    const power = 10 ** Math.floor(Math.log10(value));
    const step = [1, 2, 5, 10].find((m) => m * power >= value) ?? 10;

    return step * power;
}

/**
 * Month-end cash: rounded bars on a labelled scale, the current month solid
 * blue with its figure above it, and the movement below.
 */
export function CashTrend({ points }: { points: Point[] }) {
    const money = useMoney();
    const last = points.length - 1;
    const current = points[last];
    const previous = points[last - 1];
    const max = niceCeil(
        Math.max(...points.map((p) => Math.abs(p.closingMinor)), 1),
    );
    const plot = H - PAD.top - PAD.bottom;
    const width = W - PAD.left - PAD.right;
    const slot = width / Math.max(points.length, 1);
    const bar = Math.min(slot * 0.46, 56);
    const y = (v: number) => PAD.top + (1 - v / max) * plot;
    const change =
        current && previous ? current.closingMinor - previous.closingMinor : 0;
    const high = points.reduce(
        (a, b) => (b.closingMinor > a.closingMinor ? b : a),
        points[0],
    );
    const low = points.reduce(
        (a, b) => (b.closingMinor < a.closingMinor ? b : a),
        points[0],
    );

    return (
        <div className="grid items-center gap-6 lg:grid-cols-[minmax(0,1fr)_17rem]">
            <svg
                viewBox={`0 0 ${W} ${H}`}
                className="h-auto w-full"
                role="img"
                aria-label={`Cash at month end: ${points.map((p) => `${p.label} ${money(p.closingMinor)}`).join(', ')}`}
            >
                {[0, 0.2, 0.4, 0.6, 0.8, 1].map((t) => (
                    <g key={t}>
                        <line
                            x1={PAD.left}
                            x2={W - PAD.right}
                            y1={y(max * t)}
                            y2={y(max * t)}
                            className="stroke-border"
                            strokeDasharray={t === 0 ? undefined : '4 6'}
                        />
                        <text
                            x={PAD.left - 12}
                            y={y(max * t) + 5}
                            textAnchor="end"
                            className="fill-muted-foreground text-[14px]"
                        >
                            {compact.format((max * t) / 100)}
                        </text>
                    </g>
                ))}
                {points.map((p, i) => {
                    const top = y(Math.max(p.closingMinor, 0));
                    const cx = PAD.left + slot * i + slot / 2;

                    return (
                        <g key={p.month}>
                            <rect
                                x={cx - bar / 2}
                                y={top}
                                width={bar}
                                height={Math.max(y(0) - top, 2)}
                                rx={6}
                                fill={i === last ? '#1d5fe0' : '#c3d5f7'}
                            >
                                <title>{`${p.label}: ${money(p.closingMinor)}`}</title>
                            </rect>
                            {i === last && (
                                <text
                                    x={cx}
                                    y={top - 8}
                                    textAnchor="middle"
                                    className="fill-foreground text-[15px] font-semibold"
                                >
                                    {compact.format(p.closingMinor / 100)}
                                </text>
                            )}
                            <text
                                x={cx}
                                y={H - 8}
                                textAnchor="middle"
                                className="fill-muted-foreground text-[14px]"
                            >
                                {p.label}
                            </text>
                        </g>
                    );
                })}
            </svg>
            <dl className="grid grid-cols-2 gap-3 lg:grid-cols-1">
                {[
                    [
                        'Closing cash',
                        money(current?.closingMinor ?? 0),
                        'bg-[#1d5fe0]',
                    ],
                    [
                        `Change on ${previous?.label ?? 'last month'}`,
                        `${change >= 0 ? '+' : '-'}${money(Math.abs(change))}`,
                        change >= 0 ? 'bg-[#15803d]' : 'bg-[#b91c1c]',
                    ],
                    [
                        `Highest, ${high.label}`,
                        money(high.closingMinor),
                        'bg-[#6d28d9]',
                    ],
                    [
                        `Lowest, ${low.label}`,
                        money(low.closingMinor),
                        'bg-[#c2410c]',
                    ],
                ].map(([label, value, dot]) => (
                    <div key={label} className="rounded-lg bg-muted px-3 py-2">
                        <dt className="flex items-center gap-2 text-xs text-muted-foreground">
                            <span
                                className={`size-2 rounded-full ${dot}`}
                                aria-hidden
                            />
                            {label}
                        </dt>
                        <dd className="mt-0.5 text-sm font-semibold tabular-nums">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}
