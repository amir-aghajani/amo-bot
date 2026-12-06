import { RefreshCw } from 'lucide-react'
import { EmptyState } from '@/components/empty-state'
import { Dash, PhoneFacts } from '@/components/list-view'
import type { ServerPage } from '@/components/servers/use-server'
import { StatusDot } from '@/components/status-badge'
import { Switch } from '@/components/switch'
import { Button } from '@/components/ui/button'
import { Card, CardAction, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { DriverDescription, ProbeInbound, ServerInboundRow } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/utils'

/** An inbound as the admin knows it — kept or just probed —: its remark, else its tag. */
export const inboundName = (inbound: Pick<ProbeInbound, 'remark' | 'tag'>) => inbound.remark || inbound.tag

/**
 * What a server sells: its inbounds as the panel last listed them, each with its switch for sale — or, on a connector
 * (`driver`) whose panels have none, that the server is sold whole.
 */
export function InboundsCard({ page, inbounds, driver }: { page: ServerPage; inbounds: ServerInboundRow[]; driver?: DriverDescription }) {
  // Said only once the connector says so: while its description is read, the server is one with inbounds.
  if (driver?.traits.inbounds === false) {
    return (
      <Card>
        <CardHeader>
          <CardHeading>
            <CardTitle className="text-heading">اینباندها</CardTitle>
            <CardDescription>پنل این سرور اینباند ندارد؛ کل سرور فروخته می‌شود و هر سرویس همه پروتکل‌های روشن پنل را می‌گیرد.</CardDescription>
          </CardHeading>
        </CardHeader>
      </Card>
    )
  }

  const selling = inbounds.filter((inbound) => inbound.is_selectable && inbound.enabled).length

  return (
    <Card>
      <CardHeader>
        <CardHeading>
          <CardTitle className="text-heading">اینباندها</CardTitle>
          <CardDescription>{inbounds.length === 0 ? 'هنوز از پنل خوانده نشده است.' : `${formatNumber(selling)} از ${formatNumber(inbounds.length)} اینباند برای فروش انتخاب شده است.`}</CardDescription>
        </CardHeading>
        <CardAction>
          <Button variant="secondary" size="sm" icon={RefreshCw} busy={page.sync.isPending} onClick={() => page.sync.mutate()}>
            به‌روزرسانی از پنل
          </Button>
        </CardAction>
      </CardHeader>
      <CardContent>
        {inbounds.length === 0 ? (
          <EmptyState compact title="اینباندی ثبت نشده است" description="با «به‌روزرسانی از پنل» لیست اینباندها را بگیرید و آن‌هایی را که می‌خواهید بفروشید علامت بزنید." />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>اینباند</TableHead>
                <TableHead className="hidden md:table-cell">پروتکل</TableHead>
                <TableHead className="hidden sm:table-cell">پورت</TableHead>
                <TableHead className="hidden md:table-cell">کلاینت‌ها</TableHead>
                <TableHead className="text-end">فروش</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {inbounds.map((inbound) => (
                <TableRow key={inbound.id} className={cn(!inbound.enabled && 'text-muted-foreground')}>
                  <TableCell>
                    <div className="flex items-center gap-2.5">
                      <StatusDot tone={inbound.enabled ? 'success' : 'neutral'} />
                      <div className="grid">
                        <span className="font-medium" dir="auto">
                          {inboundName(inbound)}
                        </span>
                        {/* A long tag breaks on a phone rather than push the switch out of sight. */}
                        <span className="text-caption text-faint max-md:break-all max-md:whitespace-normal" dir="ltr">
                          #{inbound.remote_key} · {inbound.tag}
                        </span>
                        {inbound.protocol !== null && (
                          <PhoneFacts>
                            <Protocol inbound={inbound} />
                          </PhoneFacts>
                        )}
                      </div>
                      <span className="sr-only">{inbound.enabled ? 'فعال در پنل' : 'غیرفعال در پنل'}</span>
                    </div>
                  </TableCell>
                  <TableCell className="hidden md:table-cell">
                    {/* A PasarGuard group is no one protocol and has no port of its own. */}
                    {inbound.protocol === null ? <Dash /> : <Protocol inbound={inbound} />}
                  </TableCell>
                  <TableCell className="hidden sm:table-cell">
                    {inbound.port === null ? (
                      <Dash />
                    ) : (
                      <bdi dir="ltr" className="text-footnote">
                        {inbound.port}
                      </bdi>
                    )}
                  </TableCell>
                  <TableCell className="hidden tabular md:table-cell">{formatNumber(inbound.client_count)}</TableCell>
                  <TableCell className="text-end">
                    {/* One change at a time — each answer is the whole list —, the switch pressed keeping the focus meanwhile. */}
                    <Switch
                      checked={inbound.is_selectable}
                      disabled={!inbound.enabled}
                      held={page.sell.isPending}
                      onCheckedChange={(selectable) => page.sell.mutate({ inbound, selectable })}
                      aria-label={`فروش روی ${inboundName(inbound)}`}
                    />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </CardContent>
    </Card>
  )
}

/** An inbound's protocol, its transport and its security («vless/tcp+reality»), left to right. */
function Protocol({ inbound }: { inbound: ServerInboundRow }) {
  return (
    <span className="text-footnote" dir="ltr">
      {inbound.protocol}
      {inbound.network && `/${inbound.network}`}
      {inbound.security && inbound.security !== 'none' && <span className="text-muted-foreground">+{inbound.security}</span>}
    </span>
  )
}
