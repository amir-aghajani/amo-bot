import { Info } from 'lucide-react'
import { Callout } from '@/components/callout'
import { InfoTip } from '@/components/info-tip'
import { StatusDot } from '@/components/status-badge'
import type { ServerRow } from '@/lib/api-types'
import { formatDate } from '@/lib/format'
import { serverStatus } from '@/lib/statuses'

/** A server's connection as a dot and a word; with `details` (in a list) the panel's last failure behind an ⓘ. */
export function ServerStatus({ server, details = false }: { server: ServerRow; details?: boolean }) {
  const status = serverStatus(server)

  return (
    <span className="inline-flex items-center gap-2 text-body">
      <StatusDot tone={status.tone} />
      {status.label}
      {details && server.last_error && (
        <InfoTip small label={`خطای سرور ${server.name}`}>
          <LastError server={server} />
        </InfoTip>
      )}
    </span>
  )
}

/**
 * Why the server's last contact with its panel failed: the diagnosis, and under it — on a line of its own, left to right,
 * as a probe's (ProbeResult) — the panel's or cURL's words, which in one line with the Persian scramble both.
 */
export function LastError({ server }: { server: Pick<ServerRow, 'last_error' | 'last_error_detail'> }) {
  if (server.last_error === null) return null

  return (
    <span className="grid min-w-0 gap-1">
      <span>{server.last_error}</span>
      {server.last_error_detail && (
        <bdi dir="ltr" className="block text-start text-caption leading-relaxed break-all text-muted-foreground">
          {server.last_error_detail}
        </bdi>
      )}
    </span>
  )
}

/** Whether what keeps the server from selling is its owner's own doing: its services frozen, or its new purchases closed (StatesCard). */
export function heldByOwner({ unsellable_code }: Pick<ServerRow, 'unsellable_code'>): boolean {
  return unsellable_code === 'frozen' || unsellable_code === 'sales_closed'
}

/** What the owner holds on the server, in a line — «سرویس‌ها متوقف», «خرید و تمدید بسته», as the bot's servers say it —; null while nothing is. */
function heldNote({ frozen_at, sales_closed_at, renewals_closed_at }: Pick<ServerRow, 'frozen_at' | 'sales_closed_at' | 'renewals_closed_at'>): string | null {
  if (frozen_at !== null) return 'سرویس‌ها متوقف'
  const closed = [sales_closed_at !== null && 'خرید', renewals_closed_at !== null && 'تمدید'].filter((what) => typeof what === 'string')
  return closed.length > 0 ? `${closed.join(' و ')} بسته` : null
}

/**
 * What the owner holds on the server themself (heldNote()), and why nothing can be sold on it now otherwise (switched off,
 * no subscription links for a server handing them, configs on a connector that gives none, full…), as the server words
 * it; wraps in a narrow cell. A «پنل سفارشی» sold without a full test run says so instead — no error.
 */
export function UnsellableNote({ server }: { server: ServerRow }) {
  const held = heldNote(server)

  return (
    <>
      {held !== null && <span className="text-footnote text-info">{held}</span>}
      {server.unsellable_reason === null
        ? server.sold_untried && <span className="text-footnote text-muted-foreground">{SOLD_UNTRIED}</span>
        : !heldByOwner(server) && <span className="max-w-72 text-footnote whitespace-normal text-warning">{server.unsellable_reason}</span>}
    </>
  )
}

/** A «پنل سفارشی» sold without a full test run, by its owner's choice, as the screens name it (CustomWaiver::SOLD). */
const SOLD_UNTRIED = 'بدون آزمایش کامل'

/**
 * Over a server's status, while it sells without a full test run (`sold_untried`): that it does, what that means, and
 * since when — as the bot's server card says it (CustomWaiver::MEANS). No error: the server sells.
 */
export function UntriedNote({ server }: { server: Pick<ServerRow, 'sold_untried'> }) {
  if (!server.sold_untried) return null

  return (
    <Callout tone="info" icon={Info} className="text-footnote leading-relaxed">
      <span className="font-medium">{SOLD_UNTRIED}:</span> این سرور بدون آزمایش کامل فروخته می‌شود؛ اگر دستورها اشتباهی داشته باشند، در اولین خرید یا تمدید یک مشتری معلوم می‌شود. آزمایش کامل موفقی که
      با سرور ذخیره شود جای آن را می‌گیرد. <span className="text-muted-foreground">(از {formatDate(server.sold_untried.at)})</span>
    </Callout>
  )
}
