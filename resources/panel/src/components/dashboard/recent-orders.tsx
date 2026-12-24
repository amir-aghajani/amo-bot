import { ShoppingCart } from 'lucide-react'
import { Link } from 'react-router'
import { EmptyState } from '@/components/empty-state'
import { Dash, PhoneFacts } from '@/components/list-view'
import { StatusBadge } from '@/components/status-badge'
import { searchLink, TextLink } from '@/components/text-link'
import { Card } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { UserLabel, userPage } from '@/components/user-identity'
import type { RecentOrder } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatMoney, timeAgo } from '@/lib/format'
import { ORDER_STATUS, ORDER_TYPE } from '@/lib/statuses'

/** What an order was on: its plan — a service's extra traffic, time or devices said before its service's plan —, else what it was for. */
function onWhat(order: RecentOrder): string {
  if (order.plan === null) return ORDER_TYPE[order.type]
  const plan = isolate(order.plan)
  return order.type.startsWith('extra_') ? `${ORDER_TYPE[order.type]} · ${plan}` : plan
}

/** The latest orders on the overview, linked to the orders screen and their customers; «—» when they could not be read. */
export function RecentOrders({ orders, loading }: { orders: RecentOrder[] | undefined; loading?: boolean }) {
  return (
    <section aria-labelledby="recent-orders" className="grid gap-3">
      <div className="flex items-center justify-between gap-3 px-1">
        <h2 id="recent-orders" className="text-heading font-semibold">
          آخرین سفارش‌ها
        </h2>
        <TextLink to="/orders" inline className="text-footnote whitespace-nowrap">
          مشاهده همه
        </TextLink>
      </div>
      <Card className="px-4 py-1.5">
        {loading ? (
          <div className="grid gap-1.5 py-2.5" aria-busy="true" aria-label="در حال بارگذاری آخرین سفارش‌ها">
            {Array.from({ length: 5 }).map((_, i) => (
              <Skeleton key={i} className="h-9 w-full" />
            ))}
          </div>
        ) : !orders ? (
          <div className="grid place-items-center py-6">
            <Dash />
          </div>
        ) : orders.length === 0 ? (
          <EmptyState compact icon={ShoppingCart} title="هنوز سفارشی ثبت نشده است" description="اولین سفارش، از ربات یا وب‌سایت، اینجا نمایش داده می‌شود." />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>سفارش</TableHead>
                <TableHead className="hidden md:table-cell">مشتری</TableHead>
                {/* From `xl`: a tablet's card beside the rail, and a laptop's beside the sidebar, have no room for it. */}
                <TableHead className="hidden xl:table-cell">پلن</TableHead>
                <TableHead className="hidden md:table-cell">وضعیت</TableHead>
                <TableHead className="text-end">مبلغ</TableHead>
                <TableHead className="hidden text-end sm:table-cell">زمان</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {orders.map((order) => (
                <TableRow key={order.id}>
                  <TableCell className="tabular">
                    <TextLink to={searchLink('/orders', order.id)}>
                      <span dir="ltr">#{order.id}</span>
                    </TextLink>
                    <PhoneFacts>
                      <StatusBadge status={ORDER_STATUS[order.status]} />
                      <UserLabel user={order.user} />
                    </PhoneFacts>
                  </TableCell>
                  {/* Cut short inside the cell: a table cell's own max-width does not hold its column. */}
                  <TableCell className="hidden font-medium md:table-cell">
                    <Link to={userPage(order.user.id)} className="block max-w-44 truncate rounded-sm underline-offset-4 outline-none hover:underline focus-visible:focus-ring">
                      <UserLabel user={order.user} />
                    </Link>
                  </TableCell>
                  <TableCell className="hidden text-muted-foreground xl:table-cell">
                    <span className="block max-w-48 truncate">{onWhat(order)}</span>
                  </TableCell>
                  <TableCell className="hidden md:table-cell">
                    <StatusBadge status={ORDER_STATUS[order.status]} />
                  </TableCell>
                  <TableCell className="text-end tabular">{formatMoney(order.amount)}</TableCell>
                  <TableCell className="hidden text-end text-muted-foreground sm:table-cell">{timeAgo(order.created_at)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>
    </section>
  )
}
