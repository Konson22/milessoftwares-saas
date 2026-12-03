import { Head, router } from '@inertiajs/react';
import { Camera, ScanLine } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { PageHeader } from '@/components/page-header';
import { lookup } from '@/routes/resources/scan';

type Match = { id: string; label: string; url: string };

/** The browser's own barcode reader, where it has one (Chrome on Android, Edge, Safari 17+). */
type Detector = {
    detect: (source: HTMLVideoElement) => Promise<{ rawValue: string }[]>;
};
declare global {
    interface Window {
        BarcodeDetector?: new (options?: { formats?: string[] }) => Detector;
    }
}

/**
 * Find an asset by scanning or typing (ADR-0039 C2, brief §9): a USB or
 * Bluetooth scanner types into the box and presses Enter; a phone uses its
 * camera where the browser can read codes; anyone can type the asset ID,
 * barcode or serial number. Only assets the member may see are found.
 */
export default function Scan() {
    const [value, setValue] = useState('');
    const [message, setMessage] = useState<string | null>(null);
    const [matches, setMatches] = useState<Match[]>([]);
    const [busy, setBusy] = useState(false);
    const [camera, setCamera] = useState(false);
    const input = useRef<HTMLInputElement>(null);
    const video = useRef<HTMLVideoElement>(null);
    const canDetect =
        typeof window !== 'undefined' && window.BarcodeDetector !== undefined;

    const find = async (term: string) => {
        const q = term.trim();
        if (q === '' || busy) {
            return;
        }
        setBusy(true);
        setMessage(null);
        setMatches([]);
        try {
            const res = await fetch(lookup({ query: { q } }).url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const body = await res.json().catch(() => ({}));
            if (!res.ok) {
                setMessage(body.message ?? 'Nothing found for this code.');
            } else if (body.matches.length === 1) {
                router.visit(body.matches[0].url);
            } else {
                setMatches(body.matches);
            }
        } catch {
            setMessage(
                'The connection dropped. Check the network and scan again.',
            );
        } finally {
            setBusy(false);
            setValue('');
            input.current?.focus();
        }
    };

    useEffect(() => {
        if (!camera || !window.BarcodeDetector) {
            return;
        }
        let stream: MediaStream | null = null;
        let stop = false;
        const detector = new window.BarcodeDetector({
            formats: [
                'qr_code',
                'code_128',
                'code_39',
                'ean_13',
                'ean_8',
                'upc_a',
                'data_matrix',
            ],
        });
        (async () => {
            try {
                stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: 'environment' },
                });
                if (video.current === null) {
                    return;
                }
                video.current.srcObject = stream;
                await video.current.play();
                while (!stop) {
                    const codes = await detector
                        .detect(video.current)
                        .catch(() => []);
                    if (codes.length > 0) {
                        stop = true;
                        setCamera(false);
                        void find(codes[0].rawValue);
                        break;
                    }
                    await new Promise((r) => setTimeout(r, 250));
                }
            } catch {
                setMessage(
                    'The camera could not be opened. Allow camera access, or type the code.',
                );
                setCamera(false);
            }
        })();

        return () => {
            stop = true;
            stream?.getTracks().forEach((t) => t.stop());
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [camera]);

    return (
        <>
            <Head title="Scan" />
            <PageHeader
                title="Scan an asset"
                description="Scan its label with a scanner or the camera, or type its asset ID, barcode or serial number."
            />
            <Panel>
                <PanelBody className="grid gap-4">
                    <form
                        className="flex flex-wrap gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void find(value);
                        }}
                    >
                        <input
                            ref={input}
                            autoFocus
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                            placeholder="Scan or type a code"
                            aria-label="Asset code"
                            className="h-10 min-w-64 flex-1 rounded-md border px-3 font-mono"
                        />
                        <Button type="submit" disabled={busy}>
                            <ScanLine className="size-4" /> Find
                        </Button>
                        {canDetect && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCamera(!camera)}
                            >
                                <Camera className="size-4" />{' '}
                                {camera ? 'Stop camera' : 'Use camera'}
                            </Button>
                        )}
                    </form>
                    {!canDetect && (
                        <p className="text-xs text-muted-foreground">
                            This browser cannot read codes from the camera: use
                            a scanner, the phone's camera app on the QR label,
                            or type the code.
                        </p>
                    )}
                    {camera && (
                        <video
                            ref={video}
                            muted
                            playsInline
                            className="w-full max-w-md rounded-md border bg-black"
                        />
                    )}
                    {message && (
                        <p className="text-sm text-destructive">{message}</p>
                    )}
                    {matches.length > 1 && (
                        <div className="grid gap-1 text-sm">
                            <p>Several assets share this code:</p>
                            {matches.map((m) => (
                                <a
                                    key={m.id}
                                    href={m.url}
                                    className="underline"
                                >
                                    {m.label}
                                </a>
                            ))}
                        </div>
                    )}
                </PanelBody>
            </Panel>
        </>
    );
}
