import { Check, Plus, Search } from 'lucide-react';
import {
    useEffect,
    useId,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
    type KeyboardEvent,
    type ReactNode,
} from 'react';
import { createPortal } from 'react-dom';
import { cn } from '@miles/ui/lib/utils';

export type ComboOption = {
    value: string;
    label: string;
    hint?: string;
    meta?: string;
};

/**
 * A search box over a list. Typing filters the list; picking an option
 * calls onPick. With `onCreate`, text that matches nothing can be kept as
 * a new entry ("Add …"), saved by the server with the form.
 */
export function Combobox({
    id,
    options,
    text,
    onTextChange,
    selected,
    onPick,
    onCreate,
    createLabel = (value) => `Add “${value}”`,
    placeholder,
    emptyText = 'Nothing found.',
    invalid = false,
    className,
    limit = 50,
}: {
    id?: string;
    options: ComboOption[];
    /** What the box shows. */
    text: string;
    onTextChange: (text: string) => void;
    /** The option currently chosen, if any. */
    selected?: string | null;
    onPick: (option: ComboOption) => void;
    onCreate?: (text: string) => void;
    createLabel?: (text: string) => ReactNode;
    placeholder?: string;
    emptyText?: string;
    invalid?: boolean;
    className?: string;
    limit?: number;
}) {
    const fallbackId = useId();
    const inputId = id ?? `combo-${fallbackId.replace(/:/g, '')}`;
    const listId = `${inputId}-list`;
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const wrapper = useRef<HTMLDivElement>(null);
    const list = useRef<HTMLUListElement>(null);

    const query = text.trim().toLowerCase();
    const matches = useMemo(() => {
        const words = query.split(/\s+/).filter(Boolean);
        const found =
            words.length === 0
                ? options
                : options.filter((option) => {
                      const hay =
                          `${option.label} ${option.hint ?? ''}`.toLowerCase();

                      return words.every((word) => hay.includes(word));
                  });

        return found.slice(0, limit);
    }, [options, query, limit]);
    const exact = options.some(
        (option) => option.label.trim().toLowerCase() === query,
    );
    const canCreate = onCreate !== undefined && query !== '' && !exact;
    const rows = matches.length + (canCreate ? 1 : 0);

    // The list is drawn in a portal (panels clip their content), fixed
    // under the input and kept there while the page scrolls.
    const [box, setBox] = useState<{
        left: number;
        top: number;
        width: number;
    } | null>(null);
    useLayoutEffect(() => {
        if (!open) {
            return;
        }
        const place = () => {
            const rect = wrapper.current?.getBoundingClientRect();
            if (rect) {
                setBox({
                    left: rect.left,
                    top: rect.bottom + 4,
                    width: rect.width,
                });
            }
        };
        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);

        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open]);

    useEffect(() => {
        const close = (event: MouseEvent) => {
            const target = event.target as Node;
            if (
                !wrapper.current?.contains(target) &&
                !list.current?.contains(target)
            ) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', close);

        return () => document.removeEventListener('mousedown', close);
    }, []);

    useEffect(() => {
        list.current
            ?.querySelector<HTMLElement>(`[data-index="${active}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [active]);

    const choose = (index: number) => {
        if (index < matches.length) {
            onPick(matches[index]);
        } else if (canCreate) {
            onCreate?.(text.trim());
        }
        setOpen(false);
    };

    const keys = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setOpen(true);
            setActive((index) => (rows === 0 ? 0 : (index + 1) % rows));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setOpen(true);
            setActive((index) => (rows === 0 ? 0 : (index - 1 + rows) % rows));
        } else if (event.key === 'Enter') {
            if (open && rows > 0) {
                event.preventDefault();
                choose(active);
            }
        } else if (event.key === 'Escape') {
            setOpen(false);
        } else if (
            event.key === 'Tab' &&
            open &&
            canCreate &&
            matches.length === 0
        ) {
            onCreate?.(text.trim());
            setOpen(false);
        }
    };

    return (
        <div ref={wrapper} className={cn('relative', className)}>
            <div className="relative">
                <Search
                    className="pointer-events-none absolute top-1/2 left-2 size-3.5 -translate-y-1/2 text-muted-foreground"
                    aria-hidden
                />
                <input
                    id={inputId}
                    role="combobox"
                    aria-expanded={open}
                    aria-controls={listId}
                    aria-autocomplete="list"
                    aria-invalid={invalid || undefined}
                    autoComplete="off"
                    value={text}
                    placeholder={placeholder}
                    onChange={(event) => {
                        onTextChange(event.target.value);
                        setActive(0);
                        setOpen(true);
                    }}
                    onFocus={() => setOpen(true)}
                    onKeyDown={keys}
                    className={cn(
                        'flex h-8 w-full min-w-0 border border-input bg-card py-1 pr-2 pl-7 text-base outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/50 md:text-sm',
                        invalid && 'border-destructive',
                    )}
                />
            </div>
            {open &&
                box &&
                createPortal(
                    <ul
                        ref={list}
                        id={listId}
                        role="listbox"
                        style={{
                            left: box.left,
                            top: box.top,
                            width: Math.max(box.width, 224),
                        }}
                        className="fixed z-50 max-h-64 overflow-auto border bg-card py-1 text-sm text-card-foreground shadow-[4px_4px_0_0_var(--border)]"
                    >
                        {matches.map((option, index) => (
                            <li
                                key={option.value}
                                data-index={index}
                                role="option"
                                aria-selected={index === active}
                                onMouseDown={(event) => {
                                    event.preventDefault();
                                    choose(index);
                                }}
                                onMouseEnter={() => setActive(index)}
                                className={cn(
                                    'flex cursor-pointer items-center gap-2 px-2 py-1.5',
                                    index === active && 'bg-muted',
                                )}
                            >
                                <Check
                                    className={cn(
                                        'size-3.5 shrink-0',
                                        selected === option.value
                                            ? 'text-foreground'
                                            : 'text-transparent',
                                    )}
                                    aria-hidden
                                />
                                <span className="min-w-0 flex-1 truncate">
                                    {option.label}
                                    {option.hint && (
                                        <span className="ml-2 text-xs text-muted-foreground">
                                            {option.hint}
                                        </span>
                                    )}
                                </span>
                                {option.meta && (
                                    <span className="shrink-0 text-xs text-muted-foreground tabular-nums">
                                        {option.meta}
                                    </span>
                                )}
                            </li>
                        ))}
                        {canCreate && (
                            <li
                                data-index={matches.length}
                                role="option"
                                aria-selected={active === matches.length}
                                onMouseDown={(event) => {
                                    event.preventDefault();
                                    choose(matches.length);
                                }}
                                onMouseEnter={() => setActive(matches.length)}
                                className={cn(
                                    'flex cursor-pointer items-center gap-2 border-t px-2 py-1.5 font-medium',
                                    active === matches.length && 'bg-muted',
                                )}
                            >
                                <Plus
                                    className="size-3.5 shrink-0"
                                    aria-hidden
                                />
                                {createLabel(text.trim())}
                            </li>
                        )}
                        {rows === 0 && (
                            <li className="px-2 py-1.5 text-muted-foreground">
                                {emptyText}
                            </li>
                        )}
                    </ul>,
                    document.body,
                )}
        </div>
    );
}
