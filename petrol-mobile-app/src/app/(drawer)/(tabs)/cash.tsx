import { PageView } from '@/components/pages/page-view';
import { useAccess } from '@/hooks/use-page';

/**
 * The cash tab. An attendant sees My cash (their bag, and handing it in);
 * the cashier or manager sees the cash desk, where the attendants' cash is
 * counted and received.
 */
export default function CashTab() {
  const crew = useAccess((s) => s.shared?.crew ?? null);
  return <PageView path={crew ? 'cash/mine' : 'cash/desk'} />;
}
