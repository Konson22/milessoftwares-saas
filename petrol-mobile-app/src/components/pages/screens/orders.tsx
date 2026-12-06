import { Ionicons } from '@expo/vector-icons';
import * as Linking from 'expo-linking';
import { type ComponentProps, useState } from 'react';
import { Text, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Badge, Banner, EmptyState } from '@/components/ui/misc';
import { Sheet } from '@/components/ui/sheet';
import { useAction } from '@/hooks/use-page';
import { decimalsFor } from '@/lib/currencies';
import { moneyIn, time } from '@/lib/format';
import { colors } from '@/lib/theme';

import { Chips, Panel, Scroll } from '../kit';
import type { ScreenProps } from '../types';

/* petrol-app FuelOrderController@index. */

interface Order {
  id: string;
  number: string;
  status: 'requested' | 'scheduled' | 'loaded' | 'delivered' | 'cancelled';
  customer: { id: string; name: string; phone: string | null };
  product: string | null;
  productId: string;
  litres: string;
  loadedLitres: string | null;
  address: string;
  contactPhone: string | null;
  wantedAt: string | null;
  scheduledFor: string | null;
  payment: 'account' | 'on_delivery';
  vehicle: { id: string; name: string; plate: string } | null;
  driver: { id: string; name: string } | null;
  totalMinor: number | null;
  currency: string;
  paidMinor: number;
  dueMinor: number;
  deliveredAt: string | null;
  receivedBy: string | null;
  cancelReason: string | null;
}

interface Props {
  status: string;
  counts: Record<string, number>;
  orders: Order[];
  shiftOpen: boolean;
  canCreate: boolean;
  canDispatch: boolean;
  canCollect: boolean;
}

const STATUS: Record<Order['status'], { label: string; tone: 'amber' | 'blue' | 'purple' | 'green' | 'neutral' }> = {
  requested: { label: 'New', tone: 'amber' },
  scheduled: { label: 'Scheduled', tone: 'blue' },
  loaded: { label: 'On the road', tone: 'purple' },
  delivered: { label: 'Delivered', tone: 'green' },
  cancelled: { label: 'Cancelled', tone: 'neutral' },
};

const TABS = [
  { value: 'open', label: 'Open' },
  { value: 'loaded', label: 'On the road' },
  { value: 'delivered', label: 'Delivered' },
  { value: 'all', label: 'All' },
];

/**
 * Fuel orders on the phone: what is going out, to whom and where, a call to
 * the site, "delivered" for the driver, and the cash on delivery for the
 * cashier. Taking, scheduling and loading are on the web.
 */
export function OrdersScreen({ page, path, reload, go }: ScreenProps<Props>) {
  const { orders, counts, status, canDispatch, canCollect } = page.props;
  const { run, busy, errors } = useAction(path, reload);
  const [delivering, setDelivering] = useState<Order | null>(null);
  const [collecting, setCollecting] = useState<Order | null>(null);
  const [receivedBy, setReceivedBy] = useState('');
  const [amount, setAmount] = useState('');

  return (
    <Scroll onRefresh={reload}>
      <Chips
        scroll
        options={TABS.map((t) => ({ value: t.value, label: counts[t.value] ? `${t.label} (${counts[t.value]})` : t.label }))}
        value={status}
        onChange={(value) => go(`orders?status=${value}`)}
      />

      {orders.length === 0 ? (
        <EmptyState icon="car-outline" title="No orders here" message="Orders are taken on the web, under Fuel orders." />
      ) : (
        orders.map((o) => {
          const s = STATUS[o.status] ?? STATUS.cancelled;
          const phone = o.contactPhone ?? o.customer.phone;
          return (
            <Panel key={o.id} title={`${o.number} · ${o.customer.name}`} right={<Badge label={s.label} tone={s.tone} />}>
              <View className="gap-2 px-4 py-3">
                <Text className="text-base font-semibold text-slate-900">
                  {o.loadedLitres ?? o.litres} L {o.product ?? ''}
                  {o.totalMinor !== null ? ` · ${moneyIn(o.totalMinor, o.currency)}` : ''}
                </Text>
                <Line icon="location-outline" text={o.address} />
                <Line
                  icon="time-outline"
                  text={
                    o.deliveredAt
                      ? `Delivered ${time(o.deliveredAt)}${o.receivedBy ? ` to ${o.receivedBy}` : ''}`
                      : o.scheduledFor
                        ? `Leaves ${time(o.scheduledFor)}`
                        : o.wantedAt
                          ? `Wanted ${time(o.wantedAt)}`
                          : 'As soon as possible'
                  }
                />
                {o.vehicle || o.driver ? <Line icon="bus-outline" text={[o.vehicle ? `${o.vehicle.name} (${o.vehicle.plate})` : null, o.driver?.name].filter(Boolean).join(' · ')} /> : null}
                <Line icon="card-outline" text={o.payment === 'account' ? "On the customer's account" : 'Cash on delivery'} />
                {o.dueMinor > 0 ? <Banner tone="warning">{moneyIn(o.dueMinor, o.currency)} to collect</Banner> : null}
                {o.cancelReason ? <Text className="text-sm text-red-700">Cancelled: {o.cancelReason}</Text> : null}
              </View>
              <View className="flex-row flex-wrap gap-2 border-t border-slate-100 px-4 py-3">
                {phone ? <Button title="Call" icon="call-outline" variant="outline" onPress={() => void Linking.openURL(`tel:${phone}`)} /> : null}
                {(canDispatch || canCollect) && o.status === 'loaded' ? (
                  <Button
                    title="Delivered"
                    icon="checkmark-done-outline"
                    onPress={() => {
                      setReceivedBy('');
                      setDelivering(o);
                    }}
                  />
                ) : null}
                {canCollect && o.dueMinor > 0 ? (
                  <Button
                    title="Receive cash"
                    icon="cash-outline"
                    variant="outline"
                    onPress={() => {
                      setAmount((o.dueMinor / 10 ** decimalsFor(o.currency)).toFixed(decimalsFor(o.currency)));
                      setCollecting(o);
                    }}
                  />
                ) : null}
              </View>
            </Panel>
          );
        })
      )}

      <Sheet visible={delivering !== null} onClose={() => setDelivering(null)} title={delivering ? `Delivered ${delivering.number}` : 'Delivered'}>
        {delivering ? (
          <View className="gap-3">
            <Field label="Received by" value={receivedBy} onChangeText={setReceivedBy} error={errors.received_by ?? errors.order} />
            <Button
              title="Mark delivered"
              icon="checkmark-done-outline"
              loading={busy}
              onPress={async () => {
                if (await run('POST', `orders/${delivering.id}/deliver`, { received_by: receivedBy.trim() || null })) setDelivering(null);
              }}
            />
          </View>
        ) : null}
      </Sheet>

      <Sheet visible={collecting !== null} onClose={() => setCollecting(null)} title={collecting ? `Cash for ${collecting.number}` : 'Receive cash'}>
        {collecting ? (
          <View className="gap-3">
            <Text className="text-sm text-slate-600">The cash the driver brought back from {collecting.customer.name}. It goes into the drawer.</Text>
            <Field label={`Amount (${collecting.currency})`} value={amount} onChangeText={setAmount} keyboardType="decimal-pad" error={errors.amount} />
            <Button
              title="Receive cash"
              icon="cash-outline"
              loading={busy}
              onPress={async () => {
                if (await run('POST', `orders/${collecting.id}/collect`, { amount: amount.trim() })) setCollecting(null);
              }}
            />
          </View>
        ) : null}
      </Sheet>
    </Scroll>
  );
}

function Line({ icon, text }: { icon: ComponentProps<typeof Ionicons>['name']; text: string }) {
  return (
    <View className="flex-row items-start gap-2">
      <Ionicons name={icon} size={16} color={colors.faint} />
      <Text className="flex-1 text-sm text-slate-700">{text}</Text>
    </View>
  );
}
