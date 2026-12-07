import { CircleCheck, TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { inboundName } from '@/components/servers/inbounds-card'
import { StatusDot } from '@/components/status-badge'
import type { DriverDescription, PanelStatusInfo, Probe } from '@/lib/api-types'
import { DELIVERY_LABELS, handsConfigs, handsLink, type Delivery } from '@/lib/config-links'
import { formatBytes, formatNumber, formatPercent, formatSpan } from '@/lib/format'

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
 * What a connection test found: a verdict line, the host's vitals, the inbounds on offer — or, on a connector (`driver`)
 * whose panels have none, that the server is sold whole —, and whether subscription links are served, with what to do in
 * the connector's words when they are not. A server whose customers get configs alone (`delivery`, the subscription link
 * when not said) is no less sellable without them — while its panel gives configs: the probe's own word on the server it
 * tested (`capabilities`, where a Hiddify server whose links' start is unknown, or a custom recipe reading none, says
 * no), else its connector's at most. A server delivering configs that gives none is said to be unsellable so.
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
  // Said only once the connector says so, as the inbounds card does: while its description is read, the server is one with inbounds.
  const soldWhole = driver?.traits.inbounds === false
  const advice = noLinksAdvice(driver)
  // Whether the server gives configs: the probe's word, else its connector's; unknown (undefined) while neither is read.
  const givesConfigs = probe.capabilities?.configs ?? (driver === undefined ? undefined : driver.traits.configs === true)

  return (
    // Said as it appears, as a failure is (an alert): the test's verdict is the answer to the button just pressed.
    <Callout tone="success" role="status" className="py-3">
      <div className="grid gap-3">
        <div className="flex items-center gap-2">
          <CircleCheck className="size-4 shrink-0 text-success" aria-hidden />
          <span className="font-medium text-success">اتصال برقرار شد</span>
          <span className="text-footnote text-muted-foreground">
            · {soldWhole ? 'کل سرور فروخته می‌شود' : probe.inbounds ? `${formatNumber(inbounds.length)} اینباند (${formatNumber(enabled)} فعال)` : 'اینباندها خوانده نشدند'}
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
              </li>
            ))}
            {inbounds.length > 6 && <li className="text-muted-foreground">و {formatNumber(inbounds.length - 6)} اینباند دیگر…</li>}
          </ul>
        )}

        {handsConfigs(delivery) && givesConfigs === false ? (
          <p className="text-footnote text-warning">پنل این سرور کانفیگ نمی‌دهد و با «تحویل سرویس» «{DELIVERY_LABELS[delivery]}» قابل فروش نیست.</p>
        ) : !handsLink(delivery) ? (
          <p className="text-footnote text-muted-foreground">مشتری کانفیگ‌های کلاینت را جدا می‌گیرد؛ لینک اشتراک لازم نیست.</p>
        ) : probe.serves_subscriptions ? (
          <p className="text-footnote text-muted-foreground">سرور اشتراک (Subscription) پنل فعال است؛ مشتری {delivery === 'both' ? 'لینک اشتراک و کانفیگ‌ها را' : 'لینک اشتراک'} می‌گیرد.</p>
        ) : probe.subscription_probed ? (
          <p className="text-footnote text-warning">
            لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست.{advice && ` ${advice}`}
            {/* Another way to sell, where the server gives configs: the server form's «تحویل سرویس». */}
            {givesConfigs === true && ' به جای آن می‌توانید «تحویل سرویس» را «کانفیگ» کنید.'}
          </p>
        ) : (
          <p className="text-footnote text-warning">وضعیت سرور اشتراک (Subscription) مشخص نشد؛ سرور را دوباره بررسی کنید.</p>
        )}
      </div>
    </Callout>
  )
}
