import { useBotSettingsGroup } from '@/components/bot/settings/use-bot-settings-group'
import { Field } from '@/components/field'
import { MoneyField } from '@/components/money-field'
import { WalletOffNotice } from '@/components/payments/wallet-off-notice'
import { SectionCard } from '@/components/section-card'
import { SwitchRow } from '@/components/switch-row'
import { Input } from '@/components/ui/input'
import { api } from '@/lib/api'
import type { BotPaygSettingsRequest, BotSettingsData } from '@/lib/api-types'
import { amountDraft, wholeNumberOf } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { asNumbers } from '@/lib/use-form'

/**
 * «پرداخت به ازای مصرف» (the `payg` group): whether the shop sells its usage plans — off, none is offered while the
 * services sold go on being charged, as while its wallet is switched off (said here) —, the balance a service is switched
 * off at, the least a wallet line takes, the low-balance reminder and how long a service switched off for the wallet is
 * kept. Its plans are made on «پلن‌ها» (their kind, their price per GB); how often usage is read is the owner's
 * «زمان‌بندی کارها».
 */
export function PaygSection({ settings }: { settings: BotSettingsData }) {
  const group = useBotSettingsGroup(
    {
      payg_enabled: settings.payg_enabled,
      payg_stop_balance: amountDraft(settings.payg_stop_balance),
      payg_least_charge: amountDraft(settings.payg_least_charge),
      payg_warn_gb: String(settings.payg_warn_gb),
      payg_delete_after_days: String(settings.payg_delete_after_days),
    } satisfies BotPaygSettingsRequest,
    (values) => api.put('/bot/settings/payg', values),
    // Whether the usage plans are offered (their «در ربات دیده نمی‌شود»), and the services' meters (off or on by the
    // balance), read again.
    { reads: asNumbers, invalidates: [queryKeys.plans, queryKeys.subscriptions, queryKeys.everySubscription] },
  )
  const { values, set, error } = group

  return (
    <SectionCard
      form={group}
      title="پرداخت به ازای مصرف"
      description="سرویس پلن‌های «پرداخت به ازای مصرف» روی پنل سقف حجم و تاریخ پایان ندارد: مصرفش از پنل خوانده و با «قیمت هر گیگابایت» پلن از کیف پول مشتری برداشته می‌شود؛ وقتی موجودی تمام شود سرویس روی پنل خاموش می‌شود و بعد از شارژ دوباره روشن. این پلن‌ها را در «پلن‌ها» با نوع «پرداخت به ازای مصرف» می‌سازید. مصرف به‌طور پیش‌فرض هر دقیقه خوانده می‌شود؛ این فاصله را مالک فروشگاه در «تنظیمات پنل › زمان‌بندی کارها» تعیین می‌کند."
    >
      <SwitchRow
        label="فروش پلن‌های پرداخت به ازای مصرف"
        hint="روشن: این پلن‌ها در ربات، مینی‌اپ و وب‌سایت فروخته می‌شوند. خاموش: به مشتری تازه پیشنهاد نمی‌شوند، ولی سرویس‌هایی که قبلا ساخته شده‌اند مثل قبل کار می‌کنند و هزینه مصرفشان برداشته می‌شود."
        checked={values.payg_enabled}
        onCheckedChange={(checked) => set('payg_enabled', checked)}
        error={error('payg_enabled')}
      />
      {values.payg_enabled && <WalletOffNotice />}
      <div className="grid gap-4 sm:grid-cols-2">
        <MoneyField
          id="payg_stop_balance"
          label="موجودی خاموش شدن سرویس (تومان)"
          value={values.payg_stop_balance}
          onChange={(amount) => set('payg_stop_balance', amount)}
          reads={wholeNumberOf}
          error={error('payg_stop_balance')}
          hint="وقتی موجودی کیف پول مشتری (با اعتبار نماینده) به این مبلغ یا کمتر برسد، سرویس روی پنل خاموش می‌شود؛ حذف نمی‌شود و بعد از شارژ دوباره روشن می‌شود."
          zero="وقتی موجودی کیف پول تمام شود سرویس خاموش می‌شود."
          says={(money) => `در موجودی ${money} یا کمتر سرویس خاموش می‌شود.`}
        />
        <MoneyField
          id="payg_least_charge"
          label="کمترین مبلغ هر برداشت (تومان)"
          value={values.payg_least_charge}
          onChange={(amount) => set('payg_least_charge', amount)}
          reads={wholeNumberOf}
          error={error('payg_least_charge')}
          hint="هزینه مصرف جمع می‌شود تا به این مبلغ برسد و یک‌جا از کیف پول برداشته شود (یا یک روز از برداشت قبلی بگذرد)؛ سرویس خاموش‌شده هم بعد از شارژی روشن می‌شود که موجودی را دست‌کم این‌قدر بالاتر از موجودی خاموش شدن ببرد."
          says={(money) => `هر برداشت دست‌کم ${money}.`}
        />
        <Field
          id="payg_warn_gb"
          label="یادآوری کم شدن موجودی (گیگابایت)"
          error={error('payg_warn_gb')}
          hint="وقتی موجودی کیف پول فقط هزینه همین تعداد گیگابایت دیگر را بدهد، یک بار به مشتری یادآوری می‌شود (دوباره بعد از شارژ)؛ 0 یعنی بدون یادآوری."
        >
          <Input dir="ltr" inputMode="numeric" value={values.payg_warn_gb} onChange={(e) => set('payg_warn_gb', e.target.value)} className="sm:max-w-40" />
        </Field>
        <Field
          id="payg_delete_after_days"
          label="حذف سرویس خاموش‌شده (روز)"
          error={error('payg_delete_after_days')}
          hint="سرویسی که این تعداد روز به‌خاطر موجودی خاموش بماند، از پنل و فروشگاه حذف می‌شود و مشتری خبردار می‌شود؛ 0 یعنی هیچ‌وقت، تا شارژ کیف پول می‌ماند."
        >
          <Input dir="ltr" inputMode="numeric" value={values.payg_delete_after_days} onChange={(e) => set('payg_delete_after_days', e.target.value)} className="sm:max-w-40" />
        </Field>
      </div>
    </SectionCard>
  )
}
