import QRCode from 'qrcode';
import { useEffect, useState } from 'react';

/** A QR code drawn in the browser; the value never leaves the page. */
export function QrImage({
    value,
    size = 128,
}: {
    value: string;
    size?: number;
}) {
    const [src, setSrc] = useState<string | null>(null);

    useEffect(() => {
        let live = true;
        QRCode.toDataURL(value, {
            width: size * 2,
            margin: 1,
            errorCorrectionLevel: 'M',
            color: { dark: '#000000', light: '#ffffff' },
        }).then((url) => live && setSrc(url));

        return () => {
            live = false;
        };
    }, [value, size]);

    return src ? (
        <img src={src} width={size} height={size} alt="QR label" />
    ) : (
        <div style={{ width: size, height: size }} className="bg-muted" />
    );
}
