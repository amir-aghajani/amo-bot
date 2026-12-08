import { RefreshCw } from 'lucide-react'
import { EmptyState } from '@/components/empty-state'
import { Dash, PhoneFacts } from '@/components/list-view'
import type { ServerPage } from '@/components/servers/use-server'
import { StatusDot } from '@/components/status-badge'
import { Switch } from '@/components/switch'
import { Button } from '@/components/ui/button'
import { Card, CardAction, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { InboundPackage, ProbeInbound, ServerInboundRow, ServerRow } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { packageDays, packageDevices, packageTraffic } from '@/lib/packages'
import { cn } from '@/lib/utils'

/** An inbound as the admin knows it — kept or just probed —: its remark, else its tag. */
export const inboundName = (inbound: Pick<ProbeInbound, 'remark' | 'tag'>) => inbound.remark || inbound.tag

/**
 * What a server sells: its inbounds as the panel last listed them, each with its switch for sale — a package panel's
 * packages, each with its terms and price —, or, on a server whose panel has none, that it is sold whole. Judged by
 * what the server's panel can do as its settings shape it (a custom panel's by its recipe), not its connector's card.
 */
export function InboundsCard({ page, server, inbounds }: { page: ServerPage; server: ServerRow; inbounds: ServerInboundRow[] }) {
  // A connector this installation lacks says nothing of its panel (no form): its server keeps the inbounds it has.
  if (server.form !== null && !server.capabilities.inbounds) {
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
  if (server.capabilities.packages === true) return <PackagesCard page={page} inbounds={inbounds} selling={selling} />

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

/** A package's terms and price as its row's cells say them, on a phone under its title. */
function PackageFacts({ terms }: { terms: InboundPackage }) {
  return (
    <>
      <span>{packageTraffic(terms)}</span>
      <span>{packageDays(terms)}</span>
      <span>{packageDevices(terms)}</span>
      {terms.price !== null && <PackagePrice price={terms.price} />}
    </>
  )
}

/** A package's price as the panel writes it, in the panel's own currency: shown, never read as the shop's money. */
function PackagePrice({ price }: { price: string }) {
  return (
    <bdi dir="ltr" className="break-all tabular">
      {price}
    </bdi>
  )
}

/**
 * A package panel's packages as the panel last listed them («پکیج‌ها»): each with its terms — what a plan sold on it
 * must equal — and its price on the panel, and its switch for sale: plans pick among those on sale.
 */
function PackagesCard({ page, inbounds, selling }: { page: ServerPage; inbounds: ServerInboundRow[]; selling: number }) {
  return (
    <Card>
      <CardHeader>
        <CardHeading>
          <CardTitle className="text-heading">پکیج‌ها</CardTitle>
          <CardDescription>
            {inbounds.length === 0
              ? 'هنوز از پنل خوانده نشده است.'
              : `${formatNumber(selling)} از ${formatNumber(inbounds.length)} پکیج برای فروش انتخاب شده است. هر پلن روی این سرور یکی از پکیج‌ها را می‌فروشد و حجم، مدت و تعداد کاربرش باید با همان پکیج یکی باشد.`}
          </CardDescription>
        </CardHeading>
        <CardAction>
          <Button variant="secondary" size="sm" icon={RefreshCw} busy={page.sync.isPending} onClick={() => page.sync.mutate()}>
            به‌روزرسانی از پنل
          </Button>
        </CardAction>
      </CardHeader>
      <CardContent>
        {inbounds.length === 0 ? (
          <EmptyState compact title="پکیجی ثبت نشده است" description="با «به‌روزرسانی از پنل» لیست پکیج‌های پنل را بگیرید و آن‌هایی را که می‌خواهید بفروشید علامت بزنید." />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>پکیج</TableHead>
                <TableHead className="hidden md:table-cell">حجم</TableHead>
                <TableHead className="hidden md:table-cell">مدت</TableHead>
                <TableHead className="hidden md:table-cell">تعداد کاربر</TableHead>
                <TableHead className="hidden md:table-cell">قیمت در پنل</TableHead>
                <TableHead className="text-end">فروش</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {inbounds.map((inbound) => (
                <TableRow key={inbound.id} className={cn(!inbound.enabled && 'text-muted-foreground')}>
                  <TableCell>
                    <div className="flex items-center gap-2.5">
                      <StatusDot tone={inbound.enabled ? 'success' : 'neutral'} />
                      <div className="grid whitespace-normal">
                        <span className="font-medium" dir="auto">
                          {inboundName(inbound)}
                        </span>
                        <span className="text-caption break-all text-faint" dir="ltr">
                          #{inbound.remote_key}
                        </span>
                        {inbound.package && (
                          <PhoneFacts>
                            <PackageFacts terms={inbound.package} />
                          </PhoneFacts>
                        )}
                      </div>
                      <span className="sr-only">{inbound.enabled ? 'در پنل فروخته می‌شود' : 'دیگر در پنل نیست'}</span>
                    </div>
                  </TableCell>
                  <TableCell className="hidden md:table-cell">{inbound.package ? packageTraffic(inbound.package) : <Dash />}</TableCell>
                  <TableCell className="hidden md:table-cell">{inbound.package ? packageDays(inbound.package) : <Dash />}</TableCell>
                  <TableCell className="hidden md:table-cell">{inbound.package ? packageDevices(inbound.package) : <Dash />}</TableCell>
                  <TableCell className="hidden md:table-cell">{inbound.package?.price != null ? <PackagePrice price={inbound.package.price} /> : <Dash />}</TableCell>
                  <TableCell className="text-end">
                    {/* One change at a time — each answer is the whole list —, the switch pressed keeping the focus meanwhile. */}
                    <Switch
                      checked={inbound.is_selectable}
                      disabled={!inbound.enabled}
                      held={page.sell.isPending}
                      onCheckedChange={(selectable) => page.sell.mutate({ inbound, selectable })}
                      aria-label={`فروش پکیج ${inboundName(inbound)}`}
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
