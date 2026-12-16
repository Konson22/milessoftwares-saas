import { useState } from 'react';
import { Text, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Badge } from '@/components/ui/misc';
import { Sheet } from '@/components/ui/sheet';
import { useAction } from '@/hooks/use-page';
import { prettyDate } from '@/lib/format';
import { withQuery } from '@/lib/pages';
import { ROLE_LABEL, type Role } from '@/local/session';

import { Chips, DayPicker, ListRow, Panel, Scroll } from '../kit';
import type { ScreenProps } from '../types';

type Status = 'present' | 'late' | 'absent';
type Shift = 'morning' | 'evening';

interface Mark {
  status: Status;
  clockIn: string | null;
  clockOut: string | null;
  note: string | null;
}

interface Person {
  id: string;
  name: string;
  jobTitle: string | null;
  role: Role;
  morning: Mark | null;
  evening: Mark | null;
}

const STATUS = [
  { value: 'present' as const, label: 'Present' },
  { value: 'late' as const, label: 'Late' },
  { value: 'absent' as const, label: 'Absent' },
];

const tone = (status: Status) => (status === 'present' ? 'green' : status === 'late' ? 'amber' : 'red');

const label = (mark: Mark | null) => (mark ? mark.status[0].toUpperCase() + mark.status.slice(1) : 'Not marked');

/** Who worked the morning and the evening, on this device. */
export function AttendanceScreen({ page, path, reload, go }: ScreenProps<{ day: string; people: Person[] }>) {
  const { day, people } = page.props;
  const { run, busy, errors, setErrors } = useAction(path, reload);
  const [person, setPerson] = useState<Person | null>(null);
  const [shift, setShift] = useState<Shift>('morning');
  const [status, setStatus] = useState<Status>('present');
  const [clockIn, setClockIn] = useState('');
  const [clockOut, setClockOut] = useState('');
  const [note, setNote] = useState('');

  const open = (next: Person, which: Shift) => {
    const mark = next[which];
    setErrors({});
    setPerson(next);
    setShift(which);
    setStatus(mark?.status ?? 'present');
    setClockIn(mark?.clockIn ?? '');
    setClockOut(mark?.clockOut ?? '');
    setNote(mark?.note ?? '');
  };

  const save = async () => {
    if (!person) return;
    const ok = await run('POST', 'attendance', {
      user_id: person.id,
      work_date: day,
      shift,
      status,
      clock_in: status === 'absent' ? null : clockIn.trim() || null,
      clock_out: status === 'absent' ? null : clockOut.trim() || null,
      note: note.trim() || null,
    });
    if (ok) setPerson(null);
  };

  const shiftPanel = (which: Shift, title: string) => (
    <Panel title={title}>
      {people.map((row) => {
        const mark = row[which];
        return (
          <ListRow
            key={row.id}
            icon="time-outline"
            title={row.name}
            subtitle={[row.jobTitle, ROLE_LABEL[row.role], mark?.clockIn ? `${mark.clockIn}${mark.clockOut ? `–${mark.clockOut}` : ''}` : null].filter(Boolean).join(' · ')}
            right={<Badge label={label(mark)} tone={mark ? tone(mark.status) : 'neutral'} />}
            onPress={() => open(row, which)}
          />
        );
      })}
    </Panel>
  );

  return (
    <>
      <Scroll onRefresh={reload}>
        <View className="flex-row items-center justify-between border border-slate-200 bg-white px-4 py-3">
          <View>
            <Text className="text-sm text-slate-500">Who worked</Text>
            <Text className="text-xl font-bold text-slate-900">{prettyDate(day)}</Text>
          </View>
          <DayPicker day={day} onChange={(next) => go(withQuery('attendance', { day: next }))} />
        </View>
        {shiftPanel('morning', 'Morning')}
        {shiftPanel('evening', 'Evening')}
      </Scroll>

      <Sheet visible={person !== null} onClose={() => setPerson(null)} title={person ? `${person.name} · ${shift}` : 'Attendance'}>
        <Chips options={STATUS} value={status} onChange={setStatus} />
        {errors.status ? <Badge label={errors.status} tone="red" /> : null}
        {status === 'absent' ? null : (
          <View className="flex-row gap-2">
            <Field label="In" value={clockIn} onChangeText={setClockIn} placeholder="09:00" error={errors.clock_in} className="flex-1" />
            <Field label="Out" value={clockOut} onChangeText={setClockOut} placeholder="17:00" error={errors.clock_out} className="flex-1" />
          </View>
        )}
        <Field label="Note" value={note} onChangeText={setNote} maxLength={255} error={errors.note} />
        <Button title="Save" icon="checkmark" size="lg" loading={busy} onPress={save} />
      </Sheet>
    </>
  );
}
