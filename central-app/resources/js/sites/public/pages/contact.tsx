import { Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    Clock,
    Code2,
    ExternalLink,
    Handshake,
    LifeBuoy,
    Mail,
    MapPin,
    MessageCircle,
    Send,
    ShoppingBag,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import FaqList, { contactFaq } from '@/sites/public/components/faq';
import LeadForm, { Field } from '@/sites/public/components/lead-form';
import { Accent } from '@/sites/public/components/page-hero';
import Seo from '@/sites/public/components/seo';
import {
    businessAddress,
    businessAddressLine,
    SocialIcon,
    socialLinks,
    supportEmail,
    whatsappNumber,
} from '@/sites/public/components/social';
import {
    button,
    container,
    display,
    type,
} from '@/sites/public/components/styles';

type Props = {
    formToken: string;
    /** Filled in from ?subject=, e.g. by a waitlist button. */
    subject?: string | null;
    canonical: string;
};

const whatsapp = socialLinks.find((link) => link.name === 'WhatsApp');

/** The office on Google Maps (a link, so the page loads nothing from Google). */
const mapsUrl = `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(businessAddressLine)}`;

/**
 * What a message can be about: a chip fills in the form's Subject, which
 * the visitor can still edit. "Something else" clears it.
 */
const topics: { icon: LucideIcon; label: string; subject: string }[] = [
    {
        icon: ShoppingBag,
        label: 'Sales & pricing',
        subject: 'Sales and pricing',
    },
    { icon: LifeBuoy, label: 'Support', subject: 'Support' },
    { icon: Handshake, label: 'Partnership', subject: 'Partnership' },
    {
        icon: Code2,
        label: 'Custom software',
        subject: 'Project: Custom software',
    },
    { icon: MessageCircle, label: 'Something else', subject: '' },
];

/**
 * A drawn street map beside the office details: navy blocks, roads, a cyan
 * dashed route and the green pin. Decorative only; the link opens the real
 * map.
 */
function OfficeMap() {
    return (
        <svg
            aria-hidden
            viewBox="0 0 400 260"
            className="h-full w-full"
            preserveAspectRatio="xMidYMid slice"
        >
            <rect width="400" height="260" className="fill-site-navy" />
            {[
                [20, 20, 70, 60],
                [120, 20, 130, 60],
                [280, 20, 100, 60],
                [20, 110, 70, 125],
                [120, 110, 130, 45],
                [280, 110, 100, 125],
                [120, 190, 130, 45],
            ].map(([x, y, w, h]) => (
                <rect
                    key={`${x}-${y}`}
                    x={x}
                    y={y}
                    width={w}
                    height={h}
                    rx="6"
                    className="fill-site-navy-light"
                />
            ))}
            <path
                d="M0 95 H400 M105 0 V260 M265 0 V260 M105 172 H265"
                fill="none"
                strokeWidth="6"
                strokeLinecap="round"
                className="stroke-site-navy-line"
            />
            <path
                d="M0 95 H185 V150"
                fill="none"
                strokeWidth="2.5"
                strokeDasharray="7 7"
                strokeLinecap="round"
                className="stroke-site-highlight"
            />
            <path
                d="M185 104c-14 0-25 11-25 25 0 19 25 43 25 43s25-24 25-43c0-14-11-25-25-25z"
                className="fill-site-lime"
            />
            <circle cx="185" cy="129" r="9" className="fill-site-navy" />
        </svg>
    );
}

/**
 * One way to reach us, as a slim flat tile in the navy hero: a cyan icon on
 * a lighter navy square, what it is, and the address or number (a link, or
 * plain text) in white. Solid colours and a hairline, no shadow.
 */
function ReachTile({
    icon: Icon,
    title,
    children,
}: {
    icon: LucideIcon;
    title: string;
    children: ReactNode;
}) {
    return (
        <li className="flex items-center gap-3 rounded-xl bg-site-navy-light px-4 py-3 ring-1 ring-site-navy-line">
            <span className="inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-site-navy text-site-highlight ring-1 ring-site-navy-line">
                <Icon className="size-5" aria-hidden />
            </span>
            <span className="min-w-0">
                <span className="block text-xs text-slate-300">{title}</span>
                <span className="block truncate text-sm font-semibold text-white">
                    {children}
                </span>
            </span>
        </li>
    );
}

/**
 * The contact page, flat (no shadows): a compact navy hero (the title, a
 * line and a row of three slim tiles for email, WhatsApp and the office);
 * the message form (with topic chips that fill in
 * the Subject) beside a navy panel (reply time and the free trial) and the
 * social links; the office with a drawn map; and common questions.
 */
export default function Contact({ formToken, subject, canonical }: Props) {
    const { trialDays } = usePage<{ trialDays: number }>().props;
    // The Subject the form starts with: from ?subject= or a chosen topic
    // (none chosen until a chip is clicked).
    const [topic, setTopic] = useState<string | null>(subject ?? null);
    const link = 'underline-offset-4 hover:text-site-highlight hover:underline';

    return (
        <>
            <Seo
                title="Contact us"
                description="Contact Miles Global Softwares about ERP, accounting, HR or custom software: pricing, free trials, partnerships and support. Send us a message or chat on WhatsApp."
                canonical={canonical}
            />

            <section className="site-dark bg-site-navy text-slate-200">
                <div className={`${container} pt-24 pb-8 sm:pt-28 sm:pb-10`}>
                    <div className="flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
                        <div>
                            <h1
                                className={`text-[2rem] leading-tight sm:text-[2.5rem] ${display}`}
                            >
                                Get in <Accent>touch</Accent>
                            </h1>
                            <p className="mt-2 max-w-xl text-base text-pretty text-slate-200">
                                Questions about a product, pricing or a
                                partnership? We reply within one working day.
                            </p>
                        </div>
                        <a
                            href="#message-heading"
                            className={`self-start lg:self-auto ${button.light}`}
                        >
                            Send a message
                            <ArrowRight className="size-4" aria-hidden />
                        </a>
                    </div>
                    <ul
                        aria-label="Ways to reach us"
                        className="mt-6 grid gap-3 sm:grid-cols-3"
                    >
                        <ReachTile icon={Mail} title="Email us">
                            <a href={`mailto:${supportEmail}`} className={link}>
                                {supportEmail}
                            </a>
                        </ReachTile>
                        <ReachTile icon={Send} title="Chat on WhatsApp">
                            <a
                                href={whatsapp?.href}
                                target="_blank"
                                rel="noopener noreferrer"
                                className={link}
                            >
                                {whatsappNumber}
                                <span className="sr-only">
                                    {' '}
                                    (opens in a new tab)
                                </span>
                            </a>
                        </ReachTile>
                        <ReachTile icon={MapPin} title="Visit us">
                            <a href="#office-heading" className={link}>
                                {businessAddress.locality},{' '}
                                {businessAddress.country}
                            </a>
                        </ReachTile>
                    </ul>
                </div>
            </section>

            <section
                aria-labelledby="message-heading"
                className={`${container} grid gap-6 py-12 sm:py-16 lg:grid-cols-[1fr_22rem] lg:gap-8`}
            >
                <div className="rounded-2xl border border-site-line bg-white p-6 sm:p-10">
                    <h2
                        id="message-heading"
                        className={`scroll-mt-28 ${type.section} ${display}`}
                    >
                        Send us a message
                    </h2>
                    <p className="mt-2 text-site-muted">
                        Tell us what you need and we will get back to you.
                        Fields marked * are required.
                    </p>
                    <fieldset className="mt-8">
                        <legend className="text-sm font-medium text-site-ink">
                            What is it about?
                        </legend>
                        <div className="mt-3 flex flex-wrap gap-2">
                            {topics.map(
                                ({ icon: Icon, label, subject: value }) => (
                                    <button
                                        key={label}
                                        type="button"
                                        aria-pressed={topic === value}
                                        onClick={() => setTopic(value)}
                                        className="inline-flex h-10 items-center gap-2 rounded-full border border-site-line bg-white px-4 text-sm font-semibold text-site-ink transition-colors hover:border-site-accent hover:text-site-accent aria-pressed:border-site-navy aria-pressed:bg-site-navy aria-pressed:text-white"
                                    >
                                        <Icon className="size-4" aria-hidden />
                                        {label}
                                    </button>
                                ),
                            )}
                        </div>
                    </fieldset>
                    <div className="mt-6">
                        <LeadForm
                            action="/contact"
                            formToken={formToken}
                            submitLabel="Send message"
                        >
                            {(errors) => (
                                <Field
                                    // A new topic refills the field.
                                    key={topic ?? ''}
                                    name="subject"
                                    label="Subject"
                                    defaultValue={topic || undefined}
                                    error={errors.subject}
                                />
                            )}
                        </LeadForm>
                    </div>
                </div>

                <aside className="flex flex-col gap-6">
                    <div className="site-dark rounded-2xl bg-site-navy p-6 text-slate-200 sm:p-8">
                        <span className="inline-flex size-12 items-center justify-center rounded-xl bg-site-navy-light text-site-highlight ring-1 ring-site-navy-line">
                            <Clock className="size-5" aria-hidden />
                        </span>
                        <p className="mt-5 text-xl font-semibold text-white">
                            A reply within one working day
                        </p>
                        <p className="mt-2 text-sm leading-relaxed">
                            Every message reaches our team. Rather try it
                            yourself? Every application starts with a free
                            trial.
                        </p>
                        <Link
                            href="/start"
                            className={`mt-6 w-full ${button.light}`}
                        >
                            Start free trial
                            <ArrowRight className="size-4" aria-hidden />
                        </Link>
                    </div>

                    <div className="rounded-2xl border border-site-line bg-site-wash p-6 sm:p-8">
                        <p className="text-lg font-semibold text-site-ink">
                            Follow us
                        </p>
                        <p className="mt-1 text-sm text-site-muted">
                            Find us on WhatsApp and Facebook.
                        </p>
                        <div className="mt-4 flex gap-3">
                            {socialLinks.map((social) => (
                                <SocialIcon
                                    key={social.name}
                                    link={social}
                                    className="bg-site-navy text-white hover:bg-site-accent"
                                />
                            ))}
                        </div>
                    </div>
                </aside>
            </section>

            <section
                aria-labelledby="office-heading"
                className={`${container} pb-12 sm:pb-16`}
            >
                <div className="grid overflow-hidden rounded-2xl border border-site-line bg-white lg:grid-cols-2">
                    <div className="p-6 sm:p-10">
                        <span className="inline-flex size-12 items-center justify-center rounded-xl bg-site-tint text-site-accent">
                            <MapPin className="size-5" aria-hidden />
                        </span>
                        <h2
                            id="office-heading"
                            className={`mt-5 scroll-mt-28 ${type.section} ${display}`}
                        >
                            Our office in {businessAddress.locality}
                        </h2>
                        <address className="mt-4 text-base leading-relaxed text-site-body not-italic">
                            {businessAddress.street}
                            <br />
                            {businessAddress.locality},{' '}
                            {businessAddress.country}
                        </address>
                        <p className="mt-3 text-sm text-site-muted">
                            Coming over? Message us on WhatsApp first so the
                            right person is in.
                        </p>
                        <div className="mt-6 flex flex-wrap gap-3">
                            <a
                                href={mapsUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className={button.primary}
                            >
                                Open in Google Maps
                                <ExternalLink className="size-4" aria-hidden />
                                <span className="sr-only">
                                    {' '}
                                    (opens in a new tab)
                                </span>
                            </a>
                            <a
                                href={whatsapp?.href}
                                target="_blank"
                                rel="noopener noreferrer"
                                className={button.outline}
                            >
                                WhatsApp {whatsappNumber}
                                <span className="sr-only">
                                    {' '}
                                    (opens in a new tab)
                                </span>
                            </a>
                        </div>
                    </div>
                    <div className="min-h-56 lg:min-h-full">
                        <OfficeMap />
                    </div>
                </div>
            </section>

            <section
                aria-labelledby="contact-faq-heading"
                className="border-t border-site-line bg-site-wash"
            >
                <div
                    className={`${container} grid gap-8 py-12 sm:py-16 lg:grid-cols-[20rem_1fr] lg:gap-12`}
                >
                    <div>
                        <h2
                            id="contact-faq-heading"
                            className={`${type.section} ${display}`}
                        >
                            Before you <Accent>write</Accent>
                        </h2>
                        <p className="mt-3 text-site-muted">
                            Common questions about replies, demos, support and
                            partnerships.
                        </p>
                    </div>
                    <FaqList items={contactFaq(trialDays)} />
                </div>
            </section>
        </>
    );
}
