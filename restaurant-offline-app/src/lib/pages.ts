import { loadPage } from '@/local/read';
import { runAction } from '@/local/write';

/**
 * The restaurant's pages, answered on this device. A screen asks for a path
 * ("floor", "orders/<id>") and gets the same shape it always drew. An action
 * is the form that screen would send, applied to the local database.
 */

export interface AppPage<P = Record<string, any>> {
  component: string;
  props: P & SharedProps;
  url: string;
}

/** What every page carries, so the menu knows what this person may open. */
export interface SharedProps {
  access: { isOwner: boolean; permissions: string[] } | null;
  branch: { id: string; name: string } | null;
  branchPermissions: string[];
  currency: string | null;
}

export interface ActionResult {
  message: string | null;
  /** The page to show next; null: stay, and reload this one. */
  redirect: string | null;
}

export type Method = 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export async function getPage<P>(path: string): Promise<AppPage<P>> {
  return loadPage(path) as Promise<AppPage<P>>;
}

/** An action of the page at `from`, as its form would send it. */
export async function act(method: Method, path: string, data: unknown, _from: string): Promise<ActionResult> {
  return runAction(method, path, data);
}

/** A query string from filters, leaving out empty ones. */
export function withQuery(path: string, query: Record<string, string | number | boolean | null | undefined>): string {
  const params = Object.entries(query)
    .filter(([, value]) => value !== null && value !== undefined && value !== '' && value !== false)
    .map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(value === true ? '1' : String(value))}`);
  return params.length ? `${path}?${params.join('&')}` : path;
}
