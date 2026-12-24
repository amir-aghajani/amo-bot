import { useMutation, useQuery } from '@tanstack/react-query'
import { Info, RefreshCw } from 'lucide-react'
import { toast } from 'sonner'
import { CurrenciesCard } from '@/apps/admin/rates/currencies-card'
import { RateNumbersCard } from '@/apps/admin/rates/numbers-card'
import { RATES_MOVE, RATES_TIMEOUT_MS, useRatesAnswer } from '@/apps/admin/rates/rates-api'
import { RateSourcesCard } from '@/apps/admin/rates/sources-card'
import { Callout } from '@/components/callout'
import { Page, ReadFailure, useReadFailure } from '@/components/page'
import { PageHeader } from '@/components/page-header'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { api } from '@/lib/api'
import type { RatesResponse } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { queryKeys } from '@/lib/query-keys'

/** «نرخ ارز» in a paragraph, behind the header's ⓘ. */
const RATES_ABOUT =
  'قیمت پلن، خرید اضافه و سرویس دلخواه را می‌شود به دلار، تتر یا ارز دیگری نوشت؛ مشتری همیشه به تومان می‌بیند و می‌پردازد، با نرخی که اینجا خوانده و پذیرفته می‌شود. نرخ هر ارز هر چند دقیقه یک بار (کار «به‌روزرسانی نرخ ارز») از منبع‌هایش خوانده می‌شود: قیمت‌ها فقط وقتی دنبالش می‌روند که از آستانه تغییر بیشتر جابه‌جا شود، نرخی که ناگهان بیش از حد جهش عوض شود نگه داشته می‌شود تا آن را بپذیرید، و نرخی که از حداکثر عمرش کهنه‌تر شود فروش آن ارز را نگه می‌دارد و گروه گزارش‌ها خبردار می‌شود. روش پرداختی که به ارزی می‌گیرد (مثل NOWPayments به دلار) مبلغ را به همان ارز می‌خواهد.'

/**
 * «نرخ ارز» (the owner's panel, the main shop alone — one set of rates for the whole installation): the currencies with
 * where their rates stand and how each is made, the numbers every rate is judged by, the sources, and «دریافت دوباره».
 */
export function RatesPage() {
  const main = useMainShop()

  return (
    <Page width="default">
      {main ? (
        <Rates />
      ) : (
        <>
          <PageHeader title="نرخ ارز" description="نرخ ارزهایی که قیمت‌ها به آن‌ها نوشته می‌شوند." info={RATES_ABOUT} />
          <Callout tone="info" icon={Info}>
            نرخ ارز فقط در فروشگاه اصلی تنظیم می‌شود و همان نرخ‌ها برای همه فروشگاه‌ها، از جمله فروشگاه نماینده‌ها، به کار می‌رود.
          </Callout>
        </>
      )}
    </Page>
  )
}

function Rates() {
  const read = useQuery({ queryKey: queryKeys.rates, queryFn: () => api.get<RatesResponse>('/rates') })
  const failure = useReadFailure(read)
  const answered = useRatesAnswer()

  // «دریافت دوباره»: the sources asked now, as the task asks them; a 409 while a reading is at it (said by its toast).
  const refresh = useMutation({
    mutationFn: () => api.post('/rates/refresh', undefined, { timeoutMs: RATES_TIMEOUT_MS }),
    meta: { invalidates: RATES_MOVE },
    onSuccess: (answer) => {
      answered(answer)
      toast.success('نرخ‌ها دوباره خوانده شد')
    },
  })

  const header = (
    <PageHeader
      title="نرخ ارز"
      description="نرخ ارزهایی که قیمت‌ها به آن‌ها نوشته می‌شوند، از کجا خوانده می‌شوند و کی قدیمی یا مشکوک‌اند."
      info={RATES_ABOUT}
      actions={
        <Button variant="secondary" icon={RefreshCw} busy={refresh.isPending} onClick={() => refresh.mutate()}>
          دریافت دوباره
        </Button>
      }
    />
  )
  const failed = failure.error && <ReadFailure what="نرخ‌ها" failure={failure} />

  if (!read.data) {
    return (
      <>
        {header}
        {failed || <Skeleton className="h-96 w-full rounded-xl" aria-busy="true" aria-label="در حال بارگذاری نرخ‌ها" />}
      </>
    )
  }

  const { rates } = read.data
  return (
    <>
      {header}
      {failed}
      <CurrenciesCard rates={rates} />
      <RateNumbersCard rates={rates} />
      <RateSourcesCard rates={rates} />
    </>
  )
}
