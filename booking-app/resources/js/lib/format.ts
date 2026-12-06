export const WEEKDAYS = [
    { value: 1, short: 'Mon', long: 'Monday' },
    { value: 2, short: 'Tue', long: 'Tuesday' },
    { value: 3, short: 'Wed', long: 'Wednesday' },
    { value: 4, short: 'Thu', long: 'Thursday' },
    { value: 5, short: 'Fri', long: 'Friday' },
    { value: 6, short: 'Sat', long: 'Saturday' },
    { value: 7, short: 'Sun', long: 'Sunday' },
];

export function minutesLabel(minutes: number): string {
    if (minutes < 60) {
        return `${minutes} min`;
    }
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;

    return m ? `${h} h ${m} min` : `${h} h`;
}

/** "09:30" to minutes since midnight. */
export function toMinutes(time: string): number {
    const [h, m] = time.split(':').map(Number);

    return h * 60 + m;
}

export function fromMinutes(total: number): string {
    const h = Math.floor(total / 60);
    const m = total % 60;

    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
}

/** Wall-clock parts of an ISO string with offset, as written by the server. */
export function isoParts(iso: string): { date: string; time: string } {
    return { date: iso.slice(0, 10), time: iso.slice(11, 16) };
}

export function humanAction(action: string): string {
    const words = action.replace('.', ': ').replaceAll('_', ' ');

    return words.charAt(0).toUpperCase() + words.slice(1);
}

export function query(params: Record<string, unknown>): string {
    const search = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
        if (value !== null && value !== undefined && value !== '') {
            search.set(key, String(value));
        }
    }
    const text = search.toString();

    return text ? `?${text}` : '';
}
