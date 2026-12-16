import { useAuth } from '@/store/auth';

/** Who a printed bill is from: the restaurant on this device. */
export function useBusiness() {
  const name = useAuth((s) => s.me?.organization.name ?? '');
  return { name, branch: null as string | null, footer: null as string | null };
}
