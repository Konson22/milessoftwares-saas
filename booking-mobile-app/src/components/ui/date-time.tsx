import { Ionicons } from '@expo/vector-icons';
import DateTimePicker, { DateTimePickerAndroid } from '@react-native-community/datetimepicker';
import { useState } from 'react';
import { Platform, Pressable, Text, TextInput, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { Sheet } from '@/components/ui/sheet';
import { colors, webNoOutline } from '@/lib/theme';

/*
 * A date and time chosen with the phone's own picker instead of typed.
 * Values stay the text the screens already keep: "YYYY-MM-DD",
 * "HH:MM" or "YYYY-MM-DD HH:MM" on the phone's clock. The web build,
 * which has no native picker, keeps the typed box.
 */

export type DateTimeMode = 'date' | 'time' | 'datetime';

const p = (n: number) => String(n).padStart(2, '0');

export function toText(d: Date, mode: DateTimeMode): string {
  const day = `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
  const time = `${p(d.getHours())}:${p(d.getMinutes())}`;
  return mode === 'date' ? day : mode === 'time' ? time : `${day} ${time}`;
}

function fromText(value: string, mode: DateTimeMode): Date | null {
  const v = value.trim().replace('T', ' ');
  if (mode === 'time') {
    const m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(v);
    if (!m) return null;
    const d = new Date();
    d.setHours(Number(m[1]), Number(m[2]), 0, 0);
    return d;
  }
  const m = /^(\d{4})-(\d{2})-(\d{2})(?: ([01]\d|2[0-3]):([0-5]\d))?$/.exec(v);
  if (!m) return null;
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4] ?? 0), Number(m[5] ?? 0));
  return Number.isNaN(d.getTime()) ? null : d;
}

const sameDay = (a: Date, b: Date) => a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();

/** "Today, 14:30", "Yesterday", "Mon 24 Nov 2026, 08:00". */
export function friendly(value: string, mode: DateTimeMode): string {
  const d = fromText(value, mode);
  if (!d) return '';
  const time = `${p(d.getHours())}:${p(d.getMinutes())}`;
  if (mode === 'time') return time;
  const now = new Date();
  const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
  const tomorrow = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1);
  const day = sameDay(d, now)
    ? 'Today'
    : sameDay(d, yesterday)
      ? 'Yesterday'
      : sameDay(d, tomorrow)
        ? 'Tomorrow'
        : d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', ...(d.getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }) });
  return mode === 'date' ? day : `${day}, ${time}`;
}

export function DateTimeField({
  value,
  mode,
  onChange,
  placeholder,
  nowLabel,
}: {
  value: string;
  mode: DateTimeMode;
  onChange: (text: string) => void;
  placeholder?: string;
  /** The quick button's label; "Now" (or "Today" for a date). An empty label hides it. */
  nowLabel?: string;
}) {
  const [iosOpen, setIosOpen] = useState(false);
  const [iosDraft, setIosDraft] = useState(new Date());
  const now = () => onChange(toText(new Date(), mode));
  const quick = nowLabel ?? (mode === 'date' ? 'Today' : 'Now');

  if (Platform.OS === 'web') {
    const hint = { date: 'YYYY-MM-DD', time: 'HH:MM', datetime: 'YYYY-MM-DD HH:MM' }[mode];
    return (
      <View className="flex-row gap-2">
        <View className="flex-1">
          <TextInput
            value={value}
            onChangeText={onChange}
            placeholder={placeholder ?? hint}
            placeholderTextColor={colors.faint}
            keyboardType="numbers-and-punctuation"
            className="min-h-12 rounded-md border border-slate-300 bg-white px-3 text-base text-slate-900"
            style={webNoOutline}
          />
        </View>
        {quick !== '' && <Button title={quick} variant="outline" size="lg" onPress={now} />}
      </View>
    );
  }

  const current = fromText(value, mode) ?? new Date();

  const open = () => {
    if (Platform.OS === 'android') {
      // Android shows a date dialog, then a time dialog: one after the other.
      const pickTime = (base: Date) =>
        DateTimePickerAndroid.open({
          value: base,
          mode: 'time',
          is24Hour: true,
          onChange: (e, t) => {
            if (e.type !== 'set' || !t) return;
            const next = new Date(base);
            next.setHours(t.getHours(), t.getMinutes(), 0, 0);
            onChange(toText(next, mode));
          },
        });
      if (mode === 'time') {
        pickTime(current);
        return;
      }
      DateTimePickerAndroid.open({
        value: current,
        mode: 'date',
        onChange: (e, d) => {
          if (e.type !== 'set' || !d) return;
          const base = new Date(d);
          base.setHours(current.getHours(), current.getMinutes(), 0, 0);
          if (mode === 'date') onChange(toText(base, mode));
          else pickTime(base);
        },
      });
      return;
    }
    setIosDraft(current);
    setIosOpen(true);
  };

  const shown = value ? friendly(value, mode) : '';

  return (
    <>
      <View className="flex-row gap-2">
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={shown ? `${shown}. Change` : (placeholder ?? 'Choose')}
          onPress={open}
          className="min-h-12 flex-1 flex-row items-center gap-3 rounded-md border border-slate-300 bg-white px-3 active:bg-slate-50">
          <Ionicons name={mode === 'time' ? 'time-outline' : 'calendar-outline'} size={20} color={colors.muted} />
          <Text className={`flex-1 text-base ${shown ? 'text-slate-900' : 'text-slate-400'}`}>{shown || (placeholder ?? 'Tap to choose')}</Text>
          <Text className="text-sm font-semibold text-brand-600">{shown ? 'Change' : 'Choose'}</Text>
        </Pressable>
        {quick !== '' && <Button title={quick} variant="outline" size="lg" onPress={now} />}
      </View>
      {Platform.OS === 'ios' && (
        <Sheet visible={iosOpen} onClose={() => setIosOpen(false)} title={mode === 'time' ? 'Choose the time' : 'Choose the date'}>
          <DateTimePicker
            value={iosDraft}
            mode={mode}
            display={mode === 'time' ? 'spinner' : 'inline'}
            onChange={(_e, d) => d && setIosDraft(d)}
          />
          <Button
            title="Done"
            size="lg"
            onPress={() => {
              onChange(toText(iosDraft, mode));
              setIosOpen(false);
            }}
          />
        </Sheet>
      )}
    </>
  );
}
