import type { ReactNode } from 'react';
import { cn } from '@miles/ui/lib/utils';

export type LetterheadData = {
    name: string;
    logo: string | null;
    branch: string | null;
    address: string | null;
    phone: string | null;
    email: string | null;
    taxId: string | null;
    footer: string | null;
};

/**
 * The organisation's letterhead as it prints: logo, name, station and
 * contact lines on the left, the document's title and facts on the right,
 * then a navy rule. The printed copy is
 * resources/views/documents/partials/letterhead.blade.php; keep the two
 * alike. Logo and details are set in Settings → documents.
 */
export function Letterhead({
    data,
    title,
    number,
    facts = [],
    className,
}: {
    data: LetterheadData;
    title?: string;
    number?: string;
    facts?: [label: string, value: ReactNode][];
    className?: string;
}) {
    return (
        <header className={cn('border-b-2 border-[#0f2a4a] pb-4', className)}>
            <div className="flex flex-col gap-4 sm:flex-row sm:justify-between">
                <div className="min-w-0 text-sm">
                    {data.logo && (
                        <img
                            src={data.logo}
                            alt=""
                            className="mb-2 max-h-16 max-w-52 object-contain"
                        />
                    )}
                    <p className="text-base font-bold text-[#0f2a4a]">
                        {data.name}
                    </p>
                    {data.branch && <p>{data.branch}</p>}
                    <div className="text-muted-foreground">
                        {data.address && (
                            <p className="whitespace-pre-line">
                                {data.address}
                            </p>
                        )}
                        {data.phone && <p>{data.phone}</p>}
                        {data.email && <p>{data.email}</p>}
                        {data.taxId && <p>Tax ID {data.taxId}</p>}
                    </div>
                </div>
                {title && (
                    <div className="text-sm sm:text-right">
                        <p className="text-2xl font-bold tracking-wide text-[#0f2a4a] uppercase">
                            {title}
                        </p>
                        {number && <p className="mb-2">No. {number}</p>}
                        <dl className="grid grid-cols-[auto_auto] gap-x-3 gap-y-0.5 sm:justify-end">
                            {facts.map(([label, value]) => (
                                <div key={label} className="contents">
                                    <dt className="text-muted-foreground sm:text-right">
                                        {label}
                                    </dt>
                                    <dd className="sm:text-right">{value}</dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                )}
            </div>
        </header>
    );
}

/** The footer line under a printed document. */
export function LetterheadFooter({ data }: { data: LetterheadData }) {
    if (!data.footer) {
        return null;
    }

    return (
        <p className="mt-6 border-t pt-2 text-center text-xs whitespace-pre-line text-muted-foreground">
            {data.footer}
        </p>
    );
}
