import { Dices } from 'lucide-react'
import { useBotSettingsGroup } from '@/components/bot/settings/use-bot-settings-group'
import { CustomerPriceHint } from '@/components/customer-price-hint'
import { Field, FormPart } from '@/components/field'
import { MoneyField } from '@/components/money-field'
import { SectionCard } from '@/components/section-card'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api } from '@/lib/api'
import type { BotRefundsSettingsRequest, BotSettingsData, BotWalletSettingsRequest, RefundBasis } from '@/lib/api-types'
import { formatMoney, formatPercent, wholeNumberOf, wholesOf } from '@/lib/format'
import { WALLET_SETTINGS } from '@/lib/limits'
import type { PriceSurface } from '@/lib/price-display'
import { REFUND_BASIS } from '@/lib/statuses'
import { asNumbers, asSet } from '@/lib/use-form'

/** «کیف پول»: the top-ups, then «بازگشت وجه» — two groups, a card each. */
export function WalletSection({ settings }: { settings: BotSettingsData }) {
  return (
    <>
      <TopUpsCard settings={settings} />
      <RefundsCard settings={settings} />
    </>
  )
}

/**
 * Where customers see the amounts offered: in the bot in its messages' display — the one a typed amount is read in on the
 * same screen (TopUpHandler) —, and the mini app's.
 */
const PRESET_SURFACES: readonly PriceSurface[] = ['bot_messages', 'web']

/**
 * The top-up amounts: the smallest the bot accepts, the buttons it offers before "any amount" — the presets and those
 * drawn at random within a range —, and the small random sum added to a card-to-card top-up so its receipt is told apart.
 */
function TopUpsCard({ settings }: { settings: BotSettingsData }) {
  const group = useBotSettingsGroup(
    {
      topup_min: String(settings.topup_min),
      topup_presets: settings.topup_presets.join(', '),
      topup_random_count: String(settings.topup_random_count),
      topup_random_min: String(settings.topup_random_min),
      topup_random_max: String(settings.topup_random_max),
      topup_random_round: String(settings.topup_random_round),
      topup_unique_max: String(settings.topup_unique_max),
    } satisfies BotWalletSettingsRequest,
    (values) => api.put('/bot/settings/wallet', values),
    // A number is what the server reads of it («۵۰٬۰۰۰» is 50000), and the amounts offered as it keeps them, each once in
    // its own order: the same typed otherwise is no change.
    { reads: (values) => asNumbers({ ...values, topup_presets: asSet(wholesOf(values.topup_presets) ?? [values.topup_presets.trim()]) }) },
  )
  const { values, set, error } = group
  // What the typed amounts read as, under them — read as the server reads its whole numbers (a comma between groups of
  // three sets thousands apart), and nothing said of what it would refuse —, and what customers see of them.
  const presets = wholesOf(values.topup_presets) ?? []

  return (
    <SectionCard form={group} title="کیف پول" description="مبلغ‌های شارژ کیف پول در ربات و سایت. مشتری یکی از مبلغ‌های پیشنهادی یا تصادفی را می‌زند یا مبلغ دلخواه را تایپ می‌کند.">
      <div className="grid gap-4 sm:grid-cols-[1fr_2fr]">
        <MoneyField
          id="wallet_topup_min"
          label="حداقل مبلغ شارژ (تومان)"
          value={values.topup_min}
          onChange={(amount) => set('topup_min', amount)}
          reads={wholeNumberOf}
          error={error('topup_min')}
          hint="کمتر از این مبلغ پذیرفته نمی‌شود."
        />
        <Field
          id="wallet_topup_presets"
          label="مبلغ‌های پیشنهادی (تومان)"
          error={error('topup_presets')}
          hint={
            presets.length > 0 ? (
              <>
                {presets.map((amount) => formatMoney(amount)).join(' · ')}
                <CustomerPriceHint amounts={presets} surfaces={PRESET_SURFACES} />
              </>
            ) : (
              'با کاما جدا کنید؛ خالی باشد فقط «مبلغ دلخواه» می‌ماند.'
            )
          }
        >
          <Input dir="ltr" autoComplete="off" placeholder="50000, 100000, 200000, 500000" value={values.topup_presets} onChange={(e) => set('topup_presets', e.target.value)} />
        </Field>
      </div>

      <FormPart
        icon={Dices}
        title="دکمه‌های مبلغ تصادفی"
        about="کنار مبلغ‌های پیشنهادی، دکمه‌هایی با مبلغ تصادفی. هر بار که صفحه شارژ باز می‌شود، مبلغ این دکمه‌ها عوض می‌شود: مبلغ‌هایی گردشده بین کمترین و بیشترین، که نه تکراری‌اند و نه برابر یکی از مبلغ‌های پیشنهادی."
      >
        <div className="grid gap-4 sm:grid-cols-2">
          <Field id="wallet_topup_random_count" label="تعداد دکمه‌ها" error={error('topup_random_count')} hint={`0 یعنی بدون دکمه تصادفی؛ حداکثر ${WALLET_SETTINGS.RANDOM_BUTTONS_MOST}.`}>
            <Input dir="ltr" inputMode="numeric" value={values.topup_random_count} onChange={(e) => set('topup_random_count', e.target.value)} />
          </Field>
          <MoneyField
            id="wallet_topup_random_round"
            label="گرد کردن (تومان)"
            value={values.topup_random_round}
            onChange={(amount) => set('topup_random_round', amount)}
            reads={wholeNumberOf}
            error={error('topup_random_round')}
            hint="مثلا 1000 یعنی مبلغ‌ها هزار تومانی گرد می‌شوند."
          />
          <MoneyField
            id="wallet_topup_random_min"
            label="کمترین مبلغ تصادفی (تومان)"
            value={values.topup_random_min}
            onChange={(amount) => set('topup_random_min', amount)}
            reads={wholeNumberOf}
            error={error('topup_random_min')}
            hint="کمتر از حداقل مبلغ شارژ نمی‌شود."
          />
          <MoneyField
            id="wallet_topup_random_max"
            label="بیشترین مبلغ تصادفی (تومان)"
            value={values.topup_random_max}
            onChange={(amount) => set('topup_random_max', amount)}
            reads={wholeNumberOf}
            error={error('topup_random_max')}
            hint="کمتر از کمترین مبلغ تصادفی نمی‌شود."
          />
        </div>
      </FormPart>

      <MoneyField
        id="wallet_topup_unique_max"
        label="مبلغ تصادفی افزوده به شارژ کارت به کارت (تومان)"
        value={values.topup_unique_max}
        onChange={(amount) => set('topup_unique_max', amount)}
        // Past the most the server takes, the line is the hint with that bound: nothing is said of what it would refuse.
        reads={(typed) => {
          const amount = wholeNumberOf(typed)
          return amount !== null && amount <= WALLET_SETTINGS.UNIQUE_MAX ? amount : null
        }}
        error={error('topup_unique_max')}
        says={(money) =>
          `به هر شارژ کیف پول با کارت به کارت، مبلغی تصادفی بین ۱ تا ${money} اضافه می‌شود تا هر واریز مبلغی متفاوت داشته باشد و رسیدش راحت پیدا شود؛ مشتری همه مبلغ را واریز می‌کند و همه به کیف پولش می‌رود.`
        }
        hint={`0 یعنی خاموش. روشن که باشد، به هر شارژ کیف پول با کارت به کارت مبلغی تصادفی (تا ${WALLET_SETTINGS.UNIQUE_MAX} تومان) اضافه می‌شود تا هر واریز مبلغی متفاوت داشته باشد و رسیدش راحت پیدا شود.`}
        inputClassName="sm:max-w-xs"
      />
    </SectionCard>
  )
}

/** Each rule of what is left of a deleted service, in the order offered, with what it means. */
const BASES: { basis: RefundBasis; about: string }[] = [
  { basis: 'both', about: 'از حجم و زمان باقی‌مانده هر کدام کمتر است حساب می‌شود: مشتری‌ای که بیشتر حجمش را مصرف کرده، به اندازه حجم باقی‌مانده‌اش پول پس می‌گیرد.' },
  { basis: 'time', about: 'فقط روزهای باقی‌مانده حساب می‌شود، هر چقدر هم از حجم مصرف شده باشد.' },
  { basis: 'traffic', about: 'فقط حجم مصرف‌نشده حساب می‌شود، هر چقدر هم از مدت سرویس گذشته باشد.' },
]

/**
 * The example the card works out by the rule and fee typed: a 200٬000 Toman service with 60٪ of its traffic and 40٪ of
 * its time left — in whole numbers, one division rounded down, as the server works out the amount (no float's 15٬999).
 */
function refundExample(basis: RefundBasis, fee: number | null): string {
  const share = basis === 'traffic' ? 60 : 40
  const percent = fee === null || fee > 100 ? 0 : fee
  const back = Math.floor((200_000 * share * (100 - percent)) / 10_000)
  return `مثال: سرویس ${formatMoney(200_000)} با ${formatPercent(60)} حجم و ${formatPercent(40)} زمان باقی‌مانده؛ ${formatPercent(share)} از مبلغ${percent > 0 ? `، منهای ${formatPercent(percent)} کارمزد` : ''}: ${formatMoney(back)} به کیف پول مشتری برمی‌گردد.`
}

/**
 * «بازگشت وجه»: when support deletes a service (in the panel or the bot), what of what was paid for its current period
 * the delete offers to give back to the customer's wallet — by what is left of its traffic and time, less a fee. Support
 * sees the amount with its breakdown and may change it, or give nothing back.
 */
function RefundsCard({ settings }: { settings: BotSettingsData }) {
  const group = useBotSettingsGroup(
    { refund_basis: settings.refund_basis, refund_fee_percent: String(settings.refund_fee_percent) } satisfies BotRefundsSettingsRequest,
    (values) => api.put('/bot/settings/refunds', values),
    { reads: asNumbers },
  )
  const { values, set, error } = group
  const about = BASES.find((item) => item.basis === values.refund_basis)?.about

  return (
    <SectionCard
      form={group}
      title="بازگشت وجه"
      description="وقتی پشتیبانی سرویسی را حذف می‌کند (در پنل یا ربات)، می‌تواند بخشی از آنچه مشتری برای دوره فعلی آن پرداخته به کیف پولش برگرداند. مبلغ پیشنهادی با این قاعده حساب می‌شود و پشتیبانی پیش از حذف آن را با جزئیاتش می‌بیند و می‌تواند تغییرش دهد یا چیزی برنگرداند."
    >
      <Field
        id="refund_basis"
        label="مبنای محاسبه"
        error={error('refund_basis')}
        hint="سهمی از مبلغ پرداخت‌شده که برمی‌گردد. با «کمتر حجم و زمان باقی‌مانده»، سرویس با حجم نامحدود یا بدون پایان فقط با آن دیگری حساب می‌شود؛ با «فقط زمان» یا «فقط حجم»، سرویسی که آن را ندارد (بدون پایان، یا با حجم نامحدود) چیزی پس نمی‌گیرد."
      >
        {(control) => (
          <Select
            value={values.refund_basis}
            onValueChange={(picked) => {
              const basis = BASES.find((item) => item.basis === picked)?.basis
              if (basis) set('refund_basis', basis)
            }}
          >
            <SelectTrigger {...control} className="w-full sm:max-w-72">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {BASES.map(({ basis }) => (
                <SelectItem key={basis} value={basis}>
                  {REFUND_BASIS[basis]}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        )}
      </Field>
      {about && <p className="-mt-2 text-footnote text-muted-foreground">{about}</p>}
      <Field id="refund_fee_percent" label="کسر کارمزد (٪)" error={error('refund_fee_percent')} hint="این درصد از مبلغ محاسبه‌شده کم می‌شود؛ 0 یعنی بدون کارمزد، حداکثر 100.">
        <Input dir="ltr" inputMode="numeric" value={values.refund_fee_percent} onChange={(e) => set('refund_fee_percent', e.target.value)} className="sm:max-w-40" />
      </Field>
      <p className="rounded-lg bg-fill px-3 py-2.5 text-footnote text-muted-foreground">{refundExample(values.refund_basis, wholeNumberOf(values.refund_fee_percent))}</p>
    </SectionCard>
  )
}
