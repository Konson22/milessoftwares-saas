import { index as members } from '@/routes/admin/members';
import { index as orgUnits } from '@/routes/admin/org-units';
import { index as advances } from '@/routes/advances';
import { index as documents } from '@/routes/documents';
import { index as pettyCash } from '@/routes/petty-cash';
import { index as programmes } from '@/routes/programmes';
import {
    Banknote,
    CheckSquare,
    FolderKanban,
    ClipboardCheck,
    Coins,
    FileText,
    Globe,
    HandCoins,
    HandHeart,
    Handshake,
    Megaphone,
    Search,
    Landmark,
    Building2,
    Layers,
    LayoutDashboard,
    Network,
    ScrollText,
    ShoppingCart,
    Settings,
    UserCog,
    Users,
} from 'lucide-react';
import type { ShellNavItem } from '@miles/ui/shell/navigation';
import { approvals, commitments, home, myWork } from '@/routes';
import { index as procurement } from '@/routes/procurement';
import { index as fundingListings } from '@/routes/funding-listings';
import {
    interests as marketplaceInterests,
    organizations as marketplaceOrganizations,
    projects as marketplaceProjects,
} from '@/routes/marketplace';
import { edit as publicProfile } from '@/routes/public-profile';
import { index as donorConnections } from '@/routes/donor-connections';
import { index as fundingInterests } from '@/routes/funding-interests';
import {
    dashboard as fundingDashboard,
    index as beneficiaries,
    projects as fundedProjects,
    reports as donorReports,
    tasks as fundedTasks,
} from '@/routes/beneficiaries';
import { index as donorGrants } from '@/routes/beneficiaries/grants';
import { index as donorPortal } from '@/routes/donor';
import { index as audit } from '@/routes/admin/audit';
import { edit as settings } from '@/routes/admin/settings';
import { index as funders } from '@/routes/funders';
import { index as sharedProjects } from '@/routes/shared-projects';
import { index as grants } from '@/routes/grants';
import { index as people } from '@/routes/people';
import { index as projects } from '@/routes/projects';
import { index as spaces } from '@/routes/structure';

export type NavItem = ShellNavItem & {
    /** Shown to members holding this permission, or any of these (or owners); null for everyone. */
    permission: string | string[] | null;
    /** Shown only while this part of the product is on. */
    module?: string;
};

export type NavGroup = { title: string; items: NavItem[] };

/**
 * The app's sections, in menu order. Built when rendered (not at import):
 * the links carry the current organization (setUrlDefaults in the layout).
 * Only features that exist are listed.
 */
export function navigation(): NavGroup[] {
    return [
        {
            title: 'Overview',
            items: [
                {
                    title: 'Portfolio',
                    href: home(),
                    icon: LayoutDashboard,
                    permission: null,
                },
                {
                    title: 'My work',
                    href: myWork(),
                    icon: CheckSquare,
                    permission: null,
                },
            ],
        },
        {
            title: 'Projects',
            items: [
                {
                    title: 'Projects',
                    href: projects(),
                    icon: FolderKanban,
                    permission: 'projects.view',
                },
                {
                    title: 'Programmes',
                    href: programmes(),
                    icon: Layers,
                    permission: 'projects.view',
                },
                {
                    title: 'Spaces',
                    href: spaces(),
                    icon: Network,
                    permission: 'projects.view',
                },
                {
                    title: 'People',
                    href: people(),
                    icon: Users,
                    permission: 'projects.view',
                },
                {
                    // Other organizations' projects this one takes part in (ADR-0014).
                    title: 'Shared projects',
                    href: sharedProjects(),
                    icon: Handshake,
                    permission: null,
                },
                {
                    title: 'Procurement',
                    module: 'procurement',
                    href: procurement(),
                    icon: ShoppingCart,
                    permission: ['procurement.view', 'procurement.request'],
                },
            ],
        },
        {
            title: 'Funding',
            items: [
                {
                    title: 'Grants',
                    module: 'grants',
                    href: grants(),
                    icon: HandCoins,
                    permission: 'grants.view',
                },
                {
                    title: 'Funders',
                    module: 'grants',
                    href: funders(),
                    icon: Landmark,
                    permission: 'grants.view',
                },
                {
                    title: 'Public profile',
                    href: publicProfile(),
                    icon: Globe,
                    permission: 'marketplace.publish',
                },
                {
                    title: 'Funding listings',
                    module: 'grants',
                    href: fundingListings(),
                    icon: Megaphone,
                    permission: 'marketplace.publish',
                },
                {
                    title: 'Expressions of interest',
                    module: 'grants',
                    href: fundingInterests(),
                    icon: HandHeart,
                    permission: 'marketplace.publish',
                },
                {
                    title: 'Connected donors',
                    module: 'grants',
                    href: donorConnections(),
                    icon: Handshake,
                    permission: 'organization.manage',
                },
            ],
        },
        {
            title: 'Finance',
            items: [
                {
                    title: 'Approvals',
                    href: approvals(),
                    icon: ClipboardCheck,
                    permission: [
                        'finance.budgets.approve',
                        'finance.expenses.approve',
                        'finance.payments.record',
                    ],
                },
                {
                    title: 'Commitments',
                    href: commitments(),
                    icon: Banknote,
                    permission: 'finance.commitments.view',
                },
                {
                    title: 'Staff advances',
                    module: 'advances',
                    href: advances(),
                    icon: HandCoins,
                    permission: [
                        'finance.advances.request',
                        'finance.advances.view',
                    ],
                },
                {
                    title: 'Petty cash',
                    module: 'accounting',
                    href: pettyCash(),
                    icon: Coins,
                    permission: 'finance.pettycash.view',
                },
            ],
        },
        {
            title: 'Records',
            items: [
                {
                    title: 'Documents',
                    href: documents(),
                    icon: FileText,
                    permission: 'documents.view',
                    module: 'documents',
                },
            ],
        },
        {
            title: 'Administration',
            items: [
                {
                    title: 'Members',
                    href: members(),
                    icon: UserCog,
                    permission: 'organization.manage',
                },
                {
                    title: 'Departments and teams',
                    href: orgUnits(),
                    icon: Building2,
                    permission: 'organization.manage',
                },
                {
                    title: 'Settings',
                    href: settings(),
                    icon: Settings,
                    permission: 'organization.manage',
                },
                {
                    title: 'Audit log',
                    href: audit(),
                    icon: ScrollText,
                    permission: 'organization.audit.view',
                },
            ],
        },
    ];
}

export type AccountType = 'funder' | 'implementer' | null;

/**
 * A funder's menu: its funding dashboard and its own work, who it funds and
 * finding more, its records and administration. None of an implementer's
 * project, incoming-funding or finance sections.
 */
function funderNavigation(): NavGroup[] {
    const sections = navigation();
    const keep = (title: string) =>
        sections.filter((group) => group.title === title);

    return [
        {
            title: 'Overview',
            items: [
                {
                    title: 'Funding dashboard',
                    href: fundingDashboard(),
                    icon: LayoutDashboard,
                    permission: null,
                },
                {
                    title: 'My work',
                    href: myWork(),
                    icon: CheckSquare,
                    permission: null,
                },
                {
                    title: 'Shared projects',
                    href: sharedProjects(),
                    icon: Handshake,
                    permission: null,
                },
                // A funder runs projects of its own too, and brings in who implements them.
                {
                    title: 'Our projects',
                    href: projects(),
                    icon: FolderKanban,
                    permission: 'projects.view',
                },
            ],
        },
        ...fundingNavigation(),
        ...keep('Records'),
        ...keep('Administration'),
    ];
}

/**
 * For an organization that funds others: who it funds, and finding more.
 */
function fundingNavigation(): NavGroup[] {
    return [
        {
            title: 'Funding others',
            items: [
                {
                    title: 'Beneficiaries',
                    module: 'grants',
                    href: beneficiaries(),
                    icon: Handshake,
                    permission: 'grants.view',
                },
                {
                    title: 'Grants and payments',
                    module: 'grants',
                    href: donorGrants(),
                    icon: HandCoins,
                    permission: 'grants.view',
                },
                {
                    title: 'Their reports',
                    module: 'grants',
                    href: donorReports(),
                    icon: FileText,
                    permission: 'grants.view',
                },
                {
                    title: 'Funded projects',
                    module: 'grants',
                    href: fundedProjects(),
                    icon: FolderKanban,
                    permission: 'grants.view',
                },
                {
                    title: 'Funded tasks',
                    module: 'grants',
                    href: fundedTasks(),
                    icon: CheckSquare,
                    permission: 'grants.view',
                },
            ],
        },
        {
            title: 'Marketplace',
            items: [
                {
                    title: 'Discover organizations',
                    module: 'grants',
                    href: marketplaceOrganizations(),
                    icon: Search,
                    permission: 'grants.view',
                },
                {
                    title: 'Projects seeking funding',
                    module: 'grants',
                    href: marketplaceProjects(),
                    icon: Megaphone,
                    permission: 'grants.view',
                },
                {
                    title: 'Interests',
                    module: 'grants',
                    href: marketplaceInterests(),
                    icon: HandHeart,
                    permission: 'grants.view',
                },
            ],
        },
    ];
}

/**
 * The sections the member may use, without empty groups: a funder's menu or
 * an implementer's, by the organization's account type.
 */
export function visibleNavigation(
    can: (permission: string) => boolean,
    donor: { confined: boolean } | null = null,
    accountType: AccountType = null,
    modules: string[] = [],
): NavGroup[] {
    const portal: NavGroup = {
        title: 'Donor portal',
        items: [
            {
                title: 'Your grants',
                module: 'grants',
                href: donorPortal(),
                icon: HandCoins,
                permission: null,
            },
        ],
    };
    // Someone who only acts for a funder has nothing else to go to.
    if (donor?.confined) {
        return [portal];
    }

    const sections = [
        ...(donor ? [portal] : []),
        ...(accountType === 'funder' ? funderNavigation() : navigation()),
    ];

    return sections
        .map((group) => ({
            ...group,
            items: group.items.filter(
                (item) =>
                    (item.module === undefined ||
                        modules.includes(item.module)) &&
                    (item.permission === null ||
                        [item.permission].flat().some(can)),
            ),
        }))
        .filter((group) => group.items.length > 0);
}
