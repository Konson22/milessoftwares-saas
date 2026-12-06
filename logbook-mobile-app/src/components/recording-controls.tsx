import { Text, View } from 'react-native';

import { when } from '@/components/entries';
import { Choice } from '@/components/entry-form';
import { Button } from '@/components/ui/button';
import { DateTimeField, friendly } from '@/components/ui/date-time';
import { Card, Row } from '@/components/ui/misc';
import type { Estimate } from '@/logbook/activity';
import type { DaySummary, ServerCalculation } from '@/logbook/transport';
import type { KitShift } from '@/logbook/types';
import type { Occurrence } from '@/logbook/work';

/*
 * ADR-0030 on the phone: which expected reading an entry is for, the
 * shift it was recorded in, the end of an activity, and the fuel estimate
 * as a preview. The server works the estimate out again and keeps its own.
 */

const timeOf = (iso: string) => {
  const d = new Date(iso);
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
};

function Label({ children, required }: { children: string; required?: boolean }) {
  return (
    <Text className="text-base font-medium text-slate-800">
      {children}
      {required ? <Text className="text-red-600"> *</Text> : null}
    </Text>
  );
}

/** The expected reading this entry is for, or an extra one. */
export function ReadingPicker({
  choices,
  value,
  extra,
  onChange,
}: {
  choices: Occurrence[];
  value: string | null;
  extra: boolean;
  onChange: (next: { occurrenceId: string | null; extra: boolean }) => void;
}) {
  return (
    <View className="gap-2">
      <Label>Which reading is this?</Label>
      {choices.map((o) => (
        <Choice
          key={o.id}
          round
          label={`${timeOf(o.dueAt)} reading · ${when(o.dueAt)}${o.state === 'missed' ? ' (missed)' : o.state === 'overdue' ? ' (late)' : ''}`}
          selected={!extra && value === o.id}
          onPress={() => onChange({ occurrenceId: o.id, extra: false })}
        />
      ))}
      <Choice round label="An extra reading (not one of the expected ones)" selected={extra} onPress={() => onChange({ occurrenceId: null, extra: true })} />
      {!extra && value === null && <Text className="text-sm text-slate-500">Not chosen: the server matches it to a reading by its time.</Text>}
    </View>
  );
}

export function ShiftPicker({ shifts, value, required, error, onChange }: { shifts: KitShift[]; value: string | null; required: boolean; error?: string; onChange: (id: string | null) => void }) {
  return (
    <View className="gap-2">
      <Label required={required}>Shift</Label>
      {shifts.map((s) => (
        <Choice key={s.id} round label={`${s.name} · ${s.starts}–${s.ends}`} selected={value === s.id} onPress={() => onChange(value === s.id && !required ? null : s.id)} />
      ))}
      {error ? <Text className="text-sm text-red-700">{error}</Text> : null}
    </View>
  );
}

/** When the activity ended; empty while it is still going on. */
export function ActivityEnd({ started, value, error, onChange }: { started: string; value: string; error?: string; onChange: (text: string) => void }) {
  const begun = friendly(started, 'datetime');
  return (
    <View className="gap-1.5">
      <Label required>When did it end?</Label>
      {value.trim() === '' ? (
        <>
          <Text className="text-sm text-slate-500">{`Started ${begun || started}. Still going on? Go back: it stays on the phone as a draft.`}</Text>
          <Button title="It ended now" icon="stop-circle-outline" size="lg" onPress={() => onChange(nowText())} />
          <DateTimeField mode="datetime" value="" placeholder="Or choose when it ended" nowLabel="" onChange={onChange} />
        </>
      ) : (
        <>
          <Text className="text-sm text-slate-500">{`Started ${begun || started}.`}</Text>
          <DateTimeField mode="datetime" value={value} nowLabel="Now" onChange={onChange} />
        </>
      )}
      {error ? <Text className="text-sm text-red-700">{error}</Text> : null}
    </View>
  );
}

export function nowText(d = new Date()): string {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

const litres = (n: number) => `${n.toLocaleString()} L`;

/** The fuel estimate as typed: a preview, worked out again by the server. */
export function EstimateCard({ estimate }: { estimate: Estimate | null }) {
  if (!estimate) return null;
  const { resource, quantity, unit, rate, mismatch, estimated, actual, refill, difference, endBelowStart, belowLast } = estimate;
  return (
    <Card className="gap-1">
      <Text className="text-base font-semibold text-slate-900">Fuel estimate</Text>
      {resource && <Text className="text-sm text-slate-500">{`${resource.code} · ${resource.name}`}</Text>}
      {endBelowStart && <Text className="text-sm text-red-700">The end reading is below the start.</Text>}
      {belowLast !== null && <Text className="text-sm text-amber-800">{`The start is below the last end reading on record (${belowLast}). The server refuses it unless a meter change was recorded.`}</Text>}
      <Row label={unit === 'km' ? 'Distance' : 'Hours'} value={quantity === null ? '—' : `${quantity} ${unit}`} />
      <Row
        label="Rate"
        value={rate === null ? 'No rate for this resource' : mismatch ? `${rate.value} ${rate.unit} (another measure)` : `${rate.value} ${rate.unit}`}
      />
      <Row label="Estimated" value={estimated === null ? '—' : litres(estimated)} strong />
      {actual !== null && <Row label="Measured" value={litres(actual)} />}
      {difference !== null && <Row label="Difference" value={`${difference > 0 ? '+' : ''}${difference.toLocaleString()} L`} />}
      {refill !== null && <Row label="Refilled (not the fuel used)" value={litres(refill)} />}
      <Text className="text-xs text-slate-500">
        A preview from the rates on this phone. The figure kept is worked out by the server when the entry is sent. A difference is a prompt to look, not a finding.
      </Text>
    </Card>
  );
}

const FLAG_TEXT: Record<string, string> = {
  no_rate: 'No fuel rate was set for this resource at that time, so nothing was estimated.',
  rate_method_mismatch: "The resource's rate is set for another measure, so nothing was estimated.",
  rate_changed: 'The phone estimated with a different rate than the one in force; the figure here uses the rate in force.',
  overlap: 'These meter readings overlap another recorded activity on the same resource. Check that the distance or hours are not counted twice.',
};

/**
 * The fuel calculation the server kept at submission (ADR-0030 §4.7), as
 * the web entry page shows it. A difference is not a finding.
 */
/** Brief §45 D: the asset's day as it stood when the daily report was sent. */
export function DayCard({ day: d }: { day: DaySummary }) {
  const n = (v: number | null, unit: string) => (v === null ? '—' : `${v} ${unit}`);
  return (
    <Card className="gap-1">
      <Text className="text-base font-semibold text-slate-900">{`The asset's day, ${d.date}`}</Text>
      <Text className="text-sm text-slate-500">Read from the trips and fuel already recorded when the report was sent.</Text>
      <Row label="Trips" value={String(d.trips)} />
      <Row label="Distance" value={n(d.km, 'km')} strong />
      {d.odometer_start !== null && <Row label="Odometer" value={`${d.odometer_start} → ${d.odometer_end ?? '…'}`} />}
      {d.hours !== null && <Row label="Running time" value={n(d.hours, 'h')} />}
      <Row label="Fuel added" value={n(d.refill_l, 'L')} />
      <Row label="Fuel estimated" value={n(d.estimated_l, 'L')} />
      {d.records.map((r) => (
        <Text key={r.id} className="text-sm text-slate-600">
          {`${r.reference ?? 'Draft'} · ${r.sheet}${r.quantity !== null ? ` · ${r.quantity} ${r.unit ?? ''}` : ''}`}
        </Text>
      ))}
      {d.open_issues.map((i) => (
        <Text key={i.id} className={`mt-1 rounded-lg px-3 py-2 text-sm ${i.restricts ? 'bg-red-50 text-red-900' : 'bg-amber-50 text-amber-900'}`}>
          {`${i.reference} ${i.title} · ${i.severity}${i.restricts ? ' · restricts use' : ''}`}
        </Text>
      ))}
    </Card>
  );
}

export function CalculationCard({ calculation: c }: { calculation: ServerCalculation }) {
  const l = (n: number | null) => (n === null ? '—' : litres(n));
  const reading = c.measure === 'odometer' ? 'Odometer' : c.measure === 'hour_meter' ? 'Hour meter' : null;
  return (
    <Card className="gap-1">
      <Text className="text-base font-semibold text-slate-900">Fuel estimate</Text>
      <Text className="text-sm text-slate-500">{`Worked out when recorded, ${when(c.calculated_at)}, and kept as it was.`}</Text>
      {c.resource && <Row label="Resource" value={c.resource} />}
      {reading && <Row label={reading} value={`${c.inputs.start ?? '—'} → ${c.inputs.end ?? '—'}`} />}
      <Row label={c.unit === 'km' ? 'Distance' : 'Running time'} value={`${c.quantity} ${c.unit}${c.gps_km !== null ? ` (route ${c.gps_km} km)` : ''}`} />
      <Row label="Rate used" value={c.rate ? `${c.rate.value} ${c.rate.unit}, ${c.rate.fuel_type}` : 'None'} />
      <Row label="Estimated" value={l(c.estimated_l)} strong />
      <Row label="Measured" value={c.actual_l === null ? 'Not recorded' : l(c.actual_l)} />
      {c.variance_l !== null && (
        <Row
          label="Difference"
          value={`${c.variance_l > 0 ? '+' : ''}${c.variance_l} L${c.variance_pct !== null ? ` (${c.variance_pct > 0 ? '+' : ''}${c.variance_pct}%)` : ''}`}
        />
      )}
      {c.refill_l !== null && <Row label="Refilled (not the fuel used)" value={l(c.refill_l)} />}
      {c.phone?.estimated_l != null && <Row label="Phone's estimate" value={l(c.phone.estimated_l)} />}
      {c.flags.map((f) => (
        <Text key={f} className="mt-1 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
          {FLAG_TEXT[f] ?? f}
          {f === 'overlap' && c.overlaps.length > 0 ? ` ${c.overlaps.map((o) => o.reference ?? 'a draft').join(', ')}.` : ''}
        </Text>
      ))}
      <Text className="text-xs text-slate-500">
        {"The estimate comes from the resource's rate. A difference can have many causes (load, roads, idling, a meter or rate that needs checking) and is not a finding by itself."}
      </Text>
    </Card>
  );
}
