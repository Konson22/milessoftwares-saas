import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, RefreshControl, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { ConnectionPill, EntryRow, when } from '@/components/entries';
import { useOpenDrawer } from '@/components/screen-header';
import { HandoversCard } from '@/components/session-card';
import { distance } from '@/components/trip-format';
import { IconButton } from '@/components/ui/button';
import { Banner, Card, CountBadge, IconTile, ListGroup, ListItem } from '@/components/ui/misc';
import { colors } from '@/lib/theme';
import { buckets } from '@/logbook/sync';
import type { KitSheet } from '@/logbook/types';
import { tripsToDo, type Dispatch } from '@/logbook/vehicle-trips';
import { useAuth } from '@/store/auth';
import { useLogbook } from '@/store/logbook';
import { toast } from '@/store/toast';
import { useTrips } from '@/store/trips';
import { useWork } from '@/store/work';

function initials(name: string | undefined): string {
  const parts = (name ?? '').trim().split(/\s+/).filter(Boolean);
  return ((parts[0]?.[0] ?? '') + (parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? '') : '')).toUpperCase() || 'L';
}

/** What needs the person now: a summary, the places they go, sheets to write on and what waits on them. */
export default function HomeScreen() {
  const insets = useSafeAreaInsets();
  const openMenu = useOpenDrawer();
  const me = useAuth((s) => s.me);
  const needsSignIn = useAuth((s) => s.needsSignIn);
  const items = useLogbook((s) => s.items);
  const kit = useLogbook((s) => s.kit);
  const downloaded = useLogbook((s) => s.downloaded);
  const syncing = useLogbook((s) => s.syncing);
  const lastSyncAt = useLogbook((s) => s.lastSyncAt);
  const refresh = useLogbook((s) => s.refresh);
  const start = useLogbook((s) => s.start);
  const b = buckets(items);
  const tasks = useWork((s) => s.tasks);
  const due = useWork((s) => s.due);
  const unread = useWork((s) => s.unread);
  const toReview = useWork((s) => s.toReview);
  const stuck = useWork((s) => s.actions.filter((a) => a.refused !== null).length);
  const pendingActions = useWork((s) => s.actions.filter((a) => a.refused === null).length);
  const toDo = tasks.filter((t) => ['pending', 'in_progress', 'returned'].includes(t.status));
  const overdue = toDo.filter((t) => t.overdue).length;
  const trip = useTrips((s) => s.active);
  const canWrite = !!me?.can.write;
  const tripsOn = canWrite && (kit?.sheets ?? []).some((s) => s.location?.mode === 'route');
  const needYou = b.returned.length + b.refused.length;
  const attention = [...b.returned, ...b.refused, ...b.drafts].sort((x, y) => y.updatedAt.localeCompare(x.updatedAt)).slice(0, 5);
  const lastUsed = new Map<string, string>();
  for (const i of items) if ((lastUsed.get(i.sheet.id) ?? '') < i.updatedAt) lastUsed.set(i.sheet.id, i.updatedAt);
  const ready = (kit?.sheets ?? []).filter((s) => s.version.id && downloaded.includes(s.version.id));
  const shortcuts = [...ready].sort((x, y) => (lastUsed.get(y.id) ?? '').localeCompare(lastUsed.get(x.id) ?? '') || x.name.localeCompare(y.name)).slice(0, 6);
  const [opening, setOpening] = useState<string | null>(null);
  const waitingCount = b.waiting.length + pendingActions + b.refused.length + stuck;
  // ADR-0032: trips a manager planned for this driver, not begun on this phone.
  const planned = canWrite ? tripsToDo(kit, items) : [];

  const startTrip = (d: Dispatch) => {
    const sheet = (kit?.sheets ?? []).find((s) => s.id === d.sheetId);
    if (!sheet) {
      toast('The log sheet of this trip is not on this phone. Connect, then update the sheets.', 'error');
      return;
    }
    setOpening(d.id);
    start(sheet, { dispatch: d })
      .then((item) => router.push({ pathname: '/entry/[id]', params: { id: item.id } }))
      .catch((e: unknown) => toast(e instanceof Error ? e.message : 'Could not start the trip.', 'error'))
      .finally(() => setOpening(null));
  };

  const write = (sheet: KitSheet) => {
    setOpening(sheet.id);
    start(sheet)
      .then((item) => router.push({ pathname: '/entry/[id]', params: { id: item.id } }))
      .catch((e: unknown) => toast(e instanceof Error ? e.message : 'Could not start the entry.', 'error'))
      .finally(() => setOpening(null));
  };

  return (
    <View className="flex-1 bg-canvas">
      {/* App bar: stays put while the page scrolls under it. */}
      <View className="bg-brand-logo px-4 pb-3" style={{ paddingTop: insets.top + 10 }}>
        <View className="flex-row items-center gap-3">
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Menu"
            onPress={openMenu}
            className="h-11 w-11 items-center justify-center rounded-full bg-accent active:bg-accent-600">
            <Text className="text-base font-bold text-brand-950">{initials(me?.user.name)}</Text>
          </Pressable>
          <Text accessibilityRole="header" className="flex-1 text-lg font-bold text-white" numberOfLines={1}>
            {me?.organization.name ?? 'Logbook'}
          </Text>
          <View>
            <IconButton
              icon={unread > 0 ? 'notifications' : 'notifications-outline'}
              label={unread > 0 ? `Notifications: ${unread} unread` : 'Notifications'}
              onDark
              onPress={() => router.push('/notifications')}
            />
            <View className="absolute right-0 top-0" pointerEvents="none">
              <CountBadge count={unread} />
            </View>
          </View>
        </View>
      </View>
      <ScrollView
        contentContainerStyle={{ paddingBottom: insets.bottom + 24 }}
        refreshControl={<RefreshControl refreshing={syncing} onRefresh={() => void refresh()} tintColor={colors.white} colors={[colors.brand[600]]} />}>
        {/* Connection and the day's figures on a card that overlaps the blue. */}
        <View className="bg-brand-logo px-4 pb-16 pt-1">
          <View className="flex-row items-center justify-between">
            <ConnectionPill onDark />
            <Text className="text-xs text-brand-200">{lastSyncAt ? `Synced ${when(lastSyncAt)}` : 'Not synced yet'}</Text>
          </View>
        </View>

        <View className="-mt-12 gap-4 px-4">
          {canWrite && <HandoversCard />}
          <Card padded={false}>
            <View className="flex-row">
              <Figure label="Tasks to do" value={toDo.length} sub={overdue ? `${overdue} overdue` : undefined} subTone="red" onPress={() => router.push('/tasks')} />
              <View className="my-3 w-px bg-slate-100" />
              <Figure
                label="Due today"
                value={due.length}
                sub={due.some((o) => o.state === 'overdue') ? 'Some late' : undefined}
                subTone="amber"
                onPress={() => router.push('/tasks')}
              />
              <View className="my-3 w-px bg-slate-100" />
              <Figure label="Needs you" value={needYou} sub={b.drafts.length ? `${b.drafts.length} drafts` : undefined} onPress={() => router.push('/entries')} />
            </View>
          </Card>

          {needsSignIn && <Banner tone="warning">Your sign-in has expired. Sign in again from Account to send. Nothing is lost.</Banner>}
          {me && !me.can.write && !me.can.review && <Banner tone="warning">You have no Logbook role in this workspace yet. Ask its administrator.</Banner>}

          {trip && (
            <Pressable accessibilityRole="button" onPress={() => router.push('/trip')} className="flex-row items-center gap-3 rounded-2xl bg-brand-600 p-4 active:bg-brand-700">
              <IconTile icon="navigate" color={trip.status === 'recording' ? 'green' : 'amber'} size={40} solid />
              <View className="flex-1">
                <Text className="text-base font-bold text-white">{trip.status === 'recording' ? 'Trip recording' : 'Trip paused'}</Text>
                <Text className="text-sm text-brand-100">
                  {distance(trip.distanceM)} · {trip.points} positions{trip.status === 'recording' ? '' : ' · resume or end it'}
                </Text>
              </View>
              <Ionicons name="chevron-forward" size={20} color={colors.white} />
            </Pressable>
          )}

          {planned.length > 0 && (
            <ListGroup title="Planned trips">
              {planned.map((d) => (
                <ListItem
                  key={d.id}
                  icon="car"
                  color="orange"
                  title={d.resource ?? 'Vehicle'}
                  detail={[`${d.day}${d.time ? ` ${d.time}` : ''}`, d.destination, d.purpose].filter(Boolean).join(' · ')}
                  onPress={opening ? undefined : () => startTrip(d)}
                  chevron={false}
                  a11y={`Start the trip with ${d.resource ?? 'the vehicle'}`}
                  right={
                    <View className="rounded-full bg-brand-600 px-3 py-1.5">
                      <Text className="text-sm font-semibold text-white">{opening === d.id ? 'Opening…' : 'Start'}</Text>
                    </View>
                  }
                />
              ))}
            </ListGroup>
          )}

          {attention.length > 0 && (
            <ListGroup title="Finish or correct">
              {attention.map((item) => (
                <EntryRow key={item.id} item={item} flat />
              ))}
            </ListGroup>
          )}

          {canWrite && shortcuts.length > 0 && (
            <ListGroup
              title="Start an entry"
              right={
                ready.length > shortcuts.length ? (
                  <Pressable accessibilityRole="button" onPress={() => router.push('/new')} hitSlop={8}>
                    <Text className="text-sm font-semibold text-brand-600">{`All ${ready.length} sheets`}</Text>
                  </Pressable>
                ) : undefined
              }>
              {shortcuts.map((sheet) => (
                <ListItem
                  key={sheet.id}
                  icon="document-text"
                  color="blue"
                  title={sheet.name}
                  detail={lastUsed.has(sheet.id) ? `${sheet.logbook.name} · last used ${when(lastUsed.get(sheet.id) ?? null)}` : sheet.logbook.name}
                  onPress={opening ? undefined : () => write(sheet)}
                  chevron={false}
                  a11y={`New entry on ${sheet.name}`}
                  right={
                    <View className="h-9 w-9 items-center justify-center rounded-full bg-brand-600">
                      <Ionicons name={opening === sheet.id ? 'hourglass-outline' : 'add'} size={22} color={colors.white} />
                    </View>
                  }
                />
              ))}
            </ListGroup>
          )}


          {(waitingCount > 0 || me?.can.review || (tripsOn && !trip)) && (
            <ListGroup title="Also">
              {tripsOn && !trip && <ListItem icon="navigate" color="orange" title="Record a trip" detail="Follow the route with GPS" onPress={() => router.push('/trip')} />}
              {me?.can.review && <ListItem icon="checkmark-done" color="violet" title="Reviews" detail="Entries waiting for your decision" onPress={() => router.push('/reviews')} right={<Count value={toReview ?? 0} />} />}
              {waitingCount > 0 && <ListItem icon="cloud-upload" color="sky" title="Waiting to send" detail="Sent as soon as there is a connection" onPress={() => router.push('/sync')} right={<Count value={waitingCount} />} />}
            </ListGroup>
          )}
        </View>
      </ScrollView>
    </View>
  );
}

function Figure({ label, value, sub, subTone = 'muted', onPress }: { label: string; value: number; sub?: string; subTone?: 'muted' | 'red' | 'amber'; onPress: () => void }) {
  const subClass = { muted: 'text-slate-500', red: 'text-red-600', amber: 'text-amber-700' }[subTone];
  return (
    <Pressable accessibilityRole="button" accessibilityLabel={`${label}: ${value}`} onPress={onPress} className="flex-1 items-center gap-0.5 px-2 py-4 active:bg-slate-50">
      <Text className="text-2xl font-bold text-brand-800">{value}</Text>
      <Text className="text-xs font-medium text-slate-600">{label}</Text>
      <Text className={`text-[11px] font-semibold ${subClass}`}>{sub ?? ' '}</Text>
    </Pressable>
  );
}

function Count({ value }: { value: number }) {
  return <Text className={`text-base font-bold ${value > 0 ? 'text-slate-900' : 'text-slate-400'}`}>{value}</Text>;
}
