import * as DialogPrimitive from '@radix-ui/react-dialog';
import type { LucideIcon } from 'lucide-react';
import { AlertTriangle, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useState } from 'react';
import { Button } from '@miles/ui/components/ui/button';
import { cn } from '@miles/ui/lib/utils';

/**
 * Every dialog in Petrol is an AppDialog (Radix Dialog): a header with the
 * title and a close button, a scrolling body, an optional footer, over a
 * solid dark backdrop (solid colours only, nothing see-through). Nothing uses window.confirm.
 */

const WIDTHS = {
    sm: 'max-w-sm',
    md: 'max-w-md',
    lg: 'max-w-lg',
    xl: 'max-w-xl',
    '2xl': 'max-w-2xl',
    '3xl': 'max-w-3xl',
    '4xl': 'max-w-4xl',
    '5xl': 'max-w-5xl',
} as const;

export type DialogWidth = keyof typeof WIDTHS;

export function AppDialog({
    open,
    onOpenChange,
    title,
    description,
    icon: Icon,
    tone = 'default',
    header,
    footer,
    maxWidth = '2xl',
    children,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: ReactNode;
    description?: ReactNode;
    icon?: LucideIcon;
    tone?: 'default' | 'danger';
    /** In place of the icon (an avatar, say). */
    header?: ReactNode;
    footer?: ReactNode;
    maxWidth?: DialogWidth;
    children?: ReactNode;
}) {
    return (
        <DialogPrimitive.Root open={open} onOpenChange={onOpenChange}>
            <DialogPrimitive.Portal>
                {/* A solid backdrop (no see-through colours); a click on it closes. */}
                <DialogPrimitive.Overlay className="app-dialog-backdrop fixed inset-0 z-50 bg-slate-800" />
                <DialogPrimitive.Content
                    className={cn(
                        'app-dialog fixed top-1/2 left-1/2 z-50 flex max-h-[calc(100dvh-2rem)] w-[calc(100%-1.5rem)] flex-col overflow-hidden rounded-xl border border-slate-300 bg-card text-card-foreground focus:outline-none',
                        WIDTHS[maxWidth],
                    )}
                >
                    <div className="flex items-start gap-3 border-b bg-white px-5 py-4 sm:px-6">
                        {header ??
                            (Icon && (
                                <span
                                    className={cn(
                                        'flex size-10 shrink-0 items-center justify-center rounded-lg',
                                        tone === 'danger'
                                            ? 'bg-red-100 text-red-700'
                                            : 'bg-blue-100 text-blue-700',
                                    )}
                                >
                                    <Icon className="size-5" aria-hidden />
                                </span>
                            ))}
                        <div className="min-w-0 flex-1 pt-0.5">
                            <DialogPrimitive.Title className="text-lg leading-tight font-semibold text-slate-900">
                                {title}
                            </DialogPrimitive.Title>
                            {description ? (
                                <DialogPrimitive.Description className="mt-1 text-sm text-slate-500">
                                    {description}
                                </DialogPrimitive.Description>
                            ) : (
                                <DialogPrimitive.Description className="sr-only">
                                    {title}
                                </DialogPrimitive.Description>
                            )}
                        </div>
                        <DialogPrimitive.Close
                            className="-mt-1 -mr-2 flex size-9 shrink-0 items-center justify-center rounded-md text-slate-500 hover:bg-slate-100 hover:text-slate-900 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            aria-label="Close"
                        >
                            <X className="size-5" aria-hidden />
                        </DialogPrimitive.Close>
                    </div>
                    {children !== undefined && (
                        <div className="min-h-0 flex-1 overflow-y-auto px-5 py-5 sm:px-6">
                            {children}
                        </div>
                    )}
                    {footer && (
                        <div className="flex flex-wrap items-center justify-end gap-2 border-t bg-slate-50 px-5 py-3 sm:px-6">
                            {footer}
                        </div>
                    )}
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

/* ---------------------------------------------------------------- confirm */

type ConfirmOptions = {
    title: string;
    message?: ReactNode;
    confirmLabel?: string;
    destructive?: boolean;
};

let pending: {
    options: ConfirmOptions;
    resolve: (ok: boolean) => void;
} | null = null;
let show: ((options: ConfirmOptions | null) => void) | null = null;

/**
 * Asks before something that cannot be taken back. Resolves true on the
 * confirm button, false when closed any other way.
 */
export function useConfirm(): (options: ConfirmOptions) => Promise<boolean> {
    return (options) =>
        new Promise<boolean>((resolve) => {
            pending?.resolve(false);
            pending = { options, resolve };
            show?.(options);
        });
}

/** The one confirmation dialog, mounted by the layout. */
export function ConfirmHost() {
    const [options, setOptions] = useState<ConfirmOptions | null>(null);
    useEffect(() => {
        show = setOptions;
        return () => {
            show = null;
        };
    }, []);

    const settle = (ok: boolean) => {
        pending?.resolve(ok);
        pending = null;
        setOptions(null);
    };

    return (
        <AppDialog
            open={options !== null}
            onOpenChange={(open) => !open && settle(false)}
            title={options?.title ?? ''}
            description={options?.message}
            icon={options?.destructive ? AlertTriangle : undefined}
            tone={options?.destructive ? 'danger' : 'default'}
            maxWidth="md"
            footer={
                <>
                    <Button variant="outline" onClick={() => settle(false)}>
                        Cancel
                    </Button>
                    <Button
                        variant={
                            options?.destructive ? 'destructive' : 'default'
                        }
                        onClick={() => settle(true)}
                    >
                        {options?.confirmLabel ?? 'Continue'}
                    </Button>
                </>
            }
        />
    );
}

/* ---------------------------------------------------------------- button */

/**
 * A button that opens its own dialog: forms such as giving a task or
 * reporting an exception. `children` gets `close` for when it is done.
 */
export function ModalButton({
    label,
    title,
    description,
    icon,
    children,
    variant = 'default',
    size = 'sm',
    maxWidth = '2xl',
}: {
    label: string;
    title?: string;
    description?: ReactNode;
    icon?: LucideIcon;
    children: (close: () => void) => ReactNode;
    variant?: 'default' | 'outline' | 'destructive' | 'secondary';
    size?: 'sm' | 'default';
    maxWidth?: DialogWidth;
}) {
    const [open, setOpen] = useState(false);
    const close = () => setOpen(false);

    return (
        <>
            <Button size={size} variant={variant} onClick={() => setOpen(true)}>
                {label}
            </Button>
            <AppDialog
                open={open}
                onOpenChange={setOpen}
                title={title ?? label}
                description={description}
                icon={icon}
                maxWidth={maxWidth}
            >
                {open && <div className="grid gap-4">{children(close)}</div>}
            </AppDialog>
        </>
    );
}
