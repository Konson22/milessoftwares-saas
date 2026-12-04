import { AlertTriangle, Search } from "lucide-react";
import { useMemo, useState } from "react";
import { cn } from "@miles/ui/lib/utils";
import { Empty } from "./charts";

export type TankRow = {
    branchId: string;
    code: string;
    product: string;
    capacity: string;
    quantity: string;
    fill: number;
    valueMinor: number;
    low: boolean;
};

const PAGE = 12;

const litres = (value: number) => `${Math.round(value).toLocaleString()} L`;

/**
 * Tanks across the company: one card per fuel grade with its totals, then
 * the tanks themselves lowest first, so a network of many stations still
 * reads at a glance. One station shows its tanks as gauges.
 */
export function TanksSection({
    tanks,
    branches,
    colors,
    money,
}: {
    tanks: TankRow[];
    branches: { id: string; name: string }[];
    colors: Record<string, string>;
    money: (minor: number) => string;
}) {
    const [lowOnly, setLowOnly] = useState(false);
    const [query, setQuery] = useState("");
    const [all, setAll] = useState(false);
    const names = useMemo(
        () => new Map(branches.map((branch) => [branch.id, branch.name])),
        [branches],
    );
    const stations = new Set(tanks.map((tank) => tank.branchId)).size;

    if (tanks.length === 0) {
        return <Empty>No active tanks in this view.</Empty>;
    }

    const grades = [...new Set(tanks.map((tank) => tank.product))]
        .sort()
        .map((product) => {
            const rows = tanks.filter((tank) => tank.product === product);
            const quantity = rows.reduce((s, t) => s + Number(t.quantity), 0);
            const capacity = rows.reduce((s, t) => s + Number(t.capacity), 0);

            return {
                product,
                tanks: rows.length,
                low: rows.filter((tank) => tank.low).length,
                quantity,
                capacity,
                fill:
                    capacity > 0 ? Math.round((quantity * 100) / capacity) : 0,
                valueMinor: rows.reduce((s, t) => s + t.valueMinor, 0),
                lowest: rows.reduce((a, b) => (b.fill < a.fill ? b : a)),
            };
        });
    const lowCount = tanks.filter((tank) => tank.low).length;
    const station = (tank: TankRow) => names.get(tank.branchId) ?? "Station";

    const needle = query.trim().toLowerCase();
    const rows = tanks
        .filter((tank) => !lowOnly || tank.low)
        .filter(
            (tank) =>
                needle === "" ||
                station(tank).toLowerCase().includes(needle) ||
                tank.product.toLowerCase().includes(needle) ||
                tank.code.toLowerCase().includes(needle),
        )
        .sort(
            (a, b) => a.fill - b.fill || station(a).localeCompare(station(b)),
        );
    const visible = all ? rows : rows.slice(0, PAGE);

    return (
        <div className="grid gap-4">
            {/* One card per grade */}
            <div
                className={cn(
                    "grid gap-3 sm:grid-cols-2",
                    grades.length >= 3 ? "xl:grid-cols-3" : "xl:grid-cols-2",
                )}
            >
                {grades.map((grade) => {
                    const color = colors[grade.product] ?? "var(--viz-axis)";

                    return (
                        <article key={grade.product} className="border p-3">
                            <header className="flex items-start justify-between gap-2">
                                <p className="flex items-center gap-2 text-sm font-semibold">
                                    <span
                                        className="size-2.5 rounded-sm"
                                        style={{ background: color }}
                                        aria-hidden
                                    />
                                    {grade.product}
                                </p>
                                {grade.low > 0 ? (
                                    <span className="inline-flex items-center gap-1 text-xs font-medium text-amber-700">
                                        <AlertTriangle
                                            className="size-3.5"
                                            aria-hidden
                                        />
                                        {grade.low} low
                                    </span>
                                ) : (
                                    <span className="text-xs text-emerald-700">
                                        None low
                                    </span>
                                )}
                            </header>
                            <div className="mt-2 flex items-baseline justify-between gap-2">
                                <p className="text-2xl font-semibold tabular-nums">
                                    {grade.fill}%
                                </p>
                                <p className="text-right text-xs text-muted-foreground tabular-nums">
                                    {litres(grade.quantity)}
                                    <br />
                                    of {litres(grade.capacity)}
                                </p>
                            </div>
                            <Level value={grade.fill} color={color} />
                            <dl className="mt-3 grid grid-cols-3 gap-2 border-t pt-2 text-xs">
                                <div>
                                    <dt className="text-muted-foreground">
                                        Tanks
                                    </dt>
                                    <dd className="font-medium tabular-nums">
                                        {grade.tanks}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        At cost
                                    </dt>
                                    <dd className="truncate font-medium tabular-nums">
                                        {money(grade.valueMinor)}
                                    </dd>
                                </div>
                                <div className="min-w-0">
                                    <dt className="text-muted-foreground">
                                        Lowest
                                    </dt>
                                    <dd
                                        className="truncate font-medium tabular-nums"
                                        title={station(grade.lowest)}
                                    >
                                        {grade.lowest.fill}% ·{" "}
                                        {station(grade.lowest)}
                                    </dd>
                                </div>
                            </dl>
                        </article>
                    );
                })}
            </div>

            {/* The tanks themselves, lowest first */}
            {stations === 1 ? (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {[...tanks]
                        .sort((a, b) => a.code.localeCompare(b.code))
                        .map((tank) => (
                            <TankGauge
                                key={`${tank.branchId}-${tank.code}`}
                                tank={tank}
                                color={
                                    colors[tank.product] ?? "var(--viz-axis)"
                                }
                                money={money}
                            />
                        ))}
                </div>
            ) : (
                <div className="border">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2">
                        <p className="text-xs font-semibold text-muted-foreground">
                            {tanks.length} tanks at {stations} stations · lowest
                            first
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            <label className="relative">
                                <Search
                                    className="pointer-events-none absolute top-1/2 left-2 size-3.5 -translate-y-1/2 text-muted-foreground"
                                    aria-hidden
                                />
                                <input
                                    type="search"
                                    value={query}
                                    onChange={(event) =>
                                        setQuery(event.target.value)
                                    }
                                    placeholder="Station or grade"
                                    aria-label="Find a tank"
                                    className="h-7 w-44 border bg-background pr-2 pl-7 text-xs"
                                />
                            </label>
                            <div
                                className="flex border text-xs"
                                role="group"
                                aria-label="Show tanks"
                            >
                                {[
                                    {
                                        on: !lowOnly,
                                        label: `All ${tanks.length}`,
                                        value: false,
                                    },
                                    {
                                        on: lowOnly,
                                        label: `Low ${lowCount}`,
                                        value: true,
                                    },
                                ].map((option) => (
                                    <button
                                        key={option.label}
                                        type="button"
                                        aria-pressed={option.on}
                                        onClick={() => setLowOnly(option.value)}
                                        className={cn(
                                            "px-2 py-1 font-medium",
                                            option.on
                                                ? "bg-foreground text-background"
                                                : "text-muted-foreground hover:bg-muted",
                                        )}
                                    >
                                        {option.label}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>
                    {rows.length === 0 ? (
                        <p className="px-3 py-4 text-sm text-muted-foreground">
                            No tank matches.
                        </p>
                    ) : (
                        <ul className="divide-y">
                            {visible.map((tank) => (
                                <li
                                    key={`${tank.branchId}-${tank.code}`}
                                    className="grid grid-cols-[minmax(0,1fr)_5rem] items-center gap-x-3 gap-y-1 px-3 py-2 text-sm sm:grid-cols-[minmax(0,14rem)_minmax(0,9rem)_minmax(0,1fr)_3rem_minmax(0,7rem)]"
                                >
                                    <span className="min-w-0 truncate font-medium">
                                        {station(tank)}
                                    </span>
                                    <span className="flex items-center gap-1.5 text-xs text-muted-foreground sm:order-none">
                                        <span
                                            className="size-2 shrink-0 rounded-sm"
                                            style={{
                                                background:
                                                    colors[tank.product] ??
                                                    "var(--viz-axis)",
                                            }}
                                            aria-hidden
                                        />
                                        <span className="truncate">
                                            {tank.product} · {tank.code}
                                        </span>
                                    </span>
                                    <span className="col-span-2 sm:col-span-1">
                                        <Level
                                            value={tank.fill}
                                            color={
                                                tank.low
                                                    ? "var(--color-amber-500)"
                                                    : (colors[tank.product] ??
                                                      "var(--viz-axis)")
                                            }
                                            thin
                                        />
                                    </span>
                                    <span
                                        className={cn(
                                            "text-right text-xs font-semibold tabular-nums",
                                            tank.low && "text-amber-700",
                                        )}
                                    >
                                        {tank.low && (
                                            <AlertTriangle
                                                className="mr-0.5 inline size-3"
                                                aria-label="Low"
                                            />
                                        )}
                                        {tank.fill}%
                                    </span>
                                    <span className="hidden text-right text-xs text-muted-foreground tabular-nums sm:block">
                                        {litres(Number(tank.quantity))}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                    {rows.length > PAGE && (
                        <div className="border-t px-3 py-2">
                            <button
                                type="button"
                                onClick={() => setAll(!all)}
                                className="text-xs font-medium text-primary hover:underline"
                            >
                                {all
                                    ? "Show the lowest only"
                                    : `Show all ${rows.length} tanks`}
                            </button>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

/** A level bar with quarter marks, the fill in the grade colour. */
function Level({
    value,
    color,
    thin,
}: {
    value: number;
    color: string;
    thin?: boolean;
}) {
    const fill = Math.min(100, Math.max(0, value));

    return (
        <div
            className={cn(
                "relative mt-2 overflow-hidden rounded-full bg-muted",
                thin ? "mt-0 h-1.5" : "h-2.5",
            )}
            role="img"
            aria-label={`${fill}% full`}
        >
            <div
                className="h-full rounded-full"
                style={{ width: `${fill}%`, background: color }}
            />
            {!thin &&
                [25, 50, 75].map((mark) => (
                    <span
                        key={mark}
                        className="absolute inset-y-0 w-px bg-background"
                        style={{ left: `${mark}%` }}
                        aria-hidden
                    />
                ))}
        </div>
    );
}

/** One station's tank drawn as a vertical gauge, with its figures beside it. */
function TankGauge({
    tank,
    color,
    money,
}: {
    tank: TankRow;
    color: string;
    money: (minor: number) => string;
}) {
    const fill = Math.min(100, Math.max(0, tank.fill));

    return (
        <div className="flex gap-3 border p-3">
            <div
                className="relative h-24 w-10 shrink-0 overflow-hidden rounded-md border bg-muted"
                role="img"
                aria-label={`${tank.code} ${fill}% full`}
            >
                <div
                    className="absolute inset-x-0 bottom-0"
                    style={{ height: `${fill}%`, background: color }}
                />
                {[25, 50, 75].map((mark) => (
                    <div
                        key={mark}
                        className="absolute inset-x-0 border-t border-background"
                        style={{ bottom: `${mark}%` }}
                        aria-hidden
                    />
                ))}
            </div>
            <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium">{tank.product}</p>
                <p className="text-xs text-muted-foreground">{tank.code}</p>
                <p className="mt-2 text-xl font-semibold tabular-nums">
                    {fill}%
                </p>
                <p className="text-xs text-muted-foreground tabular-nums">
                    {tank.quantity} of {tank.capacity} L
                </p>
                <p className="text-xs text-muted-foreground tabular-nums">
                    {money(tank.valueMinor)} at cost
                </p>
                {tank.low && (
                    <p className="mt-1 flex items-center gap-1 text-xs font-medium text-amber-700">
                        <AlertTriangle className="size-3.5" aria-hidden />
                        Low, reorder
                    </p>
                )}
            </div>
        </div>
    );
}
