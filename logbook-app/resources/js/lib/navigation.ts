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
    CalendarCheck,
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

/**
 * ADR-0037 A1: the logbook side in the brief's four groups (Overview,
 * Recordkeeping, Configuration, Monitoring and control), each page once;
 * the asset groups follow as ADR-0034 set them.
 *
 * ADR-0034: an asset management and operational logbook. The asset
 * register comes first (vehicles are a filtered view of it, not a second
 * register); operational records are the log sheets, general or linked to
 * assets; maintenance and condition, day-to-day work, people and reports
 * support them. Notifications live behind the bell; log sheet
 * configuration lives inside Logbooks, asset types inside Assets. Items a
 * member cannot use are hidden, and empty groups with them.
 */
export const navigation: NavGroup[] = [
    {
        // ADR-0037 A1 (brief §4): Overview, Recordkeeping, Configuration, Monitoring and control.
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
            {
                title: 'Due entries',
                href: schedules({ query: { state: 'due' } }),
                icon: CalendarCheck,
                permission: null,
            },
        ],
    },
    {
        // ADR-0040 O1 (brief §24): the organization, kept by the Asset app.
        title: 'Organization',
        items: [
            {
                // ADR-0040 O5: the main account (or branch) dashboard.
                title: 'Dashboard',
                href: orgDashboard(),
                icon: LayoutDashboard,
                permission: [
                    'logbook.organization.manage',
                    'logbook.manage',
                    'logbook.people.manage',
                    'logbook.reports.view',
                    'logbook.audit.view',
                ],
            },
            {
                title: 'Branches',
                href: orgBranches(),
                icon: Building2,
                permission: [
                    'logbook.organization.manage',
                    'logbook.manage',
                    'logbook.people.manage',
                    'logbook.reports.view',
                    'logbook.audit.view',
                ],
            },
            {
                title: 'Departments',
                href: departments(),
                icon: Network,
                permission: [
                    'logbook.people.manage',
                    'logbook.organization.manage',
                    'logbook.manage',
                ],
            },
            {
                title: 'Offices',
                href: orgPlaces({ kind: 'office' }),
                icon: DoorOpen,
                permission: [
                    'logbook.organization.manage',
                    'logbook.manage',
                    'logbook.people.manage',
                    'logbook.reports.view',
                ],
            },
            {
                title: 'Stores',
                href: orgPlaces({ kind: 'store' }),
                icon: Warehouse,
                permission: [
                    'logbook.organization.manage',
                    'logbook.manage',
                    'logbook.people.manage',
                    'logbook.reports.view',
                ],
            },
            {
                title: 'Staff',
                href: orgStaff(),
                icon: Contact,
                permission: [
                    'logbook.organization.manage',
                    'logbook.manage',
                    'logbook.people.manage',
                    'logbook.reports.view',
                ],
            },
            {
                // Users with a login: invitations and roles (identity stays on Central).
                title: 'Users',
                href: people(),
                icon: UserCog,
                permission: 'logbook.people.manage',
            },
            {
                title: 'Member access',
                href: orgAccess(),
                icon: KeyRound,
                permission: ['logbook.organization.manage', 'logbook.manage'],
            },
        ],
    },
    {
        title: 'Recordkeeping',
        items: [
            {
                title: 'Logbooks',
                href: logbooks(),
                icon: BookOpen,
                permission: null,
            },
            {
                title: 'My entries',
                href: entries(),
                icon: NotebookPen,
                permission: null,
            },
            {
                title: 'All entries',
                href: entries({ query: { scope: 'all' } }),
                icon: Files,
                permission: null,
            },
            {
                title: 'Draft entries',
                href: entries({ query: { status: 'draft' } }),
                icon: FilePen,
                permission: 'logbook.entries.create',
            },
        ],
    },
    {
        title: 'Configuration',
        items: [
            {
                title: 'Recording schedules',
                href: schedules(),
                icon: CalendarClock,
                permission: 'logbook.manage',
            },
            {
                title: 'Assignments',
                href: assignments(),
                icon: UserCheck,
                permission: 'logbook.manage',
            },
            {
                title: 'Shifts',
                href: shifts(),
                icon: Clock3,
                permission: 'logbook.manage',
            },
        ],
    },
    {
        title: 'Monitoring and control',
        items: [
            {
                title: 'Reviews',
                href: reviews(),
                icon: ClipboardCheck,
                permission: 'logbook.entries.review',
            },
            {
                title: 'Issues & defects',
                href: exceptions(),
                icon: TriangleAlert,
                permission: null,
            },
            {
                title: 'Missing entries',
                href: schedules({ query: { state: 'missed' } }),
                icon: CalendarX,
                permission: ['logbook.manage', 'logbook.reports.view'],
            },
            {
                title: 'Reports & analytics',
                href: reports(),
                icon: BarChart3,
                permission: 'logbook.reports.view',
            },
            {
                title: 'Activity history',
                href: audit(),
                icon: History,
                permission: 'logbook.audit.view',
            },
        ],
    },
    {
        // ADR-0040 O6 (brief §24): the register, classification and labels.
        title: 'Assets',
        items: [
            {
                title: 'Asset dashboard',
                href: assetOverview(),
                icon: Gauge,
                permission: null,
            },
            {
                title: 'Asset register',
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
                // ADR-0040 O2: category → subcategory with specification fields; presets from there.
                title: 'Categories and subcategories',
                href: assetClassification(),
                icon: Shapes,
                permission: ['logbook.manage', 'logbook.assets.manage'],
            },
            {
                title: 'Asset labels',
                href: labels(),
                icon: QrCode,
                permission: ['logbook.manage', 'logbook.assets.manage'],
            },
            {
                // ADR-0039 C2: scanner, camera or typed code; results within reach.
                title: 'Scan',
                href: scanPage(),
                icon: ScanLine,
                permission: null,
            },
        ],
    },
    {
        // ADR-0040 O6 (brief §24): requests, approvals, issue and return, transfers and movements.
        title: 'Operations',
        items: [
            {
                // ADR-0036 phase 2: ask for assets; approvers and allocators work the queue.
                title: 'Asset requests',
                href: assetRequests(),
                icon: CalendarCheck,
                permission: [
                    'logbook.requests.create',
                    'logbook.requests.view_department',
                    'logbook.requests.approve',
                    'logbook.requests.allocate',
                    'logbook.assets.manage',
                    'logbook.manage',
                ],
            },
            {
                // ADR-0039 D2: everything waiting for a decision, from every workflow.
                title: 'Approvals',
                href: approvalsInbox(),
                icon: Inbox,
                permission: null,
            },
            {
                // ADR-0039 A2: every member sees their own handovers and returns.
                title: 'Issue & return',
                href: handovers(),
                icon: PackageOpen,
                permission: null,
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
                icon: History,
                permission: [
                    'logbook.manage',
                    'logbook.assets.manage',
                    'logbook.reports.view',
                    'logbook.audit.view',
                ],
            },
            {
                // ADR-0036 phase 3: what is out, waiting for confirmation or overdue.
                title: 'Check-outs',
                href: checkouts(),
                icon: PackageOpen,
                permission: [
                    'logbook.checkouts.manage',
                    'logbook.requests.create',
                    'logbook.requests.approve',
                    'logbook.requests.allocate',
                    'logbook.assets.manage',
                    'logbook.manage',
                ],
            },
            {
                title: 'Availability calendar',
                href: availability(),
                icon: CalendarRange,
                permission: [
                    'logbook.availability.view',
                    'logbook.assets.manage',
                    'logbook.manage',
                    'logbook.bookings.configure',
                ],
            },
            {
                // ADR-0036: which assets are booked internally or hired out.
                title: 'Booking rules',
                href: bookingRules(),
                icon: CalendarClock,
                permission: ['logbook.manage', 'logbook.bookings.configure'],
            },
            {
                // ADR-0035: operational rental tracking, no amounts.
                title: 'Rentals & hire',
                href: rentals(),
                icon: Handshake,
                permission: [
                    'logbook.rentals.view',
                    'logbook.rentals.manage',
                    'logbook.rentals.handover',
                    'logbook.rentals.close',
                    'logbook.reports.view',
                    'logbook.audit.view',
                    'logbook.manage',
                ],
            },
            {
                // ADR-0032: planned trips; managers plan, drivers start them.
                title: 'Trips',
                href: trips(),
                icon: Route,
                permission: [
                    'logbook.manage',
                    'logbook.entries.create',
                    'logbook.vehicles.operate',
                    'logbook.assets.manage',
                ],
            },
            {
                title: 'GPS routes',
                href: tracks(),
                icon: MapPin,
                permission: null,
            },
        ],
    },
    {
        // ADR-0040 O6 (brief §24): counts, their discrepancies and findings.
        title: 'Physical verification',
        items: [
            {
                title: 'Verification counts',
                href: verifications(),
                icon: ScanSearch,
                permission: [
                    'logbook.manage',
                    'logbook.assets.manage',
                    'logbook.assets.verify',
                    'logbook.audit.view',
                    'logbook.reports.view',
                ],
            },
        ],
    },
    {
        // ADR-0039 (brief §32 Governance): allocation limits and their exceptions.
        title: 'Governance',
        items: [
            {
                title: 'Approval rules',
                href: approvalRules(),
                icon: ListChecks,
                permission: ['logbook.manage'],
            },
            {
                title: 'Allocation rules',
                href: allocationRules(),
                icon: Scale,
                permission: [
                    'logbook.allocation_rules.manage',
                    'logbook.manage',
                    'logbook.policy_exceptions.request',
                    'logbook.policy_exceptions.approve',
                    'logbook.reports.view',
                    'logbook.audit.view',
                ],
            },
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
        title: 'Maintenance & condition',
        items: [
            {
                title: 'Maintenance',
                href: maintenance(),
                icon: Wrench,
                // Requesters, approvers, technicians and asset keepers; others see what they asked for.
                permission: null,
            },
            {
                title: 'Investigations',
                href: investigations(),
                icon: SearchCheck,
                // Investigators run them; auditors read them.
                permission: [
                    'logbook.investigations.manage',
                    'logbook.audit.view',
                ],
            },
        ],
    },
    {
        // ADR-0039 E (brief §24 Administration): import and, later, backups. Users and roles are on Central.
        title: 'Administration',
        items: [
            {
                title: 'Import',
                href: importsIndex(),
                icon: FileUp,
                permission: [
                    'logbook.assets.manage',
                    'logbook.manage',
                    'logbook.people.manage',
                    'logbook.organization.manage',
                ],
            },
            {
                // ADR-0039 E2: backups and their restoration tests.
                title: 'Backups',
                href: backupsIndex(),
                icon: DatabaseBackup,
                permission: ['logbook.manage', 'logbook.audit.view'],
            },
        ],
    },
    {
        title: 'Asset reports',
        items: [
            {
                // ADR-0039 D3: every report in one place (brief §25).
                title: 'Reporting centre',
                href: reportCenter(),
                icon: BarChart3,
                permission: ['logbook.reports.view'],
            },
            {
                title: 'Asset costs',
                href: costs(),
                icon: Coins,
                permission: [
                    'logbook.reports.view',
                    'logbook.assets.manage',
                    'logbook.manage',
                ],
            },
            {
                title: 'Booking report',
                href: bookingReport(),
                icon: Handshake,
                permission: ['logbook.reports.view'],
            },
            {
                title: 'Rental report',
                href: rentalReport(),
                icon: Handshake,
                permission: [
                    'logbook.rentals.manage',
                    'logbook.manage',
                    'logbook.reports.view',
                ],
            },
        ],
    },
    {
        // ADR-0028 phases 2 and 3: a page describing what is planned, nothing more.
        title: 'Coming soon',
        items: [
            {
                title: 'GPS devices',
                href: comingSoon('gps-devices'),
                icon: Radio,
                permission: 'logbook.manage',
            },
        ],
    },
];

/**
 * The sections the member may use, without empty groups.
 */
export function visibleNavigation(
    can: (permission: string) => boolean,
): NavGroup[] {
    return navigation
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
