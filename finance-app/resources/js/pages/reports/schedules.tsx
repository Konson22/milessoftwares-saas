import { Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Amount } from '@/components/amount';
import { PeriodFilter } from '@/components/period-filter';
import { ReportActions } from '@/components/report-actions';
import { schedules } from '@/routes/reports';

type Account = { code: string; name: string };

type Props = {
    from: string;
    to: string;
    balance: {
        key: string;
        title: string;
        rows: (Account & {
            openingMinor: number;
            closingMinor: number;
            movementMinor: number;
        })[];
    }[];
    period: {
        key: string;
        title: string;
        rows: (Account & { currentMinor: number; previousMinor: number })[];
    }[];
};

const Name = ({ code, name }: Account) => (
    <TableCell>
        <span className="mr-2 font-mono text-xs text-muted-foreground">
            {code}
        </span>
        {name}
    </TableCell>
);

/**
 * The accounts behind each line of the statements. Narrative notes (accounting
 * policies, related parties, commitments) are written by the organization's
 * accountant and are not generated here.
 */
export default function Schedules({ from, to, balance, period }: Props) {
    return (
        <>
            <Head title="Notes and schedules" />
            <PageHeader
                title="Notes and supporting schedules"
                description={`${from} to ${to}. The accounts behind the balance sheet and income and expenditure. Accounting policies and other narrative notes are written by your accountant.`}
            />
            <Panel className="max-w-4xl">
                <PanelToolbar>
                    <PeriodFilter form={schedules.form()} from={from} to={to} />
                    <ReportActions
                        route={schedules}
                        query={{ from, to }}
                        exports={[{ key: 'schedules', title: 'Schedules' }]}
                    />
                </PanelToolbar>
                {balance.map((section) => (
                    <Table key={section.key}>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{section.title}</TableHead>
                                <TableHead className="text-right">
                                    At {from}
                                </TableHead>
                                <TableHead className="text-right">
                                    Movement
                                </TableHead>
                                <TableHead className="text-right">
                                    At {to}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {section.rows.map((row) => (
                                <TableRow key={row.code}>
                                    <Name code={row.code} name={row.name} />
                                    <TableCell className="text-right">
                                        <Amount minor={row.openingMinor} />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.movementMinor} />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.closingMinor} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                ))}
                {period.map((section) => (
                    <Table key={section.key}>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{section.title}</TableHead>
                                <TableHead className="text-right">
                                    Previous period
                                </TableHead>
                                <TableHead className="text-right">
                                    This period
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {section.rows.map((row) => (
                                <TableRow key={row.code}>
                                    <Name code={row.code} name={row.name} />
                                    <TableCell className="text-right">
                                        <Amount minor={row.previousMinor} />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount minor={row.currentMinor} />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                ))}
            </Panel>
        </>
    );
}
