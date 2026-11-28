import { Head, router } from '@inertiajs/react';
import { Button } from '@miles/ui/components/ui/button';
import { SelectField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { QrImage } from '@/components/qr';
import type { Option } from '@/lib/logbook';
import { labels as labelsRoute } from '@/routes/resources';

type Props = {
    labels: { id: string; code: string; name: string; url: string }[];
    categories: Option[];
    category: string;
};

/**
 * Printable QR labels (ADR-0034 decision 8). The code holds a scan address
 * with a random token; the printed text is the asset code only.
 */
export default function Labels({ labels, categories, category }: Props) {
    return (
        <>
            <Head title="QR labels" />
            <div className="print:hidden">
                <PageHeader
                    title="QR labels"
                    description="Print and stick on the assets. Scanning opens the asset after sign-in, for people allowed to see it."
                    actions={
                        <Button onClick={() => window.print()}>Print</Button>
                    }
                />
                <SelectField
                    label="Category"
                    value={category}
                    onChange={(value) =>
                        router.get(
                            labelsRoute().url,
                            value ? { category: value } : {},
                            { preserveState: false },
                        )
                    }
                    options={categories}
                    empty="Every category"
                    className="mb-5 w-64"
                />
            </div>
            {labels.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No assets to label.
                </p>
            ) : (
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 print:grid-cols-4">
                    {labels.map((l) => (
                        <div
                            key={l.id}
                            className="flex flex-col items-center gap-1 rounded border bg-white p-3 text-black break-inside-avoid"
                        >
                            <QrImage value={l.url} size={112} />
                            <span className="font-mono text-sm font-semibold">
                                {l.code}
                            </span>
                        </div>
                    ))}
                </div>
            )}
        </>
    );
}
