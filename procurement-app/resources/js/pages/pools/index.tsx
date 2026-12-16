import { Head, Link } from '@inertiajs/react';
import { Layers } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel } from '@miles/ui/components/panel';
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
import { show } from '@/routes/pools';
import { PoolForm } from './show';

type Props = {
    enabled: boolean;
    pools: {
        id: string;
        name: string;
        category: string | null;
        status: string;
        validUntil: string | null;
        admitted: number;
        waiting: number;
    }[];
    categories: Option[];
    documentTypes: Option[];
    canManage: boolean;
};

/**
 * Dynamic supplier pools (ADR-0044 Phase 5): qualified suppliers apply at
 * any time against published criteria; a competition drawn on a pool is
 * open to its admitted members. Used once switched on in Settings.
 */
export default function Pools({
    enabled,
    pools,
    categories,
    documentTypes,
    canManage,
}: Props) {
    const [adding, setAdding] = useState(false);

    return (
        <>
            <Head title="Supplier pools" />
            <PageHeader
                title="Supplier pools"
                description="Pools of admitted suppliers that stay open for applications; their competitions invite the members."
                actions={
                    enabled && canManage ? (
                        <Button onClick={() => setAdding(true)}>
                            New pool
                        </Button>
                    ) : undefined
                }
            />
            <div className="grid gap-6">
                {!enabled && (
                    <p className="text-sm text-muted-foreground">
                        Supplier pools are switched off. An administrator turns
                        them on in Settings, once the organization has approved
                        their use.
                    </p>
                )}
                {adding && (
                    <PoolForm
                        pool={null}
                        categories={categories}
                        documentTypes={documentTypes}
                        onDone={() => setAdding(false)}
                    />
                )}
                <Panel>
                    {pools.length === 0 ? (
                        <EmptyState icon={Layers} title="No pools yet" />
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Pool</TableHead>
                                    <TableHead>Category</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead className="text-right">
                                        Admitted
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Waiting
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {pools.map((p) => (
                                    <TableRow key={p.id}>
                                        <TableCell>
                                            <Link
                                                href={show(p.id).url}
                                                className="font-medium hover:underline"
                                            >
                                                {p.name}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            {p.category ?? '—'}
                                        </TableCell>
                                        <TableCell>
                                            <Status value={p.status} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {p.admitted}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {p.waiting}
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
