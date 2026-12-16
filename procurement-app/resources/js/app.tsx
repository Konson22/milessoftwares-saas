import { createInertiaApp } from '@inertiajs/react';
import ProductLayout from '@/layouts/product-layout';
import SupplierLayout from '@/layouts/supplier-layout';

const appName = import.meta.env.VITE_APP_NAME || 'Tatook Procurement';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    // ADR-0044: the supplier portal has its own frame, without the organization's sections.
    layout: (name: string) =>
        name.startsWith('supplier-portal/') ? SupplierLayout : ProductLayout,
    strictMode: true,
    progress: {
        color: '#4B5563',
    },
});
