import { Fragment } from 'react'
import { Banknote, Info, MonitorSmartphone, SlidersHorizontal, TriangleAlert } from 'lucide-react'
import { PriceExamples, SurfacePreview } from '@/components/bot/settings/prices/price-preview'
import { RewordedTexts } from '@/components/bot/settings/prices/reworded-texts'
import { useBotSettingsGroup } from '@/components/bot/settings/use-bot-settings-group'
import { Callout } from '@/components/callout'
import { Field, FieldGroup, FormPart } from '@/components/field'
import { PageTabs, type PageTab } from '@/components/page-tabs'
import { SectionCard } from '@/components/section-card'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api } from '@/lib/api'
import type { BotPricesSettingsRequest, BotSettingsData } from '@/lib/api-types'
import { formatMoney, formatNumber, toPersianDigits } from '@/lib/format'
import { PRICE_STYLE } from '@/lib/limits'
import { displayStyle, PRICE_SURFACES, surfaceStyle, unitProblems, type PriceSurface, type UnitProblem } from '@/lib/price-display'
import { formatPrice, priceNumber, showsFullToman, type PriceStyleData } from '@/lib/prices'
import { queryKeys } from '@/lib/query-keys'
import { asNumbers, type Form } from '@/lib/use-form'
import { cn } from '@/lib/utils'

type Draft = ReturnType<typeof draftOf>
type Display = 'main' | 'custom'
type Currency = PriceStyleData['currency']

/** The group as its form holds it — every field, as the save sends them all; the zeros as the picker's value. */
function draftOf(settings: BotSettingsData) {
  return {
    price_custom_currency: settings.price_custom_currency,
    price_custom_zeros: String(settings.price_custom_zeros),
    price_custom_unit: settings.price_custom_unit,
    price_bot_messages: settings.price_bot_messages,
    price_bot_buttons: settings.price_bot_buttons,
    price_web: settings.price_web,
    price_main_currency: settings.price_main_currency,
    price_main_zeros: String(settings.price_main_zeros),
    price_main_unit: settings.price_main_unit,
  } satisfies BotPricesSettingsRequest
}

const CURRENCIES: PageTab<Currency>[] = [
  { value: 'toman', label: 'تومان' },
  { value: 'rial', label: 'ریال' },
]

const DISPLAYS: PageTab<Display>[] = [
  { value: 'main', label: 'اصلی' },
  { value: 'custom', label: 'سفارشی' },
]

/** The zeros a display may drop: none, up to the most. */
const ZEROS = Array.from({ length: PRICE_STYLE.ZEROS_MAX + 1 }, (_, zeros) => zeros)

/** The units offered a click away, by the currency counted — any other is typed. */
const UNIT_PICKS: Record<Currency, string[]> = {
  toman: ['تومان', 'ت', 'هزار تومان', 'T'],
  rial: ['ریال', 'هزار ریال', 'IRR'],
}

/** What each surface covers, under its choice. */
const SURFACE_HINTS: Record<PriceSurface, string> = {
  bot_messages: 'متن پیام‌ها، اعلان‌ها، یادآوری‌ها و مبلغ‌های شارژ کیف پول؛ مبلغی که مشتری تایپ می‌کند هم به همین واحد خوانده می‌شود.',
  bot_buttons: 'دکمه پلن‌ها، تمدید، خریدهای اضافه و حجم نمایندگی.',
  web: 'مینی‌اپ تلگرام، وب‌سایت فروشگاه و هر سایتی که با API فروشگاه کار می‌کند.',
}

/** The amount the zeros' meaning and the warnings are told with. */
const SAMPLE = 880_000

/**
 * «نمایش قیمت»: how prices show to the shop's customers — the custom display the owner makes (currency, zeros dropped,
 * unit), where it shows instead of the main one (the bot's messages, its buttons, the mini app and websites), each with
 * a preview that follows the draft, then the main display. Amounts are kept and paid in Toman whatever is shown; admins
 * see full Toman. Saved, the texts' and keyboards' previews are read again: their samples are shown as customers see them.
 */
export function PricesSection({ settings }: { settings: BotSettingsData }) {
  const group = useBotSettingsGroup(draftOf(settings), (values) => api.put('/bot/settings/prices', values), {
    invalidates: [queryKeys.botTexts, queryKeys.keyboards],
    reads: asNumbers,
  })
  const { values, set, error } = group

  return (
    <SectionCard
      form={group}
      title="نمایش قیمت"
      description="قیمت‌ها را برای مشتری کوتاه‌تر یا با واحد دلخواه نشان دهید، مثلا «۸۸۰ هزار تومان» به جای «۸۸۰٬۰۰۰ تومان». مبلغ‌ها همچنان به تومان نگه داشته و حساب می‌شوند؛ فقط نمایششان عوض می‌شود."
    >
      <FormPart icon={SlidersHorizontal} title="نمایش سفارشی" about="نمایشی که خودتان می‌سازید. هر جا پایین‌تر «سفارشی» انتخاب شود، قیمت‌ها این‌طور دیده می‌شوند.">
        <DisplayFields display="custom" form={group} />
      </FormPart>

      <FormPart icon={MonitorSmartphone} title="کجا نشان داده شود" about="برای هر جا یکی از دو نمایش را انتخاب کنید؛ پیش‌نمایش زیر هر کدام همراه فرم عوض می‌شود.">
        {/* A surface's choice, then its preview: one after the other on a phone; side by side from sm, the choices in one
            row and the previews in the next, so each row lines up whatever its hints' lengths. */}
        <div className="grid gap-3 sm:grid-flow-col sm:grid-cols-3 sm:grid-rows-[auto_auto] sm:gap-x-4">
          {PRICE_SURFACES.map(({ surface, label }) => (
            <Fragment key={surface}>
              <ChoiceField
                id={`price_${surface}`}
                label={label}
                hint={SURFACE_HINTS[surface]}
                error={error(`price_${surface}`)}
                value={values[`price_${surface}`]}
                options={DISPLAYS}
                onChange={(display) => set(`price_${surface}`, display)}
              />
              <SurfacePreview surface={surface} style={surfaceStyle(values, surface)} className="max-sm:not-last:mb-3" />
            </Fragment>
          ))}
        </div>
      </FormPart>

      <FormPart icon={Banknote} title="نمایش اصلی" about="نمایش جاهایی که «اصلی» دارند. پیش‌فرض آن مبلغ کامل به تومان است.">
        <DisplayFields display="main" form={group} />
      </FormPart>

      <Callout tone="info" icon={Info}>
        <p>
          مدیرها همیشه مبلغ کامل به تومان می‌بینند: در پنل، «⚙️ مدیریت» ربات و گروه گزارش‌ها. مبلغی هم که مشتری باید دقیق بپردازد یا کپی کند (کارت به کارت، درگاه پرداخت) همیشه کامل نشان داده می‌شود.
        </p>
        <p className="mt-1 text-footnote text-muted-foreground">
          مبلغی که مشتری تایپ می‌کند (مثل شارژ کیف پول یا انتقال موجودی) به همان واحدی خوانده می‌شود که می‌بیند: اگر قیمت‌ها «۸۸۰ ت» نمایش داده شوند، عدد ۸۸۰ یعنی ۸۸۰٬۰۰۰ تومان. اگر مشتری خودش «تومان»
          یا «ریال» بنویسد و واحد نمایشی چیز دیگری باشد، همان تومان یا ریال خوانده می‌شود («۲۰۰٬۰۰۰ تومان» یعنی ۲۰۰٬۰۰۰ تومان). هر جا نمایش با تومان کامل فرق دارد، پیش از تایید، مبلغ کامل به تومان هم
          کنارش نوشته می‌شود.
        </p>
      </Callout>

      <RewordedTexts messages={!showsFullToman(surfaceStyle(values, 'bot_messages'))} buttons={!showsFullToman(surfaceStyle(values, 'bot_buttons'))} />
    </SectionCard>
  )
}

interface DisplayFieldsProps {
  display: Display
  form: Pick<Form<Draft>, 'values' | 'set' | 'error'>
}

/** One display's fields — its currency, the zeros it drops, its unit — with its examples and what its unit gets wrong. */
function DisplayFields({ display, form: { values, set, error } }: DisplayFieldsProps) {
  const style = displayStyle(values, display)
  const unit = values[`price_${display}_unit`]

  return (
    <>
      <div className="grid gap-4 sm:grid-cols-2">
        <ChoiceField
          id={`price_${display}_currency`}
          label="واحد پول"
          hint="هر تومان ده ریال است."
          error={error(`price_${display}_currency`)}
          value={style.currency}
          options={CURRENCIES}
          onChange={(currency) => set(`price_${display}_currency`, currency)}
        />
        <Field id={`price_${display}_zeros`} label="صفرهای حذف‌شده" error={error(`price_${display}_zeros`)} hint={zerosMeaning(style)}>
          {(control) => (
            <Select value={values[`price_${display}_zeros`]} onValueChange={(zeros) => set(`price_${display}_zeros`, zeros)}>
              <SelectTrigger {...control} className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {ZEROS.map((zeros) => (
                  <SelectItem key={zeros} value={String(zeros)} hint={zeros === 0 ? sampleIn(style.currency) : `${sampleIn(style.currency)} ← ${priceNumber(SAMPLE, { ...style, zeros })}`}>
                    {zeros === 0 ? 'هیچ' : `${toPersianDigits(String(zeros))} صفر`}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </Field>
      </div>

      <Field id={`price_${display}_unit`} label="واحد نمایشی" optional error={error(`price_${display}_unit`)} hint="نوشته بعد از عدد، تا ۱۶ کاراکتر. خالی یعنی فقط خود عدد.">
        {(control) => (
          <div className="grid gap-2">
            <Input {...control} dir="auto" autoComplete="off" value={unit} onChange={(e) => set(`price_${display}_unit`, e.target.value)} className="sm:max-w-xs" />
            <div role="group" aria-label="واحدهای پیشنهادی" className="flex flex-wrap gap-2">
              {UNIT_PICKS[style.currency].map((pick) => {
                const pressed = unit.trim() === pick
                return (
                  <button
                    key={pick}
                    type="button"
                    aria-pressed={pressed}
                    onClick={() => set(`price_${display}_unit`, pick)}
                    className={cn(
                      'touch-target h-7 rounded-full border px-3 text-footnote transition-colors duration-150 outline-none focus-visible:focus-ring max-md:h-9',
                      pressed ? 'border-selected bg-info-soft/50 font-medium text-foreground' : 'border-border text-muted-foreground hover:bg-fill hover:text-foreground',
                    )}
                  >
                    {/[A-Za-z]/.test(pick) ? <bdi dir="ltr">{pick}</bdi> : pick}
                  </button>
                )
              })}
            </div>
          </div>
        )}
      </Field>

      <PriceExamples style={style} />
      <UnitWarning style={style} />
    </>
  )
}

/** The sample amount in a currency, in full: «۸۸۰٬۰۰۰», «۸٬۸۰۰٬۰۰۰». */
function sampleIn(currency: Currency): string {
  return priceNumber(SAMPLE, { currency, zeros: 0, unit: '' })
}

/** What the zeros picked do: «۳ صفر: ۸۸۰٬۰۰۰ ← ۸۸۰». */
function zerosMeaning(style: PriceStyleData): string {
  const full = sampleIn(style.currency)
  return style.zeros === 0 ? `عدد کامل نشان داده می‌شود: ${full}` : `${toPersianDigits(String(style.zeros))} صفر: ${full} ← ${priceNumber(SAMPLE, style)}`
}

/** The currencies as a unit's words name them. */
const CURRENCY_NAMES: Record<Currency, string> = { toman: 'تومان', rial: 'ریال' }

/** A unit's problem in words, told with the sample amount as customers would see it. */
function problemText(problem: UnitProblem, style: PriceStyleData): string {
  const seen = `${formatMoney(SAMPLE)} به شکل «${formatPrice(SAMPLE, style)}» دیده می‌شود`
  switch (problem.kind) {
    case 'blank':
      return `بدون واحد، مشتری نمی‌داند «${formatPrice(SAMPLE, style)}» یعنی ${formatMoney(SAMPLE)}؛ واحدی بنویسید که مقدار عدد را بگوید.`
    case 'currency':
      return `واحد از ${CURRENCY_NAMES[problem.says]} می‌گوید ولی عددها به ${CURRENCY_NAMES[style.currency]} شمرده می‌شوند: ${seen}.`
    case 'scale': {
      const dropped = style.zeros === 0 ? 'صفری حذف نمی‌شود' : `${toPersianDigits(String(style.zeros))} صفر حذف می‌شود`
      const times = `${formatNumber(10 ** Math.abs(problem.shift))} برابر${problem.shift < 0 ? ' کمتر' : ''}`
      const fix = problem.zeros === null ? '' : ` با این واحد ${problem.zeros === 0 ? 'صفری حذف نکنید' : `${toPersianDigits(String(problem.zeros))} صفر حذف کنید`}.`
      return `واحد «${problem.word}» دارد ولی ${dropped}: ${seen} و مشتری مبلغ‌ها را ${times} می‌خواند.${fix}`
    }
  }
}

/** A soft warning while a display's unit says what its numbers do not (unitProblems()) — saving is still allowed. */
function UnitWarning({ style }: { style: PriceStyleData }) {
  const problems = unitProblems(style)
  if (problems.length === 0) return null

  return (
    <Callout tone="warning" icon={TriangleAlert}>
      {problems.map((problem) => (
        <p key={problem.kind}>{problemText(problem, style)}</p>
      ))}
    </Callout>
  )
}

interface ChoiceFieldProps<T extends string> {
  /** The field's API name: what the settings search lands on, and the bot's own finds it by. */
  id: string
  label: string
  hint?: string
  error?: string
  value: T
  options: PageTab<T>[]
  onChange: (value: T) => void
}

/** A few choices side by side (PageTabs as a radio group, in a FieldGroup): one field of the form, under its API name. */
function ChoiceField<T extends string>({ id, label, hint, error, value, options, onChange }: ChoiceFieldProps<T>) {
  return (
    <div id={id} className="grid min-w-0">
      <FieldGroup label={label} hint={hint} error={error}>
        <PageTabs as="choice" size="sm" className="w-fit" aria-label={label} value={value} tabs={options} onChange={onChange} />
      </FieldGroup>
    </div>
  )
}
