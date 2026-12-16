import {
    BarChart3,
    BookOpen,
    Boxes,
    Building2,
    Network,
    DoorOpen,
    Warehouse,
    Contact,
    KeyRound,
    Landmark,
    CalendarCheck,
    CalendarCog,
    CalendarDays,
    ClipboardList,
    FileChartColumn,
    Milestone,
    PackageCheck,
    ReceiptText,
    CalendarClock,
    CalendarRange,
    CalendarX,
    FilePen,
    Files,
    UserCheck,
    Clock3,
    ClipboardCheck,
    ArrowLeftRight,
    Gauge,
    Scale,
    Inbox,
    ListChecks,
    ScrollText,
    ShieldAlert,
    Handshake,
    Coins,
    QrCode,
    ScanLine,
    ScanSearch,
    History,
    LayoutDashboard,
    LayoutTemplate,
    MapPin,
    ListTodo,
    NotebookPen,
    PackageOpen,
    Radio,
    Route,
    SearchCheck,
    Shapes,
    Truck,
    TriangleAlert,
    UserCog,
    Wrench,
    FileUp,
    DatabaseBackup,
} from 'lucide-react';
import type { ShellNavItem } from '@miles/ui/shell/navigation';
import { home } from '@/routes';
import { index as assignments } from '@/routes/assignments';
import { index as audit } from '@/routes/audit';
import { index as departments } from '@/routes/departments';
import { index as backupsIndex } from '@/routes/backups';
import { index as importsIndex } from '@/routes/imports';
import { dashboard as orgDashboard } from '@/routes/organization';
import { index as orgBranches } from '@/routes/organization/branches';
import { index as orgPlaces } from '@/routes/organization/places';
import { index as orgStaff } from '@/routes/organization/staff';
import { index as orgAccess } from '@/routes/organization/access';
import { index as entries } from '@/routes/entries';
import { index as exceptions } from '@/routes/exceptions';
import { index as investigations } from '@/routes/investigations';
import { index as logbooks } from '@/routes/logbooks';
import { index as maintenance } from '@/routes/maintenance';
import { index as people } from '@/routes/people';
import {
    costs,
    index as reports,
    bookings as bookingReport,
    rentals as rentalReport,
} from '@/routes/reports';
import {
    index as resources,
    calendar as availability,
    labels,
    overview as assetOverview,
    classification as assetClassification,
    templates as assetTemplates,
} from '@/routes/resources';
import { index as bookingRules } from '@/routes/resources/booking';
import { index as assetRequests } from '@/routes/requests';
import { index as checkouts } from '@/routes/checkouts';
import { index as reviews } from '@/routes/reviews';
import { index as schedules } from '@/routes/schedules';
import { index as shifts } from '@/routes/shifts';
import { comingSoon } from '@/routes';
import { index as tasks } from '@/routes/tasks';
import { index as tracks } from '@/routes/tracks';
import { index as rentals } from '@/routes/rentals';
import { index as transfers } from '@/routes/transfers';
import { index as handovers } from '@/routes/handovers';
import { scan as scanPage } from '@/routes/resources';
import { index as movements } from '@/routes/movements';
import { index as allocationRules } from '@/routes/allocation-rules';
import { index as policyExceptions } from '@/routes/policy-exceptions';
import { index as approvalsInbox } from '@/routes/approvals';
import { index as approvalRules } from '@/routes/approval-rules';
import { center as reportCenter } from '@/routes/reports';
import { index as assetPolicies } from '@/routes/asset-policies';
import { index as verifications } from '@/routes/verifications';
import { index as trips } from '@/routes/trips';

export type NavItem = ShellNavItem & {
    /** Shown to members holding this catalog permission, or any one of a list (or owners); null for everyone. */
    permission: string | string[] | null;
};

export type NavGroup = { title: string; items: NavItem[] };
// Who reaches the organization area: decided on the server (Organization::reachesArea).
export const ORGANIZATION_AREA = 'area.organization';

const MANAGE_ASSETS = ['assets.manage', 'assets.assets.manage'];

/**
 * The sidebars of the app's four areas (layouts/product-layout): Assets
 * (the front door), Logbooks, the Organization and Management (setup and
 * administration). Each page is listed once, in its area; notifications
 * live behind the bell. Items a member cannot use are hidden, and empty
 * groups with them. The layout adds the "Switch to" links.
 */

/** Assets: the register, its movement, bookings, fleet, upkeep and policies. */
export const assetsNavigation: NavGroup[] = [
    {
        title: 'Overview',
        items: [
            {
                title: 'Asset dashboard',
                href: assetOverview(),
                icon: Gauge,
                permission: null,
            },
            {
                // ADR-0039 D2: everything waiting for a decision, from every workflow.
                title: 'Approvals',
                href: approvalsInbox(),
                icon: Inbox,
                permission: null,
            },
        ],
    },
    {
        // ADR-0040 O6: the register, classification and labels.
        title: 'Asset register',
        items: [
            {
                title: 'All assets',
                href: resources(),
                icon: Boxes,
                permission: null,
            },
            {
                title: 'Vehicles',
                href: resources({ query: { category: 'vehicles' } }),
                icon: Truck,
                permission: null,
            },
            {
                // ADR-0039 C2: scanner, camera or typed code.
                title: 'Scan',
                href: scanPage(),
                icon: ScanLine,
                permission: null,
            },
        ],
    },
    {
        // Requests, issue and return, transfers and the movement history.
        title: 'Allocation & movement',
        items: [
            {
                // ADR-0036 phase 2: ask for assets; approvers and allocators work the queue.
                title: 'Asset requests',
                href: assetRequests(),
                icon: ClipboardList,
                permission: [
                    'assets.requests.create',
                    'assets.requests.view_department',
                    'assets.requests.approve',
                    'assets.requests.allocate',
                    'assets.assets.manage',
                    'assets.manage',
                ],
            },
            {
                // ADR-0039 A2: every member sees their own handovers and returns.
                title: 'Issue & return',
                href: handovers(),
                icon: PackageOpen,
                permission: null,
            },
            {
                // ADR-0036 phase 3: what is out, waiting for confirmation or overdue.
                title: 'Check-outs',
                href: checkouts(),
                icon: PackageCheck,
                permission: [
                    'assets.checkouts.manage',
                    'assets.requests.create',
                    'assets.requests.approve',
                    'assets.requests.allocate',
                    'assets.assets.manage',
                    'assets.manage',
                ],
            },
            {
                // ADR-0034 phase 3: requesters and approvers; receivers see their own.
                title: 'Transfers',
                href: transfers(),
                icon: ArrowLeftRight,
                permission: null,
            },
            {
                // ADR-0039 B1: the permanent movement history.
                title: 'Movement history',
                href: movements(),
                icon: Milestone,
                permission: [
                    'assets.manage',
                    'assets.assets.manage',
                    'assets.reports.view',
                    'assets.audit.view',
                ],
            },
        ],
    },
    {
        title: 'Bookings & rentals',
        items: [
            {
                title: 'Availability calendar',
                href: availability(),
                icon: CalendarRange,
                permission: [
                    'assets.availability.view',
                    'assets.assets.manage',
                    'assets.manage',
                    'assets.bookings.configure',
                ],
            },
            {
                // ADR-0035: operational rental tracking, no amounts.
                title: 'Rentals & hire',
                href: rentals(),
                icon: Handshake,
                permission: [
                    'assets.rentals.view',
                    'assets.rentals.manage',
                    'assets.rentals.handover',
                    'assets.rentals.close',
                    'assets.reports.view',
                    'assets.audit.view',
                    'assets.manage',
                ],
            },
        ],
    },
    {
        title: 'Fleet',
        items: [
            {
                // ADR-0032: planned trips; managers plan, drivers start them.
                title: 'Trips',
                href: trips(),
                icon: Route,
                permission: [
                    'assets.manage',
                    'assets.entries.create',
                    'assets.vehicles.operate',
                    'assets.assets.manage',
                ],
            },
            {
                title: 'GPS routes',
                href: tracks(),
                icon: MapPin,
                permission: null,
            },
            {
                // ADR-0028 phases 2 and 3: a page describing what is planned, nothing more.
                title: 'GPS devices (soon)',
                href: comingSoon('gps-devices'),
                icon: Radio,
                permission: 'assets.manage',
            },
        ],
    },
    {
        title: 'Maintenance & issues',
        items: [
            {
                title: 'Maintenance',
                href: maintenance(),
                icon: Wrench,
                // Requesters, approvers, technicians and asset keepers; others see what they asked for.
                permission: null,
            },
            {
                title: 'Issues & defects',
                href: exceptions(),
                icon: TriangleAlert,
                permission: null,
            },
            {
                title: 'Investigations',
                href: investigations(),
                icon: SearchCheck,
                // Investigators run them; auditors read them.
                permission: [
                    'assets.investigations.manage',
                    'assets.audit.view',
                ],
            },
        ],
    },
    {
        // ADR-0040 O6: counts, their discrepancies and findings.
        title: 'Verification',
        items: [
            {
                title: 'Verification counts',
                href: verifications(),
                icon: ScanSearch,
                permission: [
                    'assets.manage',
                    'assets.assets.manage',
                    'assets.assets.verify',
                    'assets.audit.view',
                    'assets.reports.view',
                ],
            },
        ],
    },
    {
        // ADR-0039 (brief §32 Governance): approvals, allocation limits and policies.
        title: 'Policies & rules',
        items: [
            {
                // Every member reads and acknowledges the policies addressed to them.
                title: 'Asset policies',
                href: assetPolicies(),
                icon: ScrollText,
                permission: null,
            },
            {
                title: 'Policy exceptions',
                href: policyExceptions(),
                icon: ShieldAlert,
                permission: null,
            },
        ],
    },
    {
        title: 'Reports',
        items: [
            {
                // ADR-0039 D3: every asset report in one place (brief §25).
                title: 'Reporting centre',
                href: reportCenter(),
                icon: BarChart3,
                permission: ['assets.reports.view'],
            },
            {
                title: 'Asset costs',
                href: costs(),
                icon: Coins,
                permission: [
                    'assets.reports.view',
                    'assets.assets.manage',
                    'assets.manage',
                ],
            },
            {
                title: 'Booking report',
                href: bookingReport(),
                icon: CalendarDays,
                permission: ['assets.reports.view'],
            },
            {
                title: 'Rental report',
                href: rentalReport(),
                icon: ReceiptText,
                permission: [
                    'assets.rentals.manage',
                    'assets.manage',
                    'assets.reports.view',
                ],
            },
        ],
    },
];

/** Logbooks: log sheets, their entries and review, recurring work and its setup. */
export const logbooksNavigation: NavGroup[] = [
    {
        title: 'Overview',
        items: [
            {
                title: 'Dashboard',
                href: home(),
                icon: LayoutDashboard,
                permission: null,
            },
            {
                title: 'My activities',
                href: tasks(),
                icon: ListTodo,
                permission: null,
            },
        ],
    },
    {
        // ADR-0037 A1: log sheets, their entries and their review.
        title: 'Logsheets',
        items: [
            {
                title: 'Logsheets',
                href: logbooks(),
                icon: BookOpen,
                permission: null,
            },
            {
                title: 'Due entries',
                href: schedules({ query: { state: 'due' } }),
                icon: CalendarCheck,
                permission: null,
            },
            {
                title: 'My entries',
                href: entries(),
                icon: NotebookPen,
                permission: null,
            },
            {
                title: 'Draft entries',
                href: entries({ query: { status: 'draft' } }),
                icon: FilePen,
                permission: 'assets.entries.create',
            },
            {
                title: 'All entries',
                href: entries({ query: { scope: 'all' } }),
                icon: Files,
                permission: null,
            },
            {
                title: 'Reviews',
                href: reviews(),
                icon: ClipboardCheck,
                permission: 'assets.entries.review',
            },
            {
                title: 'Missing entries',
                href: schedules({ query: { state: 'missed' } }),
                icon: CalendarX,
                permission: ['assets.manage', 'assets.reports.view'],
            },
        ],
    },
    {
        title: 'Logsheet setup',
        items: [
            {
                title: 'Recording schedules',
                href: schedules(),
                icon: CalendarClock,
                permission: 'assets.manage',
            },
        ],
    },
    {
        title: 'Reports',
        items: [
            {
                title: 'Logsheet reports',
                href: reports(),
                icon: FileChartColumn,
                permission: 'assets.reports.view',
            },
        ],
    },
];

/** ADR-0040 O1 (brief §24): the organization's structure, kept by the Asset app. */
export const organizationNavigation: NavGroup[] = [
    {
        title: 'Organization',
        items: [
            {
                // ADR-0040 O5: the main account (or branch) dashboard.
                title: 'Overview',
                href: orgDashboard(),
                icon: LayoutDashboard,
                permission: ORGANIZATION_AREA,
            },
            {
                title: 'Branches',
                href: orgBranches(),
                icon: Landmark,
                permission: ORGANIZATION_AREA,
            },
            {
                title: 'Departments',
                href: departments(),
                icon: Network,
                // The same rule as its routes (can:assets.people.manage).
                permission: 'assets.people.manage',
            },
            {
                title: 'Offices',
                href: orgPlaces({ kind: 'office' }),
                icon: DoorOpen,
                permission: ORGANIZATION_AREA,
            },
            {
                title: 'Stores',
                href: orgPlaces({ kind: 'store' }),
                icon: Warehouse,
                permission: ORGANIZATION_AREA,
            },
            {
                title: 'Staff',
                href: orgStaff(),
                icon: Contact,
                permission: ORGANIZATION_AREA,
            },
        ],
    },
];

/** Management: what sets the app up and keeps it running, apart from daily work. */
export const managementNavigation: NavGroup[] = [
    {
        title: 'Asset setup',
        items: [
            {
                // ADR-0040 O2: category → subcategory with specification fields.
                title: 'Categories',
                href: assetClassification(),
                icon: Shapes,
                permission: MANAGE_ASSETS,
            },
            {
                title: 'Asset templates',
                href: assetTemplates(),
                icon: LayoutTemplate,
                permission: MANAGE_ASSETS,
            },
            {
                title: 'Asset labels',
                href: labels(),
                icon: QrCode,
                permission: MANAGE_ASSETS,
            },
            {
                // ADR-0039 E1: Imports decides who may import what, per kind.
                title: 'Import',
                href: importsIndex(),
                icon: FileUp,
                permission: [
                    ...MANAGE_ASSETS,
                    'assets.people.manage',
                    'assets.organization.manage',
                ],
            },
        ],
    },
    {
        // ADR-0036, ADR-0039: booking, allocation and approval rules; logbook rosters.
        title: 'Rules',
        items: [
            {
                title: 'Booking rules',
                href: bookingRules(),
                icon: CalendarCog,
                permission: ['assets.manage', 'assets.bookings.configure'],
            },
            {
                title: 'Allocation rules',
                href: allocationRules(),
                icon: Scale,
                permission: [
                    'assets.allocation_rules.manage',
                    'assets.manage',
                    'assets.policy_exceptions.request',
                    'assets.policy_exceptions.approve',
                    'assets.reports.view',
                    'assets.audit.view',
                ],
            },
            {
                title: 'Approval rules',
                href: approvalRules(),
                icon: ListChecks,
                permission: 'assets.manage',
            },
            {
                title: 'Sheet assignments',
                href: assignments(),
                icon: UserCheck,
                permission: 'assets.manage',
            },
            {
                title: 'Shifts',
                href: shifts(),
                icon: Clock3,
                permission: 'assets.manage',
            },
        ],
    },
    {
        // ADR-0039 E (brief §24): users, access, backups, history.
        title: 'Administration',
        items: [
            {
                // Users with a login: invitations and roles (identity stays on Central).
                title: 'Users',
                href: people(),
                icon: UserCog,
                permission: 'assets.people.manage',
            },
            {
                title: 'Member access',
                href: orgAccess(),
                icon: KeyRound,
                permission: ['assets.organization.manage', 'assets.manage'],
            },
            {
                // ADR-0039 E2: backups and their restoration tests.
                title: 'Backups',
                href: backupsIndex(),
                icon: DatabaseBackup,
                permission: ['assets.manage', 'assets.audit.view'],
            },
            {
                title: 'Activity history',
                href: audit(),
                icon: History,
                permission: 'assets.audit.view',
            },
        ],
    },
];

/**
 * The sections the member may use, without empty groups.
 */
export function visibleNavigation(
    can: (permission: string) => boolean,
    groups: NavGroup[],
): NavGroup[] {
    return groups
        .map((group) => ({
            ...group,
            items: group.items.filter(
                (item) =>
                    item.permission === null ||
                    (Array.isArray(item.permission)
                        ? item.permission.some(can)
                        : can(item.permission)),
            ),
        }))
        .filter((group) => group.items.length > 0);
}
