import { useState } from 'react';
import { Text, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Badge, EmptyState } from '@/components/ui/misc';
import { Sheet } from '@/components/ui/sheet';
import { useAction } from '@/hooks/use-page';
import { amountInput, currencyCode, isoDate, money, prettyDate } from '@/lib/format';
import { withQuery } from '@/lib/pages';

import { Chips, DayPicker, ListRow, Panel, Scroll, Toggle } from '../kit';
import type { ScreenProps } from '../types';

interface Category {
  id: string;
  name: string;
}

interface Item {
  id: string;
  category: string;
  amountMinor: number;
  note: string | null;
  repeating: boolean;
}

interface Repeating {
  id: string;
  category: string;
  amountMinor: number;
  every: 'week' | 'month';
  nextOn: string;
  note: string | null;
  due: boolean;
}

interface Props {
  day: string;
  dayTotalMinor: number;
  monthTotalMinor: number;
  categories: Category[];
  items: Item[];
  repeating: Repeating[];
}

/** Money spent, once or on a repeat, kept on this device. */
export function ExpensesScreen({ page, path, reload, go }: ScreenProps<Props>) {
  const { day, dayTotalMinor, monthTotalMinor, categories, items, repeating } = page.props;
  const { run, busy, errors, setErrors } = useAction(path, reload);
  const [adding, setAdding] = useState(false);
  const [categoryId, setCategoryId] = useState(categories[0]?.id ?? '');
  const [amount, setAmount] = useState('');
  const [spentOn, setSpentOn] = useState(day);
  const [note, setNote] = useState('');
  const [repeats, setRepeats] = useState(false);
  const [every, setEvery] = useState<'week' | 'month'>('month');
  const [naming, setNaming] = useState(false);
  const [categoryName, setCategoryName] = useState('');

  const start = () => {
    setErrors({});
    setCategoryId(categories[0]?.id ?? '');
    setAmount('');
    setSpentOn(day);
    setNote('');
    setRepeats(false);
    setEvery('month');
    setAdding(true);
  };

  const save = async () => {
    const ok = await run('POST', 'expenses', {
      category_id: categoryId,
      amount: amountInput(amount.trim()),
      spent_on: spentOn.trim(),
      note: note.trim() || null,
      recurring: repeats,
      every: repeats ? every : null,
    });
    if (ok) setAdding(false);
  };

  const addCategory = async () => {
    const ok = await run('POST', 'expense-categories', { name: categoryName.trim() });
    if (ok) {
      setNaming(false);
      setCategoryName('');
    }
  };

  return (
    <>
      <Scroll onRefresh={reload}>
        <View className="flex-row items-center justify-between border border-slate-200 bg-white px-4 py-3">
          <View>
            <Text className="text-sm text-slate-500">Spent · {prettyDate(day)}</Text>
            <Text className="text-2xl font-bold text-slate-900">{money(dayTotalMinor)}</Text>
            <Text className="text-sm text-slate-500">This month {money(monthTotalMinor)}</Text>
          </View>
          <DayPicker day={day} onChange={(next) => go(withQuery('expenses', { day: next }))} />
        </View>
        <View className="flex-row gap-2">
          <Button title="Record an expense" icon="add" className="flex-1" size="lg" onPress={start} />
          <Button title="Category" icon="pricetag-outline" variant="secondary" onPress={() => { setErrors({}); setCategoryName(''); setNaming(true); }} />
        </View>
        {items.length === 0 ? (
          <EmptyState icon="cash-outline" title="Nothing spent this day" message="Rent, supplies, transport, and the rest go here." />
        ) : (
          <Panel title="This day">
            {items.map((item) => (
              <ListRow
                key={item.id}
                icon="cash-outline"
                title={item.category}
                subtitle={[item.repeating ? 'Repeating' : 'Once', item.note].filter(Boolean).join(' · ')}
                right={<Text className="text-base font-semibold text-slate-900">{money(item.amountMinor)}</Text>}
              />
            ))}
          </Panel>
        )}
        <Panel title="Repeating">
          {repeating.length === 0 ? (
            <Text className="px-4 py-4 text-base text-slate-500">None. A repeating expense is recorded again each week or month.</Text>
          ) : (
            repeating.map((item) => (
              <View key={item.id} className="gap-2 border-b border-slate-100 px-4 py-3">
                <ListRow
                  icon="repeat-outline"
                  title={item.category}
                  subtitle={`${money(item.amountMinor)} · every ${item.every === 'week' ? 'week' : 'month'} · next ${prettyDate(item.nextOn)}${item.note ? ` · ${item.note}` : ''}`}
                />
                <View className="flex-row gap-2">
                  {item.due ? <Button title="Record this period" icon="checkmark" className="flex-1" loading={busy} onPress={() => void run('POST', `expenses/${item.id}/record`, {})} /> : <Badge label="Not due yet" tone="neutral" />}
                  <Button title="Stop" icon="close" variant="outline" onPress={() => void run('POST', `expenses/${item.id}/stop`, {})} />
                </View>
              </View>
            ))
          )}
        </Panel>
      </Scroll>

      <Sheet visible={adding} onClose={() => setAdding(false)} title="New expense">
        {categories.length === 0 ? (
          <Text className="text-base text-slate-500">Add a category first.</Text>
        ) : (
          <Chips options={categories.map((category) => ({ value: category.id, label: category.name }))} value={categoryId} onChange={setCategoryId} />
        )}
        {errors.category_id ? <Badge label={errors.category_id} tone="red" /> : null}
        <Field label="Amount" prefix={currencyCode()} value={amount} onChangeText={setAmount} keyboardType="decimal-pad" error={errors.amount} autoFocus />
        <Field label="Date" value={spentOn} onChangeText={setSpentOn} placeholder={isoDate()} error={errors.spent_on} />
        <Field label="Note" value={note} onChangeText={setNote} maxLength={255} error={errors.note} />
        <Toggle label="Repeats" hint="The first one is recorded on the date above. Later ones wait until they are due." value={repeats} onChange={setRepeats} />
        {repeats ? (
          <Chips
            options={[
              { value: 'week', label: 'Every week' },
              { value: 'month', label: 'Every month' },
            ]}
            value={every}
            onChange={setEvery}
          />
        ) : null}
        {errors.every ? <Badge label={errors.every} tone="red" /> : null}
        <Button title="Save" icon="checkmark" size="lg" loading={busy} onPress={save} />
      </Sheet>

      <Sheet visible={naming} onClose={() => setNaming(false)} title="New category">
        <Field label="Name" value={categoryName} onChangeText={setCategoryName} maxLength={80} error={errors.name} autoFocus />
        <Button title="Add category" icon="checkmark" size="lg" loading={busy} onPress={addCategory} />
      </Sheet>
    </>
  );
}
