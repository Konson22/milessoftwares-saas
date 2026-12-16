import { router, useFocusEffect, useLocalSearchParams } from 'expo-router';
import { useCallback, useState } from 'react';
import { RefreshControl, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { Input } from '@/components/entry-form';
import { CONDITIONS, Chips, Waiting } from '@/components/field-forms';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { Badge, Banner, Card, ListGroup, ListItem } from '@/components/ui/misc';
import { errorMessage } from '@/lib/api/client';
import { pendingFor } from '@/logbook/field-actions';
import { field, type CountSession } from '@/logbook/transport';
import { useField } from '@/store/field';
import { toast } from '@/store/toast';

type Item = CountSession['items'][number];

const RESULTS: Record<string, string> = { found: 'Found', missing: 'Missing', damaged: 'Damaged' };

/**
 * A verification count on the phone (ADR-0034 phase 4): scan labels to mark
 * assets found, or answer each one. Answers are kept on the phone and sent
 * when connected; the count is closed and reconciled on the web.
 */
export default function CountScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const insets = useSafeAreaInsets();
  const actions = useField((s) => pendingFor(s.actions, id));
  const { record, dismiss, flush } = useField();
  const [session, setSession] = useState<CountSession | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<Item | null>(null);
  const [result, setResult] = useState('found');
  const [condition, setCondition] = useState('good');
  const [note, setNote] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      await flush();
      setSession(await field.count(id));
      setError(null);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setLoading(false);
    }
  }, [id, flush]);

  // Back from scanning: the answers just sent show.
  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load]),
  );

  const answered = (i: Item) => actions.find((a) => a.kind === 'check' && a.item === i.id && a.refused === null)?.body.result as string | undefined;

  const save = async () => {
    if (!open) return;
    if (result !== 'found' && note.trim() === '') {
      toast(result === 'missing' ? 'Say where you looked.' : 'Describe the damage.', 'error');
      return;
    }
    await record({ kind: 'check', target: id, item: open.id, body: { result, condition: result === 'missing' ? null : condition, note: note.trim() || null }, label: open.label });
    setOpen(null);
    setNote('');
  };

  const items = session?.items ?? [];
  const left = items.filter((i) => i.result === null && !answered(i)).length;

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader title={session?.reference ?? 'Count'} subtitle={session?.title} icon="arrow-back" onIcon={() => router.back()} />
      <ScrollView
        keyboardShouldPersistTaps="handled"
        refreshControl={<RefreshControl refreshing={loading} onRefresh={() => void load()} />}
        contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: insets.bottom + 32 }}>
        {error && !session ? <Banner tone="warning">{`The count could not be opened: ${error}`}</Banner> : null}
        {session && session.status !== 'open' ? <Banner tone="info">This count is closed.</Banner> : null}
        <Waiting actions={actions.filter((a) => a.refused !== null)} onDismiss={(a) => void dismiss(a)} />
        {actions.some((a) => a.refused === null) ? <Banner tone="info">{`${actions.filter((a) => a.refused === null).length} answers saved on the phone, sent when you are online.`}</Banner> : null}

        {session?.status === 'open' ? (
          <Button title="Scan labels" size="lg" icon="qr-code-outline" onPress={() => router.push({ pathname: '/scan', params: { count: id } })} />
        ) : null}
        <Text className="text-sm text-slate-600">{`${left} of ${items.length} still to check`}</Text>

        {open ? (
          <Card className="gap-3">
            <Text className="text-base font-semibold text-slate-900">{open.label}</Text>
            <Chips options={RESULTS} value={result} onChange={setResult} />
            {result !== 'missing' ? <Chips label="Condition" options={CONDITIONS} value={condition} onChange={setCondition} /> : null}
            <Input value={note} onChange={setNote} multiline placeholder={result === 'missing' ? 'Where you looked' : result === 'damaged' ? 'The damage' : 'Note (optional)'} />
            <View className="flex-row gap-2">
              <Button title="Cancel" variant="outline" onPress={() => setOpen(null)} className="flex-1" />
              <Button title="Save" onPress={() => void save()} className="flex-1" />
            </View>
          </Card>
        ) : null}

        {items.length > 0 ? (
          <ListGroup title="Assets">
            {items.map((i) => {
              const local = answered(i);
              const shown = local ?? i.result;
              return (
                <ListItem
                  key={i.id}
                  icon="cube"
                  color={shown === 'missing' ? 'red' : shown ? 'green' : 'slate'}
                  title={i.label}
                  detail={i.expected ? undefined : 'Not expected here'}
                  right={shown ? <Badge label={`${session?.results[shown] ?? shown}${local ? ' · not sent' : ''}`} tone={shown === 'missing' ? 'red' : 'green'} /> : undefined}
                  onPress={
                    session?.status === 'open'
                      ? () => {
                          setOpen(i);
                          setResult(shown ?? 'found');
                          setNote('');
                        }
                      : undefined
                  }
                />
              );
            })}
          </ListGroup>
        ) : null}
      </ScrollView>
    </View>
  );
}
