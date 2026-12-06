import { Link } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { MoreHorizontal } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useDismiss } from '@miles/ui/lib/use-dismiss';
import { cn } from '@miles/ui/lib/utils';

export type RowAction = {
    label: string;
    icon: LucideIcon;
    /** A page to open (Inertia link), or an outside link such as tel:. */
    href?: string;
    external?: boolean;
    onSelect?: () => void;
    tone?: 'danger';
};

/**
 * A record's actions. Two or fewer are buttons; more keep the first
 * `inline` as buttons and put the rest in a "More" menu.
 */
export function RowActions({
    actions,
    inline = 1,
    label,
    stretch = false,
    className,
}: {
    actions: RowAction[];
    inline?: number;
    /** Whose actions, for screen readers ("Amina"). */
    label: string;
    /** Buttons share the width (a card's footer). */
    stretch?: boolean;
    className?: string;
}) {
    const shown = actions.length <= 2 ? actions : actions.slice(0, inline);
    const rest = actions.length <= 2 ? [] : actions.slice(inline);

    return (
        <div
            className={cn(
                'flex items-center gap-1.5',
                stretch ? 'w-full' : 'justify-end',
                className,
            )}
        >
            {shown.map((action, index) => (
                <ActionButton
                    key={action.label}
                    action={action}
                    primary={index === 0}
                    stretch={stretch}
                />
            ))}
            {rest.length > 0 && <ActionMenu actions={rest} label={label} />}
        </div>
    );
}

const BUTTON =
    'inline-flex h-8 shrink-0 items-center justify-center gap-1.5 rounded-md px-3 text-xs font-semibold whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1 focus-visible:outline-none';

/** The main action filled; the others outlined; a danger action in red. */
function buttonClass(primary: boolean, tone?: 'danger'): string {
    if (tone === 'danger') {
        return 'border border-red-200 bg-white text-red-700 hover:bg-red-50';
    }
    return primary
        ? 'bg-primary text-primary-foreground shadow-sm hover:shadow-md'
        : 'border border-slate-200 bg-white text-slate-700 shadow-sm hover:border-slate-300 hover:bg-slate-50';
}

function ActionButton({
    action,
    primary,
    stretch,
}: {
    action: RowAction;
    primary: boolean;
    stretch: boolean;
}) {
    const Icon = action.icon;
    const className = cn(
        BUTTON,
        buttonClass(primary, action.tone),
        stretch && 'flex-1',
    );
    const body = (
        <>
            <Icon className="size-3.5" aria-hidden />
            {action.label}
        </>
    );

    if (action.href) {
        return action.external ? (
            <a href={action.href} className={className}>
                {body}
            </a>
        ) : (
            <Link href={action.href} className={className}>
                {body}
            </Link>
        );
    }

    return (
        <button type="button" className={className} onClick={action.onSelect}>
            {body}
        </button>
    );
}

function ActionMenu({
    actions,
    label,
}: {
    actions: RowAction[];
    label: string;
}) {
    const [open, setOpen] = useState(false);
    // Fixed to the button, so a scrolling table cannot clip it.
    const [place, setPlace] = useState<React.CSSProperties>({});
    const ref = useRef<HTMLDivElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    const menu = useRef<HTMLDivElement>(null);
    const close = useCallback(() => setOpen(false), []);
    useDismiss(ref, open, close);

    const toggle = () => {
        const box = trigger.current?.getBoundingClientRect();
        if (!open && box) {
            const below = window.innerHeight - box.bottom;
            const height = actions.length * 36 + 8;
            setPlace({
                right: Math.max(8, window.innerWidth - box.right),
                ...(below < height + 8 && box.top > height + 8
                    ? { bottom: window.innerHeight - box.top + 4 }
                    : { top: box.bottom + 4 }),
            });
        }
        setOpen((value) => !value);
    };

    // The page moved under it: close rather than float away.
    useEffect(() => {
        if (!open) {
            return;
        }
        window.addEventListener('scroll', close, true);
        window.addEventListener('resize', close);
        return () => {
            window.removeEventListener('scroll', close, true);
            window.removeEventListener('resize', close);
        };
    }, [open, close]);

    // Keyboard: the first item takes focus when the menu opens.
    useEffect(() => {
        if (open) {
            menu.current
                ?.querySelector<HTMLElement>('[role="menuitem"]')
                ?.focus();
        }
    }, [open]);

    const onKeyDown = (event: React.KeyboardEvent) => {
        if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
            return;
        }
        event.preventDefault();
        const items = Array.from(
            menu.current?.querySelectorAll<HTMLElement>('[role="menuitem"]') ??
                [],
        );
        const at = items.indexOf(document.activeElement as HTMLElement);
        const next =
            event.key === 'ArrowDown'
                ? (at + 1) % items.length
                : (at - 1 + items.length) % items.length;
        items[next]?.focus();
    };

    const item =
        'flex w-full items-center gap-2 rounded-sm px-2 py-1.5 text-left text-sm hover:bg-accent focus-visible:bg-accent focus-visible:outline-none';

    return (
        <div ref={ref} className="relative">
            <button
                ref={trigger}
                type="button"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`More actions for ${label}`}
                title="More"
                onClick={toggle}
                className={cn(
                    BUTTON,
                    'w-8 px-0',
                    open
                        ? 'border border-slate-300 bg-slate-100 text-slate-900'
                        : buttonClass(false),
                )}
            >
                <MoreHorizontal className="size-4" aria-hidden />
            </button>
            {open && (
                <div
                    ref={menu}
                    role="menu"
                    onKeyDown={onKeyDown}
                    style={place}
                    className="fixed z-50 w-52 rounded-md border bg-popover p-1 text-popover-foreground shadow-lg"
                >
                    {actions.map((action) => {
                        const Icon = action.icon;
                        const body = (
                            <>
                                <Icon
                                    className="size-4 text-muted-foreground"
                                    aria-hidden
                                />
                                {action.label}
                            </>
                        );
                        const className = cn(
                            item,
                            action.tone === 'danger' && 'text-red-700',
                        );
                        if (action.href) {
                            return action.external ? (
                                <a
                                    key={action.label}
                                    role="menuitem"
                                    href={action.href}
                                    className={className}
                                    onClick={close}
                                >
                                    {body}
                                </a>
                            ) : (
                                <Link
                                    key={action.label}
                                    role="menuitem"
                                    href={action.href}
                                    className={className}
                                    onClick={close}
                                >
                                    {body}
                                </Link>
                            );
                        }
                        return (
                            <button
                                key={action.label}
                                type="button"
                                role="menuitem"
                                className={className}
                                onClick={() => {
                                    close();
                                    action.onSelect?.();
                                }}
                            >
                                {body}
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
