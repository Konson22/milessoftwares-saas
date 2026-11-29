import { Ionicons } from '@expo/vector-icons';
import * as Crypto from 'expo-crypto';
import { router } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import { Pressable, Text, View } from 'react-native';

import { Choice, Input } from '@/components/entry-form';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/misc';
import { Sheet } from '@/components/ui/sheet';
import { colors } from '@/lib/theme';
import { addEvent, duration, EVENT_LABELS, isPaused, pausedSeconds, workedSeconds, type LocalSessionEvent, type ServerSession } from '@/logbook/sessions';
import { sessionApi, type HandoverRow } from '@/logbook/transport';
import type { FieldDef } from '@/logbook/types';
import { useLogbook } from '@/store/logbook';
import { toast } from '@/store/toast';

const newId = () => Crypto.randomUUID();

const time = (iso: string) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

/**
 * An open session on the phone (ADR-0037 A10): how long it has run, pause
 * and resume, readings and notes kept with the entry offline, and a
 * handover (online).
 */
export function SessionCard({
  startedAt,
  events,
  server,
  fields,
  members,
  me,
  onChange,
  onHandOver,
}: {
  startedAt: string;
  events: LocalSessionEvent[];
  /** What the server already has (a session handed to this person). */
  server: ServerSession | null;
  fields: FieldDef[];
  members: { id: string; name: string }[];
  me: string | null;
  onChange: (events: LocalSessionEvent[]) => void;
  onHandOver: (toUserId: string, note: string) => Promise<void>;
}) {
  const [now, setNow] = useState(() => new Date());
  const [mode, setMode] = useState<'reading' | 'note' | 'handover' | null>(null);
  const numbers = fields.filter((f) => f.type === 'integer' || f.type === 'decimal');
  const [field, setField] = useState(numbers[0]?.name ?? '');
  const [value, setValue] = useState('');
  const [note, setNote] = useState('');
  const [to, setTo] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    const timer = setInterval(() => setNow(new Date()), 30_000);
    return () => clearInterval(timer);
  }, []);

  // The server's pauses count too (a session handed over mid-way).
  const earlier: LocalSessionEvent[] = (server?.events ?? [])
    .filter((e) => e.type === 'pause' || e.type === 'resume')
    .map((e) => ({ id: e.id, type: e.type as 'pause' | 'resume', at: e.at }));
  const all = [...earlier, ...events];
  const paused = isPaused(all);

  const add = (event: Omit<LocalSessionEvent, 'id' | 'at'>) => {
    const result = addEvent(all, { ...event, id: newId(), at: new Date().toISOString() }, startedAt);
    if ('error' in result) {
      toast(result.error, 'error');
      return false;
    }
    onChange(result.events.filter((e) => !earlier.some((x) => x.id === e.id)));
    return true;
  };

  return (
    <Card className="gap-3">
      <View className="flex-row items-center gap-2">
        <Ionicons name={paused ? 'pause-circle' : 'play-circle'} size={22} color={paused ? colors.faint : colors.brand[600]} />
        <Text className="flex-1 text-base font-semibold text-slate-900">{paused ? 'Paused' : 'Session running'}</Text>
        <Text className="text-sm text-slate-500">since {time(startedAt)}</Text>
      </View>
      <Text className="text-sm text-slate-700">
        Worked {duration(workedSeconds(all, startedAt, null, now))}
        {pausedSeconds(all, now) > 0 ? ` · paused ${duration(pausedSeconds(all, now))}` : ''}
      </Text>
      <View className="flex-row flex-wrap gap-2">
        <Button title={paused ? 'Resume' : 'Pause'} icon={paused ? 'play' : 'pause'} variant={paused ? 'primary' : 'secondary'} onPress={() => add({ type: paused ? 'resume' : 'pause' })} />
        {numbers.length > 0 && <Button title="Reading" icon="speedometer-outline" variant="outline" onPress={() => setMode('reading')} />}
        <Button title="Note" icon="create-outline" variant="outline" onPress={() => setMode('note')} />
        <Button title="Hand over" icon="swap-horizontal" variant="outline" onPress={() => setMode('handover')} />
      </View>

      {[...(server?.events ?? []).map((e) => ({ key: e.id, label: e.label, at: e.at, text: [e.fieldLabel && e.value ? `${e.fieldLabel}: ${e.value}` : null, e.to ? `to ${e.to}` : null, e.note].filter(Boolean).join(' · '), by: e.by })),
        ...events.map((e) => ({ key: e.id, label: EVENT_LABELS[e.type], at: e.at, text: [e.type === 'reading' ? `${fields.find((f) => f.name === e.field)?.label ?? e.field}: ${e.value}` : null, e.note].filter(Boolean).join(' · '), by: null as string | null })),
      ].map((row) => (
        <View key={row.key} className="flex-row gap-2">
          <Text className="w-12 text-sm text-slate-500">{time(row.at)}</Text>
          <Text className="flex-1 text-sm text-slate-800">
            <Text className="font-semibold">{row.label}</Text>
            {row.text ? ` · ${row.text}` : ''}
            {row.by ? <Text className="text-slate-500"> · {row.by}</Text> : null}
          </Text>
        </View>
      ))}

      <Sheet visible={mode !== null} title={mode === 'reading' ? 'Add a reading' : mode === 'note' ? 'Add a note' : 'Hand over the session'} onClose={() => setMode(null)}>
        <View className="gap-3">
          {mode === 'reading' && (
            <>
              {numbers.map((f) => (
                <Choice key={f.name} label={f.label} selected={field === f.name} round onPress={() => setField(f.name)} />
              ))}
              <Input value={value} onChange={setValue} keyboard="decimal-pad" placeholder="Reading" />
              <Button
                title="Record reading"
                onPress={() => {
                  if (add({ type: 'reading', field, value })) {
                    setValue('');
                    setMode(null);
                  }
                }}
              />
            </>
          )}
          {mode === 'note' && (
            <>
              <Input value={note} onChange={setNote} multiline placeholder="What happened" />
              <Button
                title="Record note"
                onPress={() => {
                  if (add({ type: 'note', note })) {
                    setNote('');
                    setMode(null);
                  }
                }}
              />
            </>
          )}
          {mode === 'handover' && (
            <>
              <Text className="text-sm text-slate-600">The session is sent now and moves to them when they accept it. Until then nobody changes it. This needs a connection.</Text>
              {members
                .filter((m) => m.id !== me)
                .map((m) => (
                  <Choice key={m.id} label={m.name} selected={to === m.id} round onPress={() => setTo(m.id)} />
                ))}
              <Input value={note} onChange={setNote} placeholder="Note for them (optional)" />
              <Button
                title="Send handover"
                icon="swap-horizontal"
                loading={busy}
                disabled={!to || busy}
                onPress={() => {
                  if (!to) return;
                  setBusy(true);
                  onHandOver(to, note)
                    .then(() => {
                      setMode(null);
                      setNote('');
                    })
                    .catch((e: unknown) => toast(e instanceof Error ? e.message : 'The handover could not be sent.', 'error'))
                    .finally(() => setBusy(false));
                }}
              />
            </>
          )}
        </View>
      </Sheet>
    </Card>
  );
}

/** Handovers waiting for this person's answer (online), on the home screen. */
export function HandoversCard() {
  const [rows, setRows] = useState<HandoverRow[]>([]);
  const [busy, setBusy] = useState<string | null>(null);
  const sync = useLogbook((s) => s.sync);
  const items = useLogbook((s) => s.items);
  const load = useCallback(() => {
    sessionApi
      .waiting()
      .then(setRows)
      .catch(() => undefined);
  }, []);
  useEffect(load, [load]);

  if (rows.length === 0) return null;
  const reply = (row: HandoverRow, answer: 'accepted' | 'declined') => {
    setBusy(row.id);
    sessionApi
      .answer(row.id, answer)
      .then(() => sync({ pull: true }))
      .then(() => {
        load();
        if (answer === 'accepted') {
          const item = useLogbook.getState().items.find((i) => i.serverId === row.entryId);
          if (item) router.push({ pathname: '/entry/[id]', params: { id: item.id } });
          else toast('Accepted. The session is on this phone after the next sync.', 'success');
        }
      })
      .catch((e: unknown) => toast(e instanceof Error ? e.message : 'Could not answer the handover.', 'error'))
      .finally(() => setBusy(null));
  };
  void items;

  return (
    <Card className="gap-3">
      <Text className="text-base font-semibold text-slate-900">Handed to you</Text>
      {rows.map((row) => (
        <View key={row.id} className="gap-2 rounded-xl border border-amber-300 bg-amber-50 p-3">
          <Text className="text-sm text-amber-900">
            {row.from} hands you a {row.sheet} session{row.startedAt ? ` started ${time(row.startedAt)}` : ''}
            {row.note ? `: ${row.note}` : '.'}
          </Text>
          <View className="flex-row gap-2">
            <View className="flex-1">
              <Button title="Accept" loading={busy === row.id} disabled={busy !== null} onPress={() => reply(row, 'accepted')} />
            </View>
            <View className="flex-1">
              <Button title="Decline" variant="outline" disabled={busy !== null} onPress={() => reply(row, 'declined')} />
            </View>
          </View>
        </View>
      ))}
      <Pressable accessibilityRole="button" onPress={load}>
        <Text className="text-sm font-semibold text-brand-600">Refresh</Text>
      </Pressable>
    </Card>
  );
}
