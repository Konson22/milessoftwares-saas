import { Link } from '@inertiajs/react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Detail } from '@/components/fields';
import { show as entryShow } from '@/routes/entries';
import { show as exceptionShow } from '@/routes/exceptions';

/** Brief §45 D: the asset's day kept on a daily report when it was sent. */
export type DaySummary = {
    date: string;
    trips: number;
    km: number | null;
    hours: number | null;
    odometer_start: number | null;
    odometer_end: number | null;
    refill_l: number | null;
    estimated_l: number | null;
    records: {
        id: string;
        reference: string | null;
        sheet: string;
        quantity: number | null;
        unit: string | null;
    }[];
    open_issues: {
        id: string;
        reference: string;
        title: string;
        severity: string;
        restricts: boolean;
    }[];
};

const figure = (v: number | null, unit: string) =>
    v === null ? '—' : `${v.toLocaleString()} ${unit}`;

export function DaySummaryPanel({ day }: { day: DaySummary }) {
    return (
        <Panel>
            <PanelHeader
                title={`The asset's day, ${day.date}`}
                description="Read from the trips and fuel already recorded for this asset when the report was sent. Nothing here is recorded twice."
            />
            <PanelBody className="grid gap-4">
                <dl className="grid gap-3 sm:grid-cols-4">
                    <Detail label="Trips">{day.trips}</Detail>
                    <Detail label="Distance">{figure(day.km, 'km')}</Detail>
                    <Detail label="Odometer">
                        {day.odometer_start === null
                            ? '—'
                            : `${day.odometer_start.toLocaleString()} → ${day.odometer_end?.toLocaleString() ?? '…'}`}
                    </Detail>
                    <Detail label="Fuel added">
                        {figure(day.refill_l, 'L')}
                    </Detail>
                    {day.hours !== null && (
                        <Detail label="Hours">{figure(day.hours, 'h')}</Detail>
                    )}
                    <Detail label="Fuel estimated">
                        {figure(day.estimated_l, 'L')}
                    </Detail>
                </dl>
                {day.records.length > 0 && (
                    <div className="grid gap-1 text-sm">
                        <p className="font-medium">Records that day</p>
                        <ul className="grid gap-1">
                            {day.records.map((r) => (
                                <li key={r.id}>
                                    <Link
                                        href={entryShow(r.id)}
                                        className="hover:underline"
                                    >
                                        {r.reference ?? r.sheet}
                                    </Link>{' '}
                                    <span className="text-muted-foreground">
                                        {r.sheet}
                                        {r.quantity !== null &&
                                            ` · ${r.quantity.toLocaleString()} ${r.unit ?? ''}`}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                {day.open_issues.length > 0 && (
                    <div className="grid gap-1 text-sm">
                        <p className="font-medium">Open issues on the asset</p>
                        <ul className="grid gap-1">
                            {day.open_issues.map((i) => (
                                <li key={i.id}>
                                    <Link
                                        href={exceptionShow(i.id)}
                                        className="hover:underline"
                                    >
                                        {i.reference}
                                    </Link>{' '}
                                    {i.title}{' '}
                                    <span className="text-muted-foreground">
                                        · {i.severity}
                                        {i.restricts && ' · restricts use'}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </PanelBody>
        </Panel>
    );
}
