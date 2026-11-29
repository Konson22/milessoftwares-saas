import { Ionicons } from '@expo/vector-icons';
import * as Location from 'expo-location';
import { useState } from 'react';
import { Image, Pressable, Text, TextInput, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { DateTimeField } from '@/components/ui/date-time';
import { Sheet } from '@/components/ui/sheet';
import { matchesType } from '@/logbook/assets';
import { chooseDocument, choosePhoto, takePhoto } from '@/logbook/capture';
import { rowId } from '@/logbook/fields';
import { calculate, evaluate, type LogicField } from '@/logbook/form-logic';
import type { FieldDef, KitResource, LocalFile, ServerFile, Values } from '@/logbook/types';
import { colors, webNoOutline } from '@/lib/theme';

/*
 * Draws a template version's fields, in order, and collects the answers.
 * Checking is done on finishing (logbook/fields.ts, the server's rules);
 * this only renders, and shows the errors it is given.
 */

type Props = {
  fields: FieldDef[];
  values: Values;
  errors: Record<string, string>;
  members: { id: string; name: string }[];
  /** Active resources, for resource fields. */
  resources?: KitResource[];
  /** ADR-0031: the assets a resource field offers on this sheet; defaults to its category. */
  offeredFor?: (field: FieldDef) => KitResource[];
  files: LocalFile[];
  serverFiles: ServerFile[];
  removedFiles: string[];
  fileMaxKb: number;
  filesPerField: number;
  onChange: (name: string, value: unknown) => void;
  onAddFile: (file: LocalFile) => void;
  onRemoveFile: (file: { uri: string } | { id: string }) => void;
  onError: (message: string) => void;
  /** Where this form's errors are keyed: "" for the entry, "table.2." for a row. */
  prefix?: string;
};

export function EntryForm(props: Props) {
  const { fields, values, errors, prefix = '' } = props;
  // ADR-0037: the server's rules, sections and calculations, as the form is filled.
  const logic = evaluate(fields as LogicField[], values);
  return (
    <View className="gap-5">
      {fields
        .filter((field) => logic.visible[field.name] !== false)
        .map((field) =>
          field.type === 'section' ? (
            <View key={field.name} className="gap-0.5 border-b border-slate-200 pb-1 pt-2">
              <Text className="text-lg font-semibold text-slate-900">{field.label}</Text>
              {field.help ? <Text className="text-sm text-slate-500">{field.help}</Text> : null}
            </View>
          ) : (
            <View key={field.name} className="gap-1.5">
              <Text className="text-base font-medium text-slate-800">
                {field.label}
                {logic.required[field.name] ? <Text className="text-red-600"> *</Text> : null}
              </Text>
              {field.help ? <Text className="text-sm text-slate-500">{field.help}</Text> : null}
              {field.type === 'calculated' ? (
                <View className="min-h-12 flex-row items-center gap-2 rounded-md border border-slate-200 bg-slate-100 px-3">
                  <Text className="text-base font-medium text-slate-900">
                    {logic.values[field.name] !== undefined && logic.values[field.name] !== null
                      ? `${String(logic.values[field.name] as string)}${field.unit ? ` ${field.unit}` : ''}`
                      : (logic.errors[field.name] ?? 'Fill in the fields it uses')}
                  </Text>
                </View>
              ) : field.type === 'table' ? (
                <TableAnswer field={field} {...props} prefix={`${prefix}${field.name}.`} />
              ) : (
                <Answer field={field} value={values[field.name]} {...props} />
              )}
              {(logic.warnings[field.name] ?? []).map((w) => (
                <Text key={w} className="text-sm font-medium text-amber-800">
                  {w}
                </Text>
              ))}
              {errors[`${prefix}${field.name}`] ? (
                <Text accessibilityRole="alert" className="text-sm text-red-700">
                  {errors[`${prefix}${field.name}`]}
                </Text>
              ) : null}
            </View>
          ),
        )}
    </View>
  );
}

type Row = Values & { id: string };

/** Repeating rows (ADR-0037 A6): each keeps its id; number columns are totalled. */
function TableAnswer(props: Props & { field: FieldDef; prefix: string }) {
  const { field, values, onChange, errors, prefix } = props;
  const rows: Row[] = Array.isArray(values[field.name]) ? (values[field.name] as Row[]) : [];
  const columns = field.columns ?? [];
  const max = field.max_rows ?? 50;
  const put = (next: Row[]) => onChange(field.name, next.length > 0 ? next : undefined);
  const computed = (evaluate([field as LogicField], { [field.name]: rows }).values[field.name] as Row[] | undefined) ?? [];
  const totals = columns
    .filter((c) => ['integer', 'decimal', 'rating', 'calculated'].includes(c.type))
    .map((c) => {
      const at = (op: string) => calculate({ op, column: { table: 't', column: c.name }, decimals: 2 }, { t: computed })[0];
      return { c, total: c.summable === false ? null : at('sum'), average: at('average') };
    })
    .filter((t) => t.total !== null || t.average !== null);

  return (
    <View className="gap-3">
      {rows.length === 0 ? <Text className="text-sm text-slate-500">No rows yet.</Text> : null}
      {rows.map((row, i) => (
        <View key={row.id} className="gap-3 rounded-md border border-slate-300 bg-white p-3">
          <View className="flex-row items-center justify-between">
            <Text className="text-base font-semibold text-slate-800">Row {i + 1}</Text>
            <Pressable accessibilityRole="button" accessibilityLabel={`Remove row ${i + 1}`} onPress={() => put(rows.filter((_, k) => k !== i))} className="min-h-10 justify-center px-2">
              <Ionicons name="trash-outline" size={20} color={colors.faint} />
            </Pressable>
          </View>
          <EntryForm
            {...props}
            fields={columns}
            values={row}
            errors={errors}
            prefix={`${prefix}${i}.`}
            onChange={(name, v) =>
              put(
                rows.map((r, k) => {
                  if (k !== i) return r;
                  const next = { ...r };
                  if (v === undefined) delete next[name];
                  else next[name] = v;
                  return next;
                }),
              )
            }
          />
        </View>
      ))}
      <Button title="Add a row" icon="add" variant="secondary" disabled={rows.length >= max} onPress={() => put([...rows, { id: rowId() }])} />
      <Text className="text-sm text-slate-500">
        {rows.length} of at most {max}
        {(field.min_rows ?? 0) > 0 ? `, at least ${field.min_rows}` : ''}
      </Text>
      {rows.length > 0 &&
        totals.map((t) => (
          <Text key={t.c.name} className="text-sm text-slate-700">
            {t.c.label}: {[t.total !== null ? `total ${t.total}` : null, t.average !== null ? `average ${t.average}` : null].filter(Boolean).join(' · ')}
            {t.c.unit ? ` ${t.c.unit}` : ''}
          </Text>
        ))}
    </View>
  );
}

/** A GPS point from the phone, with its accuracy; asked only when pressed. */
function LocationAnswer({ value, onChange, onError }: { value: unknown; onChange: (v: unknown) => void; onError: (m: string) => void }) {
  const [busy, setBusy] = useState(false);
  const point = value && typeof value === 'object' ? (value as { lat: number; lng: number; accuracy?: number }) : null;
  const record = async () => {
    setBusy(true);
    try {
      const asked = await Location.requestForegroundPermissionsAsync();
      if (!asked.granted) {
        onError('Allow location access to record where this was done.');
        return;
      }
      const l = await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.High });
      onChange({
        lat: Math.round(l.coords.latitude * 1e6) / 1e6,
        lng: Math.round(l.coords.longitude * 1e6) / 1e6,
        ...(l.coords.accuracy !== null ? { accuracy: Math.round(l.coords.accuracy) } : {}),
      });
    } catch {
      onError('The location could not be found. Try again in the open.');
    } finally {
      setBusy(false);
    }
  };
  return (
    <View className="gap-2">
      {point ? (
        <Text className="text-base text-slate-800">
          {point.lat}, {point.lng}
          {point.accuracy !== undefined ? ` (±${point.accuracy} m)` : ''}
        </Text>
      ) : null}
      <View className="flex-row gap-2">
        <View className="flex-1">
          <Button
            title={busy ? 'Finding your location…' : point ? 'Record again' : 'Record location'}
            icon="location-outline"
            variant="secondary"
            loading={busy}
            disabled={busy}
            onPress={() => void record()}
          />
        </View>
        {point ? (
          <Button title="Clear" variant="ghost" onPress={() => onChange(undefined)} />
        ) : null}
      </View>
    </View>
  );
}

function Answer({ field, value, members, resources = [], offeredFor, files, serverFiles, removedFiles, fileMaxKb, filesPerField, onChange, onAddFile, onRemoveFile, onError }: Props & { field: FieldDef; value: unknown }) {
  const set = (v: unknown) => onChange(field.name, v === '' ? undefined : v);

  switch (field.type) {
    case 'text':
    case 'textarea':
      return <Input value={typeof value === 'string' ? value : ''} multiline={field.type === 'textarea'} placeholder={field.placeholder} onChange={set} />;

    case 'integer':
    case 'decimal': {
      const text = value === undefined || value === null ? '' : String(value as string | number);
      const range = normalRange(field);
      const out = range !== null && outside(field, text);
      return (
        <View className="gap-1">
          <View className="flex-row items-center gap-2">
            <View className="flex-1">
              <Input
                value={text}
                placeholder={field.placeholder}
                keyboard={field.type === 'integer' ? 'number-pad' : 'decimal-pad'}
                onChange={(t) => set(t.replace(',', '.'))}
              />
            </View>
            {field.unit ? <Text className="text-base text-slate-500">{field.unit}</Text> : null}
          </View>
          {range !== null && (
            <Text className={out ? 'text-sm font-medium text-amber-800' : 'text-sm text-slate-500'}>
              {out ? `Outside the normal range (${range}). It will be saved and flagged for the reviewer.` : `Normal range: ${range}.`}
            </Text>
          )}
        </View>
      );
    }

    case 'date':
    case 'time':
    case 'datetime': {
      const kind = field.type;
      return (
        <DateTimeField
          mode={kind}
          value={typeof value === 'string' ? value.replace('T', ' ') : ''}
          placeholder={field.placeholder}
          onChange={(t) => set(kind === 'datetime' ? t.replace(' ', 'T') : t)}
        />
      );
    }

    case 'select_one':
      return (
        <View className="gap-2">
          {(field.choices ?? []).map((c) => (
            <Choice key={c.value} label={c.label} selected={value === c.value} round onPress={() => set(value === c.value ? undefined : c.value)} />
          ))}
        </View>
      );

    case 'yes_no':
      return (
        <View className="flex-row gap-2">
          {[
            { label: 'Yes', v: true },
            { label: 'No', v: false },
          ].map((c) => (
            <View key={c.label} className="flex-1">
              <Choice label={c.label} selected={value === c.v} round onPress={() => set(value === c.v ? undefined : c.v)} />
            </View>
          ))}
        </View>
      );

    case 'select_multiple': {
      const chosen = Array.isArray(value) ? (value as string[]) : [];
      return (
        <View className="gap-2">
          {(field.choices ?? []).map((c) => (
            <Choice
              key={c.value}
              label={c.label}
              selected={chosen.includes(c.value)}
              onPress={() => {
                const next = chosen.includes(c.value) ? chosen.filter((x) => x !== c.value) : [...chosen, c.value];
                set(next.length ? next : undefined);
              }}
            />
          ))}
        </View>
      );
    }

    case 'checklist': {
      const marks = value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, string>) : {};
      return (
        <View className="gap-2">
          {(field.items ?? []).map((item) => (
            <View key={item.value} className="gap-1.5 rounded-md border border-slate-300 bg-white p-3">
              <Text className="text-base text-slate-800">{item.label}</Text>
              <View className="flex-row gap-2">
                {(
                  [
                    ['pass', 'Pass'],
                    ['fail', 'Fail'],
                    ['na', 'N/A'],
                  ] as const
                ).map(([state, label]) => (
                  <View key={state} className="flex-1">
                    <Choice
                      label={label}
                      selected={marks[item.value] === state}
                      round
                      onPress={() => {
                        const next = { ...marks };
                        if (next[item.value] === state) delete next[item.value];
                        else next[item.value] = state;
                        set(Object.keys(next).length ? next : undefined);
                      }}
                    />
                  </View>
                ))}
              </View>
            </View>
          ))}
        </View>
      );
    }

    case 'rating': {
      const scale = field.scale ?? 5;
      return (
        <View className="gap-1">
          <View className="flex-row flex-wrap gap-2">
            {Array.from({ length: scale }, (_, k) => k + 1).map((n) => (
              <Pressable
                key={n}
                accessibilityRole="radio"
                accessibilityState={{ checked: Number(value) === n }}
                onPress={() => set(Number(value) === n ? undefined : n)}
                className={`min-h-12 min-w-12 items-center justify-center rounded-md border ${Number(value) === n ? 'border-brand-600 bg-brand-600' : 'border-slate-300 bg-white'}`}>
                <Text className={`text-base font-semibold ${Number(value) === n ? 'text-white' : 'text-slate-800'}`}>{n}</Text>
              </Pressable>
            ))}
          </View>
          {field.low_label || field.high_label ? (
            <Text className="text-sm text-slate-500">
              1 = {field.low_label ?? 'lowest'} · {scale} = {field.high_label ?? 'highest'}
            </Text>
          ) : null}
        </View>
      );
    }

    case 'signature':
      return (
        <View className="gap-1">
          <Input value={typeof value === 'string' ? value : ''} placeholder="Type your full name to sign" onChange={set} />
          <Text className="text-sm text-slate-500">Your typed name is your signature on this entry.</Text>
        </View>
      );

    case 'location':
      return <LocationAnswer value={value} onChange={set} onError={onError} />;

    case 'reference':
      return (
        <View className="gap-1">
          <Input value={typeof value === 'string' ? value : ''} placeholder="Reference, such as CKO-2026-000012" onChange={(v) => set(v.toUpperCase())} />
          <Text className="text-sm text-slate-500">The server checks it exists when the entry is sent.</Text>
        </View>
      );

    case 'user':
      return <PersonPicker value={typeof value === 'string' ? value : null} members={members} label={field.label} onChange={set} />;
    case 'resource':
      return (
        <PersonPicker
          value={typeof value === 'string' ? value : null}
          members={(offeredFor ? offeredFor(field) : resources.filter((r) => matchesType(r, field.resource_type))).map((r) => ({
            id: r.id,
            name: `${r.code} · ${r.name}${r.location ? ` (${r.location})` : ''}`,
          }))}
          label={field.label}
          onChange={set}
          noun="resource"
        />
      );

    case 'file': {
      const local = files.filter((f) => f.field === field.name);
      const kept = serverFiles.filter((f) => f.field === field.name && !removedFiles.includes(f.id));
      return (
        <FilesControl
          field={field.name}
          local={local}
          server={kept}
          full={local.length + kept.length >= filesPerField}
          maxKb={fileMaxKb}
          onAdd={onAddFile}
          onRemove={onRemoveFile}
          onError={onError}
        />
      );
    }
  }
  return <Text className="text-sm text-slate-500">This field needs a newer version of the app.</Text>;
}

function FilesControl({
  field,
  local,
  server,
  full,
  maxKb,
  onAdd,
  onRemove,
  onError,
}: {
  field: string;
  local: LocalFile[];
  server: ServerFile[];
  full: boolean;
  maxKb: number;
  onAdd: (file: LocalFile) => void;
  onRemove: (file: { uri: string } | { id: string }) => void;
  onError: (message: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  const run = (work: () => Promise<LocalFile | null>) => {
    setBusy(true);
    work()
      .then((file) => file && onAdd(file))
      .catch((e: unknown) => onError(e instanceof Error ? e.message : 'The file could not be added.'))
      .finally(() => setBusy(false));
  };

  return (
    <View className="gap-2">
      {server.map((f) => (
        <FileRow key={f.id} name={f.name} note="Already sent" onRemove={() => onRemove({ id: f.id })} />
      ))}
      {local.map((f) =>
        f.mime.startsWith('image/') ? (
          <View key={f.uri} className="gap-1 rounded-xl border border-slate-200 bg-white p-2">
            <Image source={{ uri: f.uri }} accessibilityLabel={f.name} style={{ width: '100%', aspectRatio: 4 / 3 }} resizeMode="cover" />
            <FileRow name={f.name} note={size(f.size)} onRemove={() => onRemove({ uri: f.uri })} bare />
          </View>
        ) : (
          <FileRow key={f.uri} name={f.name} note={size(f.size)} onRemove={() => onRemove({ uri: f.uri })} />
        ),
      )}
      {full ? (
        <Text className="text-sm text-slate-500">This field has as many files as it takes.</Text>
      ) : (
        <View className="flex-row flex-wrap gap-2">
          <Button title="Take a photo" icon="camera-outline" variant="outline" loading={busy} onPress={() => run(() => takePhoto(field, maxKb))} />
          <Button title="Gallery" icon="image-outline" variant="outline" disabled={busy} onPress={() => run(() => choosePhoto(field, maxKb))} />
          <Button title="Document" icon="document-attach-outline" variant="outline" disabled={busy} onPress={() => run(() => chooseDocument(field, maxKb))} />
        </View>
      )}
    </View>
  );
}

const size = (bytes: number) => (bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

function FileRow({ name, note, onRemove, bare }: { name: string; note: string; onRemove: () => void; bare?: boolean }) {
  return (
    <View className={`flex-row items-center gap-2 ${bare ? '' : 'rounded-xl border border-slate-200 bg-white px-3 py-2'}`}>
      <Ionicons name="attach-outline" size={18} color={colors.muted} />
      <View className="flex-1">
        <Text className="text-sm text-slate-800" numberOfLines={1}>
          {name}
        </Text>
        <Text className="text-xs text-slate-500">{note}</Text>
      </View>
      <Pressable accessibilityRole="button" accessibilityLabel={`Remove ${name}`} hitSlop={8} onPress={onRemove} className="p-1">
        <Ionicons name="trash-outline" size={20} color={colors.dangerDark} />
      </Pressable>
    </View>
  );
}

function PersonPicker({
  value,
  members,
  label,
  onChange,
  noun = 'person',
}: {
  value: string | null;
  members: { id: string; name: string }[];
  label: string;
  onChange: (v: unknown) => void;
  noun?: 'person' | 'resource';
}) {
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState('');
  const chosen = members.find((m) => m.id === value);
  const shown = members.filter((m) => m.name.toLowerCase().includes(q.trim().toLowerCase())).slice(0, 50);

  return (
    <>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={`${label}: ${chosen?.name ?? `choose a ${noun}`}`}
        onPress={() => setOpen(true)}
        className="min-h-12 flex-row items-center gap-3 rounded-xl border border-slate-300 bg-white px-3">
        <Ionicons name={noun === 'person' ? 'person-outline' : 'cube-outline'} size={20} color={colors.muted} />
        <Text className={`flex-1 text-base ${chosen ? 'text-slate-900' : 'text-slate-400'}`}>
          {chosen?.name ?? (value ? (noun === 'person' ? 'Someone not on this phone' : 'No longer offered here: choose another') : `Choose a ${noun}`)}
        </Text>
        {value && (
          <Pressable accessibilityRole="button" accessibilityLabel="Clear" hitSlop={8} onPress={() => onChange(undefined)}>
            <Ionicons name="close-circle" size={20} color={colors.faint} />
          </Pressable>
        )}
      </Pressable>
      <Sheet visible={open} onClose={() => setOpen(false)} title={label}>
        <View className="gap-2">
          <Input value={q} placeholder={noun === 'person' ? 'Search by name' : 'Search by code or name'} onChange={setQ} />
          {shown.map((m) => (
            <Choice
              key={m.id}
              label={m.name}
              selected={m.id === value}
              round
              onPress={() => {
                onChange(m.id);
                setOpen(false);
              }}
            />
          ))}
          {shown.length === 0 && <Text className="py-4 text-center text-sm text-slate-500">{noun === 'person' ? 'Nobody matches.' : 'No resource matches.'}</Text>}
        </View>
      </Sheet>
    </>
  );
}

export function Input({
  value,
  onChange,
  multiline,
  placeholder,
  keyboard,
}: {
  value: string;
  onChange: (text: string) => void;
  multiline?: boolean;
  placeholder?: string;
  keyboard?: 'number-pad' | 'decimal-pad' | 'numbers-and-punctuation';
}) {
  return (
    <TextInput
      value={value}
      onChangeText={onChange}
      multiline={multiline}
      placeholder={placeholder}
      placeholderTextColor={colors.faint}
      keyboardType={keyboard ?? 'default'}
      className={`rounded-md border border-slate-300 bg-white px-3 text-base text-slate-900 ${multiline ? 'min-h-24 py-2' : 'min-h-12'}`}
      style={[webNoOutline, multiline ? { textAlignVertical: 'top' } : null]}
    />
  );
}

/** "2 to 8 °C": a number field's normal range, or null when it has none. */
export function normalRange(field: FieldDef): string | null {
  const unit = field.unit ? ` ${field.unit}` : '';
  const low = bound(field.expected_min);
  const high = bound(field.expected_max);
  if (low !== null && high !== null) return `${low} to ${high}${unit}`;
  if (low !== null) return `at least ${low}${unit}`;
  if (high !== null) return `at most ${high}${unit}`;
  return null;
}

/** Whether a typed reading is outside the field's normal range. */
export function outside(field: FieldDef, text: string): boolean {
  if (text.trim() === '' || Number.isNaN(Number(text))) return false;
  const n = Number(text);
  const low = bound(field.expected_min);
  const high = bound(field.expected_max);
  return (low !== null && n < low) || (high !== null && n > high);
}

function bound(v: string | number | undefined): number | null {
  return v === undefined || v === '' || Number.isNaN(Number(v)) ? null : Number(v);
}

export function Choice({ label, selected, round, onPress }: { label: string; selected: boolean; round?: boolean; onPress: () => void }) {
  return (
    <Pressable
      accessibilityRole={round ? 'radio' : 'checkbox'}
      accessibilityState={{ checked: selected }}
      onPress={onPress}
      className={`min-h-12 flex-row items-center gap-3 rounded-md border px-3 ${selected ? 'border-brand-500 bg-brand-50' : 'border-slate-300 bg-white'}`}>
      <Ionicons name={round ? (selected ? 'radio-button-on' : 'radio-button-off') : selected ? 'checkbox' : 'square-outline'} size={22} color={selected ? colors.brand[600] : colors.faint} />
      <Text className="flex-1 text-base text-slate-800">{label}</Text>
    </Pressable>
  );
}
