import { useState } from 'react';
import { Text, View } from 'react-native';

import { Input } from '@/components/entry-form';
import { CONDITIONS, Chips } from '@/components/field-forms';
import { Button } from '@/components/ui/button';
import { Badge, Banner, Card } from '@/components/ui/misc';
import type { PhoneCheckout, PhoneRelease } from '@/logbook/transport';
import { useField } from '@/store/field';
import { toast } from '@/store/toast';

/*
 * Booking work on the phone (ADR-0036 phase 5), shared by the asset page
 * (after a scan) and the Bookings desk: release a booked asset, confirm
 * or decline taking it, check it back in. What is entered is kept on the
 * phone and sent when connected; the server checks it against the same
 * rules as the web (readings against history, every accessory, inspection
 * entries) and a refusal stays on the phone with its reason.
 */

export const OUTCOMES: Record<string, string> = {
  good: 'Good order',
  needs_cleaning: 'Needs cleaning',
  needs_attention: 'Needs attention',
  damaged: 'Damaged',
  lost: 'Lost',
};

const UNIT: Record<string, string> = { odometer: 'km', hour_meter: 'hours' };
const PRESENT: Record<string, string> = { yes: 'Present', no: 'Missing' };

const number = (text: string) => (/^\d+([.,]\d+)?$/.test(text.trim()) ? Number(text.trim().replace(',', '.')) : null);

/** Every accessory answered present or missing: the server refuses a release with one left out. */
function Accessories({ names, value, onChange }: { names: string[]; value: Record<string, string>; onChange: (v: Record<string, string>) => void }) {
  if (names.length === 0) return null;
  return (
    <View className="gap-2">
      {names.map((n) => (
        <Chips key={n} label={n} options={PRESENT} value={value[n] ?? ''} onChange={(v) => onChange({ ...value, [n]: v })} />
      ))}
    </View>
  );
}

/** One booking ready to go out: who it is for, and the release form. */
export function ReleaseCard({ release, waiting }: { release: PhoneRelease; waiting: boolean }) {
  const { record } = useField();
  const [open, setOpen] = useState(false);
  const [condition, setCondition] = useState(release.hints.condition ?? 'good');
  const [reading, setReading] = useState('');
  const [marks, setMarks] = useState<Record<string, string>>({});
  const [note, setNote] = useState('');
  const { hints } = release;

  const save = async () => {
    const value = hints.measure ? number(reading) : null;
    if (hints.measure && value === null) return toast(`Give the ${UNIT[hints.measure]} reading.`, 'error');
    if (hints.measure && hints.lastReading !== null && value! < hints.lastReading) {
      return toast(`It is below the last ${hints.lastReading} recorded.`, 'error');
    }
    if (hints.accessories.some((n) => !marks[n])) return toast('Mark every accessory present or missing.', 'error');
    await record({
      kind: 'release',
      target: release.allocationId,
      item: release.resourceId,
      body: {
        condition,
        reading_measure: hints.measure,
        opening_reading: value,
        accessories: hints.accessories.map((name) => ({ name, present: marks[name] === 'yes' })),
        note: note.trim() || null,
      },
      label: `Check-out of ${release.asset} to ${release.for}`,
    });
    toast('Saved. Sent when you are online.');
    setOpen(false);
  };

  return (
    <Card className="gap-3">
      <View className="flex-row items-center gap-2">
        <Text className="flex-1 text-base font-semibold text-slate-900">{release.asset}</Text>
        <Badge label={release.request} tone="blue" />
      </View>
      <Text className="text-sm text-slate-600">{`For ${release.for} · ${release.from} → ${release.to}`}</Text>
      <Text className="text-sm text-slate-600">{release.purpose}</Text>
      {waiting ? (
        <Badge label="Check-out not sent yet" tone="amber" />
      ) : hints.needsCheckoutSheet ? (
        <Banner tone="info">Its booking rule asks for a check-out inspection: submit the inspection, then check it out on the web.</Banner>
      ) : !open ? (
        <Button title="Check out" icon="key-outline" onPress={() => setOpen(true)} />
      ) : (
        <>
          <Chips label="Condition" options={CONDITIONS} value={condition} onChange={setCondition} />
          {hints.measure ? (
            <Input
              value={reading}
              onChange={setReading}
              keyboard="decimal-pad"
              placeholder={`Reading (${UNIT[hints.measure]})${hints.lastReading !== null ? `, last ${hints.lastReading}` : ''}`}
            />
          ) : null}
          <Accessories names={hints.accessories} value={marks} onChange={setMarks} />
          <Input value={note} onChange={setNote} multiline placeholder="Note (optional)" />
          <View className="flex-row gap-2">
            <Button title="Cancel" variant="outline" onPress={() => setOpen(false)} className="flex-1" />
            <Button title="Save" onPress={() => void save()} className="flex-1" />
          </View>
        </>
      )}
    </Card>
  );
}

/** A check-out: the receiver confirms or declines; the desk checks it back in. */
export function CheckoutCard({ checkout, waiting }: { checkout: PhoneCheckout; waiting: boolean }) {
  const { record } = useField();
  const [form, setForm] = useState<'decline' | 'checkin' | null>(null);
  const [reason, setReason] = useState('');
  const [outcome, setOutcome] = useState('good');
  const [condition, setCondition] = useState(checkout.openingCondition ?? 'good');
  const [reading, setReading] = useState('');
  const [marks, setMarks] = useState<Record<string, string>>({});
  const lost = outcome === 'lost';

  const confirm = async () => {
    await record({ kind: 'confirm', target: checkout.id, item: checkout.resourceId, body: {}, label: `Taking ${checkout.asset}` });
    toast('Saved. Sent when you are online.');
  };

  const decline = async () => {
    if (reason.trim() === '') return toast('Say why you do not take it.', 'error');
    await record({ kind: 'decline', target: checkout.id, item: checkout.resourceId, body: { reason: reason.trim() }, label: `Declining ${checkout.asset}` });
    toast('Saved. Sent when you are online.');
    setForm(null);
  };

  const checkin = async () => {
    const value = !lost && checkout.measure ? number(reading) : null;
    if (!lost && checkout.measure && value === null) return toast(`Give the ${UNIT[checkout.measure]} reading on return.`, 'error');
    if (!lost && checkout.accessories.some((n) => !marks[n])) return toast('Mark every accessory present or missing.', 'error');
    if (['needs_attention', 'damaged', 'lost'].includes(outcome) && reason.trim() === '') return toast('Say what is wrong.', 'error');
    await record({
      kind: 'checkin',
      target: checkout.id,
      item: checkout.resourceId,
      body: {
        outcome,
        condition: lost ? null : condition,
        closing_reading: value,
        accessories: lost ? null : checkout.accessories.map((name) => ({ name, present: marks[name] === 'yes' })),
        note: reason.trim() || null,
      },
      label: `Check-in of ${checkout.asset}`,
    });
    toast('Saved. Sent when you are online.');
    setForm(null);
  };

  return (
    <Card className="gap-3">
      <View className="flex-row items-center gap-2">
        <Text className="flex-1 text-base font-semibold text-slate-900">{checkout.asset}</Text>
        <Badge label={checkout.overdue ? 'Overdue' : checkout.statusLabel} tone={checkout.overdue ? 'red' : checkout.status === 'pending' ? 'amber' : 'blue'} />
      </View>
      <Text className="text-sm text-slate-600">{`${checkout.reference} · ${checkout.mine ? 'You' : checkout.holder} · due ${checkout.dueAt}`}</Text>
      {checkout.openingReading ? <Text className="text-sm text-slate-600">{`Out at ${checkout.openingReading} ${UNIT[checkout.measure ?? ''] ?? ''}`}</Text> : null}
      {checkout.accessories.length > 0 ? <Text className="text-sm text-slate-600">{`With ${checkout.accessories.join(', ')}`}</Text> : null}

      {waiting ? (
        <Badge label="Saved, not sent yet" tone="amber" />
      ) : form === 'decline' ? (
        <>
          <Input value={reason} onChange={setReason} multiline placeholder="Why you do not take it" />
          <View className="flex-row gap-2">
            <Button title="Cancel" variant="outline" onPress={() => setForm(null)} className="flex-1" />
            <Button title="Decline" onPress={() => void decline()} className="flex-1" />
          </View>
        </>
      ) : form === 'checkin' ? (
        checkout.needsReturnSheet ? (
          <Banner tone="info">Its booking rule asks for a return inspection: submit the inspection, then check it in on the web.</Banner>
        ) : (
          <>
            <Chips label="How it came back" options={OUTCOMES} value={outcome} onChange={setOutcome} />
            {!lost ? <Chips label="Condition" options={CONDITIONS} value={condition} onChange={setCondition} /> : null}
            {!lost && checkout.measure ? (
              <Input value={reading} onChange={setReading} keyboard="decimal-pad" placeholder={`Closing reading (${UNIT[checkout.measure]})`} />
            ) : null}
            {!lost ? <Accessories names={checkout.accessories} value={marks} onChange={setMarks} /> : null}
            <Input value={reason} onChange={setReason} multiline placeholder={outcome === 'good' ? 'Note (optional)' : 'What is wrong'} />
            <Text className="text-xs text-slate-500">Damage, a loss or missing accessories raise an issue on the asset.</Text>
            <View className="flex-row gap-2">
              <Button title="Cancel" variant="outline" onPress={() => setForm(null)} className="flex-1" />
              <Button title="Check in" onPress={() => void checkin()} className="flex-1" />
            </View>
          </>
        )
      ) : (
        <View className="gap-2">
          {checkout.can.confirm ? <Button title="I have it" icon="checkmark-circle-outline" onPress={() => void confirm()} /> : null}
          {checkout.can.decline ? <Button title="Decline" variant="outline" onPress={() => setForm('decline')} /> : null}
          {checkout.can.receive ? <Button title="Check in" icon="return-down-back-outline" onPress={() => setForm('checkin')} /> : null}
        </View>
      )}
    </Card>
  );
}
