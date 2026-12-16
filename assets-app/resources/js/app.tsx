import { createInertiaApp } from '@inertiajs/react';
import { putConfig } from '@inertiaui/modal-react';
import LogbooksLayout, {
    AssetsLayout,
    ManagementLayout,
    OrganizationLayout,
} from '@/layouts/product-layout';

// Dialogs (Inertia UI Modal): solid panel in the app's own colours.
putConfig({
    modal: {
        closeButton: true,
        closeExplicitly: false,
        closeOnClickOutside: true,
        maxWidth: '2xl',
        paddingClasses: 'p-5 sm:p-6',
        panelClasses: 'im-panel bg-card text-card-foreground rounded-md border',
        position: 'center',
    },
});

// Pages by area (lib/navigation), checked in this order; a page in no list is a Logbooks page.
const MANAGEMENT_PAGES = [
    'resources/classification',
    'resources/templates',
    'resources/labels',
    'resources/booking',
    'imports/',
    'allocation-rules/',
    'approval-rules/',
    'assignments/',
    'shifts/',
    'people/',
    'organization/access',
    'backups/',
    'audit/',
];
const ORGANIZATION_PAGES = ['organization/', 'departments/'];
const ASSET_PAGES = [
    'resources/',
    'requests/',
    'approvals/',
    'handovers/',
    'checkouts/',
    'transfers/',
    'movements/',
    'rentals/',
    'trips/',
    'tracks/',
    'integrations/',
    'maintenance/',
    'exceptions/',
    'investigations/',
    'verifications/',
    'asset-policies/',
    'policy-exceptions/',
    'reports/center',
    'reports/costs',
    'reports/bookings',
    'reports/rentals',
];

const appName = import.meta.env.VITE_APP_NAME || 'Miles Assets Management';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name: string) =>
        MANAGEMENT_PAGES.some((page) => name.startsWith(page))
            ? ManagementLayout
            : ORGANIZATION_PAGES.some((page) => name.startsWith(page))
              ? OrganizationLayout
              : ASSET_PAGES.some((page) => name.startsWith(page))
                ? AssetsLayout
                : LogbooksLayout,
    strictMode: true,
    progress: {
        color: '#4B5563',
    },
});
