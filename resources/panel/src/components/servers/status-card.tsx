import { TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { isSecretState } from '@/components/driver-form/draft'
import { Fact, FactList } from '@/components/fact-list'
import { noLinksAdvice, ProbeResult } from '@/components/servers/probe-result'
import { LastError, ServerStatus } from '@/components/servers/server-status'
import { TextLink } from '@/components/text-link'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import type { DriverDescription, DriverValues, Probe, ServerRow } from '@/lib/api-types'
import { useMainShop, useSession } from '@/lib/auth'
import { formatDate, formatNumber, timeAgo } from '@/lib/format'

/**
 * The connection facts the card shows, read from the server's form by the fields every connector shares (PanelConnection
 * and PanelCredentials on the PHP side): the way in, a kept two-factor secret, the links' prefix, TLS, the timeout, and
 * the SOCKS5 proxy the panel is reached through — its address and username, never its password.
 */
function connectionOf(form: DriverValues) {
  const text = (name: string) => {
    const value = form[name]
    return typeof value === 'string' ? value : ''
  }
  const secret = form.totp_secret
  const proxyHost = text('proxy_host')

  return {
    token: form.auth_mode === 'token',
    username: text('username'),
    totp: isSecretState(secret) && secret.set,
    subscriptionUrl: text('subscription_url'),
    verifyTls: form.verify_tls === true,
    timeout: typeof form.timeout === 'number' ? form.timeout : null,
    proxy:
      form.proxy_enabled === true && proxyHost !== ''
        ? {
            // An IPv6 address in brackets, as its port follows it.
            address: `${proxyHost.includes(':') ? `[${proxyHost}]` : proxyHost}:${typeof form.proxy_port === 'number' ? form.proxy_port : ''}`,
            username: text('proxy_username'),
          }
        : null,
  }
}

/** The connector's own word for its way in, from its `auth_mode` choices («توکن API», «کلید API»); none until its description is read. */
function wayIn(driver: DriverDescription | undefined, mode: string): string | undefined {
  return driver?.fields.find((field) => field.name === 'auth_mode')?.options.find((option) => option.value === mode)?.label
}

/** A server's status card: its connection and last check, whether it can sell, and its facts in its connector's words. */
export function StatusCard({ server, probe, driver }: { server: ServerRow; probe: Probe | null; driver?: DriverDescription }) {
  // None while this installation has not its connector: nothing of its connection to say.
  const connection = server.form && connectionOf(server.form)
  const token = wayIn(driver, 'token')
  const advice = noLinksAdvice(driver)

  return (
    <Card>
      <CardHeader>
        <CardHeading>
          <CardTitle>وضعیت</CardTitle>
          <CardDescription>{server.last_checked_at ? `آخرین بررسی ${timeAgo(server.last_checked_at)} · ${formatDate(server.last_checked_at)}` : 'هنوز بررسی نشده است.'}</CardDescription>
        </CardHeading>
      </CardHeader>
      <CardContent className="grid gap-4">
        <ServerStatus server={server} />
        {/* A fresh check says it all; until then, what the last one left. */}
        {probe ? (
          <ProbeResult probe={probe} driver={driver} />
        ) : (
          server.last_error && (
            <Callout tone="danger" className="text-footnote">
              <LastError server={server} />
            </Callout>
          )
        )}
        {server.unsellable_reason && (
          <Callout tone="warning" icon={TriangleAlert} className="text-footnote">
            فعلا چیزی روی این سرور فروخته یا به آن منتقل نمی‌شود: {server.unsellable_reason}
          </Callout>
        )}
        <FactList className="grid-cols-[minmax(5.5rem,auto)_1fr] gap-x-4 gap-y-2 text-footnote">
          {/* The way in is named by the connector's own label, shown once its description is read. */}
          {connection && (!connection.token || token) && (
            <Fact label="احراز هویت">
              {connection.token ? (
                token
              ) : (
                <>
                  نام کاربری
                  {connection.username && (
                    <>
                      {' ('}
                      <bdi dir="ltr">{connection.username}</bdi>)
                    </>
                  )}
                  {connection.totp ? ' + TOTP' : ''}
                </>
              )}
            </Fact>
          )}
          <Fact label="لینک اشتراک">
            {server.serves_subscriptions ? (
              connection?.subscriptionUrl ? (
                <span className="break-all" dir="ltr">
                  {connection.subscriptionUrl}
                </span>
              ) : (
                'از تنظیمات پنل'
              )
            ) : server.serves_subscriptions === false ? (
              <span>
                <span className="text-danger">ساخته نمی‌شود</span>
                {/* What to do, in the connector's words — said once: not again when the reason above carries it already. */}
                {advice && !server.unsellable_reason?.includes(advice) && ` — ${advice}`}
              </span>
            ) : (
              <span className="text-warning">نامشخص — سرور را بررسی کنید</span>
            )}
          </Fact>
          <Fact label="اشتراک‌های فعال">
            <ActiveServices server={server} />
          </Fact>
          {connection?.proxy && (
            <Fact label="پراکسی SOCKS5">
              <bdi dir="ltr" className="break-all">
                {connection.proxy.address}
              </bdi>
              {connection.proxy.username && (
                <>
                  {' · نام کاربری '}
                  <bdi dir="ltr">{connection.proxy.username}</bdi>
                </>
              )}
            </Fact>
          )}
          {connection && <Fact label="گواهی TLS">{connection.verifyTls ? 'بررسی می‌شود' : 'بررسی نمی‌شود'}</Fact>}
          {connection?.timeout != null && (
            <Fact label="تایم‌اوت">
              <span className="tabular">{formatNumber(connection.timeout)} ثانیه</span>
            </Fact>
          )}
          <Fact label="افزوده‌شده">{formatDate(server.created_at, { dateStyle: 'medium' })}</Fact>
        </FactList>
      </CardContent>
    </Card>
  )
}

/**
 * The server's running services across all shops (what its capacity counts) and, of them, the open shop's, linked to the
 * subscriptions screen. The link says whose they are when other shops have services there too.
 */
function ActiveServices({ server }: { server: ServerRow }) {
  const shop = useSession().shop
  const mainShop = useMainShop()
  const { active_subscriptions: all, shop_active_subscriptions: here } = server.counts
  const others = all - here
  const list = `/subscriptions?server=${server.id}&status=active`
  const capacity = server.capacity != null && <span className="text-muted-foreground"> از {formatNumber(server.capacity)}</span>

  if (others === 0) {
    return (
      <span>
        <TextLink to={list} className="tabular">
          {formatNumber(all)}
        </TextLink>
        {capacity}
      </span>
    )
  }

  const ours = (
    <>
      {formatNumber(here)} در «<bdi>{shop.name}</bdi>»
    </>
  )

  return (
    <span className="grid gap-0.5">
      <span>
        <span className="tabular">{formatNumber(all)}</span>
        {capacity}
      </span>
      <span className="text-muted-foreground">
        {here > 0 ? (
          <TextLink to={list} className="tabular">
            {ours}
          </TextLink>
        ) : (
          <span className="tabular">{ours}</span>
        )}
        {' · '}
        <span className="tabular">
          {formatNumber(others)} در {mainShop ? 'فروشگاه نماینده‌ها' : 'فروشگاه‌های دیگر'}
        </span>
      </span>
    </span>
  )
}
