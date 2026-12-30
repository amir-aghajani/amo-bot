import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Check, Settings2 } from 'lucide-react'
import { toast } from 'sonner'
import { CurrencyModal } from '@/apps/admin/rates/currency-form'
import { isRatesConflict, OFF_WORDS, RATES_MOVE, RATES_TIMEOUT_MS, useRatesAnswer } from '@/apps/admin/rates/rates-api'
import { ConfirmModal } from '@/components/confirm-modal'
import { StatusBadge } from '@/components/status-badge'
import { Switch } from '@/components/switch'
import { Button } from '@/components/ui/button'
import { Card, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { api, ApiError } from '@/lib/api'
import type { RateCurrency, Rates, RatesResponse, RateStatus } from '@/lib/api-types'
import { currencyUnit, formatRate, markupWords } from '@/lib/currencies'
import { messageOf } from '@/lib/failure'
import { formatDate, timeAgo } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import type { Tone } from '@/lib/statuses'

/** A status's tint: fresh is well, a rate held or waiting asks the owner, too old stops sales, none yet is waiting. */
const TONES: Record<RateStatus, Tone> = { off: 'neutral', missing: 'warning', waiting: 'warning', fresh: 'success', held: 'warning', stale: 'danger' }

/** The owner's own number, by its source key. */
const MANUAL = 'manual'

/** The markup a currency's prices take on its rate; none on a manual rate (it is used as it is). */
function markupOf(currency: RateCurrency): string {
  return currency.source === MANUAL || currency.settings.sources.includes(MANUAL) ? '0' : currency.settings.markup
}

/** When a rate dates from: when it was read, or when its source priced it if that is earlier. */
function momentOf(currency: RateCurrency): string | null {
  const times = [currency.fetched_at, currency.source_time].filter((time): time is string => time !== null)
  if (times.length === 0) return null
  return times.reduce((earliest, time) => (new Date(time).getTime() < new Date(earliest).getTime() ? time : earliest))
}

/**
 * «ارزها»: every foreign currency of the catalog, each with its switch, where its rate stands (its status and why), the
 * rate last read and the rate prices are worked out at, the source it came from and how old it is; a rate held past
 * the spike bound, or a first rate waiting, with «پذیرفتن» (asked first); and its settings («تنظیم»).
 */
export function CurrenciesCard({ rates }: { rates: Rates }) {
  const [editing, setEditing] = useState<string | null>(null)
  const [accepting, setAccepting] = useState<RateCurrency | null>(null)
  const [turningOff, setTurningOff] = useState<RateCurrency | null>(null)
  const answered = useRatesAnswer()
  const queryClient = useQueryClient()
  const reread = () => void queryClient.invalidateQueries({ queryKey: queryKeys.rates })

  const toggle = useMutation({
    mutationFn: ({ code, enabled }: { code: string; enabled: boolean }) => api.patch('/rates/settings', { currencies: { [code]: { enabled } } }, { timeoutMs: RATES_TIMEOUT_MS }),
    meta: { invalidates: RATES_MOVE },
    onSuccess: (answer: RatesResponse, { code, enabled }) => {
      answered(answer)
      const name = answer.rates.currencies.find((currency) => currency.code === code)?.name ?? code
      toast.success(enabled ? `${name} روشن شد` : `${name} خاموش شد`)
    },
    // A 409, a reading being at it: said (a toast, by the mutation), and the page read again.
    onError: (failure) => {
      if (isRatesConflict(failure)) reread()
    },
  })

  const accept = useMutation({
    mutationFn: (currency: RateCurrency) => api.post('/rates/accept', { currency: currency.code, rate: currency.held_rate ?? '' }),
    meta: { invalidates: RATES_MOVE, quiet: true },
    onSuccess: (answer: RatesResponse, currency) => {
      answered(answer)
      // The rate applied, as the server took it: a reading since may have put one near the one shown there.
      const applied = answer.rates.currencies.find((row) => row.code === currency.code)
      const markup = applied ? markupOf(applied) : '0'
      toast.success(
        applied?.live_rate
          ? `نرخ ${currency.name} پذیرفته شد: هر واحد ${formatRate(applied.live_rate)} تومان${Number(markup) !== 0 && applied.pricing_rate ? `؛ قیمت‌ها با ${markupWords(markup)} آن، ${formatRate(applied.pricing_rate)} تومان` : ''}`
          : `نرخ ${currency.name} پذیرفته شد`,
      )
      setAccepting(null)
    },
    onError: (failure) => {
      if (!(failure instanceof ApiError)) return
      const conflict = isRatesConflict(failure)
      // What the dialog showed may be gone (another rate, an older one, a currency switched off): the page is read again.
      if (conflict || failure.status === 422) reread()
      if (!conflict) return
      // The rate moved, or a reading is at it: said, and the dialog, which shows what is no longer there, closes.
      toast.error(messageOf(failure))
      setAccepting(null)
    },
  })

  const label = (key: string | null) => (key === null ? null : (rates.sources.find((source) => source.driver.key === key)?.driver.label ?? key))
  const editingCurrency = rates.currencies.find((currency) => currency.code === editing) ?? null

  return (
    <Card>
      <CardHeader className="pb-4">
        <CardHeading>
          <CardTitle className="text-heading">ارزها</CardTitle>
          <CardDescription>
            ارزی که روشن باشد، نرخش خوانده می‌شود: پلن، خرید اضافه و سرویس دلخواه را می‌شود به آن قیمت گذاشت و روش پرداختی که به آن می‌گیرد پیشنهاد می‌شود. تا نرخ ارزی تازه و پذیرفته نباشد، هر چه به
            آن قیمت دارد فروخته نمی‌شود.
          </CardDescription>
        </CardHeading>
      </CardHeader>
      <ul className="grid gap-3 px-4 pb-5">
        {rates.currencies.map((currency) => (
          <li key={currency.code}>
            <CurrencyRow
              currency={currency}
              source={label(currency.source)}
              heldSource={label(currency.held_source)}
              busy={toggle.isPending}
              // Switched off, everything priced in it stops selling: asked first.
              onToggle={(enabled) => (enabled ? toggle.mutate({ code: currency.code, enabled }) : setTurningOff(currency))}
              onEdit={() => setEditing(currency.code)}
              onAccept={() => {
                accept.reset()
                setAccepting(currency)
              }}
            />
          </li>
        ))}
      </ul>

      <CurrencyModal currency={editingCurrency} rates={rates} onClose={() => setEditing(null)} />

      <ConfirmModal
        open={accepting !== null}
        onClose={() => setAccepting(null)}
        title={accepting ? `پذیرفتن نرخ ${accepting.name}` : 'پذیرفتن نرخ'}
        description={accepting?.held_rate ? acceptWords(accepting, accepting.held_rate, label(accepting.held_source)) : undefined}
        confirmLabel="پذیرفتن"
        pending={accept.isPending}
        failure={isRatesConflict(accept.error) ? null : accept.error}
        onConfirm={() => accepting && accept.mutate(accepting)}
      >
        {/* The rate in force beside the one held, both as read — without the markup. */}
        {accepting?.status === 'held' && accepting.live_rate && (
          <p className="text-footnote text-muted-foreground">{`نرخ پذیرفته‌شده فعلی: ${formatRate(accepting.live_rate)} تومان (هر دو نرخ بدون افزایش درصدی). نرخ تازه بیشتر از حد جهش با آن فاصله داشت و نگه داشته شد.`}</p>
        )}
      </ConfirmModal>

      <ConfirmModal
        open={turningOff !== null}
        onClose={() => setTurningOff(null)}
        title={turningOff ? `خاموش کردن ${turningOff.name}` : 'خاموش کردن ارز'}
        description={turningOff ? OFF_WORDS(turningOff.name) : undefined}
        confirmLabel="خاموش کردن"
        destructive
        onConfirm={() => {
          if (turningOff) toggle.mutate({ code: turningOff.code, enabled: false })
          setTurningOff(null)
        }}
      />
    </Card>
  )
}

/**
 * What «پذیرفتن» does, said before it runs: `rate` (as read, without the markup) becomes the currency's rate, and its
 * prices are worked out at it plus the owner's markup; one a reading put near it since is taken instead.
 */
function acceptWords(currency: RateCurrency, rate: string, source: string | null): string {
  const markup = markupOf(currency)
  const prices = Number(markup) === 0 ? 'قیمت‌ها با همین نرخ' : `قیمت‌ها با همین نرخ به‌علاوه افزایش درصدی شما (${markupWords(markup)})`
  return `نرخ ${currency.name} هر واحد ${formatRate(rate)} تومان${source ? ` از ${source}` : ''} می‌شود و ${prices} حساب می‌شوند؛ قیمت تومانی چیزهایی که به آن قیمت دارند همین حالا عوض می‌شود. اگر از وقتی این صفحه خوانده شد نرخ تازه‌ای نزدیک به آن خوانده شده باشد، همان پذیرفته می‌شود.`
}

interface CurrencyRowProps {
  currency: RateCurrency
  /** The source's name its rate came from, and the held one's; null for none. */
  source: string | null
  heldSource: string | null
  /** A switch is being saved (one at a time): every switch waits. */
  busy: boolean
  onToggle: (enabled: boolean) => void
  onEdit: () => void
  onAccept: () => void
}

/** One currency: its name and code, status and switch; its rates, source and age; a rate to accept; its settings. */
function CurrencyRow({ currency, source, heldSource, busy, onToggle, onEdit, onAccept }: CurrencyRowProps) {
  const at = momentOf(currency)
  const manual = currency.source === MANUAL
  const offered = (currency.status === 'held' || currency.status === 'waiting') && currency.held_rate !== null
  const markup = markupOf(currency)

  return (
    <div className="grid gap-2 rounded-xl border border-border p-3">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
        <span className="text-body font-medium">{currency.name}</span>
        <bdi dir="ltr" className="text-footnote text-muted-foreground">
          {currencyUnit(currency.code)}
        </bdi>
        <StatusBadge status={{ label: currency.status_label, tone: TONES[currency.status] }} />
        <span className="ms-auto flex items-center gap-2">
          <Button variant="secondary" size="sm" icon={Settings2} onClick={onEdit} className="max-md:h-11">
            تنظیم
          </Button>
          <Switch checked={currency.settings.enabled} onCheckedChange={onToggle} held={busy} aria-label={`روشن بودن ${currency.name}`} />
        </span>
      </div>

      {currency.reason && <p className={currency.status === 'stale' ? 'text-footnote text-danger' : 'text-footnote text-muted-foreground'}>{currency.reason}</p>}

      {currency.live_rate !== null && (
        <dl className="grid gap-x-6 gap-y-1 text-footnote sm:grid-cols-2">
          <div className="flex gap-1.5">
            <dt className="text-muted-foreground">نرخ خوانده‌شده:</dt>
            <dd className="tabular">{`${formatRate(currency.live_rate)} تومان`}</dd>
          </div>
          {currency.pricing_rate !== null && (
            <div className="flex gap-1.5">
              <dt className="text-muted-foreground">نرخ قیمت‌ها:</dt>
              {/* With the markup in it — the rates read and held are without. */}
              <dd className="tabular">{`${formatRate(currency.pricing_rate)} تومان${Number(markup) === 0 ? '' : ` (${markupWords(markup)})`}`}</dd>
            </div>
          )}
          {source && (
            <div className="flex gap-1.5">
              <dt className="text-muted-foreground">منبع:</dt>
              <dd>{source}</dd>
            </div>
          )}
          {at && (
            <div className="flex gap-1.5">
              <dt className="text-muted-foreground">{manual ? 'تنظیم:' : 'زمان نرخ:'}</dt>
              <dd title={formatDate(at)}>{timeAgo(at)}</dd>
            </div>
          )}
          {currency.stale_at && (
            <div className="flex gap-1.5">
              <dt className="text-muted-foreground">قدیمی می‌شود:</dt>
              <dd title={formatDate(currency.stale_at)}>{timeAgo(currency.stale_at)}</dd>
            </div>
          )}
        </dl>
      )}

      {offered && currency.held_rate !== null && (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg bg-warning-soft px-3 py-2 text-footnote">
          <span>
            {`${currency.status === 'held' ? 'نرخ نگه‌داشته' : 'اولین نرخ'}: ${formatRate(currency.held_rate)} تومان${Number(markup) === 0 ? '' : ' (بدون افزایش درصدی)'}`}
            {heldSource && ` از ${heldSource}`}
            {currency.held_at && ` (${timeAgo(currency.held_at)})`}
          </span>
          <Button size="sm" icon={Check} onClick={onAccept} className="ms-auto max-md:h-11">
            پذیرفتن
          </Button>
        </div>
      )}

      {/* A first rate waiting, or none yet, says it in its reason already. */}
      {currency.last_error && currency.status !== 'waiting' && currency.status !== 'missing' && <p className="text-footnote text-muted-foreground">{`خواندن آخر: ${currency.last_error}`}</p>}
    </div>
  )
}
