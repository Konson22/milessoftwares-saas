import { Head, Link, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeftRight,
    ArrowRight,
    Building2,
    ChevronRight,
    Clock,
    CreditCard,
    GitBranch,
    MailPlus,
    Plus,
    ReceiptText,
    Settings,
    ShieldCheck,
    Sparkles,
    Users,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { PropsWithChildren, ReactNode } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import type { Tone } from '@miles/ui/components/status-badge';
import { Button } from '@/shared/components/ui/button';
import { appIcon } from '@/shared/lib/app-icons';
import { formatDate, formatMoney } from '@/shared/lib/billing';
import { workspaceRoutes } from '@/sites/central/lib/workspace-routes';

/*
 * The workspace home, kept to a few lists of places: the applications first
 * (the reason people come here), then the pages an administrator manages,
 * each with the figure that matters there, and for the owner up to three
 * applications to add. Billing problems show on top until they are solved.
 */

type Organization = {
    id: string;
    displayName: string;
    status: 'active' | 'suspended';
    workspaceUrl: string | null;
    isOwner: boolean;
    isCurrent: boolean;
};

type Billing = {
    balances: { currency: string; amountMinor: number }[];
    openInvoices: number;
    overdueInvoices: number;
    nextDue: {
        id: string;
        number: string;
        dueOn: string;
        balanceMinor: number;
        currency: string;
        overdue: boolean;
    } | null;
    paymentsAwaitingConfirmation: number;
    pendingRequests: number;
    trialEndsAt: string | null;
    recentInvoices: {
        id: string;
        number: string;
        status: string;
        currency: string;
        totalMinor: number;
        dueOn: string;
    }[];
    /** Free trials running now, soonest end first. */
    trials: {
        code: string;
        name: string;
        endsAt: string | null;
        daysLeft: number | null;
    }[];
    modules: Module[];
};

type Module = {
    code: string;
    name: string;
    tagline: string | null;
    description: string | null;
    state:
        | 'trialing'
        | 'trialable'
        | 'installed'
        | 'requested'
        | 'available'
        | 'on_request'
        | 'coming_soon';
    /** Name of the installed product this one works best with. */
    pairsWith: string | null;
    /** How closely it pairs (lower is closer); null when unrelated. */
    rank: number | null;
};

type Current = {
    displayName: string;
    workspaceUrl: string | null;
    applications: {
        code: string;
        name: string;
        description: string | null;
        href: string;
    }[];
    counts: {
        members: number;
        branches: number;
        departments: number;
        pendingInvitations: number;
    };
    isOwner: boolean;
    canManageAccess: boolean;
    billing: Billing | null;
};

type Props = {
    organizations: Organization[];
    current: Current | null;
};

function daysUntil(date: string): number {
    const [year, month, day] = date.split('-').map(Number);
    const target = new Date(year, month - 1, day).getTime();
    const today = new Date().setHours(0, 0, 0, 0);

    return Math.round((target - today) / 86_400_000);
}

const plural = (n: number, one: string, many = `${one}s`) =>
    `${n} ${n === 1 ? one : many}`;

export default function Dashboard({ organizations, current }: Props) {
    const { platform } = usePage().props;

    if (!current) {
        return (
            <>
                <Head title="Home" />
                <PageHeader title="Your businesses" />
                <Businesses organizations={organizations} />
            </>
        );
    }

    return (
        <>
            <Head title="Home" />
            <PageHeader
                title={current.displayName}
                actions={
                    <>
                        {organizations.length > 1 && (
                            <Button asChild size="sm" variant="outline">
                                <a href={platform.workspacesUrl}>
                                    <ArrowLeftRight /> Switch business
                                </a>
                            </Button>
                        )}
                        {current.canManageAccess && (
                            <Button asChild size="sm">
                                <Link href="/manage/invitations">
                                    <MailPlus /> Invite people
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />

            <div className="flex flex-col gap-3">
                {current.billing && <BillingAlerts billing={current.billing} />}
                <Applications current={current} />
                <Shortcuts current={current} />
                {current.billing && (
                    <Recommendations modules={current.billing.modules} />
                )}
            </div>
        </>
    );
}

/** A titled block on the home page: the heading, then one flat panel. */
function Section({
    id,
    title,
    action,
    children,
}: PropsWithChildren<{ id: string; title: string; action?: ReactNode }>) {
    return (
        <Panel aria-labelledby={id}>
            <PanelHeader
                title={<span id={id}>{title}</span>}
                actions={action}
            />
            {children}
        </Panel>
    );
}

function BillingAlerts({ billing }: { billing: Billing }) {
    const alerts: {
        tone: 'danger' | 'warning' | 'info';
        icon: LucideIcon;
        text: string;
        href: string;
        cta: string;
    }[] = [];

    if (billing.overdueInvoices > 0 && billing.nextDue) {
        alerts.push({
            tone: 'danger',
            icon: AlertTriangle,
            text:
                billing.overdueInvoices === 1
                    ? `Invoice ${billing.nextDue.number} was due on ${formatDate(billing.nextDue.dueOn)}. Pay it to keep your applications running.`
                    : `${billing.overdueInvoices} invoices are overdue. Pay them to keep your applications running.`,
            href: workspaceRoutes.billing,
            cta: 'View billing',
        });
    }

    if (billing.trialEndsAt) {
        const days = daysUntil(billing.trialEndsAt);

        if (days <= 14) {
            alerts.push({
                tone: 'warning',
                icon: Clock,
                text:
                    days <= 0
                        ? 'Your trial ends today. Choose a plan to keep access.'
                        : `Your trial ends in ${plural(days, 'day')} (${formatDate(billing.trialEndsAt)}). Choose a plan to keep access.`,
                href: workspaceRoutes.plans,
                cta: 'See plans',
            });
        }
    }

    if (billing.paymentsAwaitingConfirmation > 0) {
        alerts.push({
            tone: 'info',
            icon: ReceiptText,
            text: `${billing.paymentsAwaitingConfirmation} reported payment${billing.paymentsAwaitingConfirmation === 1 ? ' is' : 's are'} waiting for confirmation by Miles Global Softwares.`,
            href: workspaceRoutes.billing,
            cta: 'Details',
        });
    }

    if (alerts.length === 0) {
        return null;
    }

    const tones = {
        danger: 'border-red-200 bg-red-50 text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200',
        warning:
            'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200',
        info: 'border-blue-200 bg-blue-50 text-blue-800 dark:border-blue-900 dark:bg-blue-950 dark:text-blue-200',
    };

    return (
        <div className="flex flex-col gap-2">
            {alerts.map((alert) => (
                <div
                    key={alert.text}
                    role="status"
                    className={`flex flex-wrap items-center gap-3 rounded-lg border px-4 py-3 text-sm ${tones[alert.tone]}`}
                >
                    <alert.icon className="size-4 shrink-0" aria-hidden />
                    <p className="min-w-0 flex-1">{alert.text}</p>
                    <Link
                        href={alert.href}
                        className="font-medium underline underline-offset-4"
                    >
                        {alert.cta}
                    </Link>
                </div>
            ))}
        </div>
    );
}

/**
 * One line on the home page that leads somewhere: an icon, the name, a
 * short hint, and on the right a figure or status. Every row is the whole
 * link, so the target is large and the page reads as a list of places.
 */
function Row({
    href,
    external = false,
    icon: Icon,
    strongIcon = false,
    title,
    hint,
    meta,
}: {
    href: string;
    external?: boolean;
    icon: LucideIcon;
    strongIcon?: boolean;
    title: string;
    hint?: string | null;
    meta?: ReactNode;
}) {
    const body = (
        <>
            <span
                className={`grid size-9 shrink-0 place-items-center ${strongIcon ? 'bg-primary text-primary-foreground' : 'bg-muted text-foreground'}`}
            >
                <Icon className="size-4" aria-hidden />
            </span>
            <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-medium">
                    {title}
                </span>
                {hint && (
                    <span className="block truncate text-xs text-muted-foreground">
                        {hint}
                    </span>
                )}
            </span>
            {meta && <span className="shrink-0 text-right">{meta}</span>}
            <ChevronRight
                className="size-4 shrink-0 text-muted-foreground group-hover:text-foreground"
                aria-hidden
            />
        </>
    );
    const className =
        'group flex items-center gap-3 px-3 py-2.5 hover:bg-muted focus-visible:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring';

    return (
        <li>
            {external ? (
                <a href={href} className={className}>
                    {body}
                </a>
            ) : (
                <Link href={href} className={className}>
                    {body}
                </Link>
            )}
        </li>
    );
}

/** The applications the member opens, first because that is why they came. */
function Applications({ current }: { current: Current }) {
    const trials = new Map(
        (current.billing?.trials ?? []).map((trial) => [trial.code, trial]),
    );

    return (
        <Section
            id="applications"
            title="Applications"
            action={
                current.isOwner && current.applications.length > 0 ? (
                    <Button asChild size="sm" variant="ghost">
                        <Link href={workspaceRoutes.plans}>
                            <Plus /> Add
                        </Link>
                    </Button>
                ) : undefined
            }
        >
            {current.applications.length === 0 ? (
                <EmptyState
                    icon={Sparkles}
                    title="No applications yet"
                    action={
                        current.isOwner && (
                            <Button asChild size="sm">
                                <Link href={workspaceRoutes.plans}>
                                    Browse plans
                                </Link>
                            </Button>
                        )
                    }
                >
                    {current.isOwner
                        ? 'Choose a plan or start a free trial to begin.'
                        : 'No applications have been given to you yet. Ask an administrator for access.'}
                </EmptyState>
            ) : (
                <ul className="divide-y">
                    {current.applications.map((application) => {
                        const trial = trials.get(application.code);

                        return (
                            <Row
                                key={application.code}
                                href={application.href}
                                external
                                icon={appIcon(application.code)}
                                strongIcon
                                title={application.name}
                                hint={application.description}
                                meta={
                                    trial &&
                                    trial.daysLeft !== null && (
                                        <StatusBadge
                                            tone={
                                                trial.daysLeft <= 7
                                                    ? 'warning'
                                                    : 'info'
                                            }
                                        >
                                            {trial.daysLeft === 0
                                                ? 'Trial ends today'
                                                : `Trial · ${plural(trial.daysLeft, 'day')} left`}
                                        </StatusBadge>
                                    )
                                }
                            />
                        );
                    })}
                </ul>
            )}
        </Section>
    );
}

/**
 * The places an administrator goes, each with the figure that matters
 * there: who is in, who is invited, how the business is organized, what is
 * owed. Only what the member may open is listed.
 */
function Shortcuts({ current }: { current: Current }) {
    const { abilities } = usePage().props;
    const billing = current.billing;
    const count = (n: number) => (
        <span className="text-sm font-semibold tabular-nums">{n}</span>
    );

    const rows: (Parameters<typeof Row>[0] & { show: boolean })[] = [
        {
            show: true,
            href: '/members',
            icon: Users,
            title: 'Members',
            hint: 'Everyone in this business',
            meta: count(current.counts.members),
        },
        {
            show: current.canManageAccess,
            href: '/manage/invitations',
            icon: MailPlus,
            title: 'Invitations',
            hint: 'Invite people and follow up',
            meta:
                current.counts.pendingInvitations > 0 ? (
                    <StatusBadge tone="warning">
                        {current.counts.pendingInvitations} waiting
                    </StatusBadge>
                ) : undefined,
        },
        {
            show: current.canManageAccess,
            href: '/manage/access',
            icon: ShieldCheck,
            title: 'Who can use what',
            hint: 'Applications and roles per person',
        },
        {
            show: abilities?.manageStructure ?? false,
            href: '/manage/structure',
            icon: GitBranch,
            title: 'Branches and departments',
            hint: `${plural(current.counts.branches, 'branch', 'branches')} · ${plural(current.counts.departments, 'department')}`,
        },
        {
            show: billing !== null,
            href: workspaceRoutes.billing,
            icon: ReceiptText,
            title: 'Billing',
            hint: billing?.nextDue
                ? `${billing.overdueInvoices > 0 ? 'Overdue since' : 'Next due'} ${formatDate(billing.nextDue.dueOn)}`
                : 'All invoices are paid',
            meta:
                billing && billing.balances.length > 0 ? (
                    <span
                        className={`text-sm font-semibold tabular-nums ${billing.overdueInvoices > 0 ? 'text-red-700 dark:text-red-300' : ''}`}
                    >
                        {billing.balances
                            .map((entry) =>
                                formatMoney(entry.amountMinor, entry.currency),
                            )
                            .join(' · ')}
                    </span>
                ) : undefined,
        },
        {
            show: current.isOwner,
            href: workspaceRoutes.subscription,
            icon: CreditCard,
            title: 'Plans and subscription',
            hint: 'What you pay for and when it renews',
        },
        {
            show: current.isOwner,
            href: workspaceRoutes.settings,
            icon: Settings,
            title: 'Settings',
            hint: 'Name, logo, address and currencies',
        },
    ];

    return (
        <Section id="manage" title="Manage">
            <ul className="grid divide-y lg:grid-cols-2 lg:divide-y-0 lg:[&>li]:border-b lg:[&>li:nth-child(odd)]:border-r">
                {rows
                    .filter((row) => row.show)
                    .map(({ show: _show, ...row }) => (
                        <Row key={row.title} {...row} />
                    ))}
            </ul>
        </Section>
    );
}

const moduleStates: Record<
    Module['state'],
    { label: string; tone: Tone; cta: string | null }
> = {
    trialing: { label: 'On free trial', tone: 'info', cta: null },
    trialable: { label: 'Free trial', tone: 'success', cta: 'Try it free' },
    installed: { label: 'Installed', tone: 'success', cta: null },
    requested: { label: 'Requested', tone: 'warning', cta: null },
    available: { label: 'Available', tone: 'info', cta: 'Add' },
    on_request: { label: 'On request', tone: 'neutral', cta: 'Ask us' },
    coming_soon: { label: 'Coming soon', tone: 'neutral', cta: null },
};

/**
 * What the owner could add next: only what can be added today, those that
 * work with an installed application first. Three at most; the plans page
 * has the rest.
 */
function Recommendations({ modules }: { modules: Module[] }) {
    const order: Module['state'][] = ['trialable', 'available', 'on_request'];
    const sorted = modules
        .filter((module) => order.includes(module.state))
        .map((module, index) => ({ module, index }))
        .sort(
            (a, b) =>
                order.indexOf(a.module.state) - order.indexOf(b.module.state) ||
                (a.module.rank ?? Infinity) - (b.module.rank ?? Infinity) ||
                a.index - b.index,
        )
        .map(({ module }) => module)
        .slice(0, 3);

    if (sorted.length === 0) {
        return null;
    }

    return (
        <Section
            id="recommendations"
            title="Add to your workspace"
            action={
                <Button asChild size="sm" variant="ghost">
                    <Link href={workspaceRoutes.plans}>
                        See all <ArrowRight />
                    </Link>
                </Button>
            }
        >
            <ul className="divide-y">
                {sorted.map((module) => {
                    const state = moduleStates[module.state];

                    return (
                        <Row
                            key={module.code}
                            href={
                                module.state === 'trialable'
                                    ? workspaceRoutes.trial(module.code)
                                    : workspaceRoutes.plans
                            }
                            icon={appIcon(module.code)}
                            title={module.name}
                            hint={
                                module.pairsWith
                                    ? `Works with ${module.pairsWith}`
                                    : (module.tagline ?? module.description)
                            }
                            meta={
                                <StatusBadge tone={state.tone}>
                                    {state.label}
                                </StatusBadge>
                            }
                        />
                    );
                })}
            </ul>
        </Section>
    );
}

/** The member's businesses, shown when no business is open. */
function Businesses({ organizations }: { organizations: Organization[] }) {
    const { platform } = usePage().props;

    return (
        <Section
            id="businesses"
            title="Your businesses"
            action={
                <Button asChild size="sm" variant="ghost">
                    <a href={platform.newBusinessUrl}>
                        <Plus /> New
                    </a>
                </Button>
            }
        >
            <ul className="divide-y">
                {organizations.map((organization) =>
                    organization.workspaceUrl ? (
                        <Row
                            key={organization.id}
                            href={organization.workspaceUrl}
                            external
                            icon={Building2}
                            title={organization.displayName}
                            hint={
                                [
                                    organization.isOwner ? 'Owner' : 'Member',
                                    organization.status === 'suspended' &&
                                        'Suspended',
                                ]
                                    .filter(Boolean)
                                    .join(' · ') || null
                            }
                        />
                    ) : null,
                )}
            </ul>
        </Section>
    );
}
