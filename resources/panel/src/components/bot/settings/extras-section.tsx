import { useBotSettingsGroup, useHeldWhile } from '@/components/bot/settings/use-bot-settings-group'
import { CurrencyPicker } from '@/components/currencies/currency-picker'
import { useCurrencies } from '@/components/currencies/use-currencies'
import { extraPricesAs, extraPricesIn, extraPricesRead, extraPricesRequest, shopExtraPricesDraft, withoutPrices, type ExtraPricesAs, type ListPricing } from '@/components/extras/draft'
import { ExtraPricesFields } from '@/components/extras/extra-prices-fields'
import { SectionCard } from '@/components/section-card'
import { SwitchRow } from '@/components/switch-row'
import { api } from '@/lib/api'
import type { BotExtrasSettingsRequest, BotSettingsData, CurrencyCode } from '@/lib/api-types'
import { tomanNow } from '@/lib/currencies'

/** The shop's price list's names in the bot settings: each field of a price list, `extra_` before it. */
const PREFIX = 'extra_'

/** The card's draft: the switch, the list's currency, and the shop's price list under the names the server keeps — and refuses — it by. */
type Values = { extras_enabled: boolean; extras_currency: CurrencyCode } & ExtraPricesAs<typeof PREFIX>

function draftOf(settings: BotSettingsData): Values {
  return { extras_enabled: settings.extras_enabled, extras_currency: settings.extras_currency, ...extraPricesAs(PREFIX, shopExtraPricesDraft(settings)) }
}

/** The group as its PUT sends it: the switch, the list's currency, and the price list as typed — the rows that say something. */
function requestOf(values: Values): BotExtrasSettingsRequest {
  const prices = extraPricesRequest(extraPricesIn(PREFIX, values))
  return {
    extras_enabled: values.extras_enabled,
    extras_currency: values.extras_currency,
    extra_traffic_price: prices.traffic_price,
    extra_traffic_options: prices.traffic_options,
    extra_traffic_min: prices.traffic_min,
    extra_traffic_max: prices.traffic_max,
    extra_time_price: prices.time_price,
    extra_time_options: prices.time_options,
    extra_time_min: prices.time_min,
    extra_time_max: prices.time_max,
    extra_devices_price: prices.devices_price,
    extra_devices_options: prices.devices_options,
    extra_devices_min: prices.devices_min,
    extra_devices_max: prices.devices_max,
  }
}

/**
 * «حجم، زمان و کاربر اضافه» («خرید اضافه» in the menu): whether customers may buy extra traffic, time and devices for a
 * service, the currency the shop's price list is written in, and the list itself (a plan may replace it with its own) —
 * held while the switch is off. A list in another currency sells at its rate now, each price to whole Toman; a change of
 * currency empties its prices, to be written in the new one.
 */
export function ExtrasSection({ settings }: { settings: BotSettingsData }) {
  const saved = draftOf(settings)
  const currencies = useCurrencies()
  const group = useBotSettingsGroup(saved, (body) => api.put('/bot/settings/extras', body), {
    request: requestOf,
    reads: (values) => ({ extras_enabled: values.extras_enabled, extras_currency: values.extras_currency, ...extraPricesRead(extraPricesIn(PREFIX, values), currencies.of(values.extras_currency)) }),
  })
  const { values, set, patch, error } = group
  // While nothing is sold the prices wait as they are kept, held; one changed stays open, as the save still carries it.
  const held = useHeldWhile(!values.extras_enabled, group, saved)
  const currency = currencies.of(values.extras_currency)
  const pricing: ListPricing = { currency, toman: (amount) => tomanNow(amount, currency, 1), unread: !currencies.read }

  // Another currency: the prices typed were the old one's — emptied, to be written again.
  const choose = (code: CurrencyCode) => {
    if (code === values.extras_currency) return
    patch({ extras_currency: code, ...extraPricesAs(PREFIX, withoutPrices(extraPricesIn(PREFIX, values))) })
  }

  return (
    <SectionCard
      form={group}
      title="حجم، زمان و کاربر اضافه"
      description="مشتری برای سرویسی که دارد، جدا از تمدید، حجم، زمان یا کاربر بیشتر می‌خرد؛ هر کدام جدا، از صفحه همان سرویس در ربات و وب‌سایت. قیمت‌های اینجا برای همه پلن‌هاست، مگر پلنی که قیمت‌های خودش را دارد (فرم پلن، بخش «خرید اضافه»)."
    >
      <SwitchRow
        label="فروش حجم، زمان و کاربر اضافه"
        hint="خاموش که باشد، هیچ‌کدام فروخته نمی‌شود: نه با این قیمت‌ها و نه با قیمت‌های خود پلن‌ها."
        checked={values.extras_enabled}
        onCheckedChange={(checked) => set('extras_enabled', checked)}
        error={error('extras_enabled')}
      />
      <CurrencyPicker
        id="extras_currency"
        label="ارز قیمت"
        value={values.extras_currency}
        onChange={choose}
        saved={settings.extras_currency}
        currencies={currencies.list}
        chosen={currency}
        error={error('extras_currency')}
        disabled={held('extras_currency')}
        hint="قیمت‌های این فهرست به همین ارز نوشته می‌شوند و مشتری به تومان می‌پردازد: هر قیمت با نرخ فعلی این ارز به تومان (گرد به بالا) حساب می‌شود، و تا نرخ آن آماده نباشد چیزی از این فهرست فروخته نمی‌شود. با عوض کردن ارز، قیمت‌ها پاک می‌شوند تا به ارز تازه نوشته شوند؛ همان عددهای قبلی پذیرفته نمی‌شوند."
      />
      <ExtraPricesFields form={group} prefix={PREFIX} held={(field) => held(`${PREFIX}${field}`)} pricing={pricing} />
    </SectionCard>
  )
}
