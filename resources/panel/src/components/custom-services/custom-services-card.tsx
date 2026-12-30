import { useId, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Calculator, CalendarDays, HardDrive, Server, type LucideIcon } from 'lucide-react'
import { useBotSettingsGroup, useHeldWhile } from '@/components/bot/settings/use-bot-settings-group'
import { CheckList, optionsRead } from '@/components/check-list'
import { CurrencyPicker } from '@/components/currencies/currency-picker'
import { useCurrencies } from '@/components/currencies/use-currencies'
import {
  customPrice,
  customServicesDraft,
  customServicesRead,
  customServicesRequest,
  offeredOf,
  tiersWithoutPrices,
  type CustomServicesDraft,
  type Offered,
  type QuantityKind,
} from '@/components/custom-services/draft'
import { Field, FormPart } from '@/components/field'
import { PricedRowsEditor } from '@/components/priced-rows-editor'
import { SectionCard } from '@/components/section-card'
import { serversQuery } from '@/components/servers/queries'
import { SwitchRow } from '@/components/switch-row'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { BotSettingsData, CurrencyCode, CurrencyOption, ServerRow } from '@/lib/api-types'
import { currencyUnit, formatIn, TOMAN, tomanNow } from '@/lib/currencies'
import { isolate } from '@/lib/direction'
import { formatDays, formatDevices, formatGb, formatMoney, formatNumber, wholeNumberOf } from '@/lib/format'
import { CUSTOM_SERVICE_SETTINGS, EXTRA_OPTIONS, PACKAGE, TIER_PRICES } from '@/lib/limits'
import { NO_QUOTA_BUILT, noQuota } from '@/lib/quota'
import type { Form } from '@/lib/use-form'

/** How each quantity is worded, and the form's names of its fields (the names the server refuses them by). */
interface QuantityWords {
  title: string
  icon: LucideIcon
  about: string
  unitPrice: string
  unit: string
  /** The server's bound on the quantity (lib/limits). */
  most: number
  amount: (quantity: number) => string
  /** Placeholders — guidance, in Latin digits —: a tier's start, and the amounts offered as buttons. */
  example: string
  examples: string
  fields: {
    tiers: 'custom_traffic_tiers' | 'custom_days_tiers'
    min: 'custom_traffic_min' | 'custom_days_min'
    max: 'custom_traffic_max' | 'custom_days_max'
    options: 'custom_traffic_options' | 'custom_days_options'
  }
}

const QUANTITIES: Record<QuantityKind, QuantityWords> = {
  traffic: {
    title: 'حجم',
    icon: HardDrive,
    about: 'گیگابایت‌هایی که مشتری برای سرویسش انتخاب می‌کند.',
    unitPrice: 'قیمت هر گیگابایت',
    unit: 'گیگابایت',
    most: PACKAGE.MAX_GB,
    amount: formatGb,
    example: '50',
    examples: '10, 50, 100',
    fields: { tiers: 'custom_traffic_tiers', min: 'custom_traffic_min', max: 'custom_traffic_max', options: 'custom_traffic_options' },
  },
  days: {
    title: 'مدت',
    icon: CalendarDays,
    about: 'روزهایی که سرویس از اولین اتصال کار می‌کند.',
    unitPrice: 'قیمت هر روز',
    unit: 'روز',
    most: PACKAGE.MAX_DAYS,
    amount: formatDays,
    example: '30',
    examples: '30, 60, 90',
    fields: { tiers: 'custom_days_tiers', min: 'custom_days_min', max: 'custom_days_max', options: 'custom_days_options' },
  },
}

type HostForm = Pick<Form<CustomServicesDraft>, 'values' | 'set' | 'error'>

/** The tiers' currency as the list has it, and what a price in it comes to in whole Toman now (null without a usable rate). */
interface TierPricing {
  currency: CurrencyOption
  toman: (amount: string) => string | null
  /** The currencies are not read yet (or could not be): nothing is said of the rate. */
  unread: boolean
}

/**
 * The `custom_services` bot-settings group (main shop only): the switch, the currency the tiers are written in, the GB's
 * and the days' price tiers with their bounds and the amounts offered as buttons, the devices of a built service, the
 * servers it is built on — the numbers held while the switch is off — and a calculator of what a customer pays for what
 * they build, from the tiers as typed (in Toman at the currency's rate now). A change of currency empties the tiers'
 * prices, to be written in the new one.
 */
export function CustomServicesCard({ settings }: { settings: BotSettingsData }) {
  const saved = customServicesDraft(settings)
  const currencies = useCurrencies()
  const group = useBotSettingsGroup(saved, (body) => api.put('/bot/settings/custom_services', body), {
    request: customServicesRequest,
    reads: (values) => customServicesRead(values, currencies.of(values.custom_currency)),
  })
  const { values, set, patch, error } = group
  const devices = wholeNumberOf(values.custom_devices)
  // While nothing is built its prices and numbers wait as they are kept, held; one changed stays open, as the save still
  // carries it.
  const held = useHeldWhile(!values.custom_enabled, group, saved)
  const currency = currencies.of(values.custom_currency)
  const pricing: TierPricing = { currency, toman: (amount) => tomanNow(amount, currency, 1), unread: !currencies.read }

  // Another currency: the tiers' prices were the old one's — emptied, to be written again; their starts stay.
  const choose = (code: CurrencyCode) => {
    if (code === values.custom_currency) return
    patch({ custom_currency: code, custom_traffic_tiers: tiersWithoutPrices(values.custom_traffic_tiers), custom_days_tiers: tiersWithoutPrices(values.custom_days_tiers) })
  }

  return (
    <SectionCard
      form={group}
      title="تنظیمات سرویس دلخواه"
      description="مشتری حجم و مدت سرویسش را خودش انتخاب می‌کند و قیمت هر کدام با پله‌های قیمت آن حساب می‌شود؛ قیمت حجم و قیمت مدت با هم جمع می‌شوند و تخفیف‌های مشتری از آن کم می‌شود."
    >
      <SwitchRow
        label="سرویس دلخواه فعال باشد"
        hint="روشن که باشد، در ربات زیر پلن‌ها دکمه «ساخت سرویس دلخواه» می‌آید و وب‌سایت هم آن را می‌فروشد — تا وقتی هر دو قیمت پله دارند و یکی از سرورهای انتخاب‌شده مشتری تازه می‌گیرد."
        checked={values.custom_enabled}
        onCheckedChange={(checked) => set('custom_enabled', checked)}
        error={error('custom_enabled')}
      />

      <CurrencyPicker
        id="custom_currency"
        label="ارز قیمت"
        value={values.custom_currency}
        onChange={choose}
        saved={saved.custom_currency}
        currencies={currencies.list}
        chosen={currency}
        error={error('custom_currency')}
        disabled={held('custom_currency')}
        hint="قیمت پله‌ها به همین ارز نوشته می‌شود و مشتری به تومان می‌پردازد: قیمت حجم و مدت به این ارز جمع و با نرخ فعلی آن به تومان (گرد به بالا) حساب می‌شود، و تا نرخ آن آماده نباشد سرویس دلخواه فروخته نمی‌شود. با عوض کردن ارز، قیمت پله‌ها پاک می‌شود تا به ارز تازه نوشته شود؛ همان عددهای قبلی پذیرفته نمی‌شوند."
      />

      <div className="@container">
        <div className="grid gap-4 @xl:grid-cols-2">
          <QuantityPart kind="traffic" form={group} held={held} pricing={pricing} />
          <QuantityPart kind="days" form={group} held={held} pricing={pricing} />
        </div>
      </div>

      <FormPart icon={Server} title="سرور و کاربر" about="سرویس روی همه اینباندهای قابل فروش سروری ساخته می‌شود که مشتری انتخاب می‌کند؛ اگر فقط یک سرور در دسترس باشد، انتخاب سرور پرسیده نمی‌شود.">
        <Field
          id="custom_devices"
          label="تعداد کاربر هم‌زمان"
          error={error('custom_devices')}
          hint={devices === null ? `بین 0 تا ${CUSTOM_SERVICE_SETTINGS.MAX_DEVICES}` : devices === 0 ? '0 یعنی نامحدود.' : `هر سرویس دلخواه ${formatDevices(devices)}.`}
        >
          <Input
            dir="ltr"
            inputMode="numeric"
            autoComplete="off"
            value={values.custom_devices}
            onChange={(e) => set('custom_devices', e.target.value)}
            disabled={held('custom_devices')}
            className="max-w-32"
          />
        </Field>
        <ServerChoice value={values.custom_servers} onChange={(ids) => set('custom_servers', ids)} error={error('custom_servers')} />
      </FormPart>

      <PriceCalculator draft={values} pricing={pricing} />
    </SectionCard>
  )
}

/**
 * One quantity's prices: its tiers, the bounds a customer builds within and the amounts offered as buttons — each held
 * while it waits (`held`).
 */
function QuantityPart({ kind, form, held, pricing }: { kind: QuantityKind; form: HostForm; held: (field: keyof CustomServicesDraft) => boolean; pricing: TierPricing }) {
  const id = useId()
  const words = QUANTITIES[kind]
  const { values, set, error } = form
  const field = words.fields
  const { currency } = pricing
  const offered = offeredOf(values[field.tiers], values[field.min], values[field.max], values[field.options], currency)
  // «تومان», or another currency by its unit, set apart.
  const toman = currency.code === TOMAN
  const unitName = toman ? 'تومان' : isolate(currencyUnit(currency.code))

  return (
    <FormPart icon={words.icon} title={words.title} about={words.about}>
      {/* Tiers may be typed in any order (the server keeps them smallest first); a row with both blank is nothing. */}
      <PricedRowsEditor
        label={words.unitPrice}
        // The price's unit is the column's heading («قیمت هر گیگابایت (تومان)», «… (USDT)»): the words say none.
        description={`هر پله: از چند ${words.unit} به بالا، و هر ${words.unit} به چه قیمتی. همه ${words.unit}‌ها با قیمت پله‌ای حساب می‌شوند که عدد مشتری در آن است.`}
        error={error(field.tiers)}
        rows={values[field.tiers]}
        onChange={(rows) => set(field.tiers, rows)}
        amount="from"
        headings={{ amount: `از (${words.unit})`, price: `قیمت هر ${words.unit} (${unitName})` }}
        wide
        names={(place) => {
          const row = `پله ${place}`
          return { row, amount: `${row}: از (${words.unit})`, price: `${row}: قیمت هر ${words.unit} (${unitName})` }
        }}
        example={words.example}
        decimals={!toman}
        noun="پله"
        most={TIER_PRICES.MOST}
        empty="بدون پله قیمت، سرویس دلخواه فروخته نمی‌شود."
        disabled={held(field.tiers)}
      />
      <div className="grid grid-cols-2 gap-3">
        <Field id={`${id}-min`} label={`کمترین (${words.unit})`} error={error(field.min)}>
          <Input dir="ltr" inputMode="numeric" autoComplete="off" value={values[field.min]} onChange={(e) => set(field.min, e.target.value)} disabled={held(field.min)} />
        </Field>
        <Field id={`${id}-max`} label={`بیشترین (${words.unit})`} error={error(field.max)}>
          <Input dir="ltr" inputMode="numeric" autoComplete="off" value={values[field.max]} onChange={(e) => set(field.max, e.target.value)} disabled={held(field.max)} />
        </Field>
      </div>
      <Field
        id={`${id}-options`}
        label={`دکمه‌های پیشنهادی (${words.unit})`}
        error={error(field.options)}
        hint={
          offered
            ? `${buttonsWords(offered, words)} — مشتری عدد دیگری بین کمترین و بیشترین را هم می‌نویسد.`
            : `عددها را با کاما جدا کنید (حداکثر ${EXTRA_OPTIONS.MOST} دکمه، بین 1 تا ${words.most})؛ خالی یعنی مشتری عدد را خودش می‌نویسد.`
        }
      >
        <Input dir="ltr" autoComplete="off" placeholder={words.examples} value={values[field.options]} onChange={(e) => set(field.options, e.target.value)} disabled={held(field.options)} />
      </Field>
    </FormPart>
  )
}

/** An amount of the tiers' currency in words: Toman as money, another currency Latin and set apart. */
function amountWords(amount: string, currency: Pick<CurrencyOption, 'code'>): string {
  const words = formatIn(amount, currency)
  return currency.code === TOMAN ? words : isolate(words)
}

/**
 * The buttons the bot shows of the amounts typed — and those it leaves out, outside what a customer may build (the least
 * never below the first tier), and why —, as the server offers them (CustomServices::options()).
 */
function buttonsWords({ shown, left, bounds }: Offered, words: QuantityWords): string {
  const buttons = shown.length > 0 ? `دکمه‌ها: ${shown.map(words.amount).join('، ')}` : 'دکمه‌ای نشان داده نمی‌شود'
  const out = bounds !== null && left.length > 0 ? `؛ ${left.map(words.amount).join('، ')} نشان داده نمی‌شود، چون مشتری بین ${bounds.least} تا ${bounds.most} ${words.unit} می‌سازد` : ''
  return `${buttons}${out}`
}

/** Why no service is ever built on the server, beside one ticked before; null where one may be (CustomServices::never()). */
const never = (server: ServerRow) => (server.capabilities.packages === true ? 'این سرور پکیجی است؛ سرویس دلخواه روی آن ساخته نمی‌شود.' : noQuota(server.capabilities) ? NO_QUOTA_BUILT : null)

/**
 * The servers a service may be built on, ticked among the shop's servers; one that cannot sell now says why beside it.
 * One that sells fixed packages, or whose panel holds no traffic limit, takes no service built (CustomServices::never()):
 * left out — or, ticked before it turned into one, shown so, for the save to go once it is unticked. While the shop's
 * servers are read, or could not be, the list says so.
 */
function ServerChoice({ value, onChange, error }: { value: number[]; onChange: (ids: number[]) => void; error?: string }) {
  const query = useQuery(serversQuery)
  const servers = (query.data?.servers ?? []).filter((server) => never(server) === null || value.includes(server.id))
  const options = servers.map((server) => ({
    value: server.id,
    label: server.name,
    hint: never(server) ?? (server.unsellable_reason === null ? undefined : 'الان نمی‌فروشد'),
  }))
  // A server ticked before it was deleted is shown unticked: kept until the list is changed, its id names no server the
  // builder offers.
  const known = value.filter((id) => servers.some((server) => server.id === id))

  return (
    <CheckList
      label="سرورها"
      hint="مشتری روی یکی از این سرورها سرویس می‌سازد؛ سروری که الان نمی‌فروشد (خاموش، پر یا بدون لینک اشتراک) به مشتری نشان داده نمی‌شود."
      options={options}
      value={servers.length === 0 ? value : known}
      onChange={onChange}
      error={error}
      {...optionsRead(query, 'سرورها')}
    />
  )
}

/**
 * What a customer pays for the GB and days typed here — before their discounts —, from the tiers as typed now: in Toman,
 * at the tiers' currency's rate now when it is another (each line, and the sum in that currency beside it); in that
 * currency alone while its rate is not usable.
 */
function PriceCalculator({ draft, pricing }: { draft: CustomServicesDraft; pricing: TierPricing }) {
  const id = useId()
  const [gb, setGb] = useState('50')
  const [days, setDays] = useState('30')
  const { currency } = pricing
  const price = customPrice(draft, gb, days, currency, pricing.toman)
  const foreign = currency.code !== TOMAN
  // A line's sum as charged: its Toman when it can be said, else in the currency.
  const line = (toman: string | undefined, exact: string) => (toman !== undefined ? formatMoney(toman) : amountWords(exact, currency))

  return (
    <FormPart icon={Calculator} title="ماشین حساب قیمت" about="قیمتی که مشتری برای این حجم و مدت می‌بیند، پیش از تخفیف‌هایش؛ با همین پله‌ها و مرزها، حتی پیش از ذخیره.">
      <div className="grid grid-cols-2 gap-3">
        <Field id={`${id}-gb`} label="حجم (گیگابایت)" hint={'refusals' in price ? price.refusals.traffic : undefined}>
          <Input dir="ltr" inputMode="numeric" autoComplete="off" value={gb} onChange={(e) => setGb(e.target.value)} />
        </Field>
        <Field id={`${id}-days`} label="مدت (روز)" hint={'refusals' in price ? price.refusals.days : undefined}>
          <Input dir="ltr" inputMode="numeric" autoComplete="off" value={days} onChange={(e) => setDays(e.target.value)} />
        </Field>
      </div>
      <div aria-live="polite">
        {'exact' in price && (
          <>
            <dl aria-label="قیمت سرویس" className="grid gap-1 text-footnote">
              <div className="flex justify-between gap-3">
                <dt className="text-muted-foreground">{`${formatGb(price.traffic.quantity)} × ${amountWords(price.traffic.unit, currency)}`}</dt>
                <dd className="tabular">{line(price.toman?.traffic, price.traffic.total)}</dd>
              </div>
              <div className="flex justify-between gap-3">
                <dt className="text-muted-foreground">{`${formatDays(price.days.quantity)} × ${amountWords(price.days.unit, currency)}`}</dt>
                <dd className="tabular">{line(price.toman?.days, price.days.total)}</dd>
              </div>
              <div className="flex justify-between gap-3 border-t border-border pt-1 text-body font-medium">
                <dt>{`سرویس ${formatNumber(price.traffic.quantity)} گیگابایتی ${formatNumber(price.days.quantity)} روزه`}</dt>
                <dd className="tabular">{line(price.toman?.total, price.exact)}</dd>
              </div>
            </dl>
            {foreign && !(price.toman === null && pricing.unread) && (
              <p className="mt-1 text-footnote text-muted-foreground">
                {price.toman === null
                  ? `نرخ ${currency.name} الان آماده نیست؛ تا آماده نشود سرویس دلخواه فروخته نمی‌شود.`
                  : `${amountWords(price.exact, currency)} با نرخ فعلی، یک‌جا به تومان گرد به بالا شده است.`}
              </p>
            )}
          </>
        )}
      </div>
    </FormPart>
  )
}
