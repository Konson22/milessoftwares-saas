import JsBarcode from 'jsbarcode';
import { useEffect, useRef } from 'react';

/**
 * A Code 128 barcode drawn in the browser (ADR-0039 C2). It carries the
 * asset ID only: never procurement or personal details.
 */
export function Barcode({
    value,
    height = 40,
    width = 1.4,
}: {
    value: string;
    height?: number;
    width?: number;
}) {
    const ref = useRef<SVGSVGElement>(null);

    useEffect(() => {
        if (ref.current === null) {
            return;
        }
        try {
            JsBarcode(ref.current, value, {
                format: 'CODE128',
                height,
                width,
                margin: 0,
                displayValue: false,
                background: '#ffffff',
                lineColor: '#000000',
            });
        } catch {
            // A code the format cannot hold leaves the label without a barcode.
        }
    }, [value, height, width]);

    return <svg ref={ref} role="img" aria-label={`Barcode ${value}`} />;
}
