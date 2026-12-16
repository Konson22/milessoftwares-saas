import { Head, usePage } from '@inertiajs/react';
import { Layers } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { ActionButton } from '@/components/actions';
import { Errors, Status } from '@/components/fields';
import { apply, withdraw } from '@/routes/supplier/pools';

type Props = {
    pools: {
        id: string;
        name: string;
        category: string | null;
        description: string | null;
        criteria: string;
        validUntil: string | null;
        open: boolean;
        membership: string | null;
        decisionNote: string | null;
        missing: string[];
    }[];
};

/**
 * Supplier pools (ADR-0044 Phase 5): open for applications all the time;
 * admitted members are invited to every competition the pool runs.
 */
export default function SupplierPools({ pools }: Props) {
    const errors = usePage().props.errors as Record<string, string>;

    return (
        <>
            <Head title="Supplier pools" />
            <PageHeader
                title="Supplier pools"
                description="Apply once; when admitted, you are invited to every competition the pool runs."
            />
            <div className="grid gap-6">
                <Errors errors={errors} />
                {pools.length === 0 && (
                    <Panel>
                        <EmptyState icon={Layers} title="No pools are open" />
                    </Panel>
                )}
                {pools.map((pool) => (
                    <Panel key={pool.id}>
                        <PanelHeader
                            title={pool.name}
                            description={[
                                pool.category,
                                pool.validUntil &&
                                    `open until ${pool.validUntil}`,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        />
                        <PanelBody className="grid gap-3 text-sm">
                            {pool.description && <p>{pool.description}</p>}
                            <div>
                                <p className="font-medium">
                                    Admission criteria
                                </p>
                                <p className="whitespace-pre-line">
                                    {pool.criteria}
                                </p>
                            </div>
                            {pool.missing.length > 0 && (
                                <p>
                                    Documents still needed (verified and in
                                    date): {pool.missing.join(', ')}.
                                </p>
                            )}
                            <div className="flex flex-wrap items-center gap-3">
                                {pool.membership && (
                                    <Status value={pool.membership} />
                                )}
                                {pool.decisionNote && (
                                    <span>{pool.decisionNote}</span>
                                )}
                                {pool.open &&
                                    ![
                                        'applied',
                                        'admitted',
                                        'suspended',
                                    ].includes(pool.membership ?? '') && (
                                        <ActionButton
                                            url={apply(pool.id).url}
                                            label="Apply"
                                        />
                                    )}
                                {['applied', 'admitted', 'suspended'].includes(
                                    pool.membership ?? '',
                                ) && (
                                    <ActionButton
                                        url={withdraw(pool.id).url}
                                        label="Leave the pool"
                                        variant="outline"
                                    />
                                )}
                            </div>
                        </PanelBody>
                    </Panel>
                ))}
            </div>
        </>
    );
}
