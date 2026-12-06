/** Old and new values of an audit record, side by side. */
export function Changes({
    old,
    next,
}: {
    old: Record<string, unknown> | null;
    next: Record<string, unknown> | null;
}) {
    const keys = Array.from(
        new Set([...Object.keys(old ?? {}), ...Object.keys(next ?? {})]),
    );
    if (keys.length === 0) {
        return <span className="text-muted-foreground">—</span>;
    }
    const show = (v: unknown) =>
        v === null || v === undefined || v === ''
            ? '—'
            : typeof v === 'object'
              ? JSON.stringify(v)
              : String(v);

    return (
        <ul className="grid gap-0.5">
            {keys.map((k) => (
                <li key={k} className="break-words">
                    <span className="font-medium">
                        {k.replaceAll('_', ' ')}:
                    </span>{' '}
                    {old && k in old && (
                        <span className="text-red-800 line-through">
                            {show(old[k])}
                        </span>
                    )}
                    {old && k in old && next && k in next && ' → '}
                    {next && k in next && (
                        <span className="text-emerald-800">
                            {show(next[k])}
                        </span>
                    )}
                </li>
            ))}
        </ul>
    );
}
