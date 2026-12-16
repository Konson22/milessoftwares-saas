/// <reference types="jest" />
import { addEvent, duration, isPaused, pausedSeconds, workedSeconds, type LocalSessionEvent } from './sessions';

const start = '2026-12-02T07:00:00.000Z';
const ev = (id: string, type: LocalSessionEvent['type'], at: string, extra: Partial<LocalSessionEvent> = {}): LocalSessionEvent => ({ id, type, at: `2026-12-02T${at}:00.000Z`, ...extra });

describe('sessions on the phone (the server\'s rules)', () => {
  it('pauses and resumes in order, and leaves paused time out', () => {
    let events: LocalSessionEvent[] = [];
    const add = (e: LocalSessionEvent) => {
      const r = addEvent(events, e, start);
      if ('error' in r) return r.error;
      events = r.events;
      return null;
    };
    expect(add(ev('a', 'resume', '07:10'))).toBe('The session is not paused.');
    expect(add(ev('b', 'pause', '08:00'))).toBeNull();
    expect(add(ev('c', 'pause', '08:05'))).toBe('The session is paused already.');
    expect(isPaused(events)).toBe(true);
    expect(add(ev('d', 'resume', '08:30'))).toBeNull();
    expect(add(ev('e', 'reading', '08:40', { field: 'meter', value: '12,5' }))).toBeNull();
    expect(events[2].value).toBe('12.5');
    expect(add(ev('f', 'note', '08:45', { note: '  ' }))).toBe('Write the note.');
    expect(add(ev('g', 'pause', '06:00'))).toBe('An event cannot come before the session started.');

    expect(pausedSeconds(events, new Date('2026-12-02T10:00:00Z'))).toBe(1800);
    expect(workedSeconds(events, start, '2026-12-02T10:00:00.000Z', new Date())).toBe(9000);
    // An open pause runs until now.
    const open = [...events, ev('h', 'pause', '09:00')];
    expect(pausedSeconds(open, new Date('2026-12-02T09:20:00Z'))).toBe(1800 + 1200);
    expect(duration(9000)).toBe('2 h 30 min');
    expect(duration(2700)).toBe('45 min');
  });
});
