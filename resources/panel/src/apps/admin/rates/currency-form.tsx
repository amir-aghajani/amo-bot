import { useState } from 'react'
import { X } from 'lucide-react'
import { toast } from 'sonner'
import { OFF_WORDS, RATES_MOVE, RATES_TIMEOUT_MS, scopedRefusal, useRatesAnswer } from '@/apps/admin/rates/rates-api'
import { ConfirmModal } from '@/components/confirm-modal'
import { Field, FieldGroup } from '@/components/field'
import { FormActions, SettingsFields } from '@/components/form-footer'
import { IconButton } from '@/components/icon-button'
import { Modal } from '@/components/modal'
import { OrderControls } from '@/components/order-controls'
import { PageTabs, type PageTab } from '@/components/page-tabs'
import { SwitchRow } from '@/components/switch-row'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api } from '@/lib/api'
import type { RateCurrency, RateCurrencySettingsInput, Rates, RateSide } from '@/lib/api-types'
import { currencyUnit, formatRate, manualRateOf, markupWords, percentOf } from '@/lib/currencies'
import { isolate } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { RATE_SETTINGS } from '@/lib/limits'
import { queryKeys } from '@/lib/query-keys'
import { trimmed, useForm } from '@/lib/use-form'
import { useOpenedSettings } from '@/lib/use-opened-settings'

/** The source that is the owner's own number: alone in a chain, never beside another. */
const MANUAL = 'manual'

/** Where a currency's rate comes from: its sources, in order, or the owner's own number. */
type Mode = 'sources' | 'manual'

const MODES: PageTab<Mode>[] = [
  { value: 'sources', label: 'از منبع‌ها' },
  { value: 'manual', label: 'نرخ دستی' },
]

/** A currency's settings as the form holds them: each as typed, the chain of sources in order, a symbol typed by source. */
interface Draft {
  enabled: boolean
  mode: Mode
  sources: string[]
  /** The symbol typed for a source of the chain; blank: the source's own. */
  symbols: Record<string, string>
  side: RateSide
  markup: string
  manual_rate: string
}

function draftOf(currency: RateCurrency): Draft {
  const { settings } = currency
  const manual = settings.sources.includes(MANUAL)
  return {
    enabled: settings.enabled,
    mode: manual ? 'manual' : 'sources',
    sources: settings.sources.filter((key) => key !== MANUAL),
    symbols: { ...settings.symbols },
    side: settings.side,
    markup: settings.markup,
    manual_rate: settings.manual_rate ?? '',
  }
}

/**
 * The currency's fields as the settings take them: the manual rate alone — the owner's number — or the chain with a
 * symbol for each of its sources (a blank one, and one of a source left out of the chain, back to the source's own),
 * the side and the markup.
 */
function requestOf(values: Draft, saved: RateCurrency): RateCurrencySettingsInput {
  if (values.mode === 'manual') return { enabled: values.enabled, sources: [MANUAL], manual_rate: values.manual_rate }
  const named = new Set([...values.sources, ...Object.keys(saved.settings.symbols)])
  const symbols = Object.fromEntries([...named].map((key) => [key, values.sources.includes(key) && (values.symbols[key] ?? '').trim() !== '' ? (values.symbols[key] ?? '').trim() : null]))
  return { enabled: values.enabled, sources: values.sources, symbols, side: values.side, markup: values.markup }
}

interface CurrencyModalProps {
  /** The currency whose settings are open; null while none is. */
  currency: RateCurrency | null
  rates: Rates
  onClose: () => void
}

/** «تنظیم»: one currency's rate — on or off, from its sources in order (each by its symbol) or the owner's own number. */
export function CurrencyModal({ currency, rates, onClose }: CurrencyModalProps) {
  return (
    <Modal open={currency !== null} onClose={onClose} size="lg" title={currency ? `نرخ ${currency.name}` : 'نرخ ارز'} description="جایی که نرخ این ارز از آن خوانده می‌شود و چطور به قیمت‌ها می‌رسد.">
      {currency && <CurrencyForm key={currency.code} currency={currency} rates={rates} onDone={onClose} />}
    </Modal>
  )
}

function CurrencyForm({ currency, rates, onDone }: { currency: RateCurrency; rates: Rates; onDone: () => void }) {
  const answered = useRatesAnswer()
  const form = useOpenedSettings(useForm<Draft>(draftOf(currency), { follow: true, reads: (draft) => trimmed(requestOf(draft, currency)) }), {
    request: (draft) => ({ currencies: { [currency.code]: requestOf(draft, currency) } }),
    read: queryKeys.rates,
  })
  const { values, set, revert, error, formError, failure, busy, dirty, submit, handleSubmit, body, theirs } = form
  const sources = rates.sources.filter((source) => source.driver.key !== MANUAL)
  const label = (key: string) => rates.sources.find((source) => source.driver.key === key)?.driver.label ?? key
  const left = sources.filter((source) => !values.sources.includes(source.driver.key))
  const prefix = `currencies.${currency.code}.`
  // Switching a currency off that is on is asked first: everything priced in it stops selling.
  const [askingOff, setAskingOff] = useState(false)
  const turnsOff = currency.settings.enabled && body.currencies[currency.code]?.enabled === false

  const send = async () => {
    setAskingOff(false)
    const answer = await submit(() => api.patch('/rates/settings', body, { timeoutMs: RATES_TIMEOUT_MS }).catch((refusal: unknown) => Promise.reject(scopedRefusal(refusal, prefix))), {
      invalidates: RATES_MOVE,
    })
    if (answer) {
      answered(answer)
      toast.success(`نرخ ${currency.name} ذخیره شد`)
      onDone()
    }
  }
  const ask = () => (turnsOff ? setAskingOff(true) : void send())

  const move = (index: number, by: number) => {
    const next = [...values.sources]
    const [moved] = next.splice(index, 1)
    if (moved === undefined) return
    next.splice(index + by, 0, moved)
    set('sources', next)
  }

  return (
    <form onSubmit={handleSubmit(ask)} noValidate className="grid gap-5">
      <SettingsFields form={form} onSaveOver={ask}>
        <SwitchRow
          label="روشن"
          hint="روشن که باشد، نرخش خوانده می‌شود و می‌شود قیمت‌ها را به آن نوشت و روش‌های پرداخت به آن را پیشنهاد داد؛ خاموش، هر چه به آن قیمت دارد فروخته نمی‌شود."
          checked={values.enabled}
          onCheckedChange={(enabled) => set('enabled', enabled)}
          error={error('enabled')}
        />

        <FieldGroup label="نرخ از کجا" error={values.mode === 'manual' ? error('sources') : undefined}>
          <PageTabs as="choice" size="sm" className="w-fit" aria-label="نرخ از کجا" value={values.mode} tabs={MODES} onChange={(mode) => set('mode', mode)} />
        </FieldGroup>

        {values.mode === 'manual' ? (
          <Field
            id={`rate_${currency.code}_manual`}
            label={`نرخ دستی (تومان برای هر ${isolate(currencyUnit(currency.code))})`}
            error={error('manual_rate')}
            hint={
              <>
                همین عدد، بی‌کم‌وکاست، نرخ این ارز است: قدیمی نمی‌شود، افزایش یا کاهش درصدی و حد جهش رویش نیست و با ذخیره همان لحظه به کار می‌رود. ممیز را با نقطه یا «٫» بنویسید؛ ویرگول فقط میان
                سه‌رقمی‌هاست.
                <AsRead typed={values.manual_rate} read={(typed) => manualRateOf(typed)} says={(rate) => `هر ${isolate(currencyUnit(currency.code))} ${formatRate(rate)} تومان`} />
              </>
            }
          >
            <Input dir="ltr" inputMode="decimal" autoComplete="off" value={values.manual_rate} onChange={(e) => set('manual_rate', e.target.value)} />
          </Field>
        ) : (
          <>
            <FieldGroup
              label="منبع‌ها، به ترتیب"
              error={error('sources')}
              hint="نرخ از منبع اول خوانده می‌شود، و از هر منبع بعدی فقط وقتی که قبلی‌ها نرخی نداده باشند. نماد خالی یعنی نمادی که خود منبع برای این ارز می‌شناسد."
              className="gap-2"
            >
              {values.sources.length > 0 && (
                <ol className="grid gap-2">
                  {values.sources.map((key, index) => {
                    const own = rates.sources.find((source) => source.driver.key === key)?.symbols[currency.code]
                    const refused = error(`symbols.${key}`)
                    const missing = own === undefined && refused === undefined && (values.symbols[key] ?? '').trim() === ''
                    const line = `rate_${currency.code}_symbol_${key}-line`
                    return (
                      <li key={key} className="grid gap-1">
                        <div className="grid grid-cols-[minmax(0,1fr)_minmax(0,9rem)_auto] items-center gap-2">
                          <span className="text-body">{`${formatNumber(index + 1)}. ${label(key)}`}</span>
                          <Input
                            dir="ltr"
                            autoComplete="off"
                            aria-label={`نماد ${currency.name} در ${label(key)}`}
                            aria-invalid={refused !== undefined || undefined}
                            aria-describedby={refused !== undefined || missing ? line : undefined}
                            placeholder={own ?? 'نماد'}
                            value={values.symbols[key] ?? ''}
                            onChange={(e) => set('symbols', { ...values.symbols, [key]: e.target.value })}
                          />
                          {/* Apart by a gap: on a phone each button's 44px target stays its own. */}
                          <div className="flex items-center gap-3">
                            <OrderControls label={label(key)} index={index} count={values.sources.length} onMove={(delta) => move(index, delta)} />
                            <IconButton
                              aria-label={`برداشتن ${label(key)}`}
                              onClick={() =>
                                set(
                                  'sources',
                                  values.sources.filter((other) => other !== key),
                                )
                              }
                            >
                              <X className="size-4" aria-hidden />
                            </IconButton>
                          </div>
                        </div>
                        {refused !== undefined && (
                          <p id={line} className="text-footnote text-danger">
                            {refused}
                          </p>
                        )}
                        {missing && <p id={line} className="text-footnote text-warning">{`${label(key)} این ارز را به‌طور پیش‌فرض نمی‌خواند؛ نمادش را بنویسید.`}</p>}
                      </li>
                    )
                  })}
                </ol>
              )}
              {left.length > 0 && (
                <Select value="" onValueChange={(key) => set('sources', [...values.sources, key])}>
                  <SelectTrigger aria-label="افزودن منبع" className="w-full sm:w-64">
                    <SelectValue placeholder="افزودن منبع" />
                  </SelectTrigger>
                  <SelectContent>
                    {left.map((source) => (
                      <SelectItem
                        key={source.driver.key}
                        value={source.driver.key}
                        hint={source.symbols[currency.code] === undefined ? 'این ارز را به‌طور پیش‌فرض نمی‌خواند' : `نماد: ${source.symbols[currency.code]}`}
                      >
                        {source.driver.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              )}
            </FieldGroup>

            <div className="grid gap-5 sm:grid-cols-2">
              <Field id={`rate_${currency.code}_side`} label="کدام قیمت" error={error('side')} hint="منبعی که این قیمت را ندارد، قیمت آخرین معامله را می‌دهد، وگرنه میانه را.">
                {(control) => (
                  <Select value={values.side} onValueChange={(side) => set('side', side as RateSide)}>
                    <SelectTrigger {...control} className="w-full">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {rates.sides.map((side) => (
                        <SelectItem key={side.value} value={side.value}>
                          {side.label}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                )}
              </Field>
              <Field
                id={`rate_${currency.code}_markup`}
                label="افزایش یا کاهش نرخ (درصد)"
                error={error('markup')}
                hint={
                  <>
                    قیمت‌های تومانی با نرخی این‌قدر بالاتر حساب می‌شوند؛ برای پایین‌تر، منفی بنویسید. از 50 درصد پایین‌تر تا 100 درصد بالاتر، با حداکثر دو رقم اعشار. مبلغی که روش پرداخت ارزی از مشتری
                    می‌خواهد با نرخ بدون آن حساب می‌شود.
                    <AsRead typed={values.markup} read={(typed) => percentOf(typed, RATE_SETTINGS.MARKUP_BOUNDS)} says={markupWords} />
                  </>
                }
              >
                {/* The full keyboard: a phone's decimal pad has no minus sign. */}
                <Input dir="ltr" inputMode="text" autoComplete="off" value={values.markup} onChange={(e) => set('markup', e.target.value)} />
              </Field>
            </div>
          </>
        )}
      </SettingsFields>

      <FormActions error={formError} failure={failure} onCancel={onDone} submitLabel="ذخیره" busy={busy} disabled={theirs?.shown} dirty={dirty} onRevert={revert} />

      <ConfirmModal
        open={askingOff}
        onClose={() => setAskingOff(false)}
        title={`خاموش کردن ${currency.name}`}
        description={OFF_WORDS(currency.name)}
        confirmLabel="خاموش کردن و ذخیره"
        destructive
        onConfirm={() => void send()}
      />
    </form>
  )
}

/**
 * What the server will read of a number typed (`read`; null: what it refuses), said under its field before it is saved:
 * «خوانده می‌شود: …», or that it will not be read. Nothing while the field is blank.
 */
function AsRead({ typed, read, says }: { typed: string; read: (typed: string) => string | null; says: (value: string) => string }) {
  if (typed.trim() === '') return null
  const value = read(typed)
  return value === null ? <span className="block text-warning">این عدد این‌طور خوانده نمی‌شود و ذخیره نمی‌شود.</span> : <span className="block">{`خوانده می‌شود: ${says(value)}`}</span>
}
