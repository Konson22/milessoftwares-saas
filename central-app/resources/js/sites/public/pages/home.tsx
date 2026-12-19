import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    CalendarDays,
    KeyRound,
    LifeBuoy,
    MapPin,
    MonitorSmartphone,
    Users,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import BadgeCard, { badgeLabel } from '@/sites/public/components/badge-card';
import { CtaBand } from '@/sites/public/components/blocks';
import { catalogIcon } from '@/sites/public/components/catalog';
import type { CatalogEntry } from '@/sites/public/components/catalog';
import HeroEcosystem from '@/sites/public/components/hero-ecosystem';
import WhyMiles from '@/sites/public/components/why-miles';
import { demoUrl, quoteUrl } from '@/sites/public/components/offerings';
import { Accent } from '@/sites/public/components/page-hero';
import type { Product } from '@/sites/public/components/product';
import SectionHeading from '@/sites/public/components/section-heading';
import Seo, {
    organization,
    siteName,
    softwareApplication,
} from '@/sites/public/components/seo';
import {
    button,
    container,
    display,
    section,
} from '@/sites/public/components/styles';

type Props = {
    catalog: CatalogEntry[];
    /** Registry applications (sent by the server; the hero no longer draws them). */
    products: Product[];
    trialDays: number;
    canonical: string;
};

/** How a custom project runs, in three plain steps (no links). */
const customSteps: { title: string; body: string }[] = [
    {
        title: 'Scoped with you',
        body: 'We map your workflows, approvals and reports first.',
    },
    {
        title: 'Quoted up front',
        body: 'A fixed scope and price before any work starts.',
    },
    {
        title: 'Delivered and supported',
        body: 'Set up, your team trained, and support after launch.',
    },
];

/** The platform's points, in the strip under the hero. */
const heroPoints: { icon: LucideIcon; label: string }[] = [
    { icon: MapPin, label: 'A local team in Juba' },
    { icon: LifeBuoy, label: 'Set-up, training and support' },
    { icon: KeyRound, label: 'One sign-in for every app' },
    { icon: Users, label: 'For businesses, NGOs and government' },
    { icon: MonitorSmartphone, label: 'Web, desktop and phone' },
];

export default function MarketingHome({ catalog, canonical }: Props) {
    const origin = new URL(canonical).origin;
    // The ERP band: released ERPs first, then early access, then coming soon.
    const rank = { available: 0, early_access: 1, coming_soon: 2 } as const;
    const erps = catalog
        .filter((entry) => entry.category === 'erp')
        .sort((x, y) => rank[x.status] - rank[y.status]);

    return (
        <>
            <Seo
                // Brand first, then what it is, so "Miles Global Softwares" is read as ERP
                // and business software.
                title="Miles Global Softwares | ERP for Pharmacy, Retail, Finance & HR"
                description="Miles Global Softwares: ERP and business software by Miles Global Link: pharmacy, retail, restaurant and school ERPs with accounting, HR and payroll in one account."
                canonical={canonical}
                jsonLd={{
                    '@context': 'https://schema.org',
                    '@graph': [
                        organization(origin),
                        softwareApplication(origin),
                        {
                            '@type': 'WebSite',
                            '@id': `${origin}/#website`,
                            name: siteName,
                            alternateName: 'Miles ERP',
                            url: `${origin}/`,
                            publisher: { '@id': `${origin}/#organization` },
                        },
                    ],
                }}
            />

            {/*
              The dark hero: the copy and actions on the left, the laptop
              and phone on the right from `lg`. On smaller screens the image
              comes first and the copy sits centred under it.
            */}
            <section className="site-dark relative overflow-hidden bg-site-accent text-white">
                <div
                    className={`${container} grid items-center gap-8 pt-24 pb-14 sm:gap-10 sm:pt-28 lg:grid-cols-[1fr_1.2fr] lg:gap-6 lg:pt-32 lg:pb-16`}
                >
                    <div className="text-center lg:text-left">
                        <h1
                            className={`mx-auto max-w-2xl text-[2rem] lg:mx-0 leading-[1.1] sm:text-[2.75rem] xl:text-[3.25rem] ${display}`}
                        >
                            Business software,{' '}
                            <span className="text-site-highlight">
                                set up and supported in Juba
                            </span>
                        </h1>
                        <p className="mx-auto mt-5 max-w-xl text-base leading-relaxed text-site-silver sm:text-lg lg:mx-0">
                            Pharmacy, retail, restaurant and school ERPs, with
                            accounting, HR and payroll in one account. Our team
                            in Juba sets it up, trains your staff and stays on
                            for support after launch.
                        </p>
                        <div className="mt-8 flex flex-wrap items-center justify-center gap-3 lg:justify-start">
                            <a href="#products" className={button.cyan}>
                                Explore Products
                                <ArrowRight className="size-4" aria-hidden />
                            </a>
                            <Link href={demoUrl} className={button.outlineCyan}>
                                <CalendarDays className="size-4" aria-hidden />
                                Request a Demo
                            </Link>
                        </div>
                    </div>
                    <div className="order-first mx-auto w-full max-w-xl lg:order-none lg:max-w-none">
                        <HeroEcosystem />
                    </div>
                </div>
            </section>

            {/* The platform's points, in a white strip under the hero. */}
            <section
                aria-label="Platform highlights"
                className="border-b border-site-line bg-white"
            >
                <ul
                    className={`${container} grid grid-cols-2 gap-x-4 gap-y-8 py-10 sm:grid-cols-3 lg:grid-cols-5 lg:gap-0 lg:divide-x lg:divide-site-line`}
                >
                    {heroPoints.map(({ icon: Icon, label }) => (
                        <li
                            key={label}
                            className="flex flex-col items-center gap-3 px-4 text-center text-sm leading-snug font-semibold text-site-ink last:col-span-2 sm:text-base sm:last:col-span-1"
                        >
                            <span className="inline-flex size-12 items-center justify-center rounded-lg bg-site-tint text-site-accent">
                                <Icon
                                    className="size-6"
                                    strokeWidth={1.75}
                                    aria-hidden
                                />
                            </span>
                            {label}
                        </li>
                    ))}
                </ul>
            </section>

            {/* 2. Industry ERPs: every one in the catalog, released ones first. */}
            <section
                id="products"
                aria-labelledby="erp-heading"
                className="scroll-mt-24 bg-site-wash"
            >
                <div className={`${container} ${section}`}>
                    <div className="flex flex-wrap items-end justify-between gap-6">
                        <SectionHeading
                            id="erp-heading"
                            title={
                                <>
                                    A complete system{' '}
                                    <Accent>for your trade</Accent>
                                </>
                            }
                            lead="One system for each kind of organization. Finance, HR, procurement and the other single apps are on the products page."
                            align="left"
                        />
                        <Link href="/products" className={button.outline}>
                            View all products
                            <ArrowRight className="size-4" aria-hidden />
                        </Link>
                    </div>
                    <ul className="mt-12 grid gap-5 sm:grid-cols-2 lg:grid-cols-3 lg:gap-6">
                        {erps.map((erp, index) => (
                            <BadgeCard
                                key={erp.slug}
                                href={`/${erp.url}`}
                                icon={catalogIcon(erp.icon)}
                                label={badgeLabel(erp.name)}
                                title={erp.name}
                                body={erp.summary}
                                status={erp.status}
                                round={index % 2 === 1}
                            />
                        ))}
                    </ul>
                </div>
            </section>

            {/* 3. Custom software development: built for you, not a subscription */}
            <section
                id="custom"
                aria-labelledby="custom-heading"
                className="relative scroll-mt-24 overflow-hidden bg-white"
            >
                <div className={`${container} ${section}`}>
                    <div className="grid items-center gap-10 lg:grid-cols-[1fr_1.1fr] lg:gap-16">
                        <div>
                            <SectionHeading
                                id="custom-heading"
                                title={
                                    <>
                                        Your business is unique.{' '}
                                        <Accent>
                                            Your software can be too.
                                        </Accent>
                                    </>
                                }
                                lead="Beyond our ready-made products, we build software around how you work, as a quoted project."
                                align="left"
                            />
                            <div className="mt-8 flex flex-wrap gap-3">
                                <Link
                                    href={quoteUrl('Project: Custom software')}
                                    className={button.primary}
                                >
                                    Discuss Your Project
                                    <ArrowRight
                                        className="size-4"
                                        aria-hidden
                                    />
                                </Link>
                                <Link
                                    href={quoteUrl('Quote: Custom software')}
                                    className={button.outline}
                                >
                                    Request a Quotation
                                </Link>
                            </div>
                        </div>
                        {/* The project steps on a forest panel, joined by a line. */}
                        <ol className="site-dark rounded-xl bg-site-accent p-6 text-white sm:p-10">
                            {customSteps.map((step, index) => (
                                <li
                                    key={step.title}
                                    className="relative flex gap-5 pb-8 last:pb-0"
                                >
                                    {index < customSteps.length - 1 && (
                                        <span
                                            aria-hidden
                                            className="absolute top-12 bottom-0 left-6 w-0.5 bg-site-navy"
                                        />
                                    )}
                                    <span
                                        aria-hidden
                                        className="grid size-12 shrink-0 place-items-center rounded-lg bg-site-navy text-lg font-bold text-site-highlight tabular-nums"
                                    >
                                        {String(index + 1).padStart(2, '0')}
                                    </span>
                                    <div className="pt-1.5">
                                        <h3 className="text-lg font-semibold">
                                            {step.title}
                                        </h3>
                                        <p className="mt-1 leading-relaxed text-site-silver">
                                            {step.body}
                                        </p>
                                    </div>
                                </li>
                            ))}
                        </ol>
                    </div>
                </div>
            </section>

            {/* 4. Why Miles Global Softwares */}
            <WhyMiles />

            {/* 5. Final call to action */}
            <CtaBand
                id="cta-heading"
                title={
                    <>
                        Talk to our team <Accent>in Juba.</Accent>
                    </>
                }
                body="Tell us how your business works. We show you the product that fits, then set it up and train your staff."
            >
                <Link href="/start" className={button.light}>
                    Get Started
                    <ArrowRight className="size-4" aria-hidden />
                </Link>
                <Link href={demoUrl} className={button.outlineDark}>
                    Request a Demo
                </Link>
            </CtaBand>
        </>
    );
}
