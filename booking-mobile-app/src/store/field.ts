import * as Crypto from 'expo-crypto';
import { create } from 'zustand';

import * as Field from '@/logbook/field-actions';
import type { AssetRow, CountRow, FieldAction } from '@/logbook/field-actions';
import { field, type PhoneBookings } from '@/logbook/transport';
import { uuidv7 } from '@/logbook/uuid';

import { store, useLogbook } from './logbook';

/*
 * My assets, open counts and the field outbox for the screens
 * (ADR-0034 phase 4). The list and the outbox live in the encrypted store
 * (logbook/field-actions.ts); an asset's page, a count and today's rentals
 * are read online when opened.
 */

interface FieldState {
  assets: AssetRow[];
  counts: CountRow[];
  actions: FieldAction[];
  loading: boolean;
  error: string | null;
  /** ADR-0036 phase 5: my requests, bookings and check-outs (and the desk), last fetched; readable offline. */
  bookings: PhoneBookings | null;
  bookingsError: string | null;

  reload(): Promise<void>;
  /** Sends what waits, then fetches my assets and open counts. */
  refresh(): Promise<void>;
  flush(): Promise<void>;
  /** Keeps an action on the phone and sends it when connected. */
  record(action: Pick<FieldAction, 'kind' | 'target' | 'item' | 'body' | 'label'>): Promise<void>;
  dismiss(id: string): Promise<void>;
  /** Sends what waits, then fetches the Bookings screen; offline, the copy last fetched stays. */
  loadBookings(): Promise<void>;
}

const scope = () => useLogbook.getState().scope;
let flushing: Promise<void> | null = null;

export const useField = create<FieldState>((set, get) => ({
  assets: [],
  counts: [],
  actions: [],
  loading: false,
  error: null,
  bookings: null,
  bookingsError: null,

  async reload() {
    const s = scope();
    if (!s) return set({ assets: [], counts: [], actions: [], bookings: null });
    const [mine, actions, bookings] = await Promise.all([Field.cachedMine(store, s), Field.outbox(store, s), Field.cachedBookings<PhoneBookings>(store, s)]);
    if (scope() === s) set({ assets: mine.assets, counts: mine.verifications, actions, bookings });
  },

  async loadBookings() {
    const s = scope();
    if (!s) return;
    set({ loading: true });
    try {
      await get().flush();
      const fresh = await field.bookings();
      await Field.saveBookings(store, s, fresh);
      if (scope() === s) set({ bookings: fresh, bookingsError: null });
    } catch (error) {
      if (scope() === s) set({ bookingsError: error instanceof Error ? error.message : 'Could not load bookings.' });
    } finally {
      set({ loading: false });
      await get().reload();
    }
  },

  async refresh() {
    const s = scope();
    if (!s) return;
    set({ loading: true });
    try {
      await get().flush();
      await Field.refresh(store, field, s);
      if (scope() === s) set({ error: null });
    } catch (error) {
      // Offline: the list last fetched stays readable, and work done is kept to send.
      if (scope() === s) set({ error: error instanceof Error ? error.message : 'Could not load your assets.' });
    } finally {
      set({ loading: false });
      await get().reload();
    }
  },

  flush() {
    flushing ??= (async () => {
      const s = scope();
      if (!s) return;
      if ((await Field.outbox(store, s)).some((a) => a.refused === null)) await Field.flush(store, field, s);
      await get().reload();
    })().finally(() => {
      flushing = null;
    });
    return flushing;
  },

  async record(action) {
    const s = scope();
    if (!s) return;
    await Field.queue(store, s, { ...action, id: uuidv7(Date.now(), (n) => Crypto.getRandomBytes(n)) }, new Date());
    await get().reload();
    void get().flush();
  },

  async dismiss(id) {
    const s = scope();
    if (!s) return;
    await Field.dismiss(store, s, id);
    await get().reload();
  },
}));
