import { Link } from '@inertiajs/react';
import { ActionButton } from '@/components/actions';
import { Badge } from '@/components/fields';
import { index as movements } from '@/routes/movements';
import * as resources from '@/routes/resources';

export type AssetRegisterInfo = {
    assetStatus: string;
    assetStatusLabel: string;
    serialFlagged: boolean;
    serialDuplicates: { id: string; label: string }[];
    serialReviewNote: string | null;
    lostAt: string | null;
    lostNote: string | null;
    lastVerifiedAt: string | null;
    invoiceReference: string | null;
    leaseReference: string | null;
    branch?: string | null;
    category?: string | null;
    subcategory?: string | null;
    assetTag?: string | null;
    canReview: boolean;
} | null;

const TONE: Record<
    string,
    'neutral' | 'info' | 'success' | 'warning' | 'danger'
> = {
    in_store: 'neutral',
    assigned: 'success',
    shared_use: 'info',
    in_transit: 'info',
    under_repair: 'warning',
    lost: 'danger',
    damaged: 'danger',
    retired: 'neutral',
    disposed: 'neutral',
};

/**
 * ADR-0039 C1: the asset's RFP status (derived from its records), its
 * serial-number review and loss, with the actions an officer may take.
 */
export function AssetRegisterPanel({
    resourceId,
    register,
}: {
    resourceId: string;
    register: AssetRegisterInfo;
}) {
    if (register === null) {
        return null;
    }

    return (
        <div className="mb-4 grid gap-2">
            <div className="flex flex-wrap items-center gap-2 text-sm">
                {register.branch && (
                    <span className="text-muted-foreground">
                        Branch {register.branch} ·
                    </span>
                )}
                {register.category && (
                    <span className="text-muted-foreground">
                        {register.category}
                        {register.subcategory && ` › ${register.subcategory}`} ·
                    </span>
                )}
                {register.assetTag && (
                    <span className="text-muted-foreground">
                        Tag {register.assetTag} ·
                    </span>
                )}
                <span className="text-muted-foreground">Status</span>
                <Badge tone={TONE[register.assetStatus] ?? 'neutral'}>
                    {register.assetStatusLabel}
                </Badge>
                {register.lastVerifiedAt && (
                    <span className="text-muted-foreground">
                        · last verified{' '}
                        {new Date(register.lastVerifiedAt).toLocaleDateString()}
                    </span>
                )}
                <Link
                    href={movements({ query: { asset: resourceId } }).url}
                    className="text-muted-foreground underline-offset-2 hover:underline"
                >
                    · movement history
                </Link>
                {register.canReview && register.lostAt === null && (
                    <ActionButton
                        url={resources.lost(resourceId).url}
                        label="Report lost"
                        reason="When and where was it last seen?"
                        variant="outline"
                    />
                )}
            </div>
            {register.lostAt && (
                <div className="flex flex-wrap items-center gap-2 rounded-md border border-[#f3b4b4] bg-[#fde6e6] px-3 py-2 text-sm text-[#8f1515]">
                    <span>
                        Reported lost on{' '}
                        {new Date(register.lostAt).toLocaleDateString()}:{' '}
                        {register.lostNote}. It is issued to nobody until found.
                    </span>
                    {register.canReview && (
                        <ActionButton
                            url={resources.found(resourceId).url}
                            label="Mark found"
                            reason="Where and how was it found?"
                            variant="outline"
                        />
                    )}
                </div>
            )}
            {register.serialFlagged && (
                <div className="flex flex-wrap items-center gap-2 rounded-md border border-[#f2d488] bg-[#fcf1cf] px-3 py-2 text-sm text-[#6b4600]">
                    <span>
                        Another asset has the same serial number
                        {register.serialDuplicates.length > 0 && (
                            <>
                                {': '}
                                {register.serialDuplicates.map((d, i) => (
                                    <span key={d.id}>
                                        {i > 0 && ', '}
                                        <Link
                                            href={resources.show(d.id).url}
                                            className="underline"
                                        >
                                            {d.label}
                                        </Link>
                                    </span>
                                ))}
                            </>
                        )}
                        . Check both labels before relying on it.
                    </span>
                    {register.canReview && (
                        <ActionButton
                            url={resources.serialReview(resourceId).url}
                            label="Mark reviewed"
                            reason="What did you find?"
                            variant="outline"
                        />
                    )}
                </div>
            )}
        </div>
    );
}
