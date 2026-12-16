import { Link, usePage } from '@inertiajs/react';
import { ButtonLink } from '@/components/ui';
import { ModalRoot, ModalStackProvider } from '@inertiaui/modal-react';
import {
    ArrowLeft,
    Bell,
    CalendarCheck,
    CalendarPlus,
    UserRound,
} from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { AppShell } from '@miles/ui/shell/app-shell';
import { activeItem, crumbsFor } from '@miles/ui/shell/navigation';
import { QuickSearch } from '@miles/ui/shell/quick-search';
import { ShellSidebar } from '@miles/ui/shell/sidebar';
import { UserMenu } from '@miles/ui/shell/user-menu';
import { ConfirmHost } from '@/components/dialogs';
import { visibleNavigation } from '@/lib/navigation';
import { appUrl } from '@/lib/url';

/**
 * The signed-in frame: the shared Miles shell with Miles Booking's sections
 * (filtered by permission), a quick "New booking" action, the notification
 * bell and the user menu (back to the workspace, sign out of Booking).
 */
export default function AppLayout({ children }: PropsWithChildren) {
    const { url, props } = usePage();
    const { user, organization, workspace, access, counts, flash } = props;
    const groups = visibleNavigation(access);
    const active = activeItem(groups, url, appUrl('/'));
    const canBook = access?.permissions.includes('bookings.create');

    return (
        <ModalStackProvider>
            <AppShell
                expanded
                flash={flash.success}
                crumbs={crumbsFor(
                    { label: 'Miles Booking', href: appUrl('/') },
                    active,
                    appUrl('/'),
                )}
                actions={
                    <>
                        <QuickSearch groups={groups} />
                        {canBook && (
                            <ButtonLink
                                href={appUrl('/bookings/create')}
                                aria-label="New booking"
                                className="px-2 sm:px-3"
                            >
                                <CalendarPlus className="size-4" aria-hidden />
                                <span className="hidden sm:inline">
                                    New booking
                                </span>
                            </ButtonLink>
                        )}
                        <Link
                            href={appUrl('/notifications')}
                            className="relative grid size-8 place-items-center text-muted-foreground hover:bg-accent hover:text-foreground"
                            aria-label={`Notifications${counts?.unread ? `, ${counts.unread} unread` : ''}`}
                        >
                            <Bell className="size-5" aria-hidden />
                            {counts && counts.unread > 0 && (
                                <span className="absolute -top-0.5 -right-0.5 grid h-4 min-w-4 place-items-center rounded-full bg-red-600 px-1 text-[10px] font-semibold text-white">
                                    {counts.unread > 99 ? '99+' : counts.unread}
                                </span>
                            )}
                        </Link>
                        {user && (
                            <UserMenu
                                user={{
                                    name: user.name,
                                    email: user.email ?? '',
                                }}
                                subtitle={user.role}
                                links={[
                                    {
                                        label: 'My profile',
                                        href: appUrl('/profile'),
                                        icon: UserRound,
                                    },
                                    ...(workspace
                                        ? [
                                              {
                                                  label: `${workspace.name} home`,
                                                  href: workspace.url,
                                                  icon: ArrowLeft,
                                                  external: true,
                                              },
                                          ]
                                        : []),
                                ]}
                                signOut={{
                                    label: 'Sign out of Miles Booking',
                                    action: appUrl('/logout'),
                                    method: 'post',
                                }}
                            />
                        )}
                    </>
                }
                sidebar={(onNavigate) => (
                    <ShellSidebar
                        label="Miles Booking"
                        brand={{
                            title: 'Miles Booking',
                            subtitle: organization.name,
                            icon: CalendarCheck,
                            image: organization.logo ?? undefined,
                            href: appUrl('/'),
                        }}
                        groups={groups}
                        active={active?.item ?? null}
                        onNavigate={onNavigate}
                        footer={
                            <p className="px-2 py-1 text-[11px] leading-tight text-sidebar-foreground">
                                Booking and reservations
                                <br />
                                Miles Global Softwares
                            </p>
                        }
                    />
                )}
            >
                {children}
            </AppShell>
            <ConfirmHost />
            <ModalRoot />
        </ModalStackProvider>
    );
}
