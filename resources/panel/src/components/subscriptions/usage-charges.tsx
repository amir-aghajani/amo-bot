import { Gauge } from 'lucide-react'
import { EmptyState } from '@/components/empty-state'
import { LedgerList } from '@/components/ledger-list'
import { ListView } from '@/components/list-view'
import { api } from '@/lib/api'
import type { UsageChargesResponse } from '@/lib/api-types'
import { idLabel } from '@/lib/direction'
import { formatBytes, formatDate, formatMoney, formatPricePerGb } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { poolCharge } from '@/lib/subscriptions'
import { usePagedList } from '@/lib/use-paged-list'

/**
 * A metered service's charges («پرداخت به ازای مصرف»), newest first, a page at a time: each the traffic it charged for at
 * its price per GB, when, the agent's traffic it drew (an agent's shop) and the month's usage order that gathered it once
 * the month was over — and the Toman it took from the wallet. One of the agent's traffic alone (`poolCharge`) is said as
 * that, its traffic in place of the Toman: the customer paid nothing for it.
 */
export function UsageCharges({ id }: { id: number }) {
  const list = usePagedList({ queryKey: queryKeys.usageCharges(id), read: (query) => api.get<UsageChargesResponse>(`/subscriptions/${id}/usage-charges`, query), list: 'charges' })

  return (
    <ListView
      list={list}
      noun="برداشت‌ها"
      unit="برداشت"
      skeletonRows={2}
      empty={<EmptyState compact framed icon={Gauge} title="هنوز برداشتی نشده است" description="هزینه مصرف این سرویس که از کیف پول برداشته شود اینجا ثبت می‌شود." />}
    >
      <LedgerList
        entries={list.rows.map((charge) =>
          poolCharge(charge)
            ? {
                id: charge.id,
                credit: false,
                title: 'برداشت از حجم نمایندگی',
                detail: `${formatDate(charge.created_at)} · از کیف پول مشتری چیزی برداشته نشد`,
                amount: formatBytes(charge.pool_bytes),
              }
            : {
                id: charge.id,
                credit: false,
                title: (
                  <>
                    مصرف {formatBytes(charge.bytes)}
                    <span className="text-muted-foreground"> · {formatPricePerGb(charge.gb_price)}</span>
                  </>
                ),
                detail: (
                  <>
                    {formatDate(charge.created_at)}
                    {charge.pool_bytes > 0 && ` · از حجم نمایندگی ${formatBytes(charge.pool_bytes)}`}
                    {charge.order_id !== null && <> · سفارش {idLabel(charge.order_id)}</>}
                  </>
                ),
                amount: formatMoney(charge.amount),
              },
        )}
      />
    </ListView>
  )
}
