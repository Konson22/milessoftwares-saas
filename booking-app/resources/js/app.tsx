import { createInertiaApp } from '@inertiajs/react';
import { putConfig } from '@inertiaui/modal-react';
import AppLayout from '@/layouts/app-layout';

// Dialogs (Inertia UI Modal): solid panel in the app's own colours.
putConfig({
    modal: {
        closeButton: true,
        closeExplicitly: false,
        closeOnClickOutside: true,
        maxWidth: '2xl',
        paddingClasses: 'p-5 sm:p-6',
        panelClasses: 'im-panel bg-card text-card-foreground border',
        position: 'center',
    },
});

const appName = 'Miles Booking';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: () => AppLayout,
    strictMode: true,
    progress: {
        color: '#0058f5',
    },
});
