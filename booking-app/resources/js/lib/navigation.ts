import {
    BarChart3,
    Bell,
    Boxes,
    Building2,
    CalendarDays,
    CheckSquare,
    ClipboardList,
    History,
    LayoutDashboard,
    ListChecks,
    Network,
    Settings,
    Users,
} from 'lucide-react';
import type { ShellNavItem } from '@miles/ui/shell/navigation';
import type { SharedProps } from '@/types';
import { appUrl } from '@/lib/url';

type Access = NonNullable<SharedProps['access']>;

type NavItem = ShellNavItem & { visible: (a: Access) => boolean };

const has = (a: Access, p: string) => a.permissions.includes(p);

const sections: { title: string; items: NavItem[] }[] = [
    {
        title: 'Overview',
        items: [
            {
                title: 'Dashboard',
                href: appUrl('/'),
                icon: LayoutDashboard,
                visible: (a) => has(a, 'dashboard.view'),
            },
            {
                title: 'Calendar',
                href: appUrl('/calendar'),
                icon: CalendarDays,
                visible: (a) => has(a, 'calendar.view'),
            },
        ],
    },
    {
        title: 'Reservations',
        items: [
            {
                title: 'All Bookings',
                href: appUrl('/bookings'),
                icon: ClipboardList,
                visible: (a) => a.seesAllBookings,
            },
            {
                title: 'My Bookings',
                href: appUrl('/my-bookings'),
                icon: ListChecks,
                visible: (a) => has(a, 'bookings.create'),
            },
            {
                title: 'Approvals',
                href: appUrl('/approvals'),
                icon: CheckSquare,
                visible: (a) => a.approves,
            },
        ],
    },
    {
        title: 'Resources',
        items: [
            {
                title: 'Resources',
                href: appUrl('/resources'),
                icon: Building2,
                visible: () => true,
            },
            {
                title: 'Resource Types',
                href: appUrl('/resource-types'),
                icon: Boxes,
                visible: (a) => has(a, 'resources.manage'),
            },
            {
                title: 'Departments',
                href: appUrl('/departments'),
                icon: Network,
                visible: (a) =>
                    has(a, 'departments.manage') ||
                    has(a, 'reports.view_all') ||
                    (has(a, 'reports.view') && a.managesResources),
            },
        ],
    },
    {
        title: 'Management',
        items: [
            {
                title: 'People',
                href: appUrl('/people'),
                icon: Users,
                visible: (a) => has(a, 'people.manage'),
            },
            {
                title: 'Reports and Analytics',
                href: appUrl('/reports'),
                icon: BarChart3,
                visible: (a) =>
                    has(a, 'reports.view_all') ||
                    has(a, 'reports.view') ||
                    has(a, 'reports.view_own'),
            },
            {
                title: 'Audit Trail',
                href: appUrl('/audit'),
                icon: History,
                visible: (a) => has(a, 'audit.view'),
            },
        ],
    },
    {
        title: 'System',
        items: [
            {
                title: 'Notifications',
                href: appUrl('/notifications'),
                icon: Bell,
                visible: () => true,
            },
            {
                title: 'Settings',
                href: appUrl('/settings'),
                icon: Settings,
                visible: (a) => has(a, 'settings.manage'),
            },
        ],
    },
];

/** The sections this person may open, without empty groups. */
export function visibleNavigation(access: Access | null) {
    if (!access) {
        return [];
    }

    return sections
        .map((group) => ({
            title: group.title,
            items: group.items
                .filter((item) => item.visible(access))
                .map(({ visible: _visible, ...item }) => item),
        }))
        .filter((group) => group.items.length > 0);
}
