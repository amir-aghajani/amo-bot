import { CircleCheck, TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { inboundName } from '@/components/servers/inbounds-card'
import { StatusDot } from '@/components/status-badge'
import type { DriverDescription, PanelStatusInfo, Probe } from '@/lib/api-types'
import { DELIVERY_LABELS, HANDED_WORDS, handsConfigs, handsCredentials, handsLink, type Delivery } from '@/lib/config-links'
import { formatBytes, formatNumber, formatPercent, formatSpan } from '@/lib/format'
import { packageTerms } from '@/lib/packages'

/**
 * Why a panel on connector `driver` serves no subscription links and what to do, in its connector's words (its
 * description's `no_links`: Capabilities::$noLinks on the PHP side); none from a connector that says nothing, or before
 * its description is read.
 */
export function noLinksAdvice(driver: DriverDescription | undefined): string | null {
  const said = driver?.traits.no_links
  return typeof said === 'string' && said !== '' ? said : null
}

/** The panel's core («هسته»), in a word. */
const CORE_STATES: Record<PanelStatusInfo['core_state'], string> = {
  running: 'در حال اجرا',
  stopped: 'متوقف',
  error: 'خطا',
  unknown: 'نامشخص',
}

function Stat({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <div className="grid gap-0.5 rounded-lg border border-border bg-card px-3 py-2">
      <span className="text-caption text-muted-foreground">{label}</span>
      <span className="text-body font-medium tabular">{value}</span>
      {sub && <span className="text-caption text-muted-foreground">{sub}</span>}
    </div>
  )
}

/**
 * What a connection test found: a verdict line, the host's vitals, the inbounds on offer — a package panel's packages
 * with their terms, or, on a server whose panel has none, that it is sold whole —, and whether subscription links are
 * served, with what to do in the connector's words when they are not. Each judged by the probe's own word on the server
 * it tested (`capabilities`, where a Hiddify server whose links' start is unknown, or a custom recipe reading none, says
 * no), else its connector's (`driver`) at most. A server whose customers get configs or a username and password alone
 * (`delivery`, the subscription link when not said) is no less sellable without links — while its panel gives what it
 * hands over; one delivering what its panel gives not is said to be unsellable so.
 */
export function ProbeResult({ probe, driver, delivery = 'subscription' }: { probe: Probe; driver?: DriverDescription; delivery?: Delivery }) {
  if (!probe.ok) {
    return (
      <Callout tone="danger" icon={TriangleAlert} className="py-3">
        <div className="grid min-w-0 gap-1">
          <span className="font-medium">اتصال برقرار نشد</span>
          <span className="text-footnote text-foreground">{probe.error}</span>
          {probe.error_detail && (
            <code dir="ltr" className="block text-start text-caption leading-relaxed break-all text-muted-foreground">
              {probe.error_detail}
            </code>
          )}
        </div>
      </Callout>
    )
  }

  const status = probe.status
  const inbounds = probe.inbounds ?? []
  const enabled = inbounds.filter((inbound) => inbound.enabled).length
  // Sold whole only once the probe or the connector says so: while neither is read, the server is one with inbounds.
  const soldWhole = (probe.capabilities?.inbounds ?? driver?.traits.inbounds) === false
  const packages = probe.capabilities?.packages === true
  const noun = packages ? 'پکیج' : 'اینباند'
  const advice = noLinksAdvice(driver)
  // Whether the server gives configs, and a username and password: the probe's word (a flag its panel has not is left
  // out, never false), else its connector's; unknown (undefined) while neither is read.
  const givesConfigs = probe.capabilities?.configs ?? (driver === undefined ? undefined : driver.traits.configs === true)
  const givesCredentials = probe.capabilities ? probe.capabilities.credentials === true : driver === undefined ? undefined : driver.traits.credentials === true
  // What else the owner may hand over where links are not made: what the panel gives besides.
  const instead = [givesConfigs === true && `«${DELIVERY_LABELS.configs}»`, givesCredentials === true && `«${DELIVERY_LABELS.credentials}»`].filter((choice) => typeof choice === 'string')

  return (
    // Said as it appears, as a failure is (an alert): the test's verdict is the answer to the button just pressed.
    <Callout tone="success" role="status" className="py-3">
      <div className="grid gap-3">
        <div className="flex items-center gap-2">
          <CircleCheck className="size-4 shrink-0 text-success" aria-hidden />
          <span className="font-medium text-success">اتصال برقرار شد</span>
          <span className="text-footnote text-muted-foreground">
            · {soldWhole ? 'کل سرور فروخته می‌شود' : probe.inbounds ? `${formatNumber(inbounds.length)} ${noun} (${formatNumber(enabled)} فعال)` : `${noun}‌ها خوانده نشدند`}
          </span>
        </div>

        {status && (
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            <Stat label={status.core_name ? `هسته ${status.core_name}` : 'هسته'} value={CORE_STATES[status.core_state]} sub={status.core_version || undefined} />
            {/* A panel that reports no CPU load or no disk (Remnawave) shows a dash, not a zero it never said. */}
            <Stat
              label="CPU"
              value={status.cpu_percent === null ? '—' : formatPercent(Math.round(status.cpu_percent))}
              sub={status.uptime_seconds > 0 ? `روشن از ${formatSpan(status.uptime_seconds)} پیش` : undefined}
            />
            <Stat label="RAM" value={formatBytes(status.memory_used)} sub={status.memory_total > 0 ? `از ${formatBytes(status.memory_total)}` : undefined} />
            <Stat
              label="دیسک"
              value={status.disk_total === 0 && status.disk_used === 0 ? '—' : formatBytes(status.disk_used)}
              sub={status.disk_total > 0 ? `از ${formatBytes(status.disk_total)}` : undefined}
            />
          </div>
        )}

        {inbounds.length > 0 && (
          <ul className="grid gap-1 text-footnote">
            {inbounds.slice(0, 6).map((inbound) => (
              <li key={inbound.remote_key} className="flex items-center gap-2">
                <StatusDot tone={inbound.enabled ? 'success' : 'neutral'} className="size-1.5" />
                {inbound.package ? (
                  // A package's terms in place of a protocol — what a plan sold on it must equal —, under its title on a phone.
                  <span className="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-2">
                    <bdi className="font-medium wrap-anywhere">{inboundName(inbound)}</bdi>
                    <span className="ms-auto text-muted-foreground">{packageTerms(inbound.package)}</span>
                  </span>
                ) : (
                  <>
                    <span className="min-w-0 truncate font-medium" dir="auto" title={inboundName(inbound)}>
                      {inboundName(inbound)}
                    </span>
                    <span className="shrink-0 text-muted-foreground" dir="ltr">
                      {inbound.protocol}
                      {inbound.network && `/${inbound.network}`}
                      {inbound.security && inbound.security !== 'none' && `+${inbound.security}`}
                      {inbound.port !== null && ` :${inbound.port}`}
                    </span>
                    <span className="ms-auto shrink-0 text-muted-foreground tabular">{formatNumber(inbound.client_count)} کلاینت</span>
                  </>
                )}
              </li>
            ))}
            {inbounds.length > 6 && <li className="text-muted-foreground">{`و ${formatNumber(inbounds.length - 6)} ${noun} دیگر…`}</li>}
          </ul>
        )}

        {handsConfigs(delivery) && givesConfigs === false ? (
          <p className="text-footnote text-warning">پنل این سرور کانفیگ نمی‌دهد و با «تحویل سرویس» «{DELIVERY_LABELS[delivery]}» قابل فروش نیست.</p>
        ) : handsCredentials(delivery) && givesCredentials === false ? (
          <p className="text-footnote text-warning">پنل این سرور نام کاربری و رمز مشتری را نمی‌دهد و با «تحویل سرویس» «{DELIVERY_LABELS[delivery]}» قابل فروش نیست.</p>
        ) : !handsLink(delivery) ? (
          <p className="text-footnote text-muted-foreground">{handsConfigs(delivery) ? 'مشتری کانفیگ‌های کلاینت را جدا می‌گیرد' : 'مشتری نام کاربری و رمز را می‌گیرد'}؛ لینک اشتراک لازم نیست.</p>
        ) : probe.serves_subscriptions ? (
          <p className="text-footnote text-muted-foreground">سرور اشتراک (Subscription) پنل فعال است؛ مشتری {HANDED_WORDS[delivery]} را می‌گیرد.</p>
        ) : probe.subscription_probed ? (
          <p className="text-footnote text-warning">
            لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست.{advice && ` ${advice}`}
            {/* Another way to sell, with what the server gives besides: the server form's «تحویل سرویس». */}
            {instead.length > 0 && ` به جای آن می‌توانید «تحویل سرویس» را ${instead.join(' یا ')} کنید.`}
          </p>
        ) : (
          <p className="text-footnote text-warning">وضعیت سرور اشتراک (Subscription) مشخص نشد؛ سرور را دوباره بررسی کنید.</p>
        )}
      </div>
    </Callout>
  )
}
