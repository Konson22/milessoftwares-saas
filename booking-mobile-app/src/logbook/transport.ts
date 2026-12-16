import { ApiError, request } from '@/lib/api/client';

import { KEYED, type AssetRow, type CountRow, type FieldAction, type FieldTransport } from './field-actions';
import type { ServerEntry, Transport } from './sync';
import { TransportError } from './sync';
import type { ServerTrack, TrackTransport } from './tracks';
import type { Kit, LocalFile, StoredVersion } from './types';
import type { Notice, Occurrence, Task, WorkTransport } from './work';

async function call<T>(work: () => Promise<T>): Promise<T> {
  try {
    return await work();
  } catch (error) {
    if (error instanceof ApiError) {
      if (error.timeout) throw new TransportError('timeout', error.message);
      if (error.offline) throw new TransportError('offline', error.message);
      throw new TransportError('http', error.message, error.status, error.code, error.errors);
    }
    throw new TransportError('offline', error instanceof Error ? error.message : 'Network request failed');
  }
}

/** Logbook's phone API (logbook-app routes/api.php). */
export const api: Transport = {
  kit: () => call(() => request<Kit>('GET', 'v1/kit')),
  version: (id) =>
    call(async () => {
      const v = await request<{ id: string; sheetId: string; version: number; fields: StoredVersion['fields']; engine?: number }>('GET', `v1/sheet-versions/${id}`);
      return { id: v.id, sheetId: v.sheetId, version: v.version, fields: v.fields, engine: v.engine ?? 1 };
    }),
  create: (body) => call(() => request<ServerEntry>('POST', 'v1/entries', body)),
  update: (id, body) => call(() => request<ServerEntry>('PUT', `v1/entries/${id}`, body)),
  upload: (id: string, file: LocalFile) =>
    call(() => {
      const form = new FormData();
      form.append('field', file.field);
      // React Native sends the file from its uri.
      form.append('file', { uri: file.uri, name: file.name, type: file.mime } as unknown as Blob);
      return request<{ id: string }>('POST', `v1/entries/${id}/attachments`, undefined, { form, timeoutMs: 120_000 });
    }),
  removeFile: (id) => call(() => request<void>('DELETE', `v1/attachments/${id}`)),
  submit: (id, revision) => call(() => request<ServerEntry>('POST', `v1/entries/${id}/submit`, { revision })),
  changed: (since) => call(() => request<{ serverTime: string; complete: boolean; entries: ServerEntry[] }>('GET', `v1/entries${since ? `?since=${encodeURIComponent(since)}` : ''}`)),
};

/** ADR-0037 A10: handovers, online only. */
export type HandoverRow = { id: string; entryId: string; sheet: string; from: string; note: string | null; at: string | null; startedAt: string | null };

export const sessionApi = {
  receivers: (entryId: string) => call(() => request<{ receivers: { value: string; label: string }[] }>('GET', `v1/entries/${entryId}/receivers`)).then((r) => r.receivers),
  handover: (entryId: string, toUserId: string, note: string) => call(() => request<ServerEntry>('POST', `v1/entries/${entryId}/handover`, { to_user_id: toUserId, note: note || null })),
  waiting: () => call(() => request<{ handovers: HandoverRow[] }>('GET', 'v1/handovers')).then((r) => r.handovers),
  answer: (eventId: string, answer: 'accepted' | 'declined' | 'cancelled') => call(() => request<ServerEntry>('POST', `v1/handovers/${eventId}/answer`, { answer })),
};

/** Routes (ADR-0028): state and point batches, both safe to repeat. */
export const trackApi: TrackTransport = {
  upsert: (body) => call(() => request<ServerTrack>('POST', 'v1/tracks', body)),
  points: (id, body) => call(() => request<{ acknowledged: number; refused: number[]; track: ServerTrack }>('POST', `v1/tracks/${id}/points`, body, { timeoutMs: 60_000 })),
};

/** Reviews, online only: a decision is made on the entry as the server has it now. */
export type ReviewRow = {
  id: string;
  reference: string | null;
  status: string;
  revision: number;
  occurredAt: string | null;
  submittedAt: string | null;
  logbook: string;
  sheet: { id: string; name: string; code: string };
  creator: string;
  summary: string;
};

/** ADR-0030 §4.7: the fuel calculation the server kept at submission. */
export type ServerCalculation = {
  method: 'distance' | 'hours';
  measure: 'odometer' | 'hour_meter' | 'duration';
  resource: string | null;
  inputs: { start: number | null; end: number | null };
  quantity: number;
  unit: 'km' | 'h';
  rate: { value: number; unit: string; fuel_type: string; effective_from: string } | null;
  estimated_l: number | null;
  actual_l: number | null;
  refill_l: number | null;
  variance_l: number | null;
  variance_pct: number | null;
  gps_km: number | null;
  overlaps: { id: string; reference: string | null }[];
  flags: string[];
  phone: { estimated_l: number | null } | null;
  calculated_at: string;
};

export type DaySummary = {
  date: string;
  trips: number;
  km: number | null;
  hours: number | null;
  odometer_start: number | null;
  odometer_end: number | null;
  refill_l: number | null;
  estimated_l: number | null;
  records: { id: string; reference: string | null; sheet: string; quantity: number | null; unit: string | null }[];
  open_issues: { id: string; reference: string; title: string; severity: string; restricts: boolean }[];
};

export type EntryDetail = ServerEntry & {
  creator: string;
  /** ADR-0030, absent from older servers. */
  shift?: string | null;
  activityEntry?: { id: string; label: string } | null;
  calculation?: ServerCalculation | null;
  /** Brief §45 D: the asset's day kept on a daily report, absent from older servers. */
  day?: DaySummary | null;
  canReview: boolean;
  answers: { name: string; label: string; type: string; text: string | null; unit?: string | null; outOfRange?: { direction: 'low' | 'high'; range: string } | null; files: { id: string; name: string; size: number; mime: string | null; removed: boolean }[] }[];
  reviews: { revision: number; decision: 'reviewed' | 'returned'; comment: string | null; reviewer: string; decidedAt: string | null }[];
};

export const reviews = {
  list: () => request<{ entries: ReviewRow[] }>('GET', 'v1/reviews'),
  entry: (id: string) => request<EntryDetail>('GET', `v1/entries/${id}`),
  decide: (id: string, body: { decision: 'reviewed' | 'returned'; comment: string | null; revision: number }) =>
    request<{ id: string; status: string; revision: number }>('POST', `v1/entries/${id}/review`, body),
};

/** Tasks (ADR-0026): listed and worked through the outbox in logbook/work.ts. */
export const work: WorkTransport = {
  tasks: () => call(() => request<{ serverTime: string; tasks: Task[] }>('GET', 'v1/tasks')),
  start: (id) => call(() => request<Task>('POST', `v1/tasks/${id}/start`)),
  complete: (id, body) => call(() => request<Task>('POST', `v1/tasks/${id}/complete`, body)),
};

/** Online only: due inspections, notifications, evidence. */
export const operations = {
  due: () => request<{ serverTime: string; occurrences: Occurrence[]; missed?: Occurrence[] }>('GET', 'v1/due'),
  notifications: () => request<{ unread: number; notifications: Notice[] }>('GET', 'v1/notifications'),
  read: (body: { ids?: string[]; all?: boolean }) => request<{ marked: number }>('POST', 'v1/notifications/read', body),
  evidence: (taskId: string, file: { uri: string; name: string; mime: string }) => {
    const form = new FormData();
    form.append('file', { uri: file.uri, name: file.name, type: file.mime } as unknown as Blob);
    return request<{ id: string }>('POST', `v1/tasks/${taskId}/evidence`, undefined, { form, timeoutMs: 120_000 });
  },
};

/** ADR-0034 phase 4: an asset as the phone opens it (Api\AssetController / AssetPhone::detail). */
export type AssetDetail = Omit<AssetRow, 'roles' | 'openIssues'> & {
  description: string | null;
  operationalNote: string | null;
  custodian: string | null;
  mine: boolean;
  assignedToday: boolean;
  issues: { id: string; reference: string; title: string; severity: string; status: string; restriction: string }[];
  maintenance: { id: string; reference: string; title: string; status: string; dueOn: string | null }[];
  documents: { name: string; type: string | null; expiresOn: string | null; expired: boolean }[];
  rental: { state: string; agreement: string; reference: string; until: string } | null;
  transfer: { id: string; reference: string; status: string; to: string; canReceive: boolean } | null;
  sheets: { id: string; code: string; name: string }[];
  can: { reportIssue: boolean; requestMaintenance: boolean };
  /** ADR-0036 phase 5: the booking to release here, the check-out to confirm or check in. */
  booking?: AssetBooking;
};

/** ADR-0036 phase 5 (Api\BookingController / BookingPhone). */
export type PhoneCheckout = {
  id: string;
  reference: string;
  status: 'pending' | 'out' | 'returned' | 'lost' | 'cancelled';
  statusLabel: string;
  resourceId: string;
  asset: string;
  holder: string;
  mine: boolean;
  releasedAt: string;
  dueAt: string;
  overdue: boolean;
  rental: boolean;
  measure: 'odometer' | 'hour_meter' | null;
  openingReading: string | null;
  openingCondition: string | null;
  accessories: string[];
  needsReturnSheet: boolean;
  can: { confirm: boolean; decline: boolean; receive: boolean };
};

export type PhoneRelease = {
  allocationId: string;
  request: string;
  purpose: string;
  resourceId: string;
  asset: string;
  for: string;
  from: string;
  to: string;
  hints: { accessories: string[]; measure: 'odometer' | 'hour_meter' | null; lastReading: number | null; condition: string | null; needsCheckoutSheet: boolean; needsReturnSheet: boolean };
};

export type AssetBooking = { checkout: PhoneCheckout | null; release: PhoneRelease | null; canRequest: boolean };

export type PhoneRequest = {
  id: string;
  reference: string;
  status: string;
  statusLabel: string;
  purpose: string;
  project: string | null;
  from: string;
  to: string;
  question: string | null;
  note: string | null;
  lines: string[];
  assets: string[];
};

export type PhoneBookings = {
  can: { request: boolean; desk: boolean };
  categories: { value: string; label: string }[];
  requests: PhoneRequest[];
  checkouts: PhoneCheckout[];
  desk: { ready: PhoneRelease[]; out: PhoneCheckout[]; overdue: number } | null;
};

export type BookableAsset = {
  id: string;
  code: string;
  name: string;
  label: string;
  type: string;
  category: string | null;
  location: string | null;
  condition: string | null;
  free: boolean;
  approval: boolean;
  busy: string[];
};

export type CountSession = {
  id: string;
  reference: string;
  title: string;
  status: string;
  results: Record<string, string>;
  items: { id: string; resourceId: string; label: string; expected: boolean; result: string | null; condition: string | null; note: string | null }[];
};

/** ADR-0035 R3: an agreement as the phone gets it (Api\RentalController). */
export type PhoneRental = {
  id: string;
  reference: string;
  direction: 'outbound' | 'inbound';
  status: string;
  party: string;
  startsAt: string;
  endsAt: string;
  overdue: boolean;
  revision: number;
  items: {
    id: string;
    resourceId: string;
    label: string;
    condition: string | null;
    operationalStatus: string;
    measure: 'odometer' | 'hour_meter' | null;
    openingReading: string | null;
    closingReading: string | null;
    handedOverAt: string | null;
    returnedAt: string | null;
    verified: boolean;
    next: 'handover' | 'return' | null;
  }[];
};

const fieldPath = (a: FieldAction): string => {
  switch (a.kind) {
    case 'issue':
      return `v1/assets/${a.target}/issues`;
    case 'maintenance':
      return `v1/assets/${a.target}/maintenance`;
    case 'receive':
      return `v1/transfers/${a.target}/receive`;
    case 'check':
      return `v1/verifications/${a.target}/items/${a.item}`;
    case 'found':
      return `v1/verifications/${a.target}/found`;
    case 'handover':
      return `v1/rentals/${a.target}/items/${a.item}/handover`;
    case 'return':
      return `v1/rentals/${a.target}/items/${a.item}/return`;
    case 'book':
      return 'v1/bookings/requests';
    case 'release':
      return `v1/bookings/allocations/${a.target}/checkout`;
    case 'confirm':
      return `v1/bookings/checkouts/${a.target}/confirm`;
    case 'decline':
      return `v1/bookings/checkouts/${a.target}/decline`;
    case 'checkin':
      return `v1/bookings/checkouts/${a.target}/return`;
  }
};

/** Field work on assets and rentals: the outbox in logbook/field-actions.ts, and the online reads. */
export const field: FieldTransport & {
  asset(id: string): Promise<AssetDetail>;
  scan(code: string): Promise<AssetDetail>;
  count(id: string): Promise<CountSession>;
  rentals(): Promise<{ data: PhoneRental[] }>;
  bookings(): Promise<PhoneBookings>;
  bookable(query: { from: string; to: string; category?: string | null }): Promise<{ assets: BookableAsset[] }>;
} = {
  mine: () => call(() => request<{ assets: AssetRow[]; verifications: CountRow[] }>('GET', 'v1/assets')),
  send: (a) => call(() => request<unknown>('POST', fieldPath(a), KEYED.includes(a.kind) ? { ...a.body, key: a.id } : a.body)),
  asset: (id) => request<AssetDetail>('GET', `v1/assets/${id}`),
  scan: (code) => request<AssetDetail>('GET', `v1/assets/scan?code=${encodeURIComponent(code)}`),
  count: (id) => request<CountSession>('GET', `v1/verifications/${id}`),
  rentals: () => request<{ data: PhoneRental[] }>('GET', 'v1/rentals'),
  bookings: () => request<PhoneBookings>('GET', 'v1/bookings'),
  bookable: ({ from, to, category }) =>
    request<{ assets: BookableAsset[] }>(
      'GET',
      `v1/bookings/assets?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}${category ? `&category=${encodeURIComponent(category)}` : ''}`,
    ),
};
