import { router, useFocusEffect } from 'expo-router';
import { useCallback, useState } from 'react';
import { RefreshControl, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { when } from '@/components/entries';
import { Input } from '@/components/entry-form';
import { CONDITIONS, Chips, Waiting } from '@/components/field-forms';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { Badge, Banner, Card, EmptyState } from '@/components/ui/misc';
import { errorMessage } from '@/lib/api/client';
import { field, type PhoneRental } from '@/logbook/transport';
import { useField } from '@/store/field';
import { toast } from '@/store/toast';

type Step = { rental: PhoneRental; item: PhoneRental['items'][number]; kind: 'handover' | 'return' };

const METERS: Record<string, string> = { none: 'No meter', odometer: 'Odometer', hour_meter: 'Hour meter' };

/**
 * Today's rental handovers and returns (ADR-0035 R3). Each is recorded on
 * the phone with the asset's condition and meter reading and sent when
 * connected, with its key: sending twice changes nothing, and if someone
 * else recorded it first the phone says so. Operational only, no amounts.
 */
export default function RentalsScreen() {
  const insets = useSafeAreaInsets();
  const allActions = useField((s) => s.actions);
  const { record, dismiss, flush } = useField();
  const [rentals, setRentals] = useState<PhoneRental[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [step, setStep] = useState<Step | null>(null);
  const [condition, setCondition] = useState('good');
  const [meter, setMeter] = useState('none');
  const [reading, setReading] = useState('');
  const [note, setNote] = useState('');
  const [damage, setDamage] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      await flush();
      setRentals((await field.rentals()).data);
      setError(null);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setLoading(false);
    }
  }, [flush]);

  // On opening, and on coming back to it: what was just sent shows.
  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load]),
  );

  const actions = allActions.filter((a) => a.kind === 'handover' || a.kind === 'return');
  const waiting = (itemId: string) => actions.some((a) => a.item === itemId && a.refused === null);

  const begin = (rental: PhoneRental, item: PhoneRental['items'][number], kind: Step['kind']) => {
    setStep({ rental, item, kind });
    setCondition(item.condition ?? 'good');
    setMeter(item.measure ?? 'none');
    setReading('');
    setNote('');
    setDamage('');
  };

  const save = async () => {
    if (!step) return;
    const { rental, item, kind } = step;
    const needsReading = kind === 'handover' ? meter !== 'none' : item.measure !== null;
    if (needsReading && !/^\d+([.,]\d+)?$/.test(reading.trim())) {
      toast('Give the meter reading.', 'error');
      return;
    }
    const value = needsReading ? Number(reading.trim().replace(',', '.')) : null;
    const at = new Date().toISOString();
    if (kind === 'handover') {
      await record({
        kind,
        target: rental.id,
        item: item.id,
        body: { condition, handed_over_at: at, reading_measure: meter === 'none' ? null : meter, opening_reading: value, note: note.trim() || null },
        label: `Handover of ${item.label} (${rental.reference})`,
      });
    } else {
      await record({
        kind,
        target: rental.id,
        item: item.id,
        body: { condition, returned_at: at, closing_reading: value, note: note.trim() || null, damage: damage.trim() ? { title: damage.trim(), severity: 'medium' } : null },
        label: `Return of ${item.label} (${rental.reference})`,
      });
    }
    toast('Saved. Sent when you are online.');
    setStep(null);
  };

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader title="Rentals today" subtitle="Handovers and returns" icon="arrow-back" onIcon={() => router.back()} />
      <ScrollView
        keyboardShouldPersistTaps="handled"
        refreshControl={<RefreshControl refreshing={loading} onRefresh={() => void load()} />}
        contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: insets.bottom + 32 }}>
        {error ? <Banner tone="warning">{`Rentals could not be loaded: ${error}`}</Banner> : null}
        <Waiting actions={actions} onDismiss={(a) => void dismiss(a)} />

        {step ? (
          <Card className="gap-3">
            <Text className="text-base font-semibold text-slate-900">{`${step.kind === 'handover' ? 'Hand over' : 'Take back'} ${step.item.label}`}</Text>
            {step.kind === 'return' && step.item.openingReading ? (
              <Text className="text-sm text-slate-600">{`Opening reading ${step.item.openingReading}`}</Text>
            ) : null}
            <Chips label="Condition" options={CONDITIONS} value={condition} onChange={setCondition} />
            {step.kind === 'handover' ? <Chips label="Meter" options={METERS} value={meter} onChange={setMeter} /> : null}
            {(step.kind === 'handover' ? meter !== 'none' : step.item.measure !== null) ? (
              <Input value={reading} onChange={setReading} keyboard="decimal-pad" placeholder={step.kind === 'handover' ? 'Opening reading' : 'Closing reading'} />
            ) : null}
            {step.kind === 'return' ? <Input value={damage} onChange={setDamage} placeholder="Damage or problem (leave empty if none)" /> : null}
            <Input value={note} onChange={setNote} multiline placeholder="Note (optional)" />
            <Text className="text-xs text-slate-500">Add photos of the asset on the web agreement page.</Text>
            <View className="flex-row gap-2">
              <Button title="Cancel" variant="outline" onPress={() => setStep(null)} className="flex-1" />
              <Button title="Save" onPress={() => void save()} className="flex-1" />
            </View>
          </Card>
        ) : null}

        {rentals.length === 0 && !loading && !error ? (
          <EmptyState icon="swap-horizontal-outline" title="Nothing to hand over today" message="Agreements on hire, or starting today, show here." />
        ) : null}

        {rentals.map((r) => (
          <Card key={r.id} className="gap-3">
            <View className="flex-row items-center gap-2">
              <Text className="flex-1 text-base font-semibold text-slate-900">{`${r.reference} · ${r.party}`}</Text>
              {r.overdue ? <Badge label="Overdue" tone="red" /> : <Badge label={r.direction === 'outbound' ? 'Hire out' : 'Hire in'} tone="blue" />}
            </View>
            <Text className="text-sm text-slate-600">{`${when(r.startsAt)} → ${when(r.endsAt)}`}</Text>
            {r.items.map((i) => (
              <View key={i.id} className="flex-row items-center gap-2">
                <Text className="flex-1 text-sm text-slate-800">{i.label}</Text>
                {waiting(i.id) ? (
                  <Badge label="Not sent" tone="amber" />
                ) : i.next === 'handover' ? (
                  <Button title="Hand over" variant="outline" onPress={() => begin(r, i, 'handover')} />
                ) : i.next === 'return' ? (
                  <Button title="Take back" variant="outline" onPress={() => begin(r, i, 'return')} />
                ) : (
                  <Badge label={i.returnedAt ? 'Returned' : 'Out'} tone="green" />
                )}
              </View>
            ))}
          </Card>
        ))}
      </ScrollView>
    </View>
  );
}
