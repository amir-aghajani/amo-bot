import { TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { isSecretState } from '@/components/driver-form/draft'
import { Fact, FactList } from '@/components/fact-list'
import { noLinksAdvice, ProbeResult } from '@/components/servers/probe-result'
import { heldByOwner, LastError, ServerStatus, UntriedNote } from '@/components/servers/server-status'
import { TextLink } from '@/components/text-link'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import type { DriverDescription, DriverValues, Probe, ServerRow } from '@/lib/api-types'
import { useMainShop, useSession } from '@/lib/auth'
import { DELIVERY_LABELS, handsLink } from '@/lib/config-links'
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

/**
 * A server's status card: its connection and last check, whether it can sell — or that a «پنل سفارشی» sells without a
 * full test run —, and its facts in its connector's words — what its customers get («تحویل سرویس») and, on a package
 * panel, the shop's credit there among them.
 */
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
          <ProbeResult probe={probe} driver={driver} delivery={server.delivery} />
        ) : (
          server.last_error && (
            <Callout tone="danger" className="text-footnote">
              <LastError server={server} />
            </Callout>
          )
        )}
        {/* What its owner holds themself is the card's under this one («فروش و توقف سرویس‌ها»): no warning here. */}
        {server.unsellable_reason === null ? (
          <UntriedNote server={server} />
        ) : (
          !heldByOwner(server) && (
            <Callout tone="warning" icon={TriangleAlert} className="text-footnote">
              فعلا چیزی روی این سرور فروخته یا به آن منتقل نمی‌شود: {server.unsellable_reason}
            </Callout>
          )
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
          {/* Configs on a panel that gives none: the reason above says so, and what to do. */}
          <Fact label="تحویل سرویس">{DELIVERY_LABELS[server.delivery]}</Fact>
          {server.panel_balance && (
            <Fact label="اعتبار پنل">
              <PanelBalance balance={server.panel_balance} said={server.unsellable_code === 'blocked'} />
            </Fact>
          )}
          {/* Whether its panel serves links matters while its customers get one: a server delivering configs alone needs none. */}
          {handsLink(server.delivery) && (
            <Fact label="لینک اشتراک">
              <SubscriptionLinks server={server} subscriptionUrl={connection?.subscriptionUrl ?? ''} advice={advice} />
            </Fact>
          )}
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
 * The shop's credit on a package panel as the sync last read it: what is left, in the panel's own words and currency
 * (unknown when the recipe does not read it), whether the panel blocks the account — why, unless the reason the server
 * cannot sell says it already (`said`) —, and when it was read.
 */
function PanelBalance({ balance, said }: { balance: NonNullable<ServerRow['panel_balance']>; said: boolean }) {
  return (
    <span className="grid gap-0.5">
      <span>
        {balance.available === null ? (
          <span className="text-muted-foreground">نامشخص</span>
        ) : (
          <bdi dir="ltr" className="break-all tabular">
            {balance.available}
          </bdi>
        )}
        {balance.blocked && <span className="text-danger"> · مسدود</span>}
      </span>
      {balance.blocked && !said && <span className="text-danger">حساب فروشگاه در پنل مسدود است (صورتحساب پرداخت‌نشده).</span>}
      <span className="text-muted-foreground">خوانده‌شده {timeAgo(balance.read_at)}</span>
    </span>
  )
}

/**
 * Whether its panel serves the links its customers get: the prefix they are made with (or the panel's own), not made —
 * with what to do in the connector's words (`advice`), unless the reason it cannot sell says it already —, or unknown.
 */
function SubscriptionLinks({ server, subscriptionUrl, advice }: { server: ServerRow; subscriptionUrl: string; advice: string | null }) {
  if (server.serves_subscriptions) {
    return subscriptionUrl ? (
      <span className="break-all" dir="ltr">
        {subscriptionUrl}
      </span>
    ) : (
      'از تنظیمات پنل'
    )
  }
  if (server.serves_subscriptions === false) {
    return (
      <span>
        <span className="text-danger">ساخته نمی‌شود</span>
        {advice && server.unsellable_code !== 'no_links' && ` — ${advice}`}
      </span>
    )
  }

  return <span className="text-warning">نامشخص — سرور را بررسی کنید</span>
}

/**
 * The server's services across all shops, active or frozen with it (what its capacity counts), and, of them, the open
 * shop's, linked to the same ones on the subscriptions screen. The link says whose they are when other shops have
 * services there too.
 */
function ActiveServices({ server }: { server: ServerRow }) {
  const shop = useSession().shop
  const mainShop = useMainShop()
  const { active_subscriptions: all, shop_active_subscriptions: here } = server.counts
  const others = all - here
  const list = `/subscriptions?server=${server.id}&status=current`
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
