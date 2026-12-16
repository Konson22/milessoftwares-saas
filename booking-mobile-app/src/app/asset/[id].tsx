import { router, useFocusEffect, useLocalSearchParams } from 'expo-router';
import { useCallback, useState } from 'react';
import { RefreshControl, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { CheckoutCard, ReleaseCard } from '@/components/booking-forms';
import { Input } from '@/components/entry-form';
import { AVAILABILITY, CONDITIONS, Chips, RESTRICTIONS, SEVERITIES, Waiting } from '@/components/field-forms';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { Badge, Banner, Card, ListGroup, ListItem, Row, SectionTitle } from '@/components/ui/misc';
import { errorMessage } from '@/lib/api/client';
import { pendingFor } from '@/logbook/field-actions';
import { field, type AssetDetail } from '@/logbook/transport';
import { useField } from '@/store/field';
import { useLogbook } from '@/store/logbook';
import { toast } from '@/store/toast';

type Form = 'issue' | 'maintenance' | 'receive' | null;

/**
 * One asset (ADR-0034 phase 4): its state, open issues and maintenance,
 * documents about to expire, and what the person can do here: report an
 * issue, ask for maintenance, confirm a transfer, start an inspection.
 * Read online; what is done is kept on the phone and sent when connected.
 */
export default function AssetScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const insets = useSafeAreaInsets();
  const cached = useField((s) => s.assets.find((a) => a.id === id));
  const actions = useField((s) => pendingFor(s.actions, id));
  const { record, dismiss } = useField();
  const kit = useLogbook((s) => s.kit);
  const start = useLogbook((s) => s.start);
  const [asset, setAsset] = useState<AssetDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [form, setForm] = useState<Form>(null);
  const [title, setTitle] = useState('');
  const [details, setDetails] = useState('');
  const [severity, setSeverity] = useState('medium');
  const [restriction, setRestriction] = useState('none');
  const [priority, setPriority] = useState('normal');
  const [condition, setCondition] = useState('good');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setAsset(await field.asset(id));
      setError(null);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setLoading(false);
    }
  }, [id]);

  // On opening, and on coming back to it: what was just sent shows.
  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load]),
  );

  const label = asset?.label ?? cached?.label ?? 'Asset';
  const bookingWaiting = (target: string) => actions.some((a) => a.target === target && a.refused === null);
  const transferPending = useField((s) => s.actions.some((a) => a.kind === 'receive' && a.target === asset?.transfer?.id && a.refused === null));

  const reset = () => {
    setForm(null);
    setTitle('');
    setDetails('');
  };

  const send = async () => {
    if (form === 'issue') {
      await record({ kind: 'issue', target: id, item: null, body: { title: title.trim(), description: details.trim() || null, severity, restriction }, label: `Issue on ${label}` });
    } else if (form === 'maintenance') {
      await record({ kind: 'maintenance', target: id, item: null, body: { title: title.trim(), description: details.trim() || null, priority }, label: `Maintenance request for ${label}` });
    } else if (form === 'receive' && asset?.transfer) {
      await record({ kind: 'receive', target: asset.transfer.id, item: null, body: { condition, note: details.trim() || null }, label: `Receipt of ${label}` });
    }
    toast('Saved. Sent when you are online.');
    reset();
  };

  const inspect = (sheetId: string) => {
    const sheet = kit?.sheets.find((s) => s.id === sheetId);
    if (!sheet) {
      toast('This log sheet is not on the phone. Connect, then update the sheets.', 'error');
      return;
    }
    start(sheet, { resourceId: id })
      .then((item) => router.push({ pathname: '/entry/[id]', params: { id: item.id } }))
      .catch((e: unknown) => toast(e instanceof Error ? e.message : 'Could not start the entry.', 'error'));
  };

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader title={label} subtitle={asset?.type ?? cached?.type} icon="arrow-back" onIcon={() => router.back()} />
      <ScrollView
        keyboardShouldPersistTaps="handled"
        refreshControl={<RefreshControl refreshing={loading} onRefresh={() => void load()} />}
        contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: insets.bottom + 32 }}>
        {error && !asset ? <Banner tone="warning">{`This asset could not be opened: ${error}`}</Banner> : null}
        <Waiting actions={actions} onDismiss={(a) => void dismiss(a)} />

        {asset || cached ? (
          <Card className="gap-2">
            <View className="flex-row flex-wrap items-center gap-2">
              <Badge
                label={AVAILABILITY[(asset ?? cached)!.operationalStatus] ?? (asset ?? cached)!.operationalStatus}
                tone={(asset ?? cached)!.operationalStatus === 'available' ? 'green' : 'red'}
              />
              {(asset ?? cached)!.condition ? <Badge label={CONDITIONS[(asset ?? cached)!.condition!] ?? ''} /> : null}
              {asset?.mine ? <Badge label="In your custody" tone="blue" /> : null}
              {asset?.assignedToday && !asset.mine ? <Badge label="Yours to use today" tone="blue" /> : null}
            </View>
            {asset?.operationalNote ? <Text className="text-sm text-slate-700">{asset.operationalNote}</Text> : null}
            {(asset ?? cached)!.location ? <Row label="Location" value={(asset ?? cached)!.location!} /> : null}
            {asset ? <Row label="Custodian" value={asset.custodian ?? 'Nobody'} /> : null}
            {asset?.rental ? (
              <Row
                label="Rental"
                value={`${asset.rental.reference} · ${asset.rental.state === 'reserved' ? 'reserved from' : asset.rental.state === 'hired_out' ? 'hired out until' : 'hired in until'} ${asset.rental.until}`}
              />
            ) : null}
          </Card>
        ) : null}

        {asset?.transfer ? (
          <Card className="gap-2">
            <Text className="text-base font-semibold text-slate-900">{`Transfer ${asset.transfer.reference}`}</Text>
            <Text className="text-sm text-slate-600">{`To ${asset.transfer.to} · ${asset.transfer.status === 'approved' ? 'waiting for the receiver' : 'waiting for approval'}`}</Text>
            {asset.transfer.canReceive && !transferPending && form !== 'receive' ? (
              <Button title="Confirm I received it" icon="checkmark-circle-outline" onPress={() => setForm('receive')} />
            ) : null}
          </Card>
        ) : null}

        {/* ADR-0036 phase 5: the booking to release here, or the check-out to confirm or check in */}
        {asset?.booking?.release ? <ReleaseCard release={asset.booking.release} waiting={bookingWaiting(asset.booking.release.allocationId)} /> : null}
        {asset?.booking?.checkout ? <CheckoutCard checkout={asset.booking.checkout} waiting={bookingWaiting(asset.booking.checkout.id)} /> : null}

        {form ? (
          <Card className="gap-3">
            <SectionTitle>{form === 'issue' ? 'Report an issue' : form === 'maintenance' ? 'Ask for maintenance' : 'Confirm receipt'}</SectionTitle>
            {form === 'receive' ? (
              <Chips label="Condition it arrived in" options={CONDITIONS} value={condition} onChange={setCondition} />
            ) : (
              <Input value={title} onChange={setTitle} placeholder={form === 'issue' ? 'What is wrong' : 'What needs doing'} />
            )}
            {form === 'issue' ? (
              <>
                <Chips label="How serious" options={SEVERITIES} value={severity} onChange={setSeverity} />
                <Chips label="Until it is fixed" options={RESTRICTIONS} value={restriction} onChange={setRestriction} />
              </>
            ) : null}
            {form === 'maintenance' ? (
              <Chips label="Priority" options={{ low: 'Low', normal: 'Normal', high: 'High', urgent: 'Urgent' }} value={priority} onChange={setPriority} />
            ) : null}
            <Input value={details} onChange={setDetails} multiline placeholder={form === 'receive' ? 'Note (optional)' : 'Details (optional)'} />
            <View className="flex-row gap-2">
              <Button title="Cancel" variant="outline" onPress={reset} className="flex-1" />
              <Button title="Save" disabled={form !== 'receive' && title.trim() === ''} onPress={() => void send()} className="flex-1" />
            </View>
          </Card>
        ) : (
          <View className="gap-2">
            {asset?.can.reportIssue ? <Button title="Report an issue" variant="outline" icon="warning-outline" onPress={() => setForm('issue')} /> : null}
            {asset?.can.requestMaintenance ? <Button title="Ask for maintenance" variant="outline" icon="construct-outline" onPress={() => setForm('maintenance')} /> : null}
            {asset?.booking?.canRequest ? (
              <Button title="Book this asset" variant="outline" icon="calendar-outline" onPress={() => router.push({ pathname: '/bookings', params: { tab: 'book', asset: id } })} />
            ) : null}
          </View>
        )}

        {asset && asset.sheets.length > 0 ? (
          <ListGroup title="Inspections and readings">
            {asset.sheets.map((s) => (
              <ListItem key={s.id} icon="document-text" color="teal" title={s.name} detail={s.code} onPress={() => inspect(s.id)} />
            ))}
          </ListGroup>
        ) : null}

        {asset && asset.issues.length > 0 ? (
          <ListGroup title="Open issues">
            {asset.issues.map((e) => (
              <ListItem key={e.id} icon="warning" color={e.severity === 'high' || e.severity === 'critical' ? 'red' : 'amber'} title={`${e.reference} · ${e.title}`} detail={e.status} />
            ))}
          </ListGroup>
        ) : null}

        {asset && asset.maintenance.length > 0 ? (
          <ListGroup title="Maintenance">
            {asset.maintenance.map((m) => (
              <ListItem key={m.id} icon="construct" color="orange" title={`${m.reference} · ${m.title}`} detail={[m.status.replace('_', ' '), m.dueOn && `due ${m.dueOn}`].filter(Boolean).join(' · ')} />
            ))}
          </ListGroup>
        ) : null}

        {asset && asset.documents.length > 0 ? (
          <ListGroup title="Documents expiring">
            {asset.documents.map((d) => (
              <ListItem key={d.name} icon="document" color={d.expired ? 'red' : 'amber'} title={d.name} detail={`${d.expired ? 'Expired' : 'Expires'} ${d.expiresOn}`} />
            ))}
          </ListGroup>
        ) : null}
      </ScrollView>
    </View>
  );
}
