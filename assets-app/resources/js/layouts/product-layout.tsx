import { Link, usePage } from '@inertiajs/react';
import { ModalRoot, ModalStackProvider } from '@inertiaui/modal-react';
import {
    ArrowLeft,
    Bell,
    BookOpen,
    Boxes,
    Building2,
    Settings,
} from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { AppShell } from '@miles/ui/shell/app-shell';
import type { ShellNavGroup } from '@miles/ui/shell/navigation';
import { activeItem, crumbsFor } from '@miles/ui/shell/navigation';
import { QuickSearch } from '@miles/ui/shell/quick-search';
import { ShellSidebar } from '@miles/ui/shell/sidebar';
import { UserMenu } from '@miles/ui/shell/user-menu';
import { ConfirmHost } from '@/components/dialogs';
import { useCan } from '@/lib/access';
import {
    assetsNavigation,
    logbooksNavigation,
    managementNavigation,
    organizationNavigation,
    visibleNavigation,
} from '@/lib/navigation';
import { index as notifications } from '@/routes/notifications';
import { logout } from '@/routes/platform';
import { overview as assetOverview } from '@/routes/resources';

/*
 * The app's four areas, each with its own sidebar (lib/navigation.ts):
 * Assets (the front door), Logbooks, the Organization and Management.
 * app.tsx picks the area from the page's name. An area's home is the
 * first link the member may use; the other areas they may use follow
 * under "Switch to".
 */
const AREAS = [
    { title: 'Assets', sections: assetsNavigation, icon: Boxes },
    { title: 'Logsheets', sections: logbooksNavigation, icon: BookOpen },
    {
        title: 'Organization',
        sections: organizationNavigation,
        icon: Building2,
        // Its own area, kept open beside the daily work.
        newTab: true,
    },
    { title: 'Management', sections: managementNavigation, icon: Settings },
] as const;

type Area = (typeof AREAS)[number]['title'];

/** Logbooks: log sheets, entries, review and recurring work; any page not placed elsewhere. */
export default function LogbooksLayout({ children }: PropsWithChildren) {
    return <Frame area="Logsheets">{children}</Frame>;
}

/** Assets: the register, movement, bookings, fleet, upkeep and policies. */
export function AssetsLayout({ children }: PropsWithChildren) {
    return <Frame area="Assets">{children}</Frame>;
}

/** The organization's structure: branches, departments, offices, stores, staff. */
export function OrganizationLayout({ children }: PropsWithChildren) {
    return <Frame area="Organization">{children}</Frame>;
}

/** Management: setup, rules and administration. */
export function ManagementLayout({ children }: PropsWithChildren) {
    return <Frame area="Management">{children}</Frame>;
}

/**
 * The product in the shell every Miles app shares (@miles/ui): the way
 * back to the workspace, the area's sections, search and sign-out.
 */
function Frame({ area, children }: PropsWithChildren<{ area: Area }>) {
    const { url, props } = usePage();
    const { product, workspace, user, flash, unread } = props;
    const can = useCan();
    const areas = AREAS.map((a) => ({
        ...a,
        groups: visibleNavigation(can, [...a.sections]),
    })).filter((a) => a.title === area || a.groups.length > 0);
    const current = areas.find((a) => a.title === area)!;
    // Someone who opens a page outside their links still gets a way home.
    const areaHome = current.groups[0]?.items[0]?.href ?? assetOverview();
    const switchTo: ShellNavGroup = {
        title: 'Switch to',
        items: areas
            .filter((a) => a !== current)
            .map((a) => ({
                title: a.title,
                href: a.groups[0].items[0].href,
                icon: a.icon,
                newTab: 'newTab' in a && a.newTab,
            })),
    };
    const groups =
        switchTo.items.length > 0
            ? [...current.groups, switchTo]
            : current.groups;
    // Switch-to links lead elsewhere, so they never mark this page as active.
    const active = activeItem(current.groups, url, areaHome);
    return (
        <ModalStackProvider>
            <AppShell
                expanded
                flash={flash.success}
                crumbs={crumbsFor(
                    {
                        label: area,
                        href:
                            typeof areaHome === 'string'
                                ? areaHome
                                : areaHome.url,
                    },
                    active,
                    areaHome,
                )}
                actions={
                    <>
                        <QuickSearch groups={groups} />
                        {user && (
                            <Link
                                href={notifications()}
                                aria-label={
                                    unread > 0
                                        ? `Notifications: ${unread} unread`
                                        : 'Notifications'
                                }
                                className="relative inline-flex size-10 items-center justify-center rounded-full hover:bg-muted"
                            >
                                <Bell className="size-5" />
                                {unread > 0 && (
                                    <span className="absolute top-0.5 right-0.5 min-w-4 rounded-full border-2 border-white bg-primary px-1 text-center text-[10px] leading-3.5 font-medium text-white">
                                        {unread > 99 ? '99+' : unread}
                                    </span>
                                )}
                            </Link>
                        )}
                        {user && (
                            <UserMenu
                                user={user}
                                links={
                                    workspace
                                        ? [
                                              {
                                                  label: `${workspace.name} home`,
                                                  href: workspace.url,
                                                  icon: ArrowLeft,
                                                  external: true,
                                              },
                                          ]
                                        : []
                                }
                                signOut={{
                                    label: `Sign out of ${product.name}`,
                                    ...logout.form(),
                                }}
                            />
                        )}
                    </>
                }
                sidebar={(onNavigate) => (
                    <ShellSidebar
                        label={area}
                        brand={{
                            title: product.name,
                            subtitle: area,
                            icon: BookOpen,
                            image: '/assets/images/logo.png',
                            href: assetOverview(),
                        }}
                        groups={groups}
                        active={active?.item ?? null}
                        onNavigate={onNavigate}
                    />
                )}
            >
                {children}
            </AppShell>
            <ModalRoot />
            <ConfirmHost />
        </ModalStackProvider>
    );
}
