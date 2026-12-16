import * as Crypto from 'expo-crypto';
import { useState } from 'react';
import { Pressable, Text, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Banner, EmptyState } from '@/components/ui/misc';
import { Sheet } from '@/components/ui/sheet';
import { openPage, type FieldErrors } from '@/hooks/use-page';
import { ApiError, errorMessage } from '@/lib/api/client';
import { haptic } from '@/lib/feedback';
import { amountInput, litres, moneyIn } from '@/lib/format';
import { act } from '@/lib/pages';
import { scope } from '@/offline/cache';
import { useOutbox } from '@/offline/outbox';
import { toast } from '@/store/toast';

import { Chips, Detail, ListRow, Panel, Scroll } from '../kit';
import type { ScreenProps } from '../types';
import { amountText, milliForAmount, minorIn, toMilli, totalFor, type SellProps } from './sales';

/**
 * An attendant's bill: fuel put on a customer's account. Only bills are
 * entered at a bills-only station; fuel paid in cash is not, the meter
 * counts it and the attendant hands the cash to the cashier. Without a
 * connection the bill waits on the phone and is sent under the same key.
 */
export function BillScreen({ page, path, reload }: ScreenProps<SellProps>) {
  const { shift, nozzles, methods, customers, collectionMode, crew } = page.props;
  const me = crew?.attendantId ?? null;
  const owner = scope();
  const enqueue = useOutbox((s) => s.enqueue);

  const [key, setKey] = useState(() => Crypto.randomUUID());
  // The nozzles this attendant works on the open shift, by pump: a pump
  // usually has two (petrol and diesel) under the one attendant.
  const mine = nozzles.filter((n) => me !== null && n.attendantIds.includes(me));
  const pumps = Array.from(
    mine
      .reduce((acc, n) => {
        const id = n.pump?.id ?? n.id;
        const row = acc.get(id) ?? { id, code: n.pump?.code ?? n.code, nozzles: [] as typeof mine };
        row.nozzles.push(n);
        return acc.set(id, row);
      }, new Map<string, { id: string; code: string; nozzles: typeof mine }>())
      .values(),
  );
  const [chosenPump, setPumpId] = useState<string | null>(null);
  const pump = pumps.find((p) => p.id === chosenPump) ?? (pumps.length === 1 ? pumps[0] : null);
  const [chosen, setNozzleId] = useState<string | null>(null);
  // One nozzle on the pump: it is the one. Two (petrol, diesel): the attendant picks the fuel.
  const nozzleId = pump === null ? null : chosen && pump.nozzles.some((n) => n.id === chosen) ? chosen : pump.nozzles.length === 1 ? pump.nozzles[0].id : null;
  const [by, setBy] = useState<'litres' | 'amount'>('litres');
  const [value, setValue] = useState('');
  // An existing customer picked from the list, or everything typed in: the
  // company or organisation (the station adds it), the driver, the plate.
  const [mode, setMode] = useState<'existing' | 'typed'>('existing');
  const [customerId, setCustomerId] = useState<string | null>(null);
  const [company, setCompany] = useState('');
  const [driver, setDriver] = useState('');
  // The vehicle filled: optional, printed on the receipt.
  const [plate, setPlate] = useState('');
  const [picking, setPicking] = useState(false);
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<FieldErrors>({});

  const credit = methods.find((m) => m.kind === 'credit') ?? null;
  const nozzle = mine.find((n) => n.id === nozzleId) ?? null;
  const picked = mode === 'existing' ? (customers.find((c) => c.id === customerId) ?? null) : null;
  // Typed in: billed to the company, or to the driver when there is no company.
  const typedName = mode === 'typed' ? (company.trim() || driver.trim()).replace(/\s+/g, ' ') : '';
  const customer = picked ?? (typedName ? { id: null, name: typedName } : null);
  const currency = nozzle?.currency ?? page.props.currency ?? 'USD';
  const price = nozzle?.priceMinor ?? null;
  const milli = price === null ? null : by === 'litres' ? toMilli(value) : (() => {
    const minor = minorIn(value, currency);
    return minor === null ? null : milliForAmount(minor, price);
  })();
  const total = price && milli ? totalFor(milli, price) : null;

  const payload = () => ({
    nozzle_id: nozzleId ?? '',
    litres: by === 'litres' ? value.trim() : null,
    amount: by === 'amount' ? amountInput(value) : null,
    attendant_id: me ?? '',
    // A bill takes no cash; the station's rule still names who collects.
    collected_by: collectionMode === 'cashier' ? 'cashier' : 'attendant',
    payments: [
      {
        method_id: credit?.id ?? '',
        amount: total === null ? '' : amountText(total, currency),
        reference: null,
        customer_id: picked?.id ?? null,
        customer_name: picked ? null : typedName || null,
      },
    ],
    vehicle_plate: plate.trim() === '' ? null : plate.trim().toUpperCase(),
    driver_name: driver.trim() === '' ? null : driver.trim(),
  });

  const label = () => `Bill · ${customer?.name ?? ''}${plate.trim() ? ` · ${plate.trim().toUpperCase()}` : ''} · ${milli === null ? '' : litres(milli / 1000)} · ${total === null ? '' : moneyIn(total, currency)}`;

  const reset = () => {
    setValue('');
    setCustomerId(null);
    setCompany('');
    setDriver('');
    setPlate('');
    setErrors({});
  };

  const keep = () => {
    if (!owner) return;
    enqueue({ id: key, owner, kind: 'sale.record', payload: payload(), label: label() });
    haptic.success();
    toast('No connection: the bill is kept on this phone and sent when the connection is back.', 'warning');
    setKey(Crypto.randomUUID());
    reset();
  };

  const check = (): string | null => {
    if (!credit) return 'This station has no bill (credit) payment method. Ask the manager to add one.';
    if (!pump) return 'Choose the pump.';
    if (!nozzle) return 'Choose the fuel: petrol or diesel.';
    if (price === null) return `${nozzle.product} has no selling price yet.`;
    if (milli === null || milli <= 0 || total === null) return by === 'litres' ? 'Enter the litres.' : 'Enter the amount.';
    if (!customer) return mode === 'existing' ? 'Choose the customer.' : 'Type the company or the driver name.';
    return null;
  };

  const submit = async () => {
    const problem = check();
    if (problem) {
      haptic.error();
      toast(problem, 'error');
      return;
    }
    // Always try the station first, even on a form kept from earlier: the
    // connection may be back. Only a call that cannot reach it keeps it here.
    setBusy(true);
    setErrors({});
    try {
      const result = await act('POST', 'sales', { ...payload(), idempotency_key: key }, path);
      haptic.success();
      toast(`Billed to ${customer?.name ?? 'the customer'}.`);
      setKey(Crypto.randomUUID());
      reset();
      if (result.redirect && result.redirect !== path) openPage(result.redirect);
      void reload();
    } catch (e) {
      if (e instanceof ApiError && e.offline) return keep();
      haptic.error();
      if (e instanceof ApiError && e.status === 422) setErrors(Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])));
      toast(errorMessage(e), 'error');
    } finally {
      setBusy(false);
    }
  };

  if (!shift) {
    return (
      <Scroll onRefresh={reload}>
        <EmptyState icon="time-outline" title="No shift is open" message="Bills start once the supervisor opens the shift." />
      </Scroll>
    );
  }

  if (mine.length === 0) {
    return (
      <Scroll onRefresh={reload}>
        <EmptyState icon="person-outline" title="You are not on a pump" message={`Shift ${shift.number} is open, but you are not assigned to a pump on it. Ask the supervisor.`} />
      </Scroll>
    );
  }

  return (
    <Scroll onRefresh={reload}>
      {page.stale ? <Banner tone="warning">No connection. Bills are kept on this phone and sent when the connection is back.</Banner> : null}
      {!credit ? <Banner tone="error">This station has no bill (credit) payment method. Ask the manager to add one.</Banner> : null}

      <Banner tone="info">Enter only fuel billed to a customer. Fuel paid in cash is not entered: the meter counts it. Hand the cash to the cashier.</Banner>

      <Panel title={`Pump · shift ${shift.number}`}>
        <View className="gap-3 p-4">
          {pumps.length > 1 ? (
            <Chips
              options={pumps.map((p) => ({ value: p.id, label: p.code }))}
              value={pump?.id ?? null}
              onChange={(id) => {
                setPumpId(id);
                setNozzleId(null);
              }}
            />
          ) : pump ? (
            <Text className="text-lg font-bold text-slate-900">{pump.code}</Text>
          ) : null}
          {pump ? (
            <View className="flex-row flex-wrap gap-2">
              {pump.nozzles.map((n) => {
                const on = n.id === nozzleId;
                return (
                  <Pressable
                    key={n.id}
                    accessibilityRole="radio"
                    accessibilityState={{ selected: on }}
                    accessibilityLabel={`${n.product} on ${n.code}`}
                    onPress={() => setNozzleId(n.id)}
                    className={`min-w-[40%] flex-1 border px-3 py-3 ${on ? 'border-brand-600 bg-brand-600' : 'border-slate-300 bg-white active:bg-brand-50'}`}>
                    <Text className={`text-lg font-bold ${on ? 'text-white' : 'text-slate-900'}`} numberOfLines={1}>
                      {n.product}
                    </Text>
                    <Text className={`text-sm ${on ? 'text-brand-100' : 'text-slate-600'}`}>Nozzle {n.code}</Text>
                    <Text className={`text-xs ${on ? 'text-brand-100' : 'text-slate-500'}`}>{n.priceMinor === null ? 'No price' : `${moneyIn(n.priceMinor, n.currency)} / L`}</Text>
                  </Pressable>
                );
              })}
            </View>
          ) : (
            <Text className="text-sm text-slate-500">Choose the pump.</Text>
          )}
          {pump && pump.nozzles.length > 1 && !nozzle ? <Text className="text-sm text-slate-500">Which fuel did the customer take?</Text> : null}
        </View>
        {errors.nozzle_id ? <Text className="px-4 pb-3 text-sm text-red-700">{errors.nozzle_id}</Text> : null}
      </Panel>

      <Panel title="Fuel">
        <View className="gap-3 p-4">
          <Chips
            options={[
              { value: 'litres', label: 'Litres' },
              { value: 'amount', label: `Amount (${currency})` },
            ]}
            value={by}
            onChange={(next) => {
              setBy(next);
              setValue('');
            }}
          />
          <Field
            value={value}
            onChangeText={setValue}
            keyboardType="decimal-pad"
            placeholder={by === 'litres' ? '0.000' : '0'}
            prefix={by === 'amount' ? currency : undefined}
            trailing={by === 'litres' ? <Text className="ml-2 text-base text-slate-500">L</Text> : undefined}
            error={errors.litres ?? errors.amount}
            accessibilityLabel={by === 'litres' ? 'Litres' : 'Amount'}
          />
          {total !== null && milli !== null ? (
            <View className="border border-slate-200 bg-slate-50 px-3 py-2">
              <Detail label="Litres" value={litres(milli / 1000)} />
              <Detail label="To bill" value={moneyIn(total, currency)} strong />
            </View>
          ) : null}
        </View>
      </Panel>

      <Panel title="Bill to">
        <View className="gap-3 p-4">
          <Chips
            options={[
              { value: 'existing', label: 'Existing customer' },
              { value: 'typed', label: 'Type in details' },
            ]}
            value={mode}
            onChange={(next) => {
              setMode(next);
              setErrors({});
            }}
          />
          {mode === 'existing' ? (
            <>
              <Button
                title={picked ? picked.name : 'Choose the customer'}
                icon="people-outline"
                variant={picked ? 'secondary' : 'outline'}
                size="lg"
                onPress={() => setPicking(true)}
              />
              <Text className="text-sm text-slate-500">Not on the list? Use Type in details.</Text>
            </>
          ) : (
            <>
              <Field
                label="Company or organisation"
                value={company}
                onChangeText={setCompany}
                placeholder="e.g. Kator Builders"
                autoCapitalize="words"
                icon="business-outline"
              />
              <Text className="text-sm text-slate-500">Saved as a new customer; the manager sets their credit limit. No company: the driver is billed.</Text>
            </>
          )}
          {errors.payments ? <Text className="text-sm text-red-700">{errors.payments}</Text> : null}
          <Field
            label="Driver name (optional)"
            value={driver}
            onChangeText={setDriver}
            placeholder="Who drove in"
            autoCapitalize="words"
            maxLength={80}
            icon="person-outline"
            error={errors.driver_name}
          />
          <Field
            label="Number plate (optional)"
            value={plate}
            onChangeText={setPlate}
            placeholder="e.g. SSD 123A"
            autoCapitalize="characters"
            autoCorrect={false}
            maxLength={20}
            icon="car-outline"
            error={errors.vehicle_plate}
          />
        </View>
      </Panel>

      <Button
        title={total === null ? 'Save bill' : `Save bill · ${moneyIn(total, currency)}`}
        size="lg"
        icon="checkmark"
        loading={busy}
        disabled={!credit}
        onPress={() => void submit()}
      />

      <Sheet visible={picking} onClose={() => setPicking(false)} title="Customer">
        <BillToPicker
          customers={customers}
          onPick={(id) => {
            setCustomerId(id);
            setPicking(false);
          }}
          onType={(name) => {
            setMode('typed');
            setCompany(name);
            setPicking(false);
          }}
        />
      </Sheet>
    </Scroll>
  );
}

/** Search the station's customers; a name not among them can be billed as a new customer. */
function BillToPicker({ customers, onPick, onType }: { customers: { id: string; name: string }[]; onPick: (id: string) => void; onType: (name: string) => void }) {
  const [search, setSearch] = useState('');
  const typed = search.trim().replace(/\s+/g, ' ');
  const query = typed.toLowerCase();
  const shown = customers.filter((c) => c.name.toLowerCase().includes(query)).slice(0, 50);
  const exact = customers.find((c) => c.name.toLowerCase() === query);
  return (
    <>
      <Field value={search} onChangeText={setSearch} placeholder="Search or type a customer or company" icon="search" autoCapitalize="words" accessibilityLabel="Customer name" />
      {typed.length > 1 && !exact ? (
        <Button title={`Type in "${typed}" as a new customer`} icon="person-add-outline" variant="outline" onPress={() => onType(typed)} />
      ) : null}
      {shown.length === 0 && typed.length <= 1 ? <Text className="text-base text-slate-500">No customers yet. Type a name.</Text> : null}
      {shown.map((c) => (
        <ListRow key={c.id} title={c.name} onPress={() => onPick(c.id)} />
      ))}
    </>
  );
}
