import { create } from 'zustand';

import { database } from '@/db/database';
import { hashPassword, verifyPassword } from '@/db/password';
import { setCurrency } from '@/lib/format';
import { secureStorage } from '@/lib/storage';
import { currencyOf, invalid, nameOf, newId, now, one, passwordOf, run, tx, usernameOf } from '@/local/common';
import { setSession, type Role } from '@/local/session';

const USER_KEY = 'miles-restaurant.local-user';

type Status = 'loading' | 'needsSetup' | 'signedOut' | 'ready';

export interface LocalUser {
  id: string;
  name: string;
  username: string;
  role: Role;
}

interface Place {
  name: string;
  currency: string;
  decimals: number;
}

export interface Me {
  user: LocalUser;
  organization: { id: string; name: string; currency: string; decimals: number };
  is_owner: boolean;
}

interface UserRow extends LocalUser {
  active: number;
  password_salt: string;
  password_hash: string;
}

interface AuthState {
  status: Status;
  me: Me | null;
  hydrate(): Promise<void>;
  setup(input: { restaurantName: string; currency: string; name: string; username: string; password: string }): Promise<void>;
  signIn(username: string, password: string): Promise<void>;
  changePassword(current: string, next: string): Promise<void>;
  signOut(): Promise<void>;
}

function toMe(user: LocalUser, place: Place): Me {
  return {
    user,
    organization: { id: 'local', name: place.name, currency: place.currency, decimals: place.decimals },
    is_owner: user.role === 'global_admin',
  };
}

async function enter(set: (partial: Partial<AuthState>) => void, user: LocalUser, place: Place) {
  setSession({ id: user.id, name: user.name, username: user.username, role: user.role });
  setCurrency(place.currency, place.decimals);
  await secureStorage.set(USER_KEY, user.id);
  set({ status: 'ready', me: toMe(user, place) });
}

export const useAuth = create<AuthState>((set, get) => ({
  status: 'loading',
  me: null,

  async hydrate() {
    try {
      const db = await database();
      const place = await one<Place>(db, 'SELECT name, currency, decimals FROM restaurant WHERE id = 1');
      if (!place) {
        setSession(null);
        set({ status: 'needsSetup', me: null });
        return;
      }
      const id = await secureStorage.get(USER_KEY);
      const user = id
        ? await one<UserRow>(db, 'SELECT id, name, username, role, active, password_salt, password_hash FROM users WHERE id = ?', [id])
        : null;
      if (!user || user.active !== 1) {
        await secureStorage.remove(USER_KEY);
        setSession(null);
        set({ status: 'signedOut', me: null });
        return;
      }
      await enter(set, user, place);
    } catch (error) {
      console.warn('Opening failed', error);
      setSession(null);
      set({ status: 'signedOut', me: null });
    }
  },

  async setup(input) {
    const saved = await tx(async (db) => {
      if (await one(db, 'SELECT id FROM restaurant WHERE id = 1')) throw new Error('This device already has a restaurant.');
      const restaurantName = nameOf(input.restaurantName, 'restaurant', 'the restaurant name');
      const { currency, decimals } = currencyOf(input.currency);
      const name = nameOf(input.name);
      const username = usernameOf(input.username);
      const password = passwordOf(input.password);
      const hashed = await hashPassword(password);
      const id = newId();
      await run(db, 'INSERT INTO restaurant (id, name, currency, decimals) VALUES (1, ?, ?, ?)', [restaurantName, currency, decimals]);
      await run(db, 'INSERT INTO users (id, name, username, password_salt, password_hash, role, active, created_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?)', [
        id,
        name,
        username,
        hashed.salt,
        hashed.hash,
        'global_admin',
        now(),
      ]);
      return { user: { id, name, username, role: 'global_admin' as const }, place: { name: restaurantName, currency, decimals } };
    });
    await enter(set, saved.user, saved.place);
  },

  async signIn(username, password) {
    const db = await database();
    const user = await one<UserRow>(db, 'SELECT id, name, username, role, active, password_salt, password_hash FROM users WHERE username = ?', [
      username.trim().toLowerCase(),
    ]);
    const matches = user ? await verifyPassword(password, user.password_salt, user.password_hash) : false;
    if (!user || !matches) throw new Error('That username or password is not right.');
    if (user.active !== 1) throw new Error('This account is turned off. Ask an admin.');
    const place = await one<Place>(db, 'SELECT name, currency, decimals FROM restaurant WHERE id = 1');
    if (!place) throw new Error('Set up the restaurant first.');
    await enter(set, user, place);
  },

  async changePassword(current, next) {
    const me = get().me;
    if (!me) throw new Error('Sign in again.');
    const password = passwordOf(next);
    await tx(async (db) => {
      const user = await one<UserRow>(db, 'SELECT id, name, username, role, active, password_salt, password_hash FROM users WHERE id = ?', [me.user.id]);
      if (!user || !(await verifyPassword(current, user.password_salt, user.password_hash))) invalid({ current: 'That password is not right.' });
      const hashed = await hashPassword(password);
      await run(db, 'UPDATE users SET password_salt = ?, password_hash = ? WHERE id = ?', [hashed.salt, hashed.hash, me.user.id]);
    });
  },

  async signOut() {
    setSession(null);
    await secureStorage.remove(USER_KEY);
    set({ status: 'signedOut', me: null });
  },
}));

export function useUser(): LocalUser | null {
  return useAuth((s) => s.me?.user ?? null);
}
