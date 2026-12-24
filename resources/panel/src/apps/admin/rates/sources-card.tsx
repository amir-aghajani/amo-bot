import { FlaskConical, Save } from 'lucide-react'
import { toast } from 'sonner'
import { RATES_TIMEOUT_MS, scopedRefusal, useRatesAnswer } from '@/apps/admin/rates/rates-api'
import { Callout } from '@/components/callout'
import { driverDraft, driverPayload, type DriverDraft } from '@/components/driver-form/draft'
import { DriverFields } from '@/components/driver-form/driver-fields'
import { FormError, SettingsFields } from '@/components/form-footer'
import { Button } from '@/components/ui/button'
import { Card, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { api, type ApiError } from '@/lib/api'
import type { RateQuote, Rates, RateSource, RateSourceTest } from '@/lib/api-types'
import { formatRate } from '@/lib/currencies'
import { messageOf } from '@/lib/failure'
import { formatDate, formatNumber, timeAgo } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { useForm } from '@/lib/use-form'
import { useOpenedSettings } from '@/lib/use-opened-settings'
import { useProbe } from '@/lib/use-probe'
import { useUnsavedGuard } from '@/lib/use-unsaved-guard'

/** The owner's own number: nothing to ask, nothing to try. */
const MANUAL = 'manual'

/** What a test's refusal of a form value is named under: `values.base_url`. */
const VALUES = 'values.'

/** A test refused for a value of the form: said under its field, not beside the button. */
function onFields(failure: ApiError): boolean {
  return failure.status === 422 && Object.keys(failure.errors).some((field) => field.startsWith(VALUES))
}

/**
 * «منبع‌ها»: the places rates are read from — each with what it is, how it fared in the readings, its form (tgju's
 * address) saved apart, and «تست»: asked now from the shop's own server, with the form as typed (saved or not), its
 * quotes or why it gave none. Nothing a test reads is kept.
 */
export function RateSourcesCard({ rates }: { rates: Rates }) {
  return (
    <Card>
      <CardHeader className="pb-4">
        <CardHeading>
          <CardTitle className="text-heading">منبع‌ها</CardTitle>
          <CardDescription>
            جاهایی که نرخ‌ها از آن‌ها خوانده می‌شود. فقط کار «به‌روزرسانی نرخ ارز»، «دریافت دوباره» و «تست» نرخ را از منبع می‌خوانند، و فقط از منبعی که ارز روشنی به آن نیاز دارد؛ نرخ‌ها را سرور خود
            فروشگاه می‌خواند.
          </CardDescription>
        </CardHeading>
      </CardHeader>
      <ul className="grid gap-4 px-4 pb-5">
        {rates.sources
          .filter((source) => source.driver.key !== MANUAL)
          .map((source) => (
            <li key={source.driver.key}>
              <SourceBlock source={source} rates={rates} />
            </li>
          ))}
      </ul>
    </Card>
  )
}

/** One source: what it is, how it fared, its form and its test. */
function SourceBlock({ source, rates }: { source: RateSource; rates: Rates }) {
  const { driver } = source
  const answered = useRatesAnswer()
  // A form's values as the settings take them: text, by field name.
  const typed = (values: DriverDraft): Record<string, string> => Object.fromEntries(Object.entries(driverPayload(driver, values)).map(([name, value]) => [name, String(value)]))
  const form = useOpenedSettings(useForm<DriverDraft>(driverDraft(driver, source.values), { follow: true }), {
    request: (values) => ({ sources: { [driver.key]: typed(values) } }),
    read: queryKeys.rates,
  })
  const { values, set, error, setErrors } = form
  useUnsavedGuard(form.dirty && !form.busy)
  const hasForm = driver.fields.length > 0

  const test = useProbe(
    () => api.post('/rates/test', hasForm ? { source: driver.key, values: typed(values) } : { source: driver.key }, { timeoutMs: RATES_TIMEOUT_MS }).then((answer) => answer.test),
    {
      // A form value refused lands under its field, as a save's would.
      onFailure: (refusal) => {
        if (onFields(refusal)) setErrors(Object.fromEntries(Object.entries(refusal.errors).flatMap(([field, messages]) => (field.startsWith(VALUES) ? [[field.slice(VALUES.length), messages]] : []))))
      },
    },
  )

  const save = async () => {
    const answer = await form.submit(() =>
      api.patch('/rates/settings', form.body, { timeoutMs: RATES_TIMEOUT_MS }).catch((failure: unknown) => Promise.reject(scopedRefusal(failure, `sources.${driver.key}.`))),
    )
    if (answer) {
      answered(answer)
      toast.success(`${driver.label} ذخیره شد`)
    }
  }
  // What the test said is about the form as it was: any edit drops it.
  const edit = (name: string, value: string | boolean) => {
    set(name, value)
    test.clear()
  }
  const revert = () => {
    form.revert()
    test.clear()
  }

  return (
    <form onSubmit={form.handleSubmit(save)} noValidate className="grid gap-3 rounded-xl border border-border p-4">
      <div className="grid gap-1">
        <h3 className="text-body font-medium">{driver.label}</h3>
        {driver.description && <p className="text-footnote leading-relaxed text-muted-foreground">{driver.description}</p>}
        <Health source={source} />
      </div>
      <SettingsFields form={{ ...form, revert }} onSaveOver={() => void save()}>
        {hasForm && <DriverFields driver={driver} stored={source.values} draft={values} set={edit} error={error} idPrefix={`rates_${driver.key}`} />}
      </SettingsFields>
      <FormError message={form.formError} failure={form.failure} />
      <div className="flex flex-wrap items-center gap-2">
        <Button type="button" variant="secondary" size="sm" icon={FlaskConical} busy={test.busy} onClick={() => void test.run()} className="max-md:h-11">
          تست
        </Button>
        {hasForm && (
          <Button type="submit" size="sm" icon={Save} busy={form.busy} disabled={form.theirs?.shown} aria-disabled={!form.dirty || undefined} className="max-md:h-11">
            ذخیره
          </Button>
        )}
      </div>
      {test.failure && !onFields(test.failure) && <Callout tone="danger">{messageOf(test.failure)}</Callout>}
      {test.result && <TestResult result={test.result} rates={rates} />}
    </form>
  )
}

/** Whether a moment is still to come. */
function ahead(moment: string | null): moment is string {
  return moment !== null && new Date(moment).getTime() > Date.now()
}

/** How the source fared in the readings: never asked; its last good answer; failures in a row and the last; a wait it asked for. */
function Health({ source }: { source: RateSource }) {
  const health = source.health
  if (health === null) return <p className="text-footnote text-muted-foreground">هنوز نرخی از آن خوانده نشده است.</p>
  const waiting = ahead(health.wait_until)

  return (
    <div className="grid gap-0.5 text-footnote">
      {health.ok_at && <p className="text-muted-foreground">{`آخرین پاسخ درست: ${timeAgo(health.ok_at)}`}</p>}
      {health.failures > 0 && (
        <p className="text-warning">
          {`${health.failures === 1 ? 'آخرین بار' : `${formatNumber(health.failures)} بار پشت سر هم`} جواب درست نداد${health.failed_at ? ` (${timeAgo(health.failed_at)})` : ''}${health.error ? `: ${health.error}` : '.'}`}
        </p>
      )}
      {waiting && <p className="text-muted-foreground">{`تا ${formatDate(health.wait_until)} نرخی از آن خوانده نمی‌شود؛ خود منبع خواسته است صبر کنیم.`}</p>}
    </div>
  )
}

/**
 * What a test read: why the source gave nothing, or each currency it priced — by the symbol it reads it by, its prices
 * by side in Toman (a price in Tether crossed with the same answer's Tether, named so), and when the source said it was.
 */
function TestResult({ result, rates }: { result: RateSourceTest; rates: Rates }) {
  if (result.error !== null) return <Callout tone="danger">{result.error}</Callout>
  if (result.quotes.length === 0) return <Callout tone="warning">منبع جواب داد ولی برای هیچ ارزی قیمتی نداد.</Callout>
  const name = (code: string) => rates.currencies.find((currency) => currency.code === code)?.name ?? code
  const side = (value: string) => rates.sides.find((option) => option.value === value)?.label ?? value

  return (
    <div className="grid gap-2">
      <p className="text-footnote text-success">{`جواب داد: قیمت ${formatNumber(result.quotes.length)} ارز، به تومان برای هر واحد. چیزی ذخیره نشد.`}</p>
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>ارز</TableHead>
            <TableHead>قیمت‌ها (تومان)</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {result.quotes.map((quote) => (
            <TableRow key={quote.currency}>
              <TableCell className="align-top">
                <div className="grid">
                  <span>{name(quote.currency)}</span>
                  <bdi dir="ltr" className="text-footnote text-muted-foreground">
                    {quote.symbol}
                  </bdi>
                </div>
              </TableCell>
              <TableCell className="whitespace-normal">
                <QuotePrices quote={quote} side={side} />
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  )
}

/** A quote's prices, one line a side, and how it was read: crossed with Tether, the source's own time. */
function QuotePrices({ quote, side }: { quote: RateQuote; side: (value: string) => string }) {
  return (
    <div className="grid gap-0.5 text-footnote">
      {Object.entries(quote.prices).map(([key, price]) => (
        <span key={key}>
          <span className="text-muted-foreground">{side(key)}: </span>
          <span className="tabular">{formatRate(price)}</span>
        </span>
      ))}
      {quote.via && <span className="text-muted-foreground">{`از قیمت به ${quote.via === 'USDT' ? 'تتر' : quote.via}، با قیمت تتر همین منبع`}</span>}
      {quote.source_time && <span className="text-muted-foreground">{`زمان منبع: ${formatDate(quote.source_time)}`}</span>}
    </div>
  )
}
