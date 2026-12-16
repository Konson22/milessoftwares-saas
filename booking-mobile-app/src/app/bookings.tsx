import { router, useFocusEffect, useLocalSearchParams } from 'expo-router';
import { useCallback, useState } from 'react';
import { RefreshControl, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { CheckoutCard, ReleaseCard } from '@/components/booking-forms';
import { Input } from '@/components/entry-form';
import { Chips, Waiting } from '@/components/field-forms';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { DateTimeField } from '@/components/ui/date-time';
import { Badge, Banner, Card, EmptyState, SectionTitle } from '@/components/ui/misc';
import { errorMessage } from '@/lib/api/client';
import { BOOKING, bookingPeriod } from '@/logbook/field-actions';
import { field, type BookableAsset } from '@/logbook/transport';
import { useField } from '@/store/field';
import { toast } from '@/store/toast';

type Tab = 'mine' | 'book' | 'desk';

const today = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

/**
 * Bookings on the phone (ADR-0036 phase 5): my requests and what I hold
 * (confirm taking an asset, see when it is due), booking an asset (what
 * is free is asked of the server, never guessed on the phone), and for
 * keepers the desk: bookings ready to go out and assets to check in.
 * The lists are kept to read offline; work done is sent when connected.
 */
export default function BookingsScreen() {
  const insets = useSafeAreaInsets();
  const params = useLocalSearchParams<{ tab?: Tab; asset?: string }>();
  const bookings = useField((s) => s.bookings);
  const loadError = useField((s) => s.bookingsError);
  const loading = useField((s) => s.loading);
  const allActions = useField((s) => s.actions);
  const { loadBookings, record, dismiss } = useField();
  const [tab, setTab] = useState<Tab>(params.tab ?? 'mine');

  // Book
  const [start, setStart] = useState(`${today()} 09:00`);
  const [end, setEnd] = useState(`${today()} 17:00`);
  const [category, setCategory] = useState('');
  const [found, setFound] = useState<BookableAsset[] | null>(null);
  const [searching, setSearching] = useState(false);
  const [chosen, setChosen] = useState<string[]>(params.asset ? [params.asset] : []);
  const [purpose, setPurpose] = useState('');
  const [project, setProject] = useState('');

  useFocusEffect(
    useCallback(() => {
      void loadBookings();
    }, [loadBookings]),
  );

  const actions = allActions.filter((a) => BOOKING.includes(a.kind));
  const waiting = (target: string) => actions.some((a) => a.target === target && a.refused === null);

  // "YYYY-MM-DD HH:MM" from the pickers, checked as the server reads it.
  const period = () => {
    const [d1 = '', t1 = ''] = start.trim().split(' ');
    const [d2 = '', t2 = ''] = end.trim().split(' ');
    return bookingPeriod(d1, t1, t2, d2);
  };

  // A new start moves the return along when it would come first.
  const changeStart = (value: string) => {
    setStart(value);
    if (end <= value) {
      const [d = '', t = '00:00'] = value.split(' ');
      const [h, m] = t.split(':').map(Number);
      setEnd(`${d} ${String(Math.min(h + 1, 23)).padStart(2, '0')}:${String(m).padStart(2, '0')}`);
    }
    setFound(null);
  };

  const search = async () => {
    const p = period();
    if (typeof p === 'string') return toast(p, 'error');
    setSearching(true);
    try {
      setFound((await field.bookable({ ...p, category: category || null })).assets);
    } catch (e) {
      toast(`Availability needs a connection: ${errorMessage(e)}`, 'error');
    } finally {
      setSearching(false);
    }
  };

  const send = async () => {
    const p = period();
    if (typeof p === 'string') return toast(p, 'error');
    if (purpose.trim() === '') return toast('Say what it is for.', 'error');
    if (chosen.length === 0) return toast('Choose at least one asset.', 'error');
    const names = chosen.map((id) => found?.find((a) => a.id === id)?.label ?? 'asset');
    await record({
      kind: 'book',
      target: 'request',
      item: chosen.length === 1 ? chosen[0] : null,
      body: { purpose: purpose.trim(), project: project.trim() || null, starts_at: p.from, ends_at: p.to, lines: chosen.map((id) => ({ resource_id: id })) },
      label: `Request for ${names.join(', ')}`,
    });
    toast('Request saved. Sent when you are online.');
    setChosen([]);
    setPurpose('');
    setProject('');
    setTab('mine');
  };

  const tabs: Record<string, string> = { mine: 'Mine', ...(bookings?.can.request !== false ? { book: 'Book' } : {}), ...(bookings?.can.desk ? { desk: 'Desk' } : {}) };

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader title="Bookings" subtitle="Request, take and return assets" icon="arrow-back" onIcon={() => router.back()} />
      <ScrollView
        keyboardShouldPersistTaps="handled"
        refreshControl={<RefreshControl refreshing={loading} onRefresh={() => void loadBookings()} />}
        contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: insets.bottom + 32 }}>
        {loadError ? <Banner tone="warning">{`Showing what was last loaded. ${loadError}`}</Banner> : null}
        <Waiting actions={actions} onDismiss={(id) => void dismiss(id)} />
        <Chips options={tabs} value={tab} onChange={(v) => setTab(v as Tab)} />

        {tab === 'mine' ? (
          <>
            {bookings && bookings.checkouts.length > 0 ? <SectionTitle>With you</SectionTitle> : null}
            {bookings?.checkouts.map((c) => <CheckoutCard key={c.id} checkout={c} waiting={waiting(c.id)} />)}
            <SectionTitle>My requests</SectionTitle>
            {bookings && bookings.requests.length === 0 ? (
              <EmptyState icon="calendar-outline" title="No requests" message="Book an asset from the Book tab, or scan its label." />
            ) : null}
            {bookings?.requests.map((r) => (
              <Card key={r.id} className="gap-1.5">
                <View className="flex-row items-center gap-2">
                  <Text className="flex-1 text-base font-semibold text-slate-900">{r.reference}</Text>
                  <Badge
                    label={r.statusLabel}
                    tone={['rejected', 'cancelled'].includes(r.status) ? 'red' : r.status === 'needs_info' ? 'amber' : r.status === 'allocated' ? 'green' : 'blue'}
                  />
                </View>
                <Text className="text-sm text-slate-700">{r.purpose}</Text>
                <Text className="text-sm text-slate-600">{`${r.from} → ${r.to}`}</Text>
                <Text className="text-sm text-slate-600">{r.assets.length > 0 ? `Given: ${r.assets.join(', ')}` : `Asked: ${r.lines.join(', ')}`}</Text>
                {r.question ? <Banner tone="warning">{`Question: ${r.question} Answer it on the web.`}</Banner> : null}
                {r.note ? <Text className="text-xs text-slate-500">{r.note}</Text> : null}
              </Card>
            ))}
          </>
        ) : null}

        {tab === 'book' ? (
          <>
            <Card className="gap-3">
              <SectionTitle>When</SectionTitle>
              <Text className="text-sm font-medium text-slate-700">From</Text>
              <DateTimeField mode="datetime" value={start} onChange={changeStart} placeholder="When you take it" />
              <Text className="text-sm font-medium text-slate-700">Back by</Text>
              <DateTimeField
                mode="datetime"
                value={end}
                nowLabel=""
                onChange={(v) => {
                  setEnd(v);
                  setFound(null);
                }}
                placeholder="When you bring it back"
              />
              {bookings && bookings.categories.length > 0 ? (
                <Chips label="Kind" options={{ '': 'Any', ...Object.fromEntries(bookings.categories.map((c) => [c.value, c.label])) }} value={category} onChange={setCategory} />
              ) : null}
              <Button title="Show what is free" icon="search-outline" loading={searching} onPress={() => void search()} />
            </Card>

            {found && found.length === 0 ? <EmptyState icon="cube-outline" title="Nothing bookable" message="No asset of this kind is set up for booking." /> : null}
            {found?.map((a) => {
              const on = chosen.includes(a.id);
              return (
                <Card key={a.id} className="gap-2">
                  <View className="flex-row items-center gap-2">
                    <Text className="flex-1 text-base font-semibold text-slate-900">{a.label}</Text>
                    <Badge label={a.free ? 'Free' : 'Taken'} tone={a.free ? 'green' : 'red'} />
                  </View>
                  <Text className="text-sm text-slate-600">{[a.category, a.location, a.approval ? 'needs approval' : null].filter(Boolean).join(' · ')}</Text>
                  {a.busy.map((b) => (
                    <Text key={b} className="text-sm text-red-700">
                      {b}
                    </Text>
                  ))}
                  {a.free ? (
                    <Button
                      title={on ? 'Chosen' : 'Choose'}
                      variant={on ? 'primary' : 'outline'}
                      onPress={() => setChosen(on ? chosen.filter((x) => x !== a.id) : [...chosen, a.id])}
                    />
                  ) : null}
                </Card>
              );
            })}

            {chosen.length > 0 ? (
              <Card className="gap-3">
                <SectionTitle>{`Request ${chosen.length} asset${chosen.length > 1 ? 's' : ''}`}</SectionTitle>
                <Input value={purpose} onChange={setPurpose} multiline placeholder="What it is for" />
                <Input value={project} onChange={setProject} placeholder="Project (optional)" />
                <Text className="text-xs text-slate-500">The server checks the booking rules and availability again when it receives the request.</Text>
                <Button title="Send request" icon="send-outline" onPress={() => void send()} />
              </Card>
            ) : null}
          </>
        ) : null}

        {tab === 'desk' && bookings?.desk ? (
          <>
            <SectionTitle>Ready to go out</SectionTitle>
            {bookings.desk.ready.length === 0 ? <Text className="text-sm text-slate-600">No booking starts in the next 4 hours.</Text> : null}
            {bookings.desk.ready.map((r) => (
              <ReleaseCard key={r.allocationId} release={r} waiting={waiting(r.allocationId)} />
            ))}
            <SectionTitle>{`Out now${bookings.desk.overdue > 0 ? ` · ${bookings.desk.overdue} overdue` : ''}`}</SectionTitle>
            {bookings.desk.out.length === 0 ? <Text className="text-sm text-slate-600">Nothing is checked out.</Text> : null}
            {bookings.desk.out.map((c) => (
              <CheckoutCard key={c.id} checkout={c} waiting={waiting(c.id)} />
            ))}
            <Button title="Scan a label" variant="outline" icon="qr-code-outline" onPress={() => router.push('/scan')} />
          </>
        ) : null}
      </ScrollView>
    </View>
  );
}
