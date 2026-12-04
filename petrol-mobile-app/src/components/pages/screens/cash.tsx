import * as Crypto from 'expo-crypto';
import { useState } from 'react';
import { Text, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Badge, Banner, EmptyState } from '@/components/ui/misc';
import { Sheet } from '@/components/ui/sheet';
import { useAction } from '@/hooks/use-page';
import { decimalsFor } from '@/lib/currencies';
import { moneyIn, time } from '@/lib/format';

import { ListRow, Panel, Scroll } from '../kit';
import type { ScreenProps } from '../types';

/* Figures from petrol-app App\Petrol\AttendantCash. */

export interface BagLine {
  currency: string;
  cashSoldMinor: number;
  handedInMinor: number;
  countedAtCloseMinor: number;
  pendingMinor: number;
  heldMinor: number;
  toHandInMinor: number;
  shortMinor: number;
  limitMinor: number;
  overLimit: boolean;
  handIns: number;
}

interface AttendantRow {
  attendantId: string;
  name: string;
  onPump: boolean;
  sales: number;
  litres: string;
  currencies: BagLine[];
  overLimit: boolean;
  holding: boolean;
}

interface HandIn {
  id: string;
  attendant: string;
  cashier: string | null;
  currency: string;
  declaredMinor: number;
  countedMinor: number | null;
  status: string;
  at: string | null;
  countedAt: string | null;
}

const statusTone = (status: string) => (status === 'confirmed' ? 'green' : status === 'pending' ? 'amber' : status === 'disputed' ? 'red' : undefined);
const statusLabel: Record<string, string> = { pending: 'waiting', confirmed: 'counted', disputed: 'counted short', rejected: 'refused' };

/** Minor units as the amount field expects: "350.00". */
const plain = (minor: number, code: string) => {
  const digits = decimalsFor(code);
  return (minor / 10 ** digits).toFixed(digits);
};

/** How full the bag is, against the station's limit. */
export function BagMeter({ line }: { line: BagLine }) {
  if (line.limitMinor <= 0) return null;
  const share = Math.max(0, Math.min(1, (line.heldMinor - line.pendingMinor) / line.limitMinor));
  return (
    <View className="gap-1">
      <View className="h-2.5 bg-slate-100">
        <View className={`h-2.5 ${line.overLimit ? 'bg-amber-500' : 'bg-brand-600'}`} style={{ width: `${Math.round(share * 100)}%` }} />
      </View>
      <Text className="text-xs text-slate-500">
        {Math.round(share * 100)}% of the {moneyIn(line.limitMinor, line.currency)} bag limit
      </Text>
    </View>
  );
}

/* ---------------------------------------------------------------- my cash */

interface MineProps {
  shift: { id: string; number: string } | null;
  cashier: { id: string; name: string } | null;
  me: AttendantRow | null;
  handIns: HandIn[];
}

/**
 * The attendant's bag: cash taken at the pump and not yet handed in. When it
 * is full (or at the end of the shift) they hand it to the cashier on duty,
 * who counts it. Online only: cash custody is never queued on the phone.
 */
export function MyCashScreen({ page, path, reload }: ScreenProps<MineProps>) {
  const { shift, cashier, me, handIns } = page.props;
  const { run, busy, errors } = useAction(path, reload);
  const [handing, setHanding] = useState<BagLine | null>(null);
  const [amount, setAmount] = useState('');
  const [key, setKey] = useState(() => Crypto.randomUUID());

  if (!shift) {
    return (
      <Scroll onRefresh={reload}>
        <EmptyState icon="time-outline" title="No shift is open" />
      </Scroll>
    );
  }

  return (
    <Scroll onRefresh={reload}>
      {page.stale ? <Banner tone="warning">No connection. Cash is handed in only when the station can be reached.</Banner> : null}
      <Banner tone={cashier ? 'info' : 'warning'}>{cashier ? `Cashier on duty: ${cashier.name}` : 'No cashier is on duty yet.'}</Banner>

      {!me ? (
        <EmptyState icon="person-outline" title="You are not on a pump" message="Your cash shows here once you are assigned to a pump on this shift." />
      ) : me.currencies.length === 0 ? (
        <EmptyState icon="wallet-outline" title="Your bag is empty" message="Cash you take at the pump shows here." />
      ) : (
        me.currencies.map((line) => (
          <Panel key={line.currency} title={`${line.currency} in your bag`} right={line.overLimit ? <Badge label="bag full" tone="amber" /> : null}>
            <View className="gap-3 p-4">
              <Text className="text-3xl font-semibold text-slate-900">{moneyIn(line.heldMinor, line.currency)}</Text>
              <BagMeter line={line} />
              <Text className="text-sm text-slate-600">
                Cash sold {moneyIn(line.cashSoldMinor, line.currency)} · handed in {moneyIn(line.handedInMinor, line.currency)}
                {line.pendingMinor > 0 ? ` · waiting to be counted ${moneyIn(line.pendingMinor, line.currency)}` : ''}
                {line.shortMinor > 0 ? ` · counted short ${moneyIn(line.shortMinor, line.currency)}` : ''}
              </Text>
              {cashier && line.toHandInMinor > 0 ? (
                <Button
                  title={`Hand in to ${cashier.name}`}
                  icon="arrow-up-circle-outline"
                  size="lg"
                  variant={line.overLimit ? 'primary' : 'outline'}
                  onPress={() => {
                    setAmount(plain(line.toHandInMinor, line.currency));
                    setHanding(line);
                  }}
                />
              ) : null}
            </View>
          </Panel>
        ))
      )}

      <Panel title="Hand-ins this shift">
        {handIns.length === 0 ? (
          <Text className="px-4 py-3 text-base text-slate-500">None yet.</Text>
        ) : (
          handIns.map((row) => (
            <ListRow
              key={row.id}
              title={moneyIn(row.declaredMinor, row.currency)}
              subtitle={`${row.at ? time(row.at) : ''} · to ${row.cashier ?? 'cashier'}${
                row.countedMinor !== null && row.countedMinor !== row.declaredMinor ? ` · counted ${moneyIn(row.countedMinor, row.currency)}` : ''
              }`}
              right={<Badge label={statusLabel[row.status] ?? row.status} tone={statusTone(row.status)} />}
            />
          ))
        )}
      </Panel>

      <Sheet visible={handing !== null} onClose={() => setHanding(null)} title="Hand in cash">
        {handing ? (
          <>
            <Text className="text-sm text-slate-600">
              Count it with {cashier?.name ?? 'the cashier'}. What they count is what leaves your bag.
            </Text>
            <Field label={`Amount (${handing.currency})`} value={amount} onChangeText={setAmount} keyboardType="decimal-pad" error={errors.amount ?? errors.cashier_id} />
            <Button
              title="Hand in"
              size="lg"
              loading={busy}
              onPress={async () => {
                const done = await run('POST', 'cash/remittances', { amount: amount.trim(), currency: handing.currency, idempotency_key: key });
                if (done) {
                  setHanding(null);
                  setKey(Crypto.randomUUID());
                }
              }}
            />
          </>
        ) : null}
      </Sheet>
    </Scroll>
  );
}

/* ---------------------------------------------------------------- cash desk */

interface DeskProps {
  shift: { id: string; number: string } | null;
  cashier: { id: string; name: string } | null;
  isCashier: boolean;
  drawers: { currency: string; minor: number }[];
  attendants: AttendantRow[];
  waiting: (HandIn & { cashierId: string | null })[];
  counted: HandIn[];
  canCount: boolean;
  canReject: boolean;
}

/**
 * The cashier's desk: hand-ins waiting to be counted, each attendant's bag,
 * and the drawer. Count what is in your hand; a lower count is kept as a
 * difference to explain.
 */
export function CashDeskScreen({ page, path, reload }: ScreenProps<DeskProps>) {
  const { shift, cashier, isCashier, drawers, attendants, waiting, counted, canCount, canReject } = page.props;
  const { run, busy, errors } = useAction(path, reload);
  const [counting, setCounting] = useState<HandIn | null>(null);
  const [amount, setAmount] = useState('');
  const [refusing, setRefusing] = useState(false);
  const [note, setNote] = useState('');

  if (!shift) {
    return (
      <Scroll onRefresh={reload}>
        <EmptyState icon="time-outline" title="No shift is open" />
      </Scroll>
    );
  }

  return (
    <Scroll onRefresh={reload}>
      <Panel title={`Shift ${shift.number}`}>
        <View className="gap-2 p-4">
          <Text className="text-base text-slate-800">Cashier on duty: {cashier?.name ?? 'nobody'}</Text>
          {!isCashier && canCount ? (
            <Button title="I am the cashier now" icon="person-add-outline" variant="outline" loading={busy} onPress={() => void run('POST', 'cash/desk/take')} />
          ) : null}
          {drawers.map((row) => (
            <Text key={row.currency} className="text-sm text-slate-600">
              Drawer {row.currency}: {moneyIn(row.minor, row.currency)}
            </Text>
          ))}
        </View>
      </Panel>

      <Panel title={`Waiting to be counted (${waiting.length})`}>
        {waiting.length === 0 ? (
          <Text className="px-4 py-3 text-base text-slate-500">Nothing waiting.</Text>
        ) : (
          waiting.map((row) => (
            <ListRow
              key={row.id}
              title={`${row.attendant} · ${moneyIn(row.declaredMinor, row.currency)}`}
              subtitle={`${row.at ? time(row.at) : ''} · to ${row.cashier ?? 'cashier'}`}
              right={<Badge label="count" tone="amber" />}
              onPress={
                canCount
                  ? () => {
                      setAmount('');
                      setRefusing(false);
                      setNote('');
                      setCounting(row);
                    }
                  : undefined
              }
            />
          ))
        )}
      </Panel>

      <Panel title="Attendants' bags">
        {attendants.length === 0 ? (
          <Text className="px-4 py-3 text-base text-slate-500">No attendant on this shift yet.</Text>
        ) : (
          attendants.map((row) => (
            <View key={row.attendantId} className="gap-1 border-b border-slate-100 px-4 py-3">
              <View className="flex-row items-center justify-between">
                <Text className="text-base font-medium text-slate-900">{row.name}</Text>
                {row.overLimit ? <Badge label="bag full" tone="amber" /> : !row.onPump ? <Badge label="off pump" /> : null}
              </View>
              <Text className="text-xs text-slate-500">
                {row.sales} sales · {row.litres} L
              </Text>
              {row.currencies.map((line) => (
                <Text key={line.currency} className="text-sm text-slate-700">
                  {line.currency}: in bag {moneyIn(line.heldMinor, line.currency)} · handed in {moneyIn(line.handedInMinor, line.currency)}
                  {line.pendingMinor > 0 ? ` · waiting ${moneyIn(line.pendingMinor, line.currency)}` : ''}
                  {line.shortMinor > 0 ? ` · short ${moneyIn(line.shortMinor, line.currency)}` : ''}
                </Text>
              ))}
            </View>
          ))
        )}
      </Panel>

      <Panel title="Counted this shift">
        {counted.length === 0 ? (
          <Text className="px-4 py-3 text-base text-slate-500">None yet.</Text>
        ) : (
          counted.slice(0, 20).map((row) => (
            <ListRow
              key={row.id}
              title={`${row.attendant} · ${moneyIn(row.countedMinor ?? row.declaredMinor, row.currency)}`}
              subtitle={`said ${moneyIn(row.declaredMinor, row.currency)} · ${row.countedAt ? time(row.countedAt) : ''}`}
              right={<Badge label={statusLabel[row.status] ?? row.status} tone={statusTone(row.status)} />}
            />
          ))
        )}
      </Panel>

      <Sheet visible={counting !== null} onClose={() => setCounting(null)} title={counting ? `Count ${counting.attendant}'s cash` : 'Count'}>
        {counting ? (
          refusing ? (
            <>
              <Field label="Why it is refused" value={note} onChangeText={setNote} error={errors.notes ?? errors.transfer} />
              <Button
                title="Refuse hand-in"
                variant="danger"
                size="lg"
                loading={busy}
                onPress={async () => {
                  if (await run('POST', `cash/transfers/${counting.id}/reject`, { notes: note.trim() })) setCounting(null);
                }}
              />
              <Button title="Back" variant="outline" onPress={() => setRefusing(false)} />
            </>
          ) : (
            <>
              <Text className="text-sm text-slate-600">
                {counting.attendant} says {moneyIn(counting.declaredMinor, counting.currency)}. Enter what you counted.
              </Text>
              <Field label={`Counted (${counting.currency})`} value={amount} onChangeText={setAmount} keyboardType="decimal-pad" error={errors.counted ?? errors.transfer} />
              <Button
                title="Counted"
                size="lg"
                loading={busy}
                onPress={async () => {
                  if (await run('POST', `cash/transfers/${counting.id}/confirm`, { counted: amount.trim() })) setCounting(null);
                }}
              />
              {canReject ? <Button title="Refuse instead" variant="outline" onPress={() => setRefusing(true)} /> : null}
            </>
          )
        ) : null}
      </Sheet>
    </Scroll>
  );
}
