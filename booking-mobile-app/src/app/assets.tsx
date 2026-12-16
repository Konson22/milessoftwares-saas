import { router } from 'expo-router';
import { useEffect } from 'react';
import { RefreshControl, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { AVAILABILITY, Waiting } from '@/components/field-forms';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { Badge, Banner, EmptyState, ListGroup, ListItem } from '@/components/ui/misc';
import type { AssetRow } from '@/logbook/field-actions';
import { useAuth } from '@/store/auth';
import { useField } from '@/store/field';

/**
 * My assets (ADR-0034 phase 4): what I am accountable for, what I may use
 * today, and what is on its way to me; open counts for people who count;
 * today's rentals for people who hand assets over. The list is kept on
 * the phone to read offline.
 */
export default function AssetsScreen() {
  const insets = useSafeAreaInsets();
  const can = useAuth((s) => s.me?.can);
  const { assets, counts, actions, loading, error, refresh, dismiss } = useField();

  useEffect(() => {
    void refresh();
  }, [refresh]);

  const group = (role: AssetRow['roles'][number]) => assets.filter((a) => a.roles.includes(role));
  const groups: { title: string; rows: AssetRow[] }[] = [
    { title: 'On their way to you', rows: group('incoming') },
    { title: 'In your custody', rows: group('custodian') },
    { title: 'Assigned to you today', rows: group('assigned').filter((a) => !a.roles.includes('custodian')) },
  ];

  const row = (a: AssetRow) => (
    <ListItem
      key={a.id}
      icon="cube"
      color={a.operationalStatus === 'available' ? 'blue' : 'red'}
      title={a.label}
      detail={[a.location, AVAILABILITY[a.operationalStatus] ?? a.operationalStatus].filter(Boolean).join(' · ')}
      badge={a.openIssues}
      onPress={() => router.push({ pathname: '/asset/[id]', params: { id: a.id } })}
    />
  );

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader title="My assets" subtitle="Custody, use today, transfers" icon="arrow-back" onIcon={() => router.back()} />
      <ScrollView
        refreshControl={<RefreshControl refreshing={loading} onRefresh={() => void refresh()} />}
        contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: insets.bottom + 32 }}>
        <Button title="Scan a label" size="lg" icon="qr-code-outline" onPress={() => router.push('/scan')} />
        {error && assets.length === 0 ? <Banner tone="warning">Your assets could not be loaded. Connect, then pull down to try again.</Banner> : null}
        <Waiting actions={actions} onDismiss={(id) => void dismiss(id)} />

        {can?.bookings ? (
          <ListGroup title="Bookings">
            <ListItem icon="calendar" color="violet" title="Book, take and return assets" onPress={() => router.push('/bookings')} />
          </ListGroup>
        ) : null}

        {can?.rentals ? (
          <ListGroup title="Rentals">
            <ListItem icon="swap-horizontal" color="teal" title="Today's handovers and returns" onPress={() => router.push('/rentals')} />
          </ListGroup>
        ) : null}

        {can?.verify && counts.length > 0 ? (
          <ListGroup title="Verification counts">
            {counts.map((c) => (
              <ListItem
                key={c.id}
                icon="clipboard"
                color="violet"
                title={`${c.reference} · ${c.title}`}
                detail={[c.location, `${c.checked} of ${c.items} checked`].filter(Boolean).join(' · ')}
                onPress={() => router.push({ pathname: '/count/[id]', params: { id: c.id } })}
              />
            ))}
          </ListGroup>
        ) : null}

        {groups.map((g) =>
          g.rows.length > 0 ? (
            <ListGroup key={g.title} title={g.title} right={<Badge label={String(g.rows.length)} />}>
              {g.rows.map(row)}
            </ListGroup>
          ) : null,
        )}

        {assets.length === 0 && !loading ? (
          <EmptyState icon="cube-outline" title="No assets in your name" message="Assets you look after or may use show here. Scan a label to open any other asset." />
        ) : null}
        <Text className="text-center text-xs text-slate-400">Pull down to refresh.</Text>
      </ScrollView>
    </View>
  );
}
