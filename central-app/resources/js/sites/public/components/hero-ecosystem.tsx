import { Link } from '@inertiajs/react';
import { useEffect, useId, useRef, useState } from 'react';
import type { CSSProperties } from 'react';
import {
    heroApplications,
    heroDataFlows,
    heroStage,
} from '@/sites/public/components/hero-applications';
import type { HeroApplication } from '@/sites/public/components/hero-applications';

const {
    width: W,
    height: H,
    center: C,
    rx: RX,
    ry: RY,
    dashboard: D,
    icon: ICON,
    turn: TURN,
} = heroStage;

/** Where each line starts: just inside the icon's edge. It ends at the centre. */
const FLOW_FROM = RX - ICON * 0.42;

/** A stage length as a percentage of the stage's width or height. */
const pct = (value: number, total: number) => `${(value / total) * 100}%`;

/**
 * Entrance timing: the dashboard first, then each icon slides out from
 * behind it along its spoke (1s each, see eco-out in app.css), then the
 * lines.
 */
const iconDelay = (index: number) => 200 + index * 85;
const lineDelay = (index: number) => 1250 + index * 60;

/**
 * The home hero's illustration: the laptop-and-phone picture with the eight
 * application areas slowly circling it, each joined to it by a line that a
 * few dots travel along.
 *
 * How the orbit works, with transforms only. The ring is a circle of
 * radius RX, squashed to an ellipse (scaleY RY/RX) and turned once every
 * TURN seconds. Each icon sits on a spoke of the ring at its starting
 * angle; inside, it undoes the spoke's angle, the ring's turn and the
 * squash, so it stays upright and the right shape wherever it is. The
 * lines are drawn in the ring, so they turn with it. Hovering or focusing
 * the illustration pauses the turn, so the links are easy to use.
 *
 * With reduced motion nothing turns, floats or slides: the icons rest at
 * their starting angles.
 */
export default function HeroEcosystem() {
    const uid = useId().replace(/[^a-zA-Z0-9_-]/g, '');
    const [active, setActive] = useState<string | null>(null);
    const lineId = (id: string) => `${uid}-line-${id}`;
    const figure = useRef<HTMLElement>(null);

    // Once scrolled away, the endless turning and floating stop (see
    // .is-offscreen in app.css), so the rest of the page scrolls on an idle
    // main thread.
    useEffect(() => {
        const el = figure.current;

        if (!el || !('IntersectionObserver' in window)) {
            return;
        }

        const observer = new IntersectionObserver(([entry]) => {
            el.classList.toggle('is-offscreen', !entry.isIntersecting);
        });
        observer.observe(el);

        return () => observer.disconnect();
    }, []);

    return (
        <figure
            ref={figure}
            aria-labelledby={`${uid}-caption`}
            className="eco-orbit @container relative mx-auto aspect-[700/650] w-full max-w-[min(40rem,calc((100svh-7rem)*700/650))]"
            style={
                {
                    '--turn': `${TURN}s`,
                    '--squash': RY / RX,
                    '--unsquash': RX / RY,
                } as CSSProperties
            }
        >
            <figcaption id={`${uid}-caption`} className="sr-only">
                Miles Global Softwares on a laptop and a phone, with eight areas
                of a business circling it: analytics, finance, human resources,
                inventory, sales and point of sale, projects, scheduling and
                operations.
            </figcaption>

            {/* A soft halo behind the dashboard. */}
            <div
                aria-hidden
                className="eco-halo pointer-events-none absolute aspect-[1.5] -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-site-accent shadow-[0_0_0_16px_var(--color-site-accent)]"
                style={{
                    left: pct(C.x, W),
                    top: pct(C.y, H),
                    width: pct(D.width * 1.05, W),
                }}
            />

            {/* The orbit: a square around the centre, squashed to an ellipse. */}
            <div
                className="absolute aspect-square [transform:translate(-50%,-50%)_scaleY(var(--squash))]"
                style={{
                    left: pct(C.x, W),
                    top: pct(C.y, H),
                    width: pct(RX * 2, W),
                }}
            >
                <div className="eco-spin @container absolute inset-0">
                    <svg
                        aria-hidden
                        viewBox={`${-RX} ${-RX} ${RX * 2} ${RX * 2}`}
                        fill="none"
                        className="pointer-events-none absolute inset-0 size-full overflow-visible"
                    >
                        {heroApplications.map((app, index) => {
                            const on = active === app.id;
                            const a = (app.angle * Math.PI) / 180;
                            const r = FLOW_FROM;

                            return (
                                <path
                                    key={app.id}
                                    id={lineId(app.id)}
                                    d={`M ${r * Math.cos(a)} ${r * Math.sin(a)} L 0 0`}
                                    pathLength={1}
                                    vectorEffect="non-scaling-stroke"
                                    stroke={on ? '#01A0F4' : '#01A0F4'}
                                    strokeWidth={on ? 2.5 : 1.5}
                                    strokeLinecap="round"
                                    className="eco-line"
                                    style={
                                        {
                                            '--d': `${lineDelay(index)}ms`,
                                        } as CSSProperties
                                    }
                                />
                            );
                        })}
                    </svg>

                    {/*
                      Dots travelling along a few lines, in or out. HTML moved
                      by transform and opacity (eco-flow-* in app.css), which
                      the compositor runs; SVG animateMotion repainted the
                      whole ring on the main thread every frame.
                    */}
                    {heroDataFlows.map((flow) => {
                        const angle =
                            heroApplications.find((app) => app.id === flow.id)
                                ?.angle ?? 0;

                        return (
                            <div
                                key={flow.id}
                                aria-hidden
                                className="eco-particle pointer-events-none absolute inset-0"
                                style={{ transform: `rotate(${angle}deg)` }}
                            >
                                <span className="absolute top-1/2 left-1/2 -mt-[1.1667%] -ml-[1.1667%] w-[2.3333%]">
                                    <span
                                        className={`grid aspect-square place-items-center rounded-full bg-[#01A0F4] opacity-0 ${flow.direction === 'in' ? 'eco-flow-in' : 'eco-flow-out'}`}
                                        style={
                                            {
                                                '--r': `${(FLOW_FROM / (RX * 2)) * 100}cqw`,
                                                animationDelay: `${flow.begin}s`,
                                            } as CSSProperties
                                        }
                                    >
                                        <span className="aspect-square w-[43%] rounded-full bg-[#01A0F4]" />
                                    </span>
                                </span>
                            </div>
                        );
                    })}

                    <ul>
                        {heroApplications.map((app, index) => (
                            <li
                                key={app.id}
                                // The spoke: the whole ring, turned to the
                                // icon's starting angle.
                                className="pointer-events-none absolute inset-0"
                                style={{ transform: `rotate(${app.angle}deg)` }}
                            >
                                <div
                                    className="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2"
                                    style={{ width: pct(ICON, RX * 2) }}
                                >
                                    {/* Out along the spoke to the rim. */}
                                    <div
                                        className="eco-out"
                                        style={
                                            {
                                                '--d': `${iconDelay(index)}ms`,
                                            } as CSSProperties
                                        }
                                    >
                                        {/* Undo the spoke's angle. */}
                                        <div
                                            style={{
                                                transform: `rotate(${-app.angle}deg)`,
                                            }}
                                        >
                                            {/* Undo the ring's turn and the squash. */}
                                            <div className="eco-upright">
                                                <div
                                                    onMouseEnter={() =>
                                                        setActive(app.id)
                                                    }
                                                    onMouseLeave={() =>
                                                        setActive(null)
                                                    }
                                                    className="eco-float pointer-events-auto"
                                                    style={
                                                        {
                                                            '--f': `${-index * 0.73}s`,
                                                            '--fd': `${4.8 + (index % 3) * 0.7}s`,
                                                        } as CSSProperties
                                                    }
                                                >
                                                    <ApplicationIcon
                                                        app={app}
                                                        onFocus={() =>
                                                            setActive(app.id)
                                                        }
                                                        onBlur={() =>
                                                            setActive(null)
                                                        }
                                                    />
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            </div>

            {/* The picture, above the orbit so icons slide out from behind it. */}
            <div
                className="eco-dash absolute z-30"
                style={{
                    left: pct(C.x - D.width / 2, W),
                    top: pct(C.y - D.height / 2, H),
                    width: pct(D.width, W),
                }}
            >
                <img
                    src="/images/home/hero-devices.webp?v=20261126c"
                    srcSet="/images/home/hero-devices-800.webp?v=20261126c 800w, /images/home/hero-devices.webp?v=20261126c 1462w"
                    sizes="(min-width: 1024px) 36vw, 60vw"
                    alt="Miles Global Softwares on a laptop and a phone: a dashboard with sales, receivables, inventory and expenses, and the mobile app's Sales, Inventory, Finance, HR, Projects and Reports"
                    width={1462}
                    height={872}
                    fetchPriority="high"
                    decoding="async"
                    className="block w-full"
                />
            </div>
        </figure>
    );
}

/** One application: its icon and name, a link where the site has a page. */
function ApplicationIcon({
    app,
    onFocus,
    onBlur,
}: {
    app: HeroApplication;
    onFocus: () => void;
    onBlur: () => void;
}) {
    const body = (
        <>
            <img
                src={app.icon}
                alt=""
                width={192}
                height={192}
                // The hero's pictures, the page's largest paint: fetched
                // ahead of everything else.
                fetchPriority="high"
                // White tile: the icons' royal strokes would vanish on the royal hero.
                className="mx-auto block h-auto w-full rounded-[22%] bg-white p-[12%] drop-shadow-[0_6px_10px_rgb(0_0_0/0.25)] group-hover:scale-110 group-focus-visible:scale-110 motion-safe:transition-transform motion-safe:duration-300"
            />
            <span className="absolute top-full left-1/2 mt-[0.5cqw] block w-max -translate-x-1/2 text-center text-[clamp(0.5rem,2.6cqw,0.8125rem)] leading-tight font-semibold whitespace-nowrap text-white transition-colors group-hover:text-site-highlight group-focus-visible:text-site-highlight">
                {app.name}
            </span>
        </>
    );
    const shared =
        'group relative block rounded-[22%] outline-none focus-visible:ring-2 focus-visible:ring-site-highlight focus-visible:ring-offset-4 focus-visible:ring-offset-site-night';

    if (app.href) {
        return (
            <Link
                href={app.href}
                className={shared}
                onFocus={onFocus}
                onBlur={onBlur}
            >
                {body}
            </Link>
        );
    }

    return <div className={shared}>{body}</div>;
}
