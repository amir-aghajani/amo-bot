import { useQuery } from '@tanstack/react-query'
import { ADMIN_NAV } from '@/apps/admin/nav'
import { PhpBanner } from '@/apps/admin/php-banner'
import { ShopSwitcher } from '@/apps/admin/shop-switcher'
import { agencySummaryQuery } from '@/components/agency/queries'
import type { PanelShell } from '@/components/shell/shell-context'
import { CountBadge, StatusDot } from '@/components/status-badge'

/** What the agency's pending requests are, for assistive tech. */
const PENDING = 'در انتظار'

/** The agency requests nobody has decided, beside «درخواست‌ها» — read with the agents page's own query, on that column only. */
function PendingRequests({ area, section, dot = false }: { area: string; section: string; dot?: boolean }) {
  const shown = area === 'agents' && section === 'requests'
  const { data } = useQuery({ ...agencySummaryQuery, enabled: shown })
  const pending = shown ? (data?.summary.pending ?? 0) : 0
  if (pending === 0) return null
  if (!dot) return <CountBadge count={pending} tone="warning" label={PENDING} />

  return (
    <>
      <StatusDot tone="warning" />
      <span className="sr-only"> ({PENDING})</span>
    </>
  )
}

/**
 * The owner's panel in the shared shell: their navigation, the shop picker under the brand, the agency's pending
 * requests beside their section, and over every page the strip of a host whose PHP has security holes open.
 */
export const ADMIN_SHELL: PanelShell = {
  nav: ADMIN_NAV,
  role: 'مالک فروشگاه',
  picker: ShopSwitcher,
  sectionBadge: PendingRequests,
  banner: PhpBanner,
}
