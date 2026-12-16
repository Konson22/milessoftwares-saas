/** Who is signed in on this device. The database reads it; sign-in writes it. */
export type Role = 'global_admin' | 'cashier';

export interface SessionUser {
  id: string;
  name: string;
  username: string;
  role: Role;
}

export const ROLE_LABEL: Record<Role, string> = {
  global_admin: 'Global admin',
  cashier: 'Cashier',
};

let current: SessionUser | null = null;

export function setSession(user: SessionUser | null) {
  current = user;
}

export function session(): SessionUser {
  if (!current) throw new Error('Sign in again.');
  return current;
}

export function currentSession() {
  return current;
}
