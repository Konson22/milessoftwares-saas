import { router, useLocalSearchParams } from 'expo-router';
import { useEffect, useRef, useState } from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { EntryBadges, when } from '@/components/entries';
import { EntryForm } from '@/components/entry-form';
import { LocationControl } from '@/components/location-control';
import { ActivityEnd, CalculationCard, DayCard, EstimateCard, ReadingPicker, ShiftPicker } from '@/components/recording-controls';
import { ScreenHeader } from '@/components/screen-header';
import { SessionCard } from '@/components/session-card';
import { TripStops } from '@/components/trip-stops';
import { Button } from '@/components/ui/button';
import { DateTimeField } from '@/components/ui/date-time';
import { Sheet } from '@/components/ui/sheet';
import { Banner, Card, SectionTitle } from '@/components/ui/misc';
import { estimate, phoneCalculation, readingAt, readingChoices, recordingOf, shiftAt } from '@/logbook/activity';
import { assetProblem, offered, readingsForAsset, routeClash, subjectOf } from '@/logbook/assets';
import { canFill, nowFor, text } from '@/logbook/fields';
import type { LocalSessionEvent } from '@/logbook/sessions';
import { editable, fileCounts } from '@/logbook/sync';
import { reviews, type EntryDetail } from '@/logbook/transport';
import type { EntryLocation, Item, LocalFile, StoredVersion, Values } from '@/logbook/types';
import { store, useLogbook } from '@/store/logbook';
import { toast } from '@/store/toast';
import { useAuth } from '@/store/auth';
import { useTrips } from '@/store/trips';
import { useWork } from '@/store/work';
import type { Occurrence } from '@/logbook/work';
import { assignedOnly, dispatchOf, legs, localDay, stopProblems, stopsSetting, type Stop } from '@/logbook/vehicle-trips';

/** "YYYY-MM-DD HH:MM" on the phone's clock, to and from the ISO time kept. */
const localTime = (iso: string) => nowFor('datetime', new Date(iso)).replace('T', ' ');
function parseLocal(value: string): string | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})[ T]([01]\d|2[0-3]):([0-5]\d)$/.exec(value.trim());
  if (!m) return null;
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]));
  return Number.isNaN(d.getTime()) || d.getMonth() !== Number(m[2]) - 1 ? null : d.toISOString();
}

/**
 * One entry. A draft, or an entry returned for correction, opens as its
 * form and is saved on the phone as it is typed; anything else reads.
 */
export default function EntryScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const item = useLogbook((s) => s.items.find((i) => i.id === id));
  const scope = useLogbook((s) => s.scope);
  const [version, setVersion] = useState<StoredVersion | null | undefined>(undefined);

  useEffect(() => {
    if (!scope || !item) return;
    let live = true;
    void store.version(scope, item.versionId).then((v) => live && setVersion(v));
    return () => {
      live = false;
    };
  }, [scope, item?.versionId, item]);

  if (!item) {
    return (
      <View className="flex-1 bg-canvas">
        <ScreenHeader title="Entry" icon="arrow-back" onIcon={() => router.back()} />
        <View className="p-4">
          <Banner tone="info">This entry is no longer on this phone.</Banner>
        </View>
      </View>
    );
  }

  if (version === undefined) return <View className="flex-1 bg-canvas" />;

  if (editable(item) && version && !canFill(version)) {
    // ADR-0037 A14: a newer sheet than this build can check is never filled here.
    return (
      <View className="flex-1 bg-canvas">
        <ScreenHeader title="Entry" icon="arrow-back" onIcon={() => router.back()} />
        <View className="p-4">
          <Banner tone="info">Update the app to fill this sheet. It uses form features this version of the app does not have; it can be filled on the web meanwhile.</Banner>
        </View>
      </View>
    );
  }

  return editable(item) && version ? <EditEntry key={item.id} item={item} version={version} /> : <ReadEntry item={item} version={version} />;
}

function EditEntry({ item, version }: { item: Item; version: StoredVersion }) {
  const insets = useSafeAreaInsets();
  const kit = useLogbook((s) => s.kit);
  const saveDraft = useLogbook((s) => s.saveDraft);
  const finish = useLogbook((s) => s.finish);
  const discardDraft = useLogbook((s) => s.discardDraft);

  const [values, setValues] = useState<Values>(item.values);
  const [files, setFiles] = useState<LocalFile[]>(item.files);
  const [removed, setRemoved] = useState<string[]>(item.removedFiles);
  const [occurred, setOccurred] = useState(localTime(item.occurredAt));
  const [errors, setErrors] = useState<Record<string, string>>(item.error?.fields ?? {});
  const [busy, setBusy] = useState(false);
  const [detailsOpen, setDetailsOpen] = useState(false);
  // GPS (ADR-0028): only on sheets that take a location.
  const settings = kit?.sheets.find((s) => s.id === item.sheet.id)?.location ?? null;
  const openTrip = useTrips((s) => s.active);
  const trip = settings && openTrip && openTrip.logbook === item.logbook ? openTrip : null;
  const [location, setLocation] = useState<EntryLocation | null>(item.location ?? null);
  // A new entry on the trip's own sheet is linked to it unless the person unticks it.
  // ADR-0031: the asset this entry is about; a trip recorded with another car is not linked.
  const subject = subjectOf(kit, item.sheet.id);
  const chosenAsset = subject && typeof values[subject] === 'string' ? (values[subject] as string) : null;
  const assetLabel = (kit?.resources ?? []).find((r) => r.id === chosenAsset);
  const clash = routeClash(trip, chosenAsset, assetLabel ? `${assetLabel.code} · ${assetLabel.name}` : undefined);
  const [trackId, setTrackId] = useState<string | null>(() =>
    item.trackId ?? (trip && item.serverId === null && trip.sheet.id === item.sheet.id && item.trackId === undefined && !routeClash(trip, chosenAsset) ? trip.id : null),
  );
  const place = settings ? { location, trackId } : {};

  // ADR-0030: how the sheet is recorded. Absent from older servers: nothing new is shown or sent.
  const recording = recordingOf(kit, item.sheet.id);
  const kitSheet = kit?.sheets.find((s) => s.id === item.sheet.id);
  const me = useAuth((s) => s.me?.user.id ?? null);
  const due = useWork((s) => s.due);
  const missedReadings = useWork((s) => s.missed);
  // ADR-0031: the asset this entry is about also narrows the readings it can answer.
  const choices =
    recording?.mode === 'scheduled' || item.occurrenceId
      ? readingsForAsset(readingChoices([...due, ...missedReadings], item.sheet.id, item.occurrenceId ?? null), chosenAsset, item.occurrenceId ?? null)
      : [];
  const isEvent = recording?.mode === 'event';
  const [ended, setEnded] = useState(item.activityEndedAt ? localTime(item.activityEndedAt) : '');
  const startedIso = parseLocal(occurred) ?? item.occurredAt;
  const endedIso = ended.trim() === '' ? null : parseLocal(ended);
  // ADR-0032: on an "assigned only" sheet, the vehicles assigned to the driver on the trip's day.
  const tripDay = assignedOnly(kit, item.sheet.id) ? localDay(startedIso) : undefined;
  const assetIssue = assetProblem(kit, item.sheet.id, version.fields, values, tripDay);
  const plannedTrip = dispatchOf(kit, item.dispatchId);
  const stopsOn = isEvent ? stopsSetting(kit, item.sheet.id) : 'off';
  const [stops, setStops] = useState<Stop[]>(item.stops ?? []);
  // ADR-0037 A10: an open session's pauses, readings and notes, kept with the entry.
  const [sessionEvents, setSessionEvents] = useState<LocalSessionEvent[]>(item.sessionEvents ?? []);
  const handOver = useLogbook((s) => s.handOver);
  const reading_ = (field: string | null | undefined) => (field && values[field] !== undefined && values[field] !== '' && !Number.isNaN(Number(values[field])) ? Number(values[field]) : null);
  const odometer = recording?.activity?.measure === 'odometer' ? { start: reading_(recording.activity.start_field), end: reading_(recording.activity.end_field) } : { start: null, end: null };
  const [reading, setReading] = useState<string | null>(() => item.occurrenceId ?? (item.scheduleLink === 'extra' ? null : readingAt(choices, item.occurredAt)));
  const [extra, setExtra] = useState(item.scheduleLink === 'extra');
  const shifts = recording && recording.shifts !== 'off' ? (kit?.shifts ?? []).filter((s) => s.logbookId === null || s.logbookId === kitSheet?.logbook.id) : [];
  const [shiftId, setShiftId] = useState<string | null>(() => item.shiftId ?? (shifts.length > 0 ? shiftAt(shifts, kitSheet?.logbook.id ?? null, item.occurredAt, me) : null));
  const preview = recording?.activity ? estimate(recording.activity, kit?.resources ?? [], values, startedIso, endedIso) : null;
  const recorded = (): Partial<Item> => ({
    ...(choices.length > 0 || item.occurrenceId ? { occurrenceId: extra ? null : reading, scheduleLink: extra ? ('extra' as const) : reading ? ('named' as const) : null } : {}),
    ...(shifts.length > 0 ? { shiftId } : {}),
    ...(isEvent ? { activityStartedAt: startedIso, activityEndedAt: endedIso } : {}),
    ...(recording?.activity ? { calculation: phoneCalculation(preview) } : {}),
    ...(stopsOn !== 'off' ? { stops } : {}),
    ...(isEvent ? { sessionEvents } : {}),
  });
  const latest = useRef(item);
  useEffect(() => {
    latest.current = item;
  }, [item]);

  // Kept on the phone as it is typed: closing the app loses nothing.
  const dirty = useRef(false);
  useEffect(() => {
    if (!dirty.current) return;
    const timer = setTimeout(() => {
      void saveDraft(latest.current, { values, files, removedFiles: removed, occurredAt: parseLocal(occurred) ?? latest.current.occurredAt, ...place, ...recorded() });
    }, 600);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [values, files, removed, occurred, saveDraft, location, trackId, reading, extra, shiftId, ended, stops, sessionEvents]);
  const touch = () => {
    dirty.current = true;
  };

  const save = async () => {
    const occurredAt = parseLocal(occurred);
    if (!occurredAt) {
      setErrors((e) => ({ ...e, occurred_at: 'Enter when it happened (YYYY-MM-DD HH:MM).' }));
      return null;
    }
    return saveDraft(latest.current, { values, files, removedFiles: removed, occurredAt, ...place, ...recorded() });
  };

  const send = async () => {
    setBusy(true);
    try {
      if (settings?.required && !location && !trackId) {
        setErrors((e) => ({ ...e, location: settings.mode === 'route' ? 'Take the location, or link the entry to the trip in progress.' : 'Take the location for this entry.' }));
        toast('This sheet needs a location.', 'error');
        return;
      }
      const own: Record<string, string> = {};
      // The server's check: an entry and its route are about the same car.
      if (trip && trackId === trip.id && clash) own.location = clash;
      // Never sent with an asset the sheet no longer offers; never moved to another one.
      if (assetIssue && subject) own[subject] = 'Choose an asset this log sheet records.';
      if (shifts.length > 0 && recording?.shifts === 'required' && !shiftId) own.shift_id = 'Choose the shift.';
      if (isEvent && endedIso === null) own.activity_ended_at = ended.trim() === '' ? 'Enter when the activity ended.' : 'Enter when it ended (YYYY-MM-DD HH:MM).';
      else if (isEvent && endedIso && endedIso < startedIso) own.activity_ended_at = 'The end is before the start.';
      if (preview?.endBelowStart && recording?.activity?.end_field) own[recording.activity.end_field] = 'The end reading is below the start.';
      // ADR-0032 §5: the server's stop checks, done here so they can be fixed offline.
      Object.assign(own, stopProblems(stops, { startedAt: startedIso, endedAt: endedIso, odometerStart: odometer.start, odometerEnd: odometer.end }, stopsOn));
      if (Object.keys(own).length > 0) {
        await save();
        setErrors((e) => ({ ...e, ...own }));
        if (own.shift_id) setDetailsOpen(true);
        toast('Some answers need attention.', 'error');
        return;
      }
      const saved = await save();
      if (!saved) return;
      const problems = await finish(saved);
      setErrors(problems);
      if (Object.keys(problems).length > 0) {
        toast('Some answers need attention.', 'error');
        return;
      }
      toast('Queued. It is sent as soon as there is a connection.');
      router.back();
    } catch (e) {
      toast(e instanceof Error ? e.message : 'Could not finish the entry.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const returned = item.serverStatus === 'returned';
  const counts = fileCounts({ files, serverFiles: item.serverFiles, removedFiles: removed });
  const fileTotal = Object.values(counts).reduce((a, b) => a + b, 0);

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader
        title={item.reference ?? item.sheet.name}
        subtitle={item.logbook}
        icon="arrow-back"
        onIcon={() => {
          void save().finally(() => router.back());
        }}
      />
      <KeyboardAvoidingView behavior={Platform.OS === 'web' ? undefined : 'padding'} className="flex-1">
        <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: insets.bottom + 32 }}>
          {returned && (
            <Banner tone="warning">
              Returned by {item.lastReview?.reviewer ?? 'a reviewer'}: {item.lastReview?.comment ?? 'correct and send again.'}
            </Banner>
          )}
          {item.status === 'action_required' && item.error && !returned && <Banner tone="error">{item.error.message}</Banner>}
          {assetIssue && <Banner tone="warning">{assetIssue}</Banner>}
          {plannedTrip && (
            <Banner tone="info">
              Planned trip: {plannedTrip.resource ?? 'the vehicle'} on {plannedTrip.day}
              {plannedTrip.time ? ` at ${plannedTrip.time}` : ''}
              {[plannedTrip.destination, plannedTrip.purpose].filter(Boolean).length ? ` · ${[plannedTrip.destination, plannedTrip.purpose].filter(Boolean).join(' · ')}` : ''}. Record it with this vehicle.
            </Banner>
          )}

          <View className="gap-1.5">
            <Text className="text-base font-medium text-slate-800">
              When it happened<Text className="text-red-600"> *</Text>
            </Text>
            <DateTimeField
              mode="datetime"
              value={occurred}
              onChange={(t) => {
                touch();
                setOccurred(t);
                setErrors(({ occurred_at: _gone, ...rest }) => rest);
              }}
            />
            {errors.occurred_at ? <Text className="text-sm text-red-700">{errors.occurred_at}</Text> : null}
          </View>

          {/* Reading and shift are chosen for the person; one row shows them, a sheet changes them. */}
          {(choices.length > 0 || shifts.length > 0) && (
            <DetailsRow
              lines={[
                ...(choices.length > 0 ? [{ label: 'Reading', value: extra ? 'An extra reading' : readingName(choices, reading) }] : []),
                ...(shifts.length > 0
                  ? [{ label: 'Shift', value: shifts.find((x) => x.id === shiftId)?.name ?? (recording?.shifts === 'required' ? 'Choose the shift' : 'No shift') }]
                  : []),
              ]}
              error={errors.shift_id}
              onPress={() => setDetailsOpen(true)}
            />
          )}
          <Sheet visible={detailsOpen} onClose={() => setDetailsOpen(false)} title={choices.length > 0 && shifts.length > 0 ? 'Reading and shift' : choices.length > 0 ? 'Reading' : 'Shift'}>
          {choices.length > 0 && (
            <ReadingPicker
              choices={choices}
              value={reading}
              extra={extra}
              onChange={(next) => {
                touch();
                setReading(next.occurrenceId);
                setExtra(next.extra);
              }}
            />
          )}

          {shifts.length > 0 && (
            <ShiftPicker
              shifts={shifts}
              value={shiftId}
              required={recording?.shifts === 'required'}
              error={errors.shift_id}
              onChange={(id) => {
                touch();
                setShiftId(id);
                setErrors(({ shift_id: _gone, ...rest }) => rest);
              }}
            />
          )}
          <Button title="Done" size="lg" onPress={() => setDetailsOpen(false)} />
          </Sheet>

          {settings && (
            <LocationControl
              settings={settings}
              value={location}
              trackId={trackId}
              trip={trip}
              clash={clash}
              error={errors.location}
              onChange={(next) => {
                touch();
                setLocation(next);
                setErrors(({ location: _gone, ...rest }) => rest);
              }}
              onTrack={(id) => {
                touch();
                setTrackId(id);
                setErrors(({ location: _gone, ...rest }) => rest);
              }}
            />
          )}

          <EntryForm
            fields={version.fields}
            values={values}
            errors={errors}
            members={kit?.members ?? []}
            resources={kit?.resources ?? []}
            offeredFor={(field) => offered(kit ?? null, item.sheet.id, field, tripDay)}
            files={files}
            serverFiles={item.serverFiles}
            removedFiles={removed}
            fileMaxKb={kit?.limits.fileMaxKb ?? 10240}
            filesPerField={kit?.limits.filesPerField ?? 10}
            onChange={(name, value) => {
              touch();
              setValues((v) => {
                const next = { ...v };
                if (value === undefined) delete next[name];
                else next[name] = value;
                return next;
              });
              setErrors((e) => {
                const { [name]: _gone, ...rest } = e;
                return rest;
              });
            }}
            onAddFile={(file) => {
              touch();
              setFiles((f) => [...f, file]);
            }}
            onRemoveFile={(target) => {
              touch();
              if ('uri' in target) setFiles((f) => f.filter((x) => x.uri !== target.uri));
              else setRemoved((r) => [...r, target.id]);
            }}
            onError={(message) => toast(message, 'error')}
          />

          {stopsOn !== 'off' && (
            <TripStops
              stops={stops}
              required={stopsOn === 'required'}
              odometerStart={odometer.start}
              errors={errors}
              onChange={(next) => {
                touch();
                setStops(next);
                setErrors((e) => Object.fromEntries(Object.entries(e).filter(([k]) => !k.startsWith('stops'))));
              }}
            />
          )}

          {isEvent && ended.trim() === '' && (
            <SessionCard
              startedAt={startedIso}
              events={sessionEvents}
              server={item.serverSession ?? null}
              fields={version.fields}
              members={kit?.members ?? []}
              me={me}
              onChange={(next) => {
                touch();
                setSessionEvents(next);
              }}
              onHandOver={async (to, note) => {
                const saved = await saveDraft(latest.current, { values, files, removedFiles: removed, occurredAt: parseLocal(occurred) ?? latest.current.occurredAt, ...place, ...recorded() });
                await handOver(saved, to, note);
                toast('Handover sent. It moves to them when they accept it.', 'success');
                router.back();
              }}
            />
          )}

          {/* The end comes last: it is filled in when the work is done. */}
          {isEvent && (
            <ActivityEnd
              started={occurred}
              value={ended}
              error={errors.activity_ended_at}
              onChange={(t) => {
                touch();
                setEnded(t);
                setErrors(({ activity_ended_at: _gone, ...rest }) => rest);
              }}
            />
          )}

          <EstimateCard estimate={preview} />

          {item.serverId === null && item.status === 'draft' && (
            <Button
              title="Discard draft"
              icon="trash-outline"
              variant="ghost"
              disabled={busy}
              onPress={() => {
                void discardDraft(item).then(() => router.back());
              }}
            />
          )}
        </ScrollView>
        {/* Send stays in reach however long the sheet is. */}
        <View className="gap-1 border-t border-slate-200 bg-white px-4 pt-3" style={{ paddingBottom: insets.bottom + 10 }}>
          <Button title={returned ? 'Send correction' : 'Finish and send'} icon="paper-plane-outline" size="lg" loading={busy} onPress={() => void send()} />
          <Text className="text-center text-xs text-slate-500">
            {fileTotal > 0 ? `${fileTotal} ${fileTotal === 1 ? 'file' : 'files'} · ` : ''}Saved on this phone as you type
          </Text>
        </View>
      </KeyboardAvoidingView>
    </View>
  );
}

/** The reading and shift chosen for the entry, in one tappable row. */
function DetailsRow({ lines, error, onPress }: { lines: { label: string; value: string }[]; error?: string; onPress: () => void }) {
  return (
    <View className="gap-1">
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={`${lines.map((l) => `${l.label}: ${l.value}`).join(', ')}. Change`}
        onPress={onPress}
        className={`flex-row items-center gap-3 rounded-2xl border bg-white px-4 py-3 active:bg-slate-50 ${error ? 'border-red-300' : 'border-slate-200'}`}>
        <View className="flex-1 gap-0.5">
          {lines.map((l) => (
            <Text key={l.label} className="text-sm text-slate-600">
              {`${l.label}: `}
              <Text className="font-semibold text-slate-900">{l.value}</Text>
            </Text>
          ))}
        </View>
        <Text className="text-sm font-semibold text-brand-600">Change</Text>
      </Pressable>
      {error ? <Text className="text-sm text-red-700">{error}</Text> : null}
    </View>
  );
}

function readingName(choices: Occurrence[], id: string | null): string {
  const o = choices.find((c) => c.id === id);
  if (!o) return 'Matched by its time';
  const d = new Date(o.dueAt);
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')} reading${o.state === 'missed' ? ' (missed)' : o.state === 'overdue' ? ' (late)' : ''}`;
}

function ReadEntry({ item, version }: { item: Item; version: StoredVersion | null }) {
  const insets = useSafeAreaInsets();
  const kit = useLogbook((s) => s.kit);
  const people = Object.fromEntries([...(kit?.members ?? []).map((m) => [m.id, m.name]), ...(kit?.resources ?? []).map((r) => [r.id, `${r.code} · ${r.name}`])]);
  const files = [...item.serverFiles, ...item.files.map((f) => ({ id: f.uri, field: f.field, name: f.name, size: f.size, mime: f.mime }))];
  // ADR-0030: the server's own fuel figure and shift, read when online. Offline, the phone's figure stays.
  const [server, setServer] = useState<EntryDetail | null>(null);
  useEffect(() => {
    if (!item.serverId || item.serverStatus === 'draft') return;
    let live = true;
    reviews
      .entry(item.serverId)
      .then((e) => live && setServer(e))
      .catch(() => undefined);
    return () => {
      live = false;
    };
  }, [item.serverId, item.serverStatus, item.revision]);
  const shiftName = server?.shift ?? kit?.shifts?.find((s) => s.id === item.shiftId)?.name ?? (item.shiftId ? 'recorded' : null);

  return (
    <View className="flex-1 bg-canvas">
      <ScreenHeader title={item.reference ?? item.sheet.name} subtitle={`${item.sheet.code} · ${item.logbook}`} icon="arrow-back" onIcon={() => router.back()} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: insets.bottom + 24 }}>
        <EntryBadges item={item} />
        {item.status === 'failed' && item.error && <Banner tone="warning">{item.error.message} It is retried by itself.</Banner>}
        {item.status === 'action_required' && item.error && <Banner tone="error">{item.error.message}</Banner>}
        {item.lastReview && (
          <Banner tone={item.lastReview.decision === 'reviewed' ? 'success' : 'warning'}>
            {item.lastReview.decision === 'reviewed' ? 'Reviewed' : 'Returned'} by {item.lastReview.reviewer}
            {item.lastReview.decidedAt ? ` on ${when(item.lastReview.decidedAt)}` : ''}
            {item.lastReview.comment ? `: ${item.lastReview.comment}` : '.'}
          </Banner>
        )}

        <Card className="gap-1">
          <Text className="text-sm text-slate-500">Happened {when(item.occurredAt)}</Text>
          {item.submittedAt && <Text className="text-sm text-slate-500">Submitted {when(item.submittedAt)}</Text>}
          {item.syncedAt && <Text className="text-sm text-slate-500">Sent from this phone {when(item.syncedAt)}</Text>}
          {item.location && (
            <Text className="text-sm text-slate-500">
              Location {item.location.lat.toFixed(5)}, {item.location.lng.toFixed(5)}
              {item.location.accuracy_m != null ? ` (±${Math.round(item.location.accuracy_m)} m)` : ''}
            </Text>
          )}
          {item.trackId && <Text className="text-sm text-slate-500">Written on a recorded trip</Text>}
          {item.activityEndedAt && <Text className="text-sm text-slate-500">Activity ended {when(item.activityEndedAt)}</Text>}
          {shiftName && <Text className="text-sm text-slate-500">Shift: {shiftName}</Text>}
          {server?.activityEntry && <Text className="text-sm text-slate-500">Recorded during {server.activityEntry.label}</Text>}
          {item.scheduleLink === 'extra' && <Text className="text-sm text-slate-500">An extra reading</Text>}
          {item.calculation && !server?.calculation && <Text className="text-sm text-slate-500">Fuel estimated on this phone: {item.calculation.estimated_l} L (the server keeps its own figure)</Text>}
        </Card>

        {server?.calculation && <CalculationCard calculation={server.calculation} />}
        {server?.day && <DayCard day={server.day} />}

        {(item.stops ?? []).length > 0 && <StopsRead stops={item.stops ?? []} />}

        {item.awaitingHandover && item.serverSession?.pending ? (
          <Banner tone="info">Handed to {item.serverSession.pending.toName}. It moves to them when they accept it; nobody changes it until then.</Banner>
        ) : item.heldByMe === false && item.serverStatus === 'draft' ? (
          <Banner tone="info">This session was handed over. The person carrying it on finishes it.</Banner>
        ) : null}
        <SectionTitle>Answers</SectionTitle>
        {!version ? (
          <Banner tone="info">The template of this entry is not on this phone. Its answers are on the web.</Banner>
        ) : (
          <Card className="gap-3">
            {version.fields.filter((field) => field.type !== 'section').map((field) => {
              const fieldFiles = files.filter((f) => f.field === field.name);
              const shown = field.type === 'file' ? fieldFiles.map((f) => f.name).join(', ') : text(field, item.values[field.name], people);
              return (
                <View key={field.name} className="gap-0.5">
                  <Text className="text-sm font-medium text-slate-500">{field.label}</Text>
                  <Text className="text-base text-slate-900">{shown || '—'}</Text>
                </View>
              );
            })}
          </Card>
        )}
      </ScrollView>
    </View>
  );
}

/** ADR-0032 §5: the trip's stops, read only. */
function StopsRead({ stops }: { stops: Stop[] }) {
  const km = legs(stops, null);
  return (
    <>
      <SectionTitle>Stops ({stops.length})</SectionTitle>
      <Card className="gap-3">
        {stops.map((s, i) => (
          <View key={i} className="gap-0.5">
            <Text className="text-base font-medium text-slate-900">
              {i + 1}. {s.place}
              {s.purpose ? ` · ${s.purpose}` : ''}
            </Text>
            <Text className="text-sm text-slate-500">
              {when(s.arrived_at)}
              {s.departed_at ? ` to ${when(s.departed_at)}` : ''}
              {s.odometer !== null ? ` · ${s.odometer} km` : ''}
              {km[i] !== null && i > 0 ? ` · ${km[i]} km from the previous stop` : ''}
              {s.note ? ` · ${s.note}` : ''}
            </Text>
          </View>
        ))}
      </Card>
    </>
  );
}
