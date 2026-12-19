import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    Check,
    FileText,
    Layers,
    LifeBuoy,
    MonitorSmartphone,
} from 'lucide-react';
import {
    CtaBand,
    StepBand,
    cardSurface,
} from '@/sites/public/components/blocks';
import { quoteUrl, services } from '@/sites/public/components/offerings';
import { Accent, BrandHero } from '@/sites/public/components/page-hero';
import SectionHeading from '@/sites/public/components/section-heading';
import Seo, { organization } from '@/sites/public/components/seo';
import { socialLinks } from '@/sites/public/components/social';
import { button, display } from '@/sites/public/components/styles';

type Props = {
    trialDays: number;
    canonical: string;
};

/** What every custom project comes with, beside the hero. */
const heroFacts = [
    {
        icon: FileText,
        title: 'Quoted up front',
        body: 'A written scope, timeline and price first.',
    },
    {
        icon: MonitorSmartphone,
        title: 'Any screen',
        body: 'Web, Windows, Android and iOS.',
    },
    {
        icon: Layers,
        title: 'Proven modules',
        body: 'Built on the platform our own ERPs run on.',
    },
    {
        icon: LifeBuoy,
        title: 'Supported after launch',
        body: 'Training, and maintenance as agreed.',
    },
];

const steps = [
    {
        title: 'Requirements',
        body: 'Tell us what you need, by the contact form or WhatsApp. We assess your requirements first.',
    },
    {
        title: 'Quotation and plan',
        body: 'You get a written scope, timeline and quotation before any work starts.',
    },
    {
        title: 'Build and review',
        body: 'We build in short steps and show you each one, so there are no surprises.',
    },
    {
        title: 'Launch and support',
        body: 'We deploy it, train your team and provide the maintenance you agree with us.',
    },
];

/** Changing a Miles Global Softwares product versus building something new. */
const choices = [
    {
        title: 'Customize a Miles Global Softwares product',
        body: 'You run one of our ready-made ERPs, adapted to you: fields, documents, reports, print layouts and approval steps.',
        points: [
            'Product licence: subscription, or one-time where offered',
            'Plus a setup or customization charge',
            'The product keeps receiving its updates',
        ],
        href: quoteUrl('Quote: ERP customization'),
        cta: 'Request a quotation',
    },
    {
        title: 'Commission a new system',
        body: 'We build software that does not exist yet, for your requirements: an ERP, an application or an integration.',
        points: [
            'Requirements assessment first',
            'Project quotation with scope and timeline',
            'Optional maintenance agreement',
        ],
        href: quoteUrl('Project: Custom software'),
        cta: 'Discuss your project',
    },
];

/**
 * Custom development: new systems built for one customer, and changes to a
 * Miles Global Softwares product. The ready-made products are in the catalog.
 */
export default function Services({ canonical }: Props) {
    const origin = new URL(canonical).origin;
    const whatsapp = socialLinks.find((link) => link.name === 'WhatsApp');

    return (
        <>
            <Seo
                title="Custom ERP, web, desktop and mobile apps"
                description="Custom software development: ERP systems, web, desktop and mobile applications, system integration and ERP customization. Request a quotation."
                canonical={canonical}
                jsonLd={{
                    '@context': 'https://schema.org',
                    '@graph': services.map((service) => ({
                        '@type': 'Service',
                        name: service.title,
                        description: service.body,
                        url: `${canonical}#${service.id}`,
                        provider: organization(origin),
                    })),
                }}
            />

            <BrandHero
                dark
                title={
                    <>
                        Custom software{' '}
                        <Accent>built around your business</Accent>
                    </>
                }
                asideClassName=""
                aside={
                    <ul className="grid gap-4 rounded-xl bg-white p-5 shadow-xs ring-1 ring-site-line sm:grid-cols-2 sm:p-6">
                        {heroFacts.map(({ icon: Icon, title, body }) => (
                            <li key={title} className="flex items-start gap-3">
                                <span className="inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-site-tint text-site-accent">
                                    <Icon className="size-5" aria-hidden />
                                </span>
                                <span>
                                    <span className="block text-sm font-semibold text-site-ink">
                                        {title}
                                    </span>
                                    <span className="mt-0.5 block text-sm leading-snug text-site-muted">
                                        {body}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>
                }
            >
                <Link
                    href={quoteUrl('Project: Custom software')}
                    className={button.primary}
                >
                    Discuss your project
                    <ArrowRight className="size-4" aria-hidden />
                </Link>
                <Link
                    href={quoteUrl('Quote: Custom software')}
                    className={button.outlineDark}
                >
                    Request a quotation
                </Link>
            </BrandHero>

            <section
                id="what-we-build"
                aria-labelledby="build-heading"
                className="scroll-mt-24 bg-white"
            >
                <div className="mx-auto max-w-7xl px-4 py-16 sm:px-6 sm:py-24 lg:px-8">
                    <SectionHeading
                        id="build-heading"
                        title={
                            <>
                                What we <Accent>build for you</Accent>
                            </>
                        }
                        lead="Six kinds of work, each scoped and quoted on its own or together as one project."
                        align="left"
                    />
                    <ul className="mt-12 grid gap-5 md:grid-cols-2 lg:grid-cols-6">
                        {services.map((service, i) => {
                            const Icon = service.icon;
                            const featured = i === 0;
                            const span = featured
                                ? 'md:col-span-2 lg:col-span-6 lg:grid lg:grid-cols-2 lg:gap-x-16'
                                : i < 3
                                  ? 'lg:col-span-3'
                                  : 'lg:col-span-2';

                            return (
                                <li
                                    key={service.id}
                                    id={service.id}
                                    className={`group flex scroll-mt-28 flex-col rounded-xl bg-white p-6 ring-1 ring-site-line transition-colors duration-200 target:ring-2 target:ring-site-accent hover:ring-site-accent sm:p-7 ${featured ? 'lg:p-10' : ''} ${span}`}
                                >
                                    <div>
                                        <span
                                            className={`inline-flex items-center justify-center rounded-2xl bg-site-accent text-site-highlight ${featured ? 'size-14' : 'size-12'}`}
                                        >
                                            <Icon
                                                className={
                                                    featured
                                                        ? 'size-7'
                                                        : 'size-6'
                                                }
                                                aria-hidden
                                            />
                                        </span>
                                        <h2
                                            className={`mt-6 ${featured ? 'text-3xl' : 'text-xl'} ${display}`}
                                        >
                                            {service.title}
                                        </h2>
                                        <p
                                            className={`mt-2 leading-relaxed text-site-muted ${featured ? 'text-base' : 'text-sm'}`}
                                        >
                                            {service.body}
                                        </p>
                                    </div>
                                    <div className="flex flex-1 flex-col">
                                        <ul
                                            className={`mt-5 flex-1 space-y-2.5 border-t border-site-line pt-5 ${featured ? 'lg:mt-0 lg:border-t-0 lg:border-l lg:pt-0 lg:pl-16' : ''}`}
                                        >
                                            {service.points.map((point) => (
                                                <li
                                                    key={point}
                                                    className="flex items-start gap-2.5 text-sm font-medium text-site-ink"
                                                >
                                                    <Check
                                                        className="mt-0.5 size-4 shrink-0 text-site-accent-ink"
                                                        strokeWidth={2}
                                                        aria-hidden
                                                    />
                                                    {point}
                                                </li>
                                            ))}
                                        </ul>
                                        <Link
                                            href={service.href}
                                            className={`mt-6 inline-flex items-center gap-2 self-start text-sm font-semibold text-site-accent-ink hover:underline ${featured ? 'lg:pl-16' : ''}`}
                                        >
                                            {service.cta}
                                            <span className="sr-only">
                                                : {service.title}
                                            </span>
                                            <ArrowRight
                                                className="size-4 transition-transform group-hover:translate-x-1"
                                                aria-hidden
                                            />
                                        </Link>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            </section>

            <section
                id="customize-or-build"
                aria-labelledby="choice-heading"
                className="scroll-mt-24 border-t border-site-line bg-white"
            >
                <div className="mx-auto max-w-7xl px-4 py-16 sm:px-6 sm:py-24 lg:px-8">
                    <SectionHeading
                        id="choice-heading"
                        title={
                            <>
                                Customize a product, or{' '}
                                <Accent>commission a new system</Accent>
                            </>
                        }
                        lead="Two different kinds of work, priced differently."
                        align="left"
                    />
                    <div className="mt-12 grid gap-6 md:grid-cols-2">
                        {choices.map((option, i) => (
                            <div
                                key={option.title}
                                className={`${cardSurface} flex flex-col overflow-hidden`}
                            >
                                <div className="site-dark bg-site-accent px-7 py-7 sm:px-9">
                                    <h3 className={`text-2xl ${display}`}>
                                        {option.title}
                                    </h3>
                                </div>
                                <div className="flex flex-1 flex-col p-7 sm:p-9">
                                    <p className="leading-relaxed text-site-muted">
                                        {option.body}
                                    </p>
                                    <ul className="mt-5 flex-1 space-y-3 text-sm font-medium text-site-ink">
                                        {option.points.map((point) => (
                                            <li
                                                key={point}
                                                className="flex items-start gap-2.5"
                                            >
                                                <Check
                                                    className="mt-0.5 size-4 shrink-0 text-site-accent-ink"
                                                    strokeWidth={2}
                                                    aria-hidden
                                                />
                                                {point}
                                            </li>
                                        ))}
                                    </ul>
                                    <Link
                                        href={option.href}
                                        className={`mt-8 self-start ${i === 0 ? button.outline : button.primary}`}
                                    >
                                        {option.cta}
                                        <ArrowRight
                                            className="size-4"
                                            aria-hidden
                                        />
                                    </Link>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </section>

            <StepBand
                id="process"
                className="border-t border-site-line bg-white!"
                title={
                    <>
                        How we <Accent>work with you</Accent>
                    </>
                }
                lead="The same four steps for an application, an integration or a custom ERP."
                steps={steps}
            />

            <div className="bg-white pt-16 sm:pt-24">
                <CtaBand
                    id="services-cta-heading"
                    title={
                        <>
                            Have a project in mind? <Accent>Let's talk.</Accent>
                        </>
                    }
                    body="Tell us what you need and we reply within one working day with the next steps towards your quotation."
                >
                    <Link
                        href={quoteUrl('Project: Custom software')}
                        className={button.light}
                    >
                        Discuss your project
                        <ArrowRight className="size-4" aria-hidden />
                    </Link>
                    <Link
                        href={quoteUrl('Quote: Custom software')}
                        className={button.outlineDark}
                    >
                        Request a quotation
                    </Link>
                    {whatsapp && (
                        <a
                            href={whatsapp.href}
                            target="_blank"
                            rel="noopener noreferrer"
                            className={button.outlineDark}
                        >
                            Chat on WhatsApp
                        </a>
                    )}
                </CtaBand>
            </div>
        </>
    );
}
