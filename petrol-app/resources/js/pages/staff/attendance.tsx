import { Form, Head, router } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { attendance } from '@/routes/staff';
import { mark } from '@/routes/staff/attendance';

type Person = {
    id: string;
    name: string;
    position: string;
    status: string | null;
    note: string | null;
    onPump: boolean;
};

type MonthRow = {
    id: string;
    name: string;
    position: string;
    present: number;
    late: number;
    absent: number;
    leave: number;
    off: number;
    pumpDays: number;
};

type Props = {
    date: string;
    today: string;
    people: Person[];
    month: { from: string; to: string; rows: MonthRow[] };
    canMark: boolean;
};

const STATUSES = ['present', 'late', 'absent', 'leave', 'off'];
const COUNTS = ['present', 'late', 'absent', 'leave', 'off'] as const;

export default function StaffAttendance({
    date,
    today,
    people,
    month,
    canMark,
}: Props) {
    return (
        <>
            <Head title="Attendance" />
            <PageHeader
                title="Attendance"
                description="Who came to work at this station. Daily pay counts the days marked present or late. Pump days come from the shift records."
            />
            <div className="mb-4 flex items-center gap-2">
                <Input
                    type="date"
                    value={date}
                    max={today}
                    aria-label="Day"
                    className="w-44"
                    onChange={(event) =>
                        router.get(
                            attendance.url({
                                query: { date: event.target.value },
                            }),
                        )
                    }
                />
            </div>
            <Panel className="mb-4">
                <PanelHeader title={`Register for ${date}`} />
                <PanelBody>
                    {people.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Nobody is placed at this station yet.
                        </p>
                    ) : (
                        <Form {...mark.form()} className="space-y-2">
                            <input type="hidden" name="date" value={date} />
                            {people.map((person, index) => (
                                <div
                                    key={`${date}-${person.id}`}
                                    className="flex flex-wrap items-center gap-3 border-b py-2"
                                >
                                    <input
                                        type="hidden"
                                        name={`entries[${index}][attendant_id]`}
                                        value={person.id}
                                    />
                                    <div className="w-56">
                                        <p className="font-medium">
                                            {person.name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {person.position}
                                            {person.onPump
                                                ? ' · worked a pump'
                                                : ''}
                                        </p>
                                    </div>
                                    <select
                                        name={`entries[${index}][status]`}
                                        defaultValue={
                                            person.status ??
                                            (person.onPump ? 'present' : '')
                                        }
                                        disabled={!canMark}
                                        aria-label={`${person.name} status`}
                                        className="h-9 rounded-md border bg-background px-2 text-sm"
                                    >
                                        <option value="">Not marked</option>
                                        {STATUSES.map((status) => (
                                            <option key={status} value={status}>
                                                {status}
                                            </option>
                                        ))}
                                    </select>
                                    <Input
                                        name={`entries[${index}][note]`}
                                        defaultValue={person.note ?? ''}
                                        placeholder="Note"
                                        disabled={!canMark}
                                        aria-label={`${person.name} note`}
                                        className="w-64"
                                    />
                                </div>
                            ))}
                            {canMark && (
                                <Button type="submit">Save attendance</Button>
                            )}
                        </Form>
                    )}
                </PanelBody>
            </Panel>
            <Panel>
                <PanelHeader title={`${month.from} to ${month.to}`} />
                <PanelBody>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="text-left text-muted-foreground">
                                <tr>
                                    <th className="py-1 pr-3">Person</th>
                                    {COUNTS.map((key) => (
                                        <th
                                            key={key}
                                            className="py-1 pr-3 text-right capitalize"
                                        >
                                            {key}
                                        </th>
                                    ))}
                                    <th className="py-1 pr-3 text-right">
                                        Pump days
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {month.rows.map((row) => (
                                    <tr key={row.id} className="border-t">
                                        <td className="py-1 pr-3">
                                            {row.name}
                                            <span className="block text-xs text-muted-foreground">
                                                {row.position}
                                            </span>
                                        </td>
                                        {COUNTS.map((key) => (
                                            <td
                                                key={key}
                                                className="py-1 pr-3 text-right"
                                            >
                                                {row[key]}
                                            </td>
                                        ))}
                                        <td className="py-1 pr-3 text-right">
                                            {row.pumpDays}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </PanelBody>
            </Panel>
        </>
    );
}
