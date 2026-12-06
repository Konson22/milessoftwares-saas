import { Head, Link, usePage } from '@inertiajs/react';
import {
    Banknote,
    Droplets,
    Fuel,
    ReceiptText,
    ShieldCheck,
    Truck,
    Users,
} from 'lucide-react';
import { PageHeader } from '@miles/ui/components/page-header';
import { StatCard } from '@miles/ui/components/stat-card';
import { cn } from '@miles/ui/lib/utils';
import { formatMoney } from '@/lib/money';
import { useMoney } from '@/lib/use-money';
import { desk as deskRoute } from '@/routes/cash';
import { index as ordersIndex } from '@/routes/orders';
import { index as sales } from '@/routes/sales';
import { index as settings } from '@/routes/settings';
import { index as shifts } from '@/routes/shifts';
import { index as tanks } from '@/routes/tanks';

type Props = {
    station: {
        code: string;
        hours: string | null;
        collectionMode: string;
        active: boolean;
        main: boolean;
    } | null;
    shift: { id: string; number: string; status: string } | null;
    today: { count: number; total_minor: number; milli: number } | null;
    lowTanks: number | null;
    pendingApprovals: number | null;
    creditMinor: number | null;
    cashDesk: {
        waiting: number;
        waitingByCurrency: Record<string, number>;
        receivedToday: Record<string, number>;
    } | null;
    orders: {
        requested: number;
        scheduled: number;
        loaded: number;
        dueOnDelivery: number;
    } | null;
    canSetup: boolean;
};

const byCurrency = (amounts: Record<string, number>) =>
    Object.entries(amounts)
        .map(([code, minor]) => formatMoney(minor, code))
        .join(' · ');

export default function Home({
    station,
    shift,
    today,
    lowTanks,
    pendingApprovals,
    creditMinor,
    cashDesk,
    orders,
    canSetup,
}: Props) {
    const { workspace, user, branch, currency } = usePage().props;
    const money = useMoney();

    return (
        <>
            <Head title="Home" />
            <PageHeader
                title={branch?.name ?? 'Petrol Station'}
                description={`Welcome, ${user?.name}.${workspace ? ` ${workspace.name}.` : ''}${station ? ` Station ${station.code}.` : ''}${station?.main ? ' Main branch.' : ''}`}
            />

            {station === null && canSetup && (
                <p className="mb-4 text-sm">
                    This branch is not a station yet.{' '}
                    <Link href={settings()} className="underline">
                        Set it up
                    </Link>
                    .
                </p>
            )}

            {cashDesk && (
                <Link
                    href={deskRoute()}
                    className={cn(
                        'mb-4 flex flex-wrap items-center gap-4 rounded-xl border p-4 shadow-sm transition-colors',
                        cashDesk.waiting > 0
                            ? 'border-amber-300 bg-amber-50 hover:bg-amber-100'
                            : 'bg-card hover:bg-slate-50',
                    )}
                >
                    <span
                        aria-hidden
                        className={cn(
                            'flex size-12 items-center justify-center rounded-xl',
                            cashDesk.waiting > 0
                                ? 'bg-amber-500 text-white'
                                : 'bg-blue-600 text-white',
                        )}
                    >
                        <Banknote className="size-6" />
                    </span>
                    <div className="min-w-0 flex-1">
                        <p className="text-base font-semibold">
                            {cashDesk.waiting > 0
                                ? `${cashDesk.waiting} hand-in${cashDesk.waiting === 1 ? '' : 's'} from attendants to count`
                                : 'Cash desk'}
                        </p>
                        <p className="text-sm text-slate-600">
                            {cashDesk.waiting > 0
                                ? `Declared ${byCurrency(cashDesk.waitingByCurrency)}. Count it and confirm.`
                                : "Receive the attendants' cash here when they hand it in."}
                            {Object.keys(cashDesk.receivedToday).length > 0 &&
                                ` Received today: ${byCurrency(cashDesk.receivedToday)}.`}
                        </p>
                    </div>
                    <span className="text-sm font-medium text-primary">
                        Open the cash desk
                    </span>
                </Link>
            )}

            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <StatCard
                    label="Open shift"
                    value={shift?.number ?? 'None'}
                    hint={shift ? shift.status : 'Open a shift before selling'}
                    icon={Fuel}
                    accent="blue"
                    href={shifts()}
                />
                {today && (
                    <StatCard
                        label="Today's sales"
                        value={money(today.total_minor)}
                        hint={`${today.count} receipts`}
                        icon={ReceiptText}
                        accent="blue"
                        href={sales()}
                    />
                )}
                {lowTanks !== null && (
                    <StatCard
                        label="Low tanks"
                        value={lowTanks}
                        hint="At or below the station threshold"
                        icon={Droplets}
                        accent="amber"
                        href={tanks()}
                    />
                )}
                {pendingApprovals !== null && (
                    <StatCard
                        label="Closings to approve"
                        value={pendingApprovals}
                        hint="Submitted or under review"
                        icon={ShieldCheck}
                        accent="amber"
                        href={shifts()}
                    />
                )}
                {orders && (
                    <StatCard
                        label="Fuel orders"
                        value={
                            orders.requested + orders.scheduled + orders.loaded
                        }
                        hint={`${orders.requested} new · ${orders.loaded} on the road${orders.dueOnDelivery > 0 ? ` · ${orders.dueOnDelivery} cash to collect` : ''}`}
                        icon={Truck}
                        accent={
                            orders.requested > 0 || orders.dueOnDelivery > 0
                                ? 'amber'
                                : 'blue'
                        }
                        href={ordersIndex()}
                    />
                )}
                {creditMinor !== null && (
                    <StatCard
                        label="Credit outstanding"
                        value={money(creditMinor)}
                        hint={`Across ${workspace?.name ?? 'the company'}`}
                        icon={Users}
                        accent="blue"
                    />
                )}
            </div>
            {currency === null && station?.hours && (
                <p className="mt-4 text-sm text-muted-foreground">
                    Hours: {station.hours}
                </p>
            )}
        </>
    );
}
