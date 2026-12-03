import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@miles/ui/components/ui/button';
import { Barcode } from '@/components/barcode';
import { SelectField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { QrImage } from '@/components/qr';
import type { Option } from '@/lib/logbook';
import { labels as labelsRoute } from '@/routes/resources';

type Props = {
    labels: { id: string; code: string; name: string; url: string }[];
    categories: Option[];
    locations: Option[];
    category: string;
    location: string;
};

/** Common label stock: width × height in millimetres and labels per A4 row. */
const SIZES: Record<
    string,
    { label: string; w: number; h: number; qr: number; bar: number }
> = {
    small: { label: 'Small 38 × 21 mm', w: 38, h: 21, qr: 56, bar: 18 },
    medium: { label: 'Medium 63.5 × 38 mm', w: 63.5, h: 38.1, qr: 92, bar: 30 },
    large: { label: 'Large 99 × 67 mm', w: 99.1, h: 67.7, qr: 160, bar: 48 },
};

/**
 * Printable asset labels (ADR-0034 decision 8; ADR-0039 C2). The QR code
 * holds a scan address with a random token, the barcode the asset ID; the
 * printed text is the asset ID (and the name if asked). Scanning opens
 * the asset after sign-in, for people allowed to see it.
 */
export default function Labels({
    labels,
    categories,
    locations,
    category,
    location,
}: Props) {
    const [content, setContent] = useState('both');
    const [size, setSize] = useState('medium');
    const [withName, setWithName] = useState(true);
    const s = SIZES[size];
    const filter = (patch: Record<string, string>) => {
        const query = Object.fromEntries(
            Object.entries({ category, location, ...patch }).filter(
                ([, v]) => v !== '',
            ),
        );
        router.get(labelsRoute().url, query, { preserveState: true });
    };

    return (
        <>
            <Head title="Asset labels" />
            <style>{`@media print { @page { size: A4; margin: 8mm; } }`}</style>
            <div className="print:hidden">
                <PageHeader
                    title="Asset labels"
                    description="Print on label sheets and stick on the assets. Scanning opens the asset after sign-in, for people allowed to see it; no purchase or personal details are on the label."
                    actions={
                        <Button
                            onClick={() => window.print()}
                            disabled={labels.length === 0}
                        >
                            Print {labels.length} label(s)
                        </Button>
                    }
                />
                <div className="mb-5 grid gap-3 sm:grid-cols-5">
                    <SelectField
                        label="Category"
                        value={category}
                        onChange={(value) => filter({ category: value })}
                        options={categories}
                        empty="Every category"
                    />
                    <SelectField
                        label="Location"
                        value={location}
                        onChange={(value) => filter({ location: value })}
                        options={locations}
                        empty="Everywhere"
                    />
                    <SelectField
                        label="Code"
                        value={content}
                        onChange={setContent}
                        options={[
                            { value: 'both', label: 'QR code and barcode' },
                            { value: 'qr', label: 'QR code only' },
                            { value: 'barcode', label: 'Barcode only' },
                        ]}
                    />
                    <SelectField
                        label="Label size"
                        value={size}
                        onChange={setSize}
                        options={Object.entries(SIZES).map(([value, v]) => ({
                            value,
                            label: v.label,
                        }))}
                    />
                    <label className="flex items-end gap-2 pb-2 text-sm">
                        <input
                            type="checkbox"
                            checked={withName}
                            onChange={(e) => setWithName(e.target.checked)}
                        />
                        Print the asset name
                    </label>
                </div>
            </div>
            {labels.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No assets to label.
                </p>
            ) : (
                <div className="flex flex-wrap gap-[2mm]">
                    {labels.map((l) => (
                        <div
                            key={l.id}
                            style={{ width: `${s.w}mm`, height: `${s.h}mm` }}
                            className="flex items-center justify-center gap-2 overflow-hidden border border-[#d0d5dd] bg-white p-[1.5mm] text-black break-inside-avoid print:border-[#e4e7ec]"
                        >
                            {content !== 'barcode' && (
                                <QrImage value={l.url} size={s.qr} />
                            )}
                            <div className="flex min-w-0 flex-col items-center">
                                {content !== 'qr' && (
                                    <Barcode
                                        value={l.code}
                                        height={s.bar}
                                        width={size === 'small' ? 1 : 1.4}
                                    />
                                )}
                                <span className="font-mono text-[9pt] leading-tight font-semibold">
                                    {l.code}
                                </span>
                                {withName && size !== 'small' && (
                                    <span className="max-w-full truncate text-[7pt] leading-tight">
                                        {l.name}
                                    </span>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </>
    );
}
