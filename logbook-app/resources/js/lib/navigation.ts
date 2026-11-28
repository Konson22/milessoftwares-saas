import {
    BarChart3,
    BookOpen,
    Boxes,
    Building2,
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
    Handshake,
    Coins,
    QrCode,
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
} from 'lucide-react';
import type { ShellNavItem } from '@miles/ui/shell/navigation';
import { home } from '@/routes';
import { index as assignments } from '@/routes/assignments';
import { index as audit } from '@/routes/audit';
import { index as departments } from '@/routes/departments';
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
    templates as assetTypes,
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
        title: 'Asset management',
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
                title: 'Categories & types',
                href: assetTypes(),
                icon: Shapes,
                permission: ['logbook.manage', 'logbook.assets.manage'],
            },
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
                // ADR-0034 phase 3: requesters and approvers; receivers see their own.
                title: 'Transfers',
                href: transfers(),
                icon: ArrowLeftRight,
                permission: null,
            },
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
            {
                title: 'QR labels',
                href: labels(),
                icon: QrCode,
                permission: ['logbook.manage', 'logbook.assets.manage'],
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
        title: 'People & organization',
        items: [
            {
                title: 'People',
                href: people(),
                icon: UserCog,
                permission: 'logbook.people.manage',
            },
            {
                title: 'Departments',
                href: departments(),
                icon: Building2,
                permission: 'logbook.people.manage',
            },
        ],
    },
    {
        title: 'Asset reports',
        items: [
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
