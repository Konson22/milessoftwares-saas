import { usePage } from '@inertiajs/react';
import { Building2, Home, Layers, Truck } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { AppShell } from '@miles/ui/shell/app-shell';
import { activeItem, crumbsFor } from '@miles/ui/shell/navigation';
import type { ShellNavGroup } from '@miles/ui/shell/navigation';
import { ShellSidebar } from '@miles/ui/shell/sidebar';
import { UserMenu } from '@miles/ui/shell/user-menu';
import { company, home, logout, pools } from '@/routes/supplier';

type Portal = {
    user: { name: string; email: string };
    company: { id: string; name: string; role: string } | null;
};

/**
 * The supplier portal (ADR-0044) in the shared shell: the person's company,
 * its competitions, orders and pools. Nothing of the organization's own
 * sections; the server decides what each page shows.
 */
export default function SupplierLayout({ children }: PropsWithChildren) {
    const { url, props } = usePage();
    const portal = (props as unknown as { supplierPortal?: Portal })
        .supplierPortal;
    const workspace = props.workspace;
    const groups: ShellNavGroup[] = [
        {
            title: 'Supplier portal',
            items: [
                { title: 'Home', href: home(), icon: Home },
                ...(portal?.company
                    ? [
                          {
                              title: 'Company',
                              href: company(),
                              icon: Building2,
                          },
                          {
                              title: 'Supplier pools',
                              href: pools(),
                              icon: Layers,
                          },
                      ]
                    : []),
            ],
        },
    ];
    const active = activeItem(groups, url, home());
    const title = workspace
        ? `${workspace.name} supplier portal`
        : 'Supplier portal';

    return (
        <AppShell
            flash={props.flash.success}
            crumbs={crumbsFor(
                { label: title, href: home().url },
                active,
                home(),
            )}
            actions={
                portal && (
                    <UserMenu
                        user={portal.user}
                        subtitle={portal.company?.name ?? title}
                        links={[]}
                        signOut={{ label: 'Sign out', ...logout.form() }}
                    />
                )
            }
            sidebar={(onNavigate) => (
                <ShellSidebar
                    label={title}
                    brand={{
                        title,
                        subtitle: portal?.company?.name,
                        icon: Truck,
                        href: home(),
                    }}
                    groups={groups}
                    active={active?.item ?? null}
                    onNavigate={onNavigate}
                />
            )}
        >
            {children}
        </AppShell>
    );
}
