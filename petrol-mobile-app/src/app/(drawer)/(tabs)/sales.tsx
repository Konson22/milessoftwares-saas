import { PageView } from '@/components/pages/page-view';
import { useAccess } from '@/hooks/use-page';

/** The Sales tab: the latest sales at this branch; an attendant's own bills. */
export default function SalesTab() {
  const crew = useAccess((s) => s.shared?.crew ?? null);
  const path = crew ? `sales?attendant=${crew.attendantId}` : 'sales';
  return <PageView key={path} path={path} />;
}
