/// <reference types="jest" />
import { bookingPeriod, cachedMine, dismiss, flush, outbox, pendingFor, queue, refresh, scannedCode, type FieldAction, type FieldTransport } from './field-actions';
import { MemoryStore } from './memory-store';
import { TransportError } from './sync';

/*
 * The field outbox against a fake server that behaves like logbook-app's
 * Api\AssetController and Api\RentalController: issues and handovers keyed
 * by the phone's id (a repeat finds the same record), 409 once the state
 * moved on, replies that can be lost after the server acted.
 */

const SCOPE = 'acme|u1';
const T0 = new Date('2026-11-28T08:00:00Z');

function fakeServer() {
  const issues = new Map<string, string>();
  const handedOver = new Set<string>();
  let loseNextReply = false;
  let offline = false;
  const transport: FieldTransport = {
    mine: async () => ({ assets: [{ id: 'a1', code: 'GEN-01', name: 'Generator', label: 'GEN-01 · Generator', type: 'Generator', condition: 'good', operationalStatus: 'available', stage: 'active', location: null, roles: ['custodian'], openIssues: 0 }], verifications: [] }),
    send: async (action: FieldAction) => {
      if (offline) throw new TransportError('offline', 'Network request failed');
      if (action.kind === 'issue') {
        if (!issues.has(action.id)) issues.set(action.id, `EXC-${issues.size + 1}`);
      } else if (action.kind === 'handover') {
        const item = action.item!;
        if (handedOver.has(item) && !issues.has(`h:${action.id}`)) throw new TransportError('http', 'This asset was already handed over.', 409, 'conflict');
        handedOver.add(item);
        issues.set(`h:${action.id}`, item);
      } else if (action.kind === 'maintenance') {
        throw new TransportError('http', 'The given data was invalid.', 422, null, { title: ['Say what needs doing.'] });
      }
      if (loseNextReply) {
        loseNextReply = false;
        throw new TransportError('timeout', 'Logbook took too long to answer.');
      }
      return {};
    },
  };
  return {
    transport,
    issues,
    loseReply: () => (loseNextReply = true),
    setOffline: (v: boolean) => (offline = v),
  };
}

const issue = (id: string) => ({ id, kind: 'issue' as const, target: 'a1', body: { title: 'Leak' }, label: 'Issue on GEN-01' });

test('a lost reply is resent with the same key and makes one issue', async () => {
  const store = new MemoryStore();
  const server = fakeServer();
  await queue(store, SCOPE, issue('k1'), T0);
  server.loseReply();
  const first = await flush(store, server.transport, SCOPE, () => T0, () => 0.5);
  expect(first.sent).toBe(0);
  expect((await outbox(store, SCOPE))[0].nextAttemptAt).not.toBeNull();
  const later = await flush(store, server.transport, SCOPE, () => new Date(T0.getTime() + 3_600_000));
  expect(later.sent).toBe(1);
  expect(server.issues.size).toBe(1);
  expect(await outbox(store, SCOPE)).toHaveLength(0);
});

test('offline keeps everything; a double tap on a handover is queued once', async () => {
  const store = new MemoryStore();
  const server = fakeServer();
  server.setOffline(true);
  const handover = { kind: 'handover' as const, target: 'r1', item: 'i1', body: { condition: 'good' }, label: 'Handover of GEN-01' };
  await queue(store, SCOPE, { ...handover, id: 'h1' }, T0);
  await queue(store, SCOPE, { ...handover, id: 'h2' }, T0);
  expect(await outbox(store, SCOPE)).toHaveLength(1);
  await flush(store, server.transport, SCOPE, () => T0);
  expect((await outbox(store, SCOPE))[0].attempts).toBe(1);
});

test('a conflict or a refused field is kept, marked, until dismissed', async () => {
  const store = new MemoryStore();
  const server = fakeServer();
  const handover = { kind: 'handover' as const, target: 'r1', item: 'i1', body: { condition: 'good' }, label: 'Handover' };
  await queue(store, SCOPE, { ...handover, id: 'h1' }, T0);
  await flush(store, server.transport, SCOPE, () => T0);
  // Someone else's phone handed it over meanwhile.
  await queue(store, SCOPE, { ...handover, id: 'h2' }, T0);
  await queue(store, SCOPE, { id: 'm1', kind: 'maintenance', target: 'a1', body: { title: '' }, label: 'Maintenance on GEN-01' }, T0);
  const result = await flush(store, server.transport, SCOPE, () => T0);
  expect(result.refused).toBe(2);
  const kept = await outbox(store, SCOPE);
  expect(kept.map((a) => a.refused?.message)).toEqual(['This asset was already handed over.', 'Say what needs doing.']);
  expect(kept[0].refused?.code).toBe('conflict');
  // Refused actions are not sent again.
  expect((await flush(store, server.transport, SCOPE, () => T0)).refused).toBe(0);
  await dismiss(store, SCOPE, 'h2');
  expect(await outbox(store, SCOPE)).toHaveLength(1);
});

test('a count item answered twice before sending sends the last answer', async () => {
  const store = new MemoryStore();
  await queue(store, SCOPE, { id: 'c1', kind: 'check', target: 'v1', item: 'x', body: { result: 'missing', note: 'Not here' }, label: 'LAP-01' }, T0);
  await queue(store, SCOPE, { id: 'c2', kind: 'check', target: 'v1', item: 'x', body: { result: 'found' }, label: 'LAP-01' }, T0);
  const kept = await outbox(store, SCOPE);
  expect(kept).toHaveLength(1);
  expect(kept[0].body).toEqual({ result: 'found' });
});

test('my assets are kept to read offline, and a scan is sent as read', async () => {
  const store = new MemoryStore();
  const server = fakeServer();
  await refresh(store, server.transport, SCOPE);
  expect((await cachedMine(store, SCOPE)).assets[0].code).toBe('GEN-01');
  expect(scannedCode('  https://acme.milessoftwares.com/logbook/a/AbC123  ')).toBe('https://acme.milessoftwares.com/logbook/a/AbC123');
  expect(scannedCode('   ')).toBeNull();
});

describe('bookings on the phone (ADR-0036 phase 5)', () => {
  it('reads a booking period as the server does, or says what is wrong', () => {
    expect(bookingPeriod('2026-12-01', '09:00', '17:00')).toEqual({ from: '2026-12-01 09:00', to: '2026-12-01 17:00' });
    expect(bookingPeriod('2026-12-01', '09:00', '08:00', '2026-12-03')).toEqual({ from: '2026-12-01 09:00', to: '2026-12-03 08:00' });
    expect(bookingPeriod('2026-12-01', '17:00', '09:00')).toBe('The return comes after the start.');
    expect(bookingPeriod('1/12/2026', '09:00', '17:00')).toBe('Give the day as YYYY-MM-DD.');
    expect(bookingPeriod('2026-12-01', '9', '17:00')).toBe('Give the times as HH:MM.');
  });

  it('keeps one release of a booking, and shows booking work on its asset', async () => {
    const store = new MemoryStore();
    await queue(store, SCOPE, { id: 'r1', kind: 'release', target: 'alloc1', item: 'asset1', body: { condition: 'good' }, label: 'Release' }, T0);
    const twice = await queue(store, SCOPE, { id: 'r2', kind: 'release', target: 'alloc1', item: 'asset1', body: { condition: 'good' }, label: 'Release' }, T0);
    expect(twice.map((a) => a.id)).toEqual(['r1']);
    expect(pendingFor(twice, 'asset1').map((a) => a.id)).toEqual(['r1']);
    expect(pendingFor(twice, 'alloc1').map((a) => a.id)).toEqual(['r1']);
  });

  it('keeps a refused check-in, with the reason, until dismissed', async () => {
    const store = new MemoryStore();
    await queue(store, SCOPE, { id: 'c1', kind: 'checkin', target: 'co1', item: 'asset1', body: { outcome: 'good' }, label: 'Check-in' }, T0);
    const sent: FieldAction[] = [];
    const refuse: FieldTransport = {
      mine: async () => ({ assets: [], verifications: [] }),
      send: async (a) => {
        sent.push(a);
        throw new TransportError('http', 'The given data was invalid.', 422, null, { closing_reading: ['Give the odometer reading on return.'] });
      },
    };
    expect(await flush(store, refuse, SCOPE, () => T0)).toEqual({ sent: 0, refused: 1, signIn: false });
    const [kept] = await outbox(store, SCOPE);
    expect(kept.refused?.message).toBe('Give the odometer reading on return.');
    // Nothing more is sent until the person dismisses it.
    await flush(store, refuse, SCOPE, () => T0);
    expect(sent).toHaveLength(1);
  });
});
