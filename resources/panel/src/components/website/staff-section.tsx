import { Info, TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { FieldGroup } from '@/components/field'
import { SectionCard } from '@/components/section-card'
import { SwitchRow } from '@/components/switch-row'
import { TextLink } from '@/components/text-link'
import { useWebsiteGroup } from '@/components/website/use-website-group'
import type { StaffGrant, Website, WebsiteRequest } from '@/lib/api-types'

/** The card's draft: its two switches and the grants, as the request takes them. */
type Draft = Required<Pick<WebsiteRequest, 'staff_enabled' | 'staff_strong_sign_in' | 'staff_grants'>>

function draftOf({ staff }: Website): Draft {
  return { staff_enabled: staff.enabled, staff_strong_sign_in: staff.strong_sign_in, staff_grants: staff.grants }
}

/** What each grant lets the shop's admins do on the website, in the grants' own order (the API's). */
const GRANTS = [
  {
    value: 'catalog',
    label: 'پلن‌ها و دسته‌بندی‌ها',
    hint: 'ساختن، ویرایش، مرتب کردن، روشن و خاموش کردن و حذف پلن‌ها و دسته‌بندی‌ها؛ و گروه‌های مشتری: ساختن، ویرایش، مرتب کردن و حذف آن‌ها و گذاشتن مشتری در گروه «همکار» (قیمت نماینده).',
  },
  { value: 'wallet', label: 'کیف پول مشتری', hint: 'کم و زیاد کردن موجودی کیف پول مشتری.' },
  {
    value: 'refunds',
    label: 'بازپرداخت',
    hint: 'بازپرداخت پرداخت مشتری، همان «بازپرداخت» صفحه پرداخت‌ها؛ و برگرداندن بخشی از پول به کیف پول مشتری هنگام حذف سرویسش (حذف خودش دسترسی «حذف یا انتقال سرویس» را هم می‌خواهد).',
  },
  {
    value: 'payments',
    label: 'رسیدها و روش‌های پرداخت مشتری',
    hint: 'رد کردن یکجای رسیدهای در انتظار بررسی و پاک کردن عکسشان (رد کردن رسیدها یکی‌یکی همیشه ممکن است)؛ و کارت «روش‌های پرداخت» در صفحه مشتری: مجاز یا مسدود کردن او برای هر روش پرداخت (لیست سفید و لیست سیاه).',
  },
  { value: 'extend', label: 'افزایش زمان و حجم سرویس', hint: 'دادن روز و حجم بیشتر به سرویس یک مشتری.' },
  { value: 'manual_orders', label: 'افزودن سفارش برای مشتری', hint: 'ساختن سرویس برای مشتری به صورت رایگان، از کیف پولش یا با پولی که بیرون از فروشگاه گرفته شده؛ بلافاصله تحویل می‌شود.' },
  { value: 'delete', label: 'حذف یا انتقال سرویس', hint: 'حذف همیشگی سرویس مشتری از سرورش و از فروشگاه، یا انتقال آن به حساب مشتری دیگر.' },
  { value: 'account_security', label: 'امنیت حساب مشتری', hint: 'خاموش کردن ورود دو مرحله‌ای حساب وب‌سایت مشتری و خارج کردنش از همه دستگاه‌ها.' },
] as const satisfies readonly { value: StaffGrant; label: string; hint: string }[]

/** The grants the card words: one the API adds is a type error at switched() until it is among them, never dropped by a save. */
type Worded = (typeof GRANTS)[number]['value']

/** The grants with one of them switched: kept in the grants' own order, as the server keeps them, so a draft put back reads as unchanged. */
function switched(grants: Worded[], grant: Worded, on: boolean): StaffGrant[] {
  return GRANTS.map(({ value }) => value).filter((value) => (value === grant ? on : grants.includes(value)))
}

/**
 * «مدیران سایت»: whether the bot's admins may work the shop from the website (the Store API's /admin/*), whether they
 * must sign in strongly, and the extra grants beyond daily work. The card warns that the guards only stop an admin
 * acting on their own account — two admins can do it for each other.
 */
export function StaffSection({ website }: { website: Website }) {
  const group = useWebsiteGroup(website, draftOf, (values) => values)
  const { values, set, error } = group

  return (
    <SectionCard
      form={group}
      title="مدیریت فروشگاه از وب‌سایت"
      description="مدیران ربات با حساب وب‌سایت خودشان کارهای روزانه فروشگاه را در وب‌سایت انجام می‌دهند: رسیدها و پرداخت‌ها، سفارش‌ها، سرویس‌ها، تیکت‌ها، مشتری‌ها و ارسال‌های همگانی. تنظیم روش‌های پرداخت، ربات، گروه گزارش‌ها و وب‌سایت، و تعیین مدیرها در وب‌سایت نیست؛ از پنل یا از «⚙️ مدیریت» ربات انجام می‌شود. ورود هر مدیر تا ۱۲ ساعت برای کار مدیریتی معتبر است و بعد از آن باید دوباره تاییدش کند؛ برای تایید پرداخت، چون سرویس تحویل می‌دهد، باید در ۱۵ دقیقه گذشته وارد شده یا ورودش را دوباره تایید کرده باشد."
    >
      <Callout tone="info" icon={Info}>
        مدیران ربات همان کاربرانی هستند که نقش مدیر دارند؛ آن‌ها را در{' '}
        <TextLink inline to="/users?role=admin">
          لیست کاربران
        </TextLink>{' '}
        ببینید و از منوی هر کاربر، مدیر ربات کنید یا مدیریت را بردارید.
      </Callout>
      <Callout tone="warning" icon={TriangleAlert}>
        هیچ مدیری درباره حساب خودش تصمیم نمی‌گیرد: پرداخت، کیف پول، سرویس و نظر خودش با مدیر دیگری است، و حساب مدیران و نماینده‌ها در وب‌سایت تغییر نمی‌کند. ولی دو مدیر این کارها را برای هم انجام
        می‌دهند؛ پس نقش مدیر را فقط به کسانی بدهید که به آن‌ها اعتماد دارید.
      </Callout>

      <SwitchRow
        label="کار مدیران از وب‌سایت"
        hint="خاموش باشد، وب‌سایت هیچ کار مدیریتی را نمی‌پذیرد."
        checked={values.staff_enabled}
        onCheckedChange={(checked) => set('staff_enabled', checked)}
        error={error('staff_enabled')}
      />
      <SwitchRow
        label="ورود امن مدیران"
        hint="کار مدیریتی فقط از ورودی پذیرفته می‌شود که با تلگرام، گوگل، یا رمز عبور یا کد پیامکی همراه کد ورود دو مرحله‌ای بوده است؛ کد پیامکی تنها کافی نیست. خاموش باشد، رمز عبور تنها هم کافی است."
        checked={values.staff_strong_sign_in}
        onCheckedChange={(checked) => set('staff_strong_sign_in', checked)}
        error={error('staff_strong_sign_in')}
      />

      <FieldGroup
        label="کارهای بیشتر"
        description="این کارها فقط وقتی از وب‌سایت انجام می‌شود که روشنشان کنید، و مدیر برای هر کدام باید در ۱۵ دقیقه گذشته وارد شده یا ورودش را دوباره تایید کرده باشد."
        error={error('staff_grants')}
        className="gap-3"
      >
        {GRANTS.map((grant) => (
          <SwitchRow
            key={grant.value}
            label={grant.label}
            hint={grant.hint}
            checked={values.staff_grants.includes(grant.value)}
            onCheckedChange={(checked) => set('staff_grants', switched(values.staff_grants, grant.value, checked))}
          />
        ))}
      </FieldGroup>
    </SectionCard>
  )
}
