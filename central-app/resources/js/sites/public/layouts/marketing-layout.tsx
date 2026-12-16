import { Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    ChevronDown,
    ChevronRight,
    Code2,
    Download,
    House,
    Info,
    KeyRound,
    LayoutGrid,
    Layers,
    Mail,
    MapPin,
    Menu,
    MessageSquare,
    Phone,
    Tag,
    UserRound,
    X,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { PropsWithChildren } from 'react';
import { milesProducts } from '@/sites/public/components/content';
import Analytics from '@/sites/public/components/analytics';
import MetaPixel from '@/sites/public/components/meta-pixel';
import { demoUrl } from '@/sites/public/components/offerings';
import {
    businessAddress,
    businessAddressLine,
    facebookUrl,
    SocialIcon,
    socialLinks,
    supportEmail,
    whatsappNumber,
} from '@/sites/public/components/social';
import { container } from '@/sites/public/components/styles';
import { login, register } from '@/routes';

type MenuItem = {
    title: string;
    body?: string;
    href: string;
    icon: LucideIcon;
};

/**
 * A link, or a menu of links. `section` lists the paths under which a link
 * stays highlighted (a product's own page under Products).
 */
type NavEntry =
    | { title: string; href: string; icon: LucideIcon; section?: string[] }
    | { title: string; id: string; items: MenuItem[] };

const nav: NavEntry[] = [
    { title: 'Home', href: '/', icon: House },
    {
        title: 'Products',
        href: '/products',
        icon: LayoutGrid,
        section: ['/products', '/erp', '/apps'],
    },
    {
        title: 'Solutions',
        id: 'solutions',
        items: [
            {
                title: 'Miles Workspace',
                body: 'One account, team and permissions for every application.',
                href: '/platform',
                icon: Layers,
            },
            {
                title: 'Custom Software',
                body: 'Software built or adapted around how you work.',
                href: '/services',
                icon: Code2,
            },
        ],
    },
    { title: 'Pricing', href: '/pricing', icon: Tag },
    {
        title: 'Resources',
        id: 'resources',
        items: [
            {
                title: 'Downloads',
                body: 'Windows and Android apps, with setup help.',
                href: '/downloads',
                icon: Download,
            },
            {
                title: 'Activate a licence',
                body: 'Get the activation code for an offline install.',
                href: '/activate',
                icon: KeyRound,
            },
        ],
    },
    { title: 'About Us', href: '/about', icon: Info },
    { title: 'Contact', href: '/contact', icon: MessageSquare },
];

/** A menu link without its fragment, for the current-page check. */
function pageOf(href: string): string {
    return href.split('#')[0];
}

/**
 * Where a header link stands for the current path: "page" on its own page,
 * "true" under its section (a product page under Products), else none.
 */
function currentOf(
    entry: { href: string; section?: string[] },
    path: string,
): 'page' | 'true' | undefined {
    if (entry.href === path) {
        return 'page';
    }

    return entry.section?.some((prefix) => path.startsWith(`${prefix}/`))
        ? 'true'
        : undefined;
}

/** The logo; `light` has white lettering, for dark bands. */
function Brand({ light = false }: { light?: boolean }) {
    return (
        <Link
            href="/"
            aria-label="Miles Global Softwares home"
            className="flex shrink-0 items-center"
        >
            <img
                src={
                    light
                        ? '/images/logo-site-light.webp?v=20261216'
                        : '/images/logo-site.webp?v=20261216'
                }
                alt="Miles Global Softwares"
                width={528}
                height={160}
                className={`h-11 w-auto sm:h-14 xl:h-[4.25rem] ${light ? '' : 'lg:max-xl:hidden'}`}
            />
            {/* Between lg and xl the full nav leaves no room for the wordmark. */}
            {!light && (
                <img
                    src="/images/logo-icon.png?v=20261216"
                    alt=""
                    width={256}
                    height={256}
                    className="hidden size-14 lg:max-xl:block"
                />
            )}
        </Link>
    );
}

/**
 * The header's sign-in link: a soft pill with a user icon, quieter than
 * Get Started. `full` stretches it across its cell (the phone menu).
 */
function LoginButton({ full = false }: { full?: boolean }) {
    return (
        <a
            href={login.url()}
            className={`inline-flex h-11 items-center justify-center gap-2 rounded-full bg-site-wash px-5 text-sm font-semibold text-site-ink ring-1 ring-site-line transition-colors hover:bg-site-tint hover:text-site-accent hover:ring-site-tint-strong ${full ? 'w-full' : ''}`}
        >
            <UserRound className="size-4" aria-hidden />
            Login
        </a>
    );
}

/**
 * The header's main action: a blue pill with a white arrow badge that
 * slides on hover. `full` stretches it across its cell (the phone menu).
 */
function StartButton({
    full = false,
    onClick,
}: {
    full?: boolean;
    onClick?: () => void;
}) {
    return (
        <Link
            href="/start"
            onClick={onClick}
            className={`group inline-flex h-11 items-center justify-center gap-2.5 rounded-full bg-site-accent py-1 pr-1.5 pl-5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-site-accent-hover ${full ? 'w-full' : ''}`}
        >
            Get Started
            <span className="inline-flex size-8 items-center justify-center rounded-full bg-white text-site-accent motion-safe:transition-transform group-hover:translate-x-0.5">
                <ArrowRight className="size-4" aria-hidden />
            </span>
        </Link>
    );
}

/** The current page, for aria-current and the highlighted nav item. */
function useCurrentPath(): string {
    const { url } = usePage();

    return url.split('?')[0];
}

/**
 * A menu in the header: a disclosure button over its links. Closes on
 * Escape, on a click elsewhere and when a link is followed.
 */
function NavMenu({
    title,
    id,
    items,
    path,
}: {
    title: string;
    id: string;
    items: MenuItem[];
    path: string;
}) {
    const [open, setOpen] = useState(false);
    const ref = useRef<HTMLLIElement>(null);
    const current = items.some(
        (item) =>
            path === pageOf(item.href) ||
            path.startsWith(`${pageOf(item.href)}/`),
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };
        const onPointerDown = (event: PointerEvent) => {
            if (!ref.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        };

        window.addEventListener('keydown', onKeyDown);
        window.addEventListener('pointerdown', onPointerDown);

        return () => {
            window.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('pointerdown', onPointerDown);
        };
    }, [open]);

    return (
        <li ref={ref} className="relative">
            <button
                type="button"
                aria-expanded={open}
                aria-controls={`${id}-menu`}
                onClick={() => setOpen((value) => !value)}
                className={`inline-flex items-center gap-1 px-2.5 py-2 transition-colors hover:text-site-accent xl:px-3 ${current ? 'font-semibold text-site-accent' : ''}`}
            >
                {title}
                <ChevronDown
                    className={`size-4 transition-transform ${open ? 'rotate-180' : ''}`}
                    aria-hidden
                />
            </button>
            <div
                id={`${id}-menu`}
                hidden={!open}
                className="absolute top-full left-1/2 mt-3 max-h-[calc(100svh-6rem)] w-80 -translate-x-1/2 overflow-y-auto rounded-xl border border-site-line bg-white p-2 text-site-ink shadow-lg"
            >
                <ul>
                    {items.map(({ icon: Icon, ...item }) => (
                        <li key={item.href}>
                            <Link
                                href={item.href}
                                onClick={() => setOpen(false)}
                                aria-current={
                                    path === item.href ? 'page' : undefined
                                }
                                className={`flex gap-3 rounded-xl whitespace-normal transition-colors hover:bg-slate-50 aria-[current=page]:bg-site-tint ${item.body ? 'items-start p-3' : 'items-center px-3 py-2'}`}
                            >
                                <span className="inline-flex size-9 shrink-0 items-center justify-center rounded-lg bg-site-tint text-site-accent">
                                    <Icon className="size-4" aria-hidden />
                                </span>
                                <span>
                                    <span className="block font-semibold">
                                        {item.title}
                                    </span>
                                    {item.body && (
                                        <span className="block text-sm font-normal text-slate-600">
                                            {item.body}
                                        </span>
                                    )}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            </div>
        </li>
    );
}

/**
 * The navy strip above the main nav: support's email, the WhatsApp number
 * and the office's city on the left, the social links on the right. It
 * folds away once the page is scrolled (`folded`), so the sticky header
 * stays slim. Phones show the email and the icons only.
 */
function ContactStrip({ folded }: { folded: boolean }) {
    const whatsapp = socialLinks.find((link) => link.name === 'WhatsApp');

    return (
        <div
            className={`site-dark overflow-hidden bg-site-accent text-xs text-white transition-[height] duration-300 sm:text-[13px] ${folded ? 'h-0' : 'h-9'}`}
            inert={folded}
        >
            <div
                className={`${container} flex h-9 items-center justify-between gap-4`}
            >
                <ul className="flex min-w-0 items-center gap-x-5">
                    <li className="min-w-0">
                        <a
                            href={`mailto:${supportEmail}`}
                            className="flex items-center gap-1.5 truncate hover:text-white hover:underline"
                        >
                            <Mail
                                className="size-3.5 shrink-0 text-site-highlight"
                                aria-hidden
                            />
                            {supportEmail}
                        </a>
                    </li>
                    {whatsapp && (
                        <li className="hidden sm:block">
                            <a
                                href={whatsapp.href}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="flex items-center gap-1.5 hover:text-white hover:underline"
                            >
                                <Phone
                                    className="size-3.5 shrink-0 text-site-highlight"
                                    aria-hidden
                                />
                                {whatsappNumber}
                                <span className="sr-only">
                                    {' '}
                                    on WhatsApp (opens in a new tab)
                                </span>
                            </a>
                        </li>
                    )}
                    <li className="hidden items-center gap-1.5 md:flex">
                        <MapPin
                            className="size-3.5 shrink-0 text-site-highlight"
                            aria-hidden
                        />
                        {businessAddress.locality}, {businessAddress.country}
                    </li>
                </ul>
                <div className="flex shrink-0 items-center gap-2">
                    <span className="hidden text-white sm:inline">
                        Follow us
                    </span>
                    {socialLinks.map((link) => (
                        <SocialIcon
                            key={link.name}
                            link={link}
                            small
                            className="text-white hover:bg-site-navy hover:text-site-highlight"
                        />
                    ))}
                </div>
            </div>
        </div>
    );
}

export default function MarketingLayout({ children }: PropsWithChildren) {
    const { trialDays } = usePage<{ trialDays: number }>().props;
    const [menuOpen, setMenuOpen] = useState(false);
    const [scrolled, setScrolled] = useState(false);
    const path = useCurrentPath();

    const menuButton = useRef<HTMLButtonElement>(null);
    // Stable, so the menu's Escape listener is not re-added every render;
    // focus goes back to the button that opened it.
    const closeMenu = useCallback(() => {
        setMenuOpen(false);
        menuButton.current?.focus();
    }, []);

    // Scrolled past the first 24px: the marker at the top of the page has
    // left the viewport. An observer, not window.scrollY, so nothing reads
    // layout on the main thread (Lighthouse: forced reflow).
    const topMarker = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const marker = topMarker.current;

        if (!marker || !('IntersectionObserver' in window)) {
            return;
        }

        const observer = new IntersectionObserver(([entry]) =>
            setScrolled(!entry.isIntersecting),
        );
        observer.observe(marker);

        return () => observer.disconnect();
    }, []);

    return (
        <div className="site-public relative flex min-h-screen flex-col overflow-x-clip bg-white font-public text-site-body antialiased">
            <div
                ref={topMarker}
                aria-hidden
                className="pointer-events-none absolute top-0 left-0 h-6 w-px"
            />
            <Analytics />
            <MetaPixel />
            <a
                href="#main"
                className="sr-only focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:z-50 focus:rounded focus:bg-white focus:px-3 focus:py-2"
            >
                Skip to content
            </a>
            <header
                className={`fixed inset-x-0 top-0 z-40 border-b bg-white transition-[border-color,box-shadow] duration-300 ${scrolled ? 'border-site-line shadow-sm' : 'border-transparent'}`}
            >
                <ContactStrip folded={scrolled} />
                <nav
                    aria-label="Main"
                    className={`${container} flex h-[4.5rem] items-center gap-4 xl:gap-6`}
                >
                    <Brand />
                    <ul
                        className={`mx-auto hidden items-center text-sm font-medium whitespace-nowrap text-site-ink lg:flex xl:gap-1 xl:text-[15px]`}
                    >
                        {nav.map((item) =>
                            'items' in item ? (
                                <NavMenu
                                    key={item.id}
                                    title={item.title}
                                    id={item.id}
                                    items={item.items}
                                    path={path}
                                />
                            ) : (
                                <li key={item.href}>
                                    <Link
                                        href={item.href}
                                        aria-current={currentOf(item, path)}
                                        className={`relative block px-2.5 py-2 transition-colors after:absolute after:inset-x-2.5 after:-bottom-[1.4rem] after:h-0.5 after:scale-x-0 after:bg-site-accent after:transition-transform hover:text-site-accent aria-[current=page]:font-semibold aria-[current=page]:text-site-accent aria-[current=page]:after:scale-x-100 aria-[current=true]:font-semibold aria-[current=true]:text-site-accent aria-[current=true]:after:scale-x-100 xl:px-3 xl:after:inset-x-3`}
                                    >
                                        {item.title}
                                    </Link>
                                </li>
                            ),
                        )}
                    </ul>
                    <div className="ml-auto hidden items-center gap-2 whitespace-nowrap lg:ml-0 lg:flex">
                        <LoginButton />
                        <StartButton />
                    </div>
                    <button
                        ref={menuButton}
                        type="button"
                        className="ml-auto inline-flex size-11 shrink-0 items-center justify-center rounded-xl bg-site-accent text-white hover:bg-site-navy lg:hidden"
                        aria-expanded={menuOpen}
                        aria-controls="mobile-menu"
                        onClick={() => setMenuOpen(true)}
                    >
                        <Menu className="size-5" aria-hidden />
                        <span className="sr-only">Menu</span>
                    </button>
                </nav>
            </header>
            <MobileMenu
                open={menuOpen}
                path={path}
                trialDays={trialDays}
                onClose={closeMenu}
            />
            {/* The contact strip's height, so pages clear the taller header. */}
            <main id="main" className="flex-1 pt-9">
                {children}
            </main>
            <footer className="site-dark bg-site-accent text-sm text-white">
                <div
                    className={`${container} grid grid-cols-2 gap-x-6 gap-y-10 py-14 sm:py-16 md:grid-cols-3 lg:grid-cols-[1.6fr_1fr_1fr_1fr]`}
                >
                    <div className="col-span-2 md:col-span-3 lg:col-span-1">
                        <Brand light />
                        <p className="mt-5 max-w-xs leading-relaxed">
                            Bring it all together: Miles Global Softwares
                            products in one workspace, and custom software for
                            web, desktop and mobile.
                        </p>
                        <Link
                            href="/contact"
                            className="mt-6 inline-flex items-center gap-2 font-semibold text-white hover:underline"
                        >
                            Questions? Talk to us
                            <ArrowRight className="size-4" aria-hidden />
                        </Link>
                        <div className="mt-5 flex gap-3">
                            {socialLinks.map((link) => (
                                <SocialIcon
                                    key={link.name}
                                    link={link}
                                    className="bg-site-accent text-white ring-1 ring-site-navy-line hover:bg-site-navy hover:ring-slate-400"
                                />
                            ))}
                        </div>
                    </div>
                    {/* Slugs from resources/content/marketing-catalog.json. */}
                    <FooterColumn
                        title="Products"
                        links={[
                            ...milesProducts.map((product) => ({
                                title: product.title,
                                href: `/${product.category === 'erp' ? 'erp' : 'apps'}/${product.slug}`,
                            })),
                            { title: 'All products', href: '/products' },
                            { title: 'Industry ERPs', href: '/products#erp' },
                            {
                                title: 'Business Applications',
                                href: '/products#apps',
                            },
                            { title: 'Downloads', href: '/downloads' },
                            { title: 'Coming soon', href: '/coming-soon' },
                        ]}
                    />
                    <FooterColumn
                        title="Company"
                        links={[
                            { title: 'About Us', href: '/about' },
                            { title: 'Miles Workspace', href: '/platform' },
                            { title: 'Custom Software', href: '/services' },
                            { title: 'Pricing', href: '/pricing' },
                            { title: 'Contact', href: '/contact' },
                        ]}
                    />
                    <FooterColumn
                        title="Account"
                        links={[
                            { title: 'Get started', href: '/start' },
                            { title: 'Request a demo', href: demoUrl },
                            {
                                title: 'Sign in',
                                href: login.url(),
                                external: true,
                            },
                            {
                                title: 'Create an account',
                                href: register.url(),
                                external: true,
                            },
                            {
                                title: 'Download the apps',
                                href: '/downloads',
                            },
                        ]}
                    />
                </div>
                {/*
                  The business's name, address, phone and email, word for word
                  as on the Google Business Profile and in the structured data
                  (seo.tsx organization()). rel="me" on the Facebook link tells
                  search engines the page is ours.
                */}
                <div className="border-t border-site-navy-line">
                    <address
                        className={`${container} flex flex-wrap gap-x-6 gap-y-2 py-5 text-white not-italic`}
                    >
                        <span>{businessAddressLine}</span>
                        <a
                            href={`tel:${whatsappNumber.replace(/ /g, '')}`}
                            className="hover:text-white hover:underline"
                        >
                            {whatsappNumber}
                        </a>
                        <a
                            href={`mailto:${supportEmail}`}
                            className="hover:text-white hover:underline"
                        >
                            {supportEmail}
                        </a>
                        <a
                            href={facebookUrl}
                            rel="me noopener noreferrer"
                            target="_blank"
                            className="hover:text-white hover:underline"
                        >
                            Facebook
                        </a>
                    </address>
                </div>
                <div className="border-t border-site-navy-line">
                    <div
                        className={`${container} flex flex-wrap items-center justify-between gap-x-6 gap-y-3 py-6`}
                    >
                        <p className="text-white">
                            Miles Global Softwares is a product of Miles Global
                            Link Co. Ltd · © {new Date().getFullYear()}
                        </p>
                        <div className="flex flex-wrap gap-x-6 gap-y-2">
                            <Link
                                href="/privacy"
                                className="hover:text-white hover:underline"
                            >
                                Privacy policy
                            </Link>
                            <Link
                                href="/terms"
                                className="hover:text-white hover:underline"
                            >
                                Terms of service
                            </Link>
                        </div>
                    </div>
                </div>
            </footer>
        </div>
    );
}

function FooterColumn({
    title,
    links,
}: {
    title: string;
    links: { title: string; href: string; external?: boolean }[];
}) {
    const linkClass = 'inline-flex py-0.5 transition-colors hover:text-white';

    return (
        <div>
            <h2 className="text-sm font-semibold text-white">{title}</h2>
            <ul className="mt-4 space-y-2.5">
                {links.map((link) => (
                    <li key={link.href}>
                        {link.external ? (
                            <a href={link.href} className={linkClass}>
                                {link.title}
                            </a>
                        ) : (
                            <Link href={link.href} className={linkClass}>
                                {link.title}
                            </Link>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * The phone and tablet menu: a full-screen panel that slides in from the
 * right. The logo and a close button on top; each page as a row with its
 * icon; Solutions and Resources as described cards; then Login and Get
 * Started, and the contact block (email, WhatsApp, social links) at the
 * foot. While open the page behind does not scroll; Escape, the close
 * button or following a link closes it.
 */
function MobileMenu({
    open,
    path,
    trialDays,
    onClose,
}: {
    open: boolean;
    path: string;
    trialDays: number;
    onClose: () => void;
}) {
    const closeButton = useRef<HTMLButtonElement>(null);
    const whatsapp = socialLinks.find((link) => link.name === 'WhatsApp');

    useEffect(() => {
        if (!open) {
            return;
        }

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        const root = document.documentElement;
        const overflow = root.style.overflow;

        root.style.overflow = 'hidden';
        window.addEventListener('keydown', onKeyDown);
        closeButton.current?.focus();

        return () => {
            root.style.overflow = overflow;
            window.removeEventListener('keydown', onKeyDown);
        };
    }, [open, onClose]);

    return (
        <div
            id="mobile-menu"
            role="dialog"
            aria-modal="true"
            aria-label="Menu"
            inert={!open}
            className={`fixed inset-0 z-50 flex flex-col bg-white motion-safe:duration-300 lg:hidden ${open ? 'translate-x-0 motion-safe:transition-[translate]' : 'invisible translate-x-full motion-safe:transition-[translate,visibility]'}`}
        >
            <div className="flex h-[4.5rem] shrink-0 items-center justify-between border-b border-site-line px-4 sm:px-6">
                <Brand />
                <button
                    ref={closeButton}
                    type="button"
                    onClick={onClose}
                    className="inline-flex size-11 items-center justify-center rounded-xl bg-site-wash text-site-ink ring-1 ring-site-line hover:bg-site-tint"
                >
                    <X className="size-5" aria-hidden />
                    <span className="sr-only">Close menu</span>
                </button>
            </div>

            <nav
                aria-label="Main"
                className="flex-1 overflow-y-auto px-4 py-5 sm:px-6"
            >
                <ul className="space-y-1.5">
                    {nav.map((item) =>
                        'items' in item ? null : (
                            <li key={item.href}>
                                <Link
                                    href={item.href}
                                    aria-current={currentOf(item, path)}
                                    onClick={onClose}
                                    className="group flex items-center gap-3 rounded-xl px-3 py-2.5 text-base font-semibold text-site-ink hover:bg-site-wash aria-[current=page]:bg-site-tint aria-[current=page]:text-site-accent aria-[current=true]:bg-site-tint aria-[current=true]:text-site-accent"
                                >
                                    <span className="inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-site-tint text-site-accent group-aria-[current=page]:bg-site-accent group-aria-[current=page]:text-white group-aria-[current=true]:bg-site-accent group-aria-[current=true]:text-white">
                                        <item.icon
                                            className="size-5"
                                            aria-hidden
                                        />
                                    </span>
                                    <span className="flex-1">{item.title}</span>
                                    <ChevronRight
                                        className="size-4 text-slate-400"
                                        aria-hidden
                                    />
                                </Link>
                            </li>
                        ),
                    )}
                </ul>

                {nav.map((item) =>
                    'items' in item ? (
                        <section key={item.id} className="mt-6">
                            <h2 className="px-1 text-sm font-semibold text-site-muted">
                                {item.title}
                            </h2>
                            <ul className="mt-2 grid gap-2 sm:grid-cols-2">
                                {item.items.map(({ icon: Icon, ...link }) => (
                                    <li key={link.href}>
                                        <Link
                                            href={link.href}
                                            aria-current={
                                                path === pageOf(link.href)
                                                    ? 'page'
                                                    : undefined
                                            }
                                            onClick={onClose}
                                            className="flex h-full items-start gap-3 rounded-xl border border-site-line p-3 hover:border-site-accent aria-[current=page]:border-site-accent aria-[current=page]:bg-site-tint"
                                        >
                                            <span className="inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-site-accent text-white">
                                                <Icon
                                                    className="size-5"
                                                    aria-hidden
                                                />
                                            </span>
                                            <span>
                                                <span className="block font-semibold text-site-ink">
                                                    {link.title}
                                                </span>
                                                {link.body && (
                                                    <span className="mt-0.5 block text-sm leading-snug text-site-muted">
                                                        {link.body}
                                                    </span>
                                                )}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null,
                )}
            </nav>

            <div className="shrink-0 border-t border-site-line">
                <div className="grid grid-cols-2 gap-2 px-4 pt-4 pb-3 sm:px-6">
                    <LoginButton full />
                    <StartButton full onClick={onClose} />
                    <p className="col-span-2 text-center text-xs text-site-muted">
                        {trialDays}-day free trial, no payment details.
                    </p>
                </div>
                <div className="site-dark flex items-center justify-between gap-3 bg-site-accent px-4 py-3 text-sm text-white sm:px-6">
                    <div className="min-w-0 space-y-1">
                        <a
                            href={`mailto:${supportEmail}`}
                            className="flex items-center gap-2 truncate hover:text-white"
                        >
                            <Mail
                                className="size-4 shrink-0 text-site-highlight"
                                aria-hidden
                            />
                            {supportEmail}
                        </a>
                        {whatsapp && (
                            <a
                                href={whatsapp.href}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="flex items-center gap-2 hover:text-white"
                            >
                                <Phone
                                    className="size-4 shrink-0 text-site-highlight"
                                    aria-hidden
                                />
                                {whatsappNumber}
                                <span className="sr-only">
                                    {' '}
                                    on WhatsApp (opens in a new tab)
                                </span>
                            </a>
                        )}
                    </div>
                    <div className="flex shrink-0 gap-2">
                        {socialLinks.map((link) => (
                            <SocialIcon
                                key={link.name}
                                link={link}
                                className="bg-site-accent text-white ring-1 ring-site-navy-line hover:text-site-highlight"
                            />
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}
