import { Head, Link } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelHeader, PanelToolbar } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Input } from '@miles/ui/components/ui/input';
import { followUp, show } from '@/routes/fixed-assets';

type Asset = { id: string; number: string; name: string };

type Props = {
    months: number;
    service: (Asset & {
        dueOn: string;
        daysOverdue: number;
        lastJob: string;
    })[];
    verification: (Asset & { reason: string; lastOn: string | null })[];
};

/** Assets whose next service is due or late, and assets that need a physical check. */
export default function FollowUp({ months, service, verification }: Props) {
    const name = (asset: Asset) => (
        <Link
            href={show(asset.id)}
            className="font-medium underline-offset-2 hover:underline"
        >
            {asset.number} · {asset.name}
        </Link>
    );

    return (
        <>
            <Head title="Asset follow-up" />
            <PageHeader
                title="Asset follow-up"
                description="Services due within 30 days or overdue, and assets to verify. Log a service or a verification on the asset itself."
            />
            <Panel className="mb-3">
                <PanelHeader title="Services due" />
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Asset</TableHead>
                            <TableHead>Last job</TableHead>
                            <TableHead>Next service</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {service.length === 0 && (
                            <TableEmpty colSpan={3}>
                                No service is due.
                            </TableEmpty>
                        )}
                        {service.map((asset) => (
                            <TableRow key={asset.id}>
                                <TableCell>{name(asset)}</TableCell>
                                <TableCell>{asset.lastJob}</TableCell>
                                <TableCell>
                                    {asset.dueOn}{' '}
                                    {asset.daysOverdue > 0 && (
                                        <StatusBadge tone="danger">
                                            {asset.daysOverdue} days overdue
                                        </StatusBadge>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Panel>
            <Panel>
                <PanelToolbar>
                    <form
                        method="get"
                        action={followUp.url()}
                        className="flex items-end gap-2"
                    >
                        <label className="grid gap-1 text-xs font-medium text-muted-foreground">
                            Not verified in the last (months)
                            <Input
                                name="months"
                                type="number"
                                min={1}
                                max={60}
                                defaultValue={months}
                                className="w-28"
                                onBlur={(event) =>
                                    event.currentTarget.form?.submit()
                                }
                            />
                        </label>
                    </form>
                </PanelToolbar>
                <PanelHeader title="To verify" />
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Asset</TableHead>
                            <TableHead>Why</TableHead>
                            <TableHead>Last verified</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {verification.length === 0 && (
                            <TableEmpty colSpan={3}>
                                Every asset has been verified.
                            </TableEmpty>
                        )}
                        {verification.map((asset) => (
                            <TableRow key={asset.id}>
                                <TableCell>{name(asset)}</TableCell>
                                <TableCell>{asset.reason}</TableCell>
                                <TableCell>{asset.lastOn ?? '—'}</TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Panel>
        </>
    );
}
