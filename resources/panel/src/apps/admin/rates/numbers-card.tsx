import { RATES_MOVE, RATES_TIMEOUT_MS } from '@/apps/admin/rates/rates-api'
import { Field } from '@/components/field'
import { SectionCard } from '@/components/section-card'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api } from '@/lib/api'
import type { Rates, RatesResponse, RatesSettingsRequest } from '@/lib/api-types'
import { formatMoney } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { asNumbers } from '@/lib/use-form'
import { useSettingsGroup } from '@/lib/use-settings-group'

/** The global numbers as the form holds them: each as typed, the rounding step as its choice. */
interface Draft {
  rounding_step: string
  threshold: string
  max_age_hours: string
  spike: string
  agreement: string
}

function draftOf({ settings }: Rates): Draft {
  return {
    rounding_step: String(settings.rounding_step),
    threshold: settings.threshold,
    max_age_hours: String(settings.max_age_hours),
    spike: settings.spike,
    agreement: settings.agreement,
  }
}

/**
 * The numbers every currency's rate is judged by (RateSettings): how its Toman prices are rounded, how far the live
 * rate moves before prices follow, how old a rate may grow, how far a new one may jump before it is held for the owner,
 * and how near two sources must agree for a first rate. Saved together (a part of the settings), between two readings.
 */
export function RateNumbersCard({ rates }: { rates: Rates }) {
  const group = useSettingsGroup<Draft, RatesResponse, RatesResponse, RatesSettingsRequest>({
    save: (body) => api.patch('/rates/settings', body, { timeoutMs: RATES_TIMEOUT_MS }),
    request: (values) => ({ ...values, rounding_step: Number(values.rounding_step) }),
    queryKey: queryKeys.rates,
    apply: (_current, result) => result,
    initial: draftOf(rates),
    saved: 'تنظیمات نرخ ارز ذخیره شد',
    // The step moves every price written in a currency.
    invalidates: RATES_MOVE,
    reads: asNumbers,
  })
  const { values, set, error } = group

  return (
    <SectionCard
      form={group}
      title="قاعده‌های نرخ"
      description="این عددها برای همه ارزها یکی است: قیمت تومانی چیزهایی که به ارز نوشته شده‌اند چطور گرد شود، نرخ چقدر جابه‌جا شود تا قیمت‌ها دنبالش بروند، و کی نرخی قدیمی، مشکوک یا قابل اعتماد است."
    >
      <div className="grid gap-5 sm:grid-cols-2">
        <Field
          id="rates_rounding_step"
          label="گرد کردن قیمت تومانی"
          error={error('rounding_step')}
          hint="قیمت تومانی پلنی که به ارز دیگری قیمت دارد، رو به بالا تا مضربی از این مبلغ گرد می‌شود. قیمت خرید اضافه و سرویس دلخواه همیشه فقط به تومان کامل گرد می‌شود."
        >
          {(control) => (
            <Select value={values.rounding_step} onValueChange={(step) => set('rounding_step', step)}>
              <SelectTrigger {...control} className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {rates.roundings.map((step) => (
                  <SelectItem key={step} value={String(step)}>
                    {step === 1 ? 'بدون گرد کردن' : formatMoney(step)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
        </Field>
        <Field
          id="rates_threshold"
          label="آستانه تغییر قیمت (درصد)"
          error={error('threshold')}
          hint="قیمت‌ها فقط وقتی دنبال نرخ تازه می‌روند که این‌قدر از نرخ قیمت‌گذاری فاصله بگیرد، تا با هر جابه‌جایی کوچک عوض نشوند؛ 0 یعنی با هر تغییر. باید کمتر از حد جهش باشد."
        >
          <Input dir="ltr" inputMode="decimal" autoComplete="off" value={values.threshold} onChange={(e) => set('threshold', e.target.value)} />
        </Field>
        <Field
          id="rates_max_age_hours"
          label="حداکثر عمر نرخ (ساعت)"
          error={error('max_age_hours')}
          hint="نرخی که این‌قدر به‌روز نشود قدیمی است: هر چه به آن ارز قیمت دارد تا نرخ تازه فروخته نمی‌شود و گروه گزارش‌ها خبردار می‌شود. بین 1 تا 72 و دست‌کم دو برابر فاصله اجرای «به‌روزرسانی نرخ ارز»؛ نرخ دستی کهنه نمی‌شود."
        >
          <Input dir="ltr" inputMode="numeric" autoComplete="off" value={values.max_age_hours} onChange={(e) => set('max_age_hours', e.target.value)} />
        </Field>
        <Field
          id="rates_spike"
          label="حد جهش نرخ (درصد)"
          error={error('spike')}
          hint="نرخ تازه‌ای که بیش از این با نرخ پذیرفته‌شده فاصله داشته باشد نگه داشته می‌شود تا آن را بپذیرید؛ تا آن موقع با نرخ قبلی فروخته می‌شود. بین 1 تا 100."
        >
          <Input dir="ltr" inputMode="decimal" autoComplete="off" value={values.spike} onChange={(e) => set('spike', e.target.value)} />
        </Field>
        <Field
          id="rates_agreement"
          label="توافق منبع‌ها برای اولین نرخ (درصد)"
          error={error('agreement')}
          hint="اولین نرخ یک ارز خودش پذیرفته می‌شود که دو منبعش حداکثر این‌قدر با هم فاصله داشته باشند؛ وگرنه منتظر پذیرفتن شما می‌ماند. بین 0.1 تا 20."
        >
          <Input dir="ltr" inputMode="decimal" autoComplete="off" value={values.agreement} onChange={(e) => set('agreement', e.target.value)} />
        </Field>
      </div>
    </SectionCard>
  )
}
