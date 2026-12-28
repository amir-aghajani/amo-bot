import { QrBackgroundCard } from '@/components/bot/qr-background-card'
import { SwitchCard } from '@/components/bot/settings/switch-card'
import { api } from '@/lib/api'
import type { BotSettingsResponse } from '@/lib/api-types'

/** Whether a delivered service comes with a QR code of its link, and the picture it is drawn on. */
export function QrSection({ data }: { data: BotSettingsResponse }) {
  return (
    <>
      <SwitchCard
        field="qr_enabled"
        checked={data.settings.qr_enabled}
        save={(values) => api.put('/bot/settings/qr', values)}
        title="کد QR"
        description="همراه لینک اتصال، تصویر کد QR آن را برای مشتری بفرستید و زیر کانفیگ‌ها دکمه کد QR بگذارید."
        label="ساخت کد QR"
        hint="روشن که باشد، سرویس تحویل‌شده، سرویس جابه‌جاشده، لینک تازه و «🔗 لینک اشتراک» با تصویر کد QR لینک اتصال روی پس‌زمینه پایین فرستاده می‌شوند و متن سرویس زیر تصویر می‌آید؛ مشتری با اسکن آن، سرویس را به برنامه اضافه می‌کند. زیر پیام کانفیگ‌ها هم (برای سروری که کانفیگ تحویل می‌دهد) دکمه «🔳 کد QR کانفیگ‌ها» می‌آید که برای هر کانفیگ، تا ۱۰ کانفیگ، یک تصویر کد QR می‌فرستد. کانفیگی که فایل است (مثل فایل وایرگارد)، دکمه نمی‌خواهد: کد QR آن خودش پشت فایل فرستاده می‌شود، مگر متن فایل برای اسکن بیش از حد بلند باشد."
      />
      <QrBackgroundCard background={data.qr_background} />
    </>
  )
}
