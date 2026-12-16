import { Ionicons } from '@expo/vector-icons';
import { useState } from 'react';
import { Text, View } from 'react-native';

import { Button, IconButton } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Badge } from '@/components/ui/misc';
import { Sheet } from '@/components/ui/sheet';
import { useAction } from '@/hooks/use-page';
import { prettyDate, quantityText } from '@/lib/format';
import { withQuery } from '@/lib/pages';
import { colors } from '@/lib/theme';
import { INVENTORY_UNITS, type InventoryUnit } from '@/local/common';

import { Chips, DayPicker, ListRow, Panel, Scroll } from '../kit';
import type { ScreenProps } from '../types';

type Shift = 'morning' | 'evening';

interface StoreItem {
  id: string;
  name: string;
  unit: string;
  onHandMilli: number;
  lowMilli: number;
}

interface UseRow {
  id: string;
  itemId: string;
  name: string;
  unit: string;
  quantityMilli: number;
  note: string | null;
  shift: Shift;
  recordedBy: string;
}

interface Props {
  day: string;
  items: StoreItem[];
  uses: UseRow[];
}

const amount = (milli: number, unit: string) => `${quantityText(milli)} ${unit}`;

/** What the kitchen has, and what each shift used. */
export function InventoryScreen({ page, path, reload, go }: ScreenProps<Props>) {
  const { day, items, uses } = page.props;
  const { run, busy, errors, setErrors } = useAction(path, reload);
  const [adding, setAdding] = useState(false);
  const [using, setUsing] = useState<Shift | null>(null);
  const [editing, setEditing] = useState<StoreItem | null>(null);
  const [name, setName] = useState('');
  const [unit, setUnit] = useState<InventoryUnit>('kg');
  const [quantity, setQuantity] = useState('');
  const [low, setLow] = useState('');
  const [itemId, setItemId] = useState('');
  const [note, setNote] = useState('');

  const reset = () => {
    setErrors({});
    setName('');
    setUnit('kg');
    setQuantity('');
    setLow('');
    setItemId(items[0]?.id ?? '');
    setNote('');
  };

  const startAdd = () => {
    reset();
    setAdding(true);
  };

  const startUse = (shift: Shift) => {
    reset();
    setUsing(shift);
  };

  const startEdit = (item: StoreItem) => {
    reset();
    setName(item.name);
    setLow(quantityText(item.lowMilli));
    setEditing(item);
  };

  const saveItem = async () => {
    const ok = await run('POST', 'inventory', { name: name.trim(), unit, quantity: quantity.trim(), low: low.trim() });
    if (ok) setAdding(false);
  };

  const saveUse = async () => {
    if (!using) return;
    const ok = await run('POST', 'inventory/uses', { item_id: itemId, work_date: day, shift: using, quantity: quantity.trim(), note: note.trim() || null });
    if (ok) setUsing(null);
  };

  const saveEdit = async () => {
    if (!editing) return;
    const ok = await run('POST', `inventory/${editing.id}`, { name: name.trim(), low: low.trim(), quantity: quantity.trim(), note: note.trim() || null });
    if (ok) setEditing(null);
  };

  const chosen = items.find((item) => item.id === itemId) ?? items[0];

  const shiftPanel = (shift: Shift, title: string) => {
    const rows = uses.filter((row) => row.shift === shift);
    return (
      <Panel title={title}>
        {rows.length === 0 ? <Text className="px-4 py-4 text-base text-slate-500">Nothing used this {shift}.</Text> : null}
        {rows.map((row) => (
          <View key={row.id} className="min-h-14 flex-row items-center gap-3 border-b border-slate-100 px-4 py-2.5">
            <Ionicons name="restaurant-outline" size={20} color={colors.muted} />
            <View className="flex-1">
              <Text className="text-base font-semibold text-slate-900" numberOfLines={1}>
                {row.name}
              </Text>
              <Text className="text-sm text-slate-500" numberOfLines={2}>
                {[row.recordedBy, row.note].filter(Boolean).join(' · ')}
              </Text>
            </View>
            <Text className="text-base font-semibold text-slate-900">{amount(row.quantityMilli, row.unit)}</Text>
            <IconButton icon="arrow-undo-outline" label={`Undo ${row.name}`} disabled={busy} onPress={() => void run('POST', `inventory/uses/${row.id}/undo`, {})} />
          </View>
        ))}
        <View className="p-3">
          <Button title="Record use" icon="add" disabled={items.length === 0} onPress={() => startUse(shift)} />
        </View>
      </Panel>
    );
  };

  return (
    <>
      <Scroll onRefresh={reload}>
        <View className="flex-row items-center justify-between border border-slate-200 bg-white px-4 py-3">
          <View>
            <Text className="text-sm text-slate-500">Used on the shift</Text>
            <Text className="text-xl font-bold text-slate-900">{prettyDate(day)}</Text>
          </View>
          <DayPicker day={day} onChange={(next) => go(withQuery('inventory', { day: next }))} />
        </View>
        {shiftPanel('morning', 'Morning')}
        {shiftPanel('evening', 'Evening')}
        <Panel title="Store" right={<Button title="Add item" icon="add" variant="secondary" onPress={startAdd} />}>
          {items.length === 0 ? (
            <Text className="px-4 py-4 text-base text-slate-500">Nothing in the store yet. Add rice, oil, and the rest, then record what a shift uses.</Text>
          ) : (
            items.map((item) => (
              <ListRow
                key={item.id}
                icon="cube-outline"
                title={item.name}
                subtitle={`${amount(item.onHandMilli, item.unit)} on hand`}
                right={item.onHandMilli <= 0 ? <Badge label="Out" tone="red" /> : item.onHandMilli <= item.lowMilli ? <Badge label="Low" tone="amber" /> : undefined}
                onPress={() => startEdit(item)}
              />
            ))
          )}
        </Panel>
      </Scroll>

      <Sheet visible={adding} onClose={() => setAdding(false)} title="New item">
        <Field label="Name" value={name} onChangeText={setName} placeholder="Rice" error={errors.name} autoFocus />
        <Chips options={[...INVENTORY_UNITS]} value={unit} onChange={setUnit} />
        {errors.unit ? <Badge label={errors.unit} tone="red" /> : null}
        <Field label="In the store now" value={quantity} onChangeText={setQuantity} keyboardType="decimal-pad" placeholder="0" prefix={unit} error={errors.quantity} />
        <Field label="Low at" value={low} onChangeText={setLow} keyboardType="decimal-pad" placeholder="0" prefix={unit} hint="Warn when the store is at or below this." error={errors.low} />
        <Button title="Save" icon="checkmark" size="lg" loading={busy} onPress={saveItem} />
      </Sheet>

      <Sheet visible={using !== null} onClose={() => setUsing(null)} title={using === 'evening' ? 'Evening use' : 'Morning use'}>
        {items.length === 0 ? (
          <Text className="text-base text-slate-500">Add an item first.</Text>
        ) : (
          <Chips options={items.map((item) => ({ value: item.id, label: item.name }))} value={itemId} onChange={setItemId} scroll />
        )}
        {errors.item_id ? <Badge label={errors.item_id} tone="red" /> : null}
        <Field
          label="Quantity used"
          value={quantity}
          onChangeText={setQuantity}
          keyboardType="decimal-pad"
          placeholder="10"
          prefix={chosen?.unit}
          error={errors.quantity}
          autoFocus
        />
        {chosen ? <Text className="text-sm text-slate-500">{amount(chosen.onHandMilli, chosen.unit)} on hand</Text> : null}
        <Field label="Note" value={note} onChangeText={setNote} maxLength={255} error={errors.note} />
        <Button title="Save" icon="checkmark" size="lg" loading={busy} onPress={saveUse} />
      </Sheet>

      <Sheet visible={editing !== null} onClose={() => setEditing(null)} title={editing?.name ?? 'Item'}>
        {editing ? <Text className="text-base text-slate-500">{amount(editing.onHandMilli, editing.unit)} on hand</Text> : null}
        <Field label="Name" value={name} onChangeText={setName} error={errors.name} />
        <Field label="Low at" value={low} onChangeText={setLow} keyboardType="decimal-pad" prefix={editing?.unit} error={errors.low} />
        <Field label="Add to the store" value={quantity} onChangeText={setQuantity} keyboardType="decimal-pad" placeholder="0" prefix={editing?.unit} error={errors.quantity} />
        <Field label="Note" value={note} onChangeText={setNote} maxLength={255} error={errors.note} />
        <Button title="Save" icon="checkmark" size="lg" loading={busy} onPress={saveEdit} />
      </Sheet>
    </>
  );
}
