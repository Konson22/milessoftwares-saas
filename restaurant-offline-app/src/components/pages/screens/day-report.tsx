import type { ReactNode } from 'react';
import { Text, View } from 'react-native';

import { IconButton } from '@/components/ui/button';
import { openPage } from '@/hooks/use-page';
import { isoDate, money, monthTitle, plural, prettyDate, shiftDate, shiftMonth } from '@/lib/format';
import { withQuery } from '@/lib/pages';

import { Chips, ListRow, Panel, Scroll } from '../kit';
import type { ScreenProps } from '../types';

type Range = 'day' | 'week' | 'month' | 'all';
type Group = { name: string; count: number; totalMinor: number };

interface Props {
  range: Range;
  day: string;
  from: string;
  to: string;
  userId: string | null;
  users: { id: string; name: string }[];
  takings: { count: number; totalMinor: number; averageMinor: number; discountMinor: number; refundedMinor: number };
  byMethod: Group[];
  byCashier: Group[];
  byWaiter: Group[];
  bestSellers: { name: string; quantity: number; totalMinor: number }[];
  bestDays: { day: string; count: number; totalMinor: number }[];
  bestWeekdays: Group[];
  busiestHours: { hour: string; count: number; totalMinor: number }[];
  discounts: { id: string; number: string; discountMinor: number; reason: string | null; by: string }[];
  voidedBills: { id: string; number: string; totalMinor: number; reason: string | null; by: string | null }[];
  cancelledOrders: { id: string; number: string; reason: string | null }[];
  voidedLines: { id: string; order: string; orderId: string; name: string; quantity: number; reason: string | null; by: string | null }[];
  expenses: { count: number; totalMinor: number; rows: { id: string; category: string; amountMinor: number; note: string | null; spentOn: string }[] } | null;
}

const RANGES: { value: Range; label: string }[] = [
  { value: 'day', label: 'Day' },
  { value: 'week', label: 'Week' },
  { value: 'month', label: 'Month' },
  { value: 'all', label: 'All time' },
];

function Section({ title, empty, children }: { title: string; empty: boolean; children: ReactNode }) {
  return <Panel title={title}>{empty ? <Text className="px-4 py-4 text-base text-slate-500">None.</Text> : children}</Panel>;
}

function Figure({ label, value }: { label: string; value: string }) {
  return (
    <View className="min-w-[45%] flex-1 rounded-xl border border-slate-200 bg-white px-4 py-3">
      <Text className="text-sm text-slate-500">{label}</Text>
      <Text className="text-xl font-bold text-slate-900">{value}</Text>
    </View>
  );
}

const by = (who: string | null) => (who ? ` · ${who}` : '');

function hourLabel(hour: string) {
  const n = Number(hour);
  if (!Number.isInteger(n)) return hour;
  return `${n % 12 || 12} ${n < 12 ? 'AM' : 'PM'}`;
}

function periodLabel(range: Range, day: string, from: string, to: string) {
  if (range === 'all') return 'All time';
  if (range === 'month') return monthTitle(day);
  if (range === 'week') return `${prettyDate(from)} – ${prettyDate(to)}`;
  return prettyDate(day);
}

const latest = <T,>(rows: T[], n = 40) => rows.slice(0, n);

/** Takings for a day, week, month, or everything on this device, optionally for one person. */
export function DayReportScreen({ page, reload, go }: ScreenProps<Props>) {
  const p = page.props;
  const today = isoDate();
  const filters = (next: { day?: string | null; range?: Range; user?: string | null }) => {
    const range = next.range === undefined ? p.range : next.range;
    const day = next.day === undefined ? p.day : next.day;
    const user = next.user === undefined ? p.userId : next.user;
    go(withQuery('reports', { day: day === today ? null : day, range: range === 'day' ? null : range, user }));
  };
  const step = (dir: -1 | 1) => {
    const next = p.range === 'month' ? shiftMonth(p.day, dir) : shiftDate(p.day, p.range === 'week' ? dir * 7 : dir);
    filters({ day: next });
  };
  const groups = (rows: Group[]) =>
    rows.map((row) => <ListRow key={row.name} title={row.name} subtitle={plural(row.count, 'bill')} right={<Text className="text-base font-semibold text-slate-900">{money(row.totalMinor)}</Text>} />);
  const capped = (title: string, count: number) => (count > 40 ? `${title} · latest 40` : title);

  return (
    <Scroll onRefresh={reload}>
      <View className="gap-3 border border-slate-200 bg-white px-4 py-3">
        <Chips options={RANGES} value={p.range} onChange={(range) => filters({ range })} />
        <View className="flex-row items-center justify-between gap-2">
          <View className="flex-1">
            <Text className="text-sm text-slate-500">Takings · {plural(p.takings.count, 'bill')}</Text>
            <Text className="text-2xl font-bold text-slate-900">{money(p.takings.totalMinor)}</Text>
          </View>
          {p.range === 'all' ? (
            <Text className="text-sm font-semibold text-slate-800">All time</Text>
          ) : (
            <View className="flex-row items-center">
              <IconButton icon="chevron-back" label="Earlier" onPress={() => step(-1)} />
              <Text className="min-w-28 text-center text-sm font-semibold text-slate-800">{periodLabel(p.range, p.day, p.from, p.to)}</Text>
              <IconButton icon="chevron-forward" label="Later" disabled={p.to >= today} onPress={() => step(1)} />
            </View>
          )}
        </View>
        <Chips
          scroll
          options={[{ value: 'everyone', label: 'Everyone' }, ...p.users.map((user) => ({ value: user.id, label: user.name }))]}
          value={p.userId ?? 'everyone'}
          onChange={(id) => filters({ user: id === 'everyone' ? null : id })}
        />
      </View>

      <View className="flex-row flex-wrap gap-2">
        <Figure label="Average bill" value={money(p.takings.averageMinor)} />
        <Figure label="Discounts" value={money(p.takings.discountMinor)} />
        <Figure label="Refunds" value={money(p.takings.refundedMinor)} />
        <Figure label="Orders cancelled" value={String(p.cancelledOrders.length)} />
        {p.expenses ? <Figure label="Expenses" value={money(p.expenses.totalMinor)} /> : null}
      </View>

      <Section title="Best sellers" empty={p.bestSellers.length === 0}>
        {p.bestSellers.map((item) => (
          <ListRow
            key={item.name}
            title={item.name}
            subtitle={`${item.quantity} sold`}
            right={<Text className="text-base font-semibold text-slate-900">{money(item.totalMinor)}</Text>}
          />
        ))}
      </Section>
      {p.range === 'day' ? null : (
        <Section title="Best days" empty={p.bestDays.length === 0}>
          {p.bestDays.map((row) => (
            <ListRow
              key={row.day}
              title={prettyDate(row.day)}
              subtitle={plural(row.count, 'bill')}
              right={<Text className="text-base font-semibold text-slate-900">{money(row.totalMinor)}</Text>}
              onPress={() => filters({ day: row.day, range: 'day' })}
            />
          ))}
        </Section>
      )}
      {p.range === 'day' ? null : (
        <Section title="Best weekdays" empty={p.bestWeekdays.length === 0}>
          {groups(p.bestWeekdays)}
        </Section>
      )}
      <Section title="Busiest hours" empty={p.busiestHours.length === 0}>
        {p.busiestHours.map((row) => (
          <ListRow key={row.hour} title={hourLabel(row.hour)} subtitle={plural(row.count, 'bill')} right={<Text className="text-base font-semibold text-slate-900">{money(row.totalMinor)}</Text>} />
        ))}
      </Section>
      <Section title="Paid by" empty={p.byMethod.length === 0}>
        {groups(p.byMethod)}
      </Section>
      <Section title="Taken by cashier" empty={p.byCashier.length === 0}>
        {groups(p.byCashier)}
      </Section>
      <Section title="Sold by" empty={p.byWaiter.length === 0}>
        {groups(p.byWaiter)}
      </Section>

      {p.expenses ? (
        <Section title={capped('Expenses', p.expenses.rows.length)} empty={p.expenses.rows.length === 0}>
          {latest(p.expenses.rows).map((row) => (
            <ListRow
              key={row.id}
              title={row.category}
              subtitle={[p.range === 'day' ? null : prettyDate(row.spentOn), row.note].filter(Boolean).join(' · ')}
              right={<Text className="text-base font-semibold text-slate-900">{money(row.amountMinor)}</Text>}
            />
          ))}
        </Section>
      ) : null}
      <Section title={capped('Discounts', p.discounts.length)} empty={p.discounts.length === 0}>
        {latest(p.discounts).map((bill) => (
          <ListRow
            key={bill.id}
            title={`Bill ${bill.number}`}
            subtitle={`${bill.reason ?? ''}${by(bill.by)}`}
            right={<Text className="text-base text-slate-900">− {money(bill.discountMinor)}</Text>}
            onPress={() => openPage(`bills/${bill.id}`)}
          />
        ))}
      </Section>
      <Section title={capped('Refunds', p.voidedBills.length)} empty={p.voidedBills.length === 0}>
        {latest(p.voidedBills).map((bill) => (
          <ListRow
            key={bill.id}
            title={`Bill ${bill.number}`}
            subtitle={`${bill.reason ?? ''}${by(bill.by)}`}
            right={<Text className="text-base text-slate-900">{money(bill.totalMinor)}</Text>}
            onPress={() => openPage(`bills/${bill.id}`)}
          />
        ))}
      </Section>
      <Section title={capped('Lines voided', p.voidedLines.length)} empty={p.voidedLines.length === 0}>
        {latest(p.voidedLines).map((line) => (
          <ListRow
            key={line.id}
            title={`${line.quantity} × ${line.name}`}
            subtitle={`${line.reason ?? ''}${by(line.by)}`}
            right={<Text className="text-sm text-slate-500">{line.order}</Text>}
            onPress={() => openPage(`orders/${line.orderId}`)}
          />
        ))}
      </Section>
      <Section title={capped('Orders cancelled', p.cancelledOrders.length)} empty={p.cancelledOrders.length === 0}>
        {latest(p.cancelledOrders).map((order) => (
          <ListRow key={order.id} title={order.number} subtitle={order.reason ?? ''} onPress={() => openPage(`orders/${order.id}`)} />
        ))}
      </Section>
    </Scroll>
  );
}
