import { GiftsReport } from '@/components/purchase-gifts/gifts-report'
import { OffersList } from '@/components/purchase-gifts/offers-list'
import { SectionedPage } from '@/components/sectioned-page'
import { PURCHASE_GIFT_SECTIONS } from '@/components/shell/nav'

type Section = (typeof PURCHASE_GIFT_SECTIONS)[number]['value']

const HEADERS: Record<Section, { title: string; description: string }> = {
  offers: {
    title: 'هدیه همراه خرید',
    description: 'هدیه‌ای که خودکار با خرید یا تمدید پلن‌های انتخابی می‌آید: زمان، حجم یا کاربر اضافه، شارژ کیف پول، سرویس رایگان یا کد تخفیف.',
  },
  report: {
    title: 'گزارش هدیه‌ها',
    description: 'هدیه‌ها در هر بازه به چند سفارش رسید، چقدر هزینه داشت، و هر هدیه به چه کسی داده شد.',
  },
}

/** How the gifts work, behind the header's ⓘ on both sections. */
const PROGRAM =
  'مشتری هدیه را پیش از پرداخت می‌بیند و همان را می‌گیرد؛ تغییر یا حذف یک هدیه، سفارش‌های ثبت‌شده را عوض نمی‌کند. زمان، حجم و کاربر اضافه همراه خود سرویس می‌آید و بقیه بلافاصله بعد از تحویل. اگر چند هدیه به یک سفارش برسد، همه داده می‌شوند. هدیه‌ای که به آن پلن یا سرور نمی‌خورد — مثلا حجم روی پلن نامحدود — به مشتری نشان داده نمی‌شود. با بازپرداخت سفارش، هدیه‌هایش هم پس گرفته می‌شود، مگر آنچه دیگر برگشتنی نیست، مثل کدی که استفاده شده.'

/** «هدیه همراه خرید» (both panels), in two sections: the offers, and what their gifts came to. */
export function PurchaseGiftsPage() {
  return (
    <SectionedPage sections={PURCHASE_GIFT_SECTIONS} header={(current) => ({ ...HEADERS[current.value], info: PROGRAM })}>
      {{
        offers: <OffersList />,
        report: <GiftsReport />,
      }}
    </SectionedPage>
  )
}
