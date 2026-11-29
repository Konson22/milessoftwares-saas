/*
 * Sessions on the phone (ADR-0037 A10): an event-based entry with a start
 * and no end yet. Pauses, resumes, readings and notes are kept with the
 * entry, offline, each with its own id, and sent with it; the server
 * (logbook-app App\Logbook\Sessions) skips any it already has. A handover
 * is always made online.
 */

export type SessionEventType = 'pause' | 'resume' | 'reading' | 'note';

export type LocalSessionEvent = {
  id: string;
  type: SessionEventType;
  /** ISO time it happened. */
  at: string;
  field?: string;
  value?: string;
  note?: string;
};

/** What the server says about the session (absent before ADR-0037). */
export type ServerSession = {
  state: 'running' | 'paused' | 'waiting' | 'ended';
  startedAt: string;
  endedAt: string | null;
  pausedSeconds: number;
  workedSeconds: number;
  holder: { id: string; name: string };
  pending: { id: string; to: string; toName: string; from: string; fromName: string; note: string | null } | null;
  events: { id: string; type: string; label: string; at: string; by: string; note: string | null; fieldLabel: string | null; value: string | null; to: string | null; answer: string | null }[];
};

export const EVENT_LABELS: Record<SessionEventType, string> = { pause: 'Paused', resume: 'Resumed', reading: 'Reading', note: 'Note' };

const byTime = (events: LocalSessionEvent[]) => [...events].sort((a, b) => a.at.localeCompare(b.at));

/** Paused when the last pause or resume is a pause. */
export function isPaused(events: LocalSessionEvent[]): boolean {
  const last = byTime(events)
    .filter((e) => e.type === 'pause' || e.type === 'resume')
    .pop();
  return last?.type === 'pause';
}

/** Seconds paused up to `until` (an open pause runs until then): the server's rule. */
export function pausedSeconds(events: LocalSessionEvent[], until: Date): number {
  let total = 0;
  let since: number | null = null;
  for (const e of byTime(events)) {
    const t = new Date(e.at).getTime();
    if (e.type === 'pause' && since === null) since = t;
    else if (e.type === 'resume' && since !== null) {
      total += Math.max(0, Math.floor((t - since) / 1000));
      since = null;
    }
  }
  if (since !== null && until.getTime() > since) total += Math.floor((until.getTime() - since) / 1000);
  return total;
}

/** Time worked from the start to the end (or now), pauses left out. */
export function workedSeconds(events: LocalSessionEvent[], startedAt: string, endedAt: string | null, now: Date): number {
  const end = endedAt ? new Date(endedAt) : now;
  const gross = Math.max(0, Math.floor((end.getTime() - new Date(startedAt).getTime()) / 1000));
  return Math.max(0, gross - pausedSeconds(events, end));
}

/**
 * A new event, checked as the server checks it: not before the start, a
 * pause only while running, a resume only while paused, a reading with
 * a value, a note with text. Returns the error to show instead.
 */
export function addEvent(
  events: LocalSessionEvent[],
  event: LocalSessionEvent,
  startedAt: string,
): { events: LocalSessionEvent[] } | { error: string } {
  if (new Date(event.at).getTime() < new Date(startedAt).getTime()) return { error: 'An event cannot come before the session started.' };
  const before = events.filter((e) => e.at <= event.at);
  if (event.type === 'pause' && isPaused(before)) return { error: 'The session is paused already.' };
  if (event.type === 'resume' && !isPaused(before)) return { error: 'The session is not paused.' };
  if (event.type === 'reading' && (!event.field || !event.value || Number.isNaN(Number(event.value.replace(',', '.'))))) return { error: 'Give the reading as a number.' };
  if (event.type === 'note' && !(event.note ?? '').trim()) return { error: 'Write the note.' };
  const clean: LocalSessionEvent = {
    ...event,
    ...(event.value !== undefined ? { value: event.value.replace(',', '.').trim() } : {}),
    ...(event.note !== undefined ? { note: event.note.trim() } : {}),
  };
  return { events: [...events, clean] };
}

/** "2 h 05 min", "45 min". */
export function duration(seconds: number): string {
  const minutes = Math.floor(seconds / 60);
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  return h > 0 ? `${h} h ${String(m).padStart(2, '0')} min` : `${m} min`;
}
