import {
    ArrowLeftRight,
    BarChart3,
    Boxes,
    BookOpen,
    ClipboardCheck,
    ClipboardList,
    FileText,
    LayoutDashboard,
    MapPin,
    PackageCheck,
    Percent,
    Gift,
    ScanBarcode,
    ReceiptText,
    Settings2,
    ShoppingCart,
    Tags,
    Trash2,
    Truck,
    Undo2,
    Users,
    Wallet,
    Coins,
} from 'lucide-react';
import type { ShellNavItem } from '@miles/ui/shell/navigation';
import { home } from '@/routes';
import { edit as counterSettings } from '@/routes/counter-settings';
import { index as currencies } from '@/routes/currencies';
import { index as counts } from '@/routes/counts';
import { index as customers } from '@/routes/customers';
import { index as disposals } from '@/routes/disposals';
import { index as locations } from '@/routes/locations';
import { edit as loyalty } from '@/routes/loyalty';
import { index as orders } from '@/routes/orders';
import { index as priceLists } from '@/routes/price-lists';
import { index as products } from '@/routes/products';
import { index as promotions } from '@/routes/promotions';
import { index as purchaseOrders } from '@/routes/purchase-orders';
import { index as receipts } from '@/routes/receipts';
import { index as reports } from '@/routes/reports';
import { create as counter, index as sales } from '@/routes/sales';
import { index as serials } from '@/routes/serials';
import { index as stock } from '@/routes/stock';
import { index as supplierReturns } from '@/routes/supplier-returns';
import { index as suppliers } from '@/routes/suppliers';
import { index as tills } from '@/routes/tills';
import { index as transfers } from '@/routes/transfers';

export type NavItem = ShellNavItem & {
    /** Shown to members holding this catalog permission (or owners); null for everyone. */
    permission: string | null;
    /**
     * org: permission anywhere is enough (medicines, suppliers).
     * branch: only when working in a branch where the permission applies.
     */
    scope: 'org' | 'branch';
};

export type NavGroup = { title: string; items: NavItem[] };

/**
 * The shop's sections, in menu order.
 */
export const navigation: NavGroup[] = [
    {
        title: 'Overview',
        items: [
            {
                title: 'Dashboard',
                href: home(),
                icon: LayoutDashboard,
                permission: null,
                scope: 'org',
            },
            {
                title: 'Reports',
                href: reports(),
                icon: BarChart3,
                permission: 'retail.reports.view',
                scope: 'branch',
            },
        ],
    },
    {
        title: 'Counter',
        items: [
            {
                title: 'Counter',
                href: counter(),
                icon: ShoppingCart,
                permission: 'retail.sales.create',
                scope: 'branch',
            },
            {
                title: 'Sales',
                href: sales(),
                icon: ReceiptText,
                permission: 'retail.sales.view',
                scope: 'branch',
            },
            {
                title: 'Shifts',
                href: tills(),
                icon: Wallet,
                permission: 'retail.sales.create',
                scope: 'branch',
            },
            {
                title: 'Customers',
                href: customers(),
                icon: Users,
                permission: 'retail.customers.view',
                scope: 'branch',
            },
            {
                title: 'Counter settings',
                href: counterSettings(),
                icon: Settings2,
                permission: 'retail.sales.settings',
                scope: 'branch',
            },
            {
                title: 'Currencies',
                href: currencies(),
                icon: Coins,
                permission: 'retail.sales.settings',
                scope: 'org',
            },
        ],
    },
    {
        title: 'Wholesale',
        items: [
            {
                title: 'Orders',
                href: orders(),
                icon: FileText,
                permission: 'retail.orders.view',
                scope: 'branch',
            },
            {
                title: 'Price lists',
                href: priceLists(),
                icon: BookOpen,
                permission: 'retail.prices.manage',
                scope: 'org',
            },
            {
                title: 'Promotions',
                href: promotions(),
                icon: Percent,
                permission: 'retail.prices.manage',
                scope: 'org',
            },
            {
                title: 'Loyalty',
                href: loyalty(),
                icon: Gift,
                permission: 'retail.prices.manage',
                scope: 'org',
            },
        ],
    },
    {
        title: 'Inventory',
        items: [
            {
                title: 'Stock',
                href: stock(),
                icon: Boxes,
                permission: 'retail.stock.view',
                scope: 'branch',
            },
            {
                title: 'Shelves',
                href: locations(),
                icon: MapPin,
                permission: 'retail.stock.view',
                scope: 'branch',
            },
            {
                title: 'Stock counts',
                href: counts(),
                icon: ClipboardCheck,
                permission: 'retail.stock.view',
                scope: 'branch',
            },
            {
                title: 'Serial numbers',
                href: serials(),
                icon: ScanBarcode,
                permission: 'retail.stock.view',
                scope: 'branch',
            },
            {
                title: 'Transfers',
                href: transfers(),
                icon: ArrowLeftRight,
                permission: 'retail.stock.view',
                scope: 'branch',
            },
            {
                title: 'Write-offs',
                href: disposals(),
                icon: Trash2,
                permission: 'retail.stock.adjust',
                scope: 'branch',
            },
            {
                title: 'Products',
                href: products(),
                icon: Tags,
                permission: 'retail.products.view',
                scope: 'org',
            },
        ],
    },
    {
        title: 'Purchasing',
        items: [
            {
                title: 'Purchase orders',
                href: purchaseOrders(),
                icon: ClipboardList,
                permission: 'retail.purchasing.view',
                scope: 'branch',
            },
            {
                title: 'Goods received',
                href: receipts(),
                icon: PackageCheck,
                permission: 'retail.purchasing.view',
                scope: 'branch',
            },
            {
                title: 'Returns',
                href: supplierReturns(),
                icon: Undo2,
                permission: 'retail.purchasing.view',
                scope: 'branch',
            },
            {
                title: 'Suppliers',
                href: suppliers(),
                icon: Truck,
                permission: 'retail.purchasing.view',
                scope: 'org',
            },
        ],
    },
];

function itemVisible(
    item: NavItem,
    can: (permission: string) => boolean,
    canHere: (permission: string) => boolean,
    hasBranch: boolean,
): boolean {
    if (item.permission === null) {
        return true;
    }

    if (item.scope === 'org') {
        return can(item.permission);
    }

    return hasBranch && canHere(item.permission);
}

/**
 * The sections the member may use in this branch, without empty groups.
 */
export function visibleNavigation(
    can: (permission: string) => boolean,
    canHere: (permission: string) => boolean,
    hasBranch: boolean,
    groups: NavGroup[] = navigation,
): NavGroup[] {
    return groups
        .map((group) => ({
            ...group,
            items: group.items.filter((item) =>
                itemVisible(item, can, canHere, hasBranch),
            ),
        }))
        .filter((group) => group.items.length > 0);
}
