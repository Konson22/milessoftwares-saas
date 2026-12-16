import { Head, Link } from '@inertiajs/react';
import { FileSignature } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Status } from '@/components/fields';
import type { Option } from '@/lib/procurement';
import { quantity } from '@/lib/procurement';
import { show } from '@/routes/frameworks';
import { show as requisition } from '@/routes/requisitions';
import { AgreementForm } from './show';

type Props = {
    agreements: {
        id: string;
        number: string;
        title: string;
        supplier: string;
        status: string;
        startsOn: string | null;
        endsOn: string | null;
        ceiling: string | null;
        used: string;
    }[];
    demand: {
        item: string;
        unit: string | null;
        quantity: string;
        requisitions: {
            id: string;
            number: string;
            department: string | null;
        }[];
    }[];
    suppliers: Option[];
    categories: Option[];
    currencies: string[];
    itemTypes: string[];
    canManage: boolean;
};

/**
 * Framework agreements (long-term arrangements, ADR-0044 Phase 6) and the
 * recurring demand that may justify one, or buying together.
 */
export default function Frameworks(props: Props) {
    const { agreements, demand, canManage } = props;
    const [adding, setAdding] = useState(false);

    return (
        <>
            <Head title="Framework agreements" />
            <PageHeader
                title="Framework agreements"
                description="Agreed prices from one supplier for a period; orders are called off against them."
                actions={
                    canManage ? (
                        <Button onClick={() => setAdding(true)}>
                            New agreement
                        </Button>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                {adding && (
                    <AgreementForm
                        agreement={null}
                        items={[]}
                        suppliers={props.suppliers}
                        categories={props.categories}
                        currencies={props.currencies}
                        itemTypes={props.itemTypes}
                        onDone={() => setAdding(false)}
                    />
                )}
                <Panel>
                    {agreements.length === 0 ? (
                        <EmptyState
                            icon={FileSignature}
                            title="No agreements yet"
                        >
                            Draft one here, or from an approved award on its
                            sourcing event.
                        </EmptyState>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Agreement</TableHead>
                                    <TableHead>Supplier</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead>Period</TableHead>
                                    <TableHead className="text-right">
                                        Ordered / ceiling
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {agreements.map((a) => (
                                    <TableRow key={a.id}>
                                        <TableCell>
                                            <Link
                                                href={show(a.id).url}
                                                className="font-medium hover:underline"
                                            >
                                                {a.number}
                                            </Link>
                                            <span className="ml-2">
                                                {a.title}
                                            </span>
                                        </TableCell>
                                        <TableCell>{a.supplier}</TableCell>
                                        <TableCell>
                                            <Status value={a.status} />
                                        </TableCell>
                                        <TableCell>
                                            {a.startsOn} – {a.endsOn}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {a.used} /{' '}
                                            {a.ceiling ?? 'no ceiling'}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </Panel>
                <Panel>
                    <PanelHeader
                        title="Recurring demand"
                        description="The same item on more than one approved requisition not yet being bought: join them on one sourcing event, or call them off an agreement."
                    />
                    {demand.length === 0 ? (
                        <EmptyState
                            icon={FileSignature}
                            title="Nothing repeats right now"
                        />
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Item</TableHead>
                                    <TableHead className="text-right">
                                        Total quantity
                                    </TableHead>
                                    <TableHead>Requisitions</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {demand.map((d) => (
                                    <TableRow key={`${d.item}|${d.unit}`}>
                                        <TableCell>{d.item}</TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {quantity(d.quantity)} {d.unit}
                                        </TableCell>
                                        <TableCell className="text-sm">
                                            {d.requisitions.map((r, i) => (
                                                <span key={r.id}>
                                                    {i > 0 && ', '}
                                                    <Link
                                                        href={
                                                            requisition(r.id)
                                                                .url
                                                        }
                                                        className="hover:underline"
                                                    >
                                                        {r.number}
                                                    </Link>
                                                    {r.department &&
                                                        ` (${r.department})`}
                                                </span>
                                            ))}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </Panel>
            </div>
        </>
    );
}
