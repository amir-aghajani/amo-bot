import { useEffect, useRef, useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { Headset, Hourglass, RefreshCw, Timer, TimerOff } from 'lucide-react'
import { useHold } from '@/apps/app/lib/hold'
import { currencyAmount, formatPrice } from '@/apps/app/lib/prices'
import { keys, queryClient } from '@/apps/app/lib/query'
import { problemOf, store } from '@/apps/app/lib/store'
import { orderAgain } from '@/apps/app/screens/pay/parts/order-words'
import { OrderFacts, Outcome, PayAgain } from '@/apps/app/screens/pay/parts/outcome'
import { useSupportDoor } from '@/apps/app/screens/pay/parts/support'
import { BankCard, TransferAmount } from '@/apps/app/screens/pay/parts/transfer'
import { useAppActive } from '@/apps/app/telegram/active'
import { result } from '@/apps/app/telegram/haptics'
import { inPreview, openLink } from '@/apps/app/telegram/webapp'
import { Button, MainAction } from '@/apps/app/ui/button'
import { CopyValue } from '@/apps/app/ui/fields'
import { Section } from '@/apps/app/ui/section'
import { Notice, Refusal } from '@/apps/app/ui/states'
import { Countdown, Price, useReached } from '@/apps/app/ui/visuals'
import { stateChanged } from '@/lib/api'
import type { StoreOrder, StorePayment } from '@/lib/api-types'
import { CANONICAL_PRICE_STYLE } from '@/lib/prices'

/*
 * Paying an order on an online gateway's page: the sum it asks in full Toman, whatever the shop's price style — the
 * gateway's fee in it too, when the customer pays one, as the bot words it beside that exact sum; a gateway asked in
 * another currency (NOWPayments' dollars), what its page asks there under it, «5.00 USD» (`currency_amount`) —,
 * how long the page takes money, and «پرداخت در درگاه», which opens it in Telegram's browser (or, for a Telegram mini
 * app gateway, in Telegram) while this screen stays behind and watches: the order is read every few seconds (the
 * screen above), the gateway is asked as the customer comes back, and «بررسی پرداخت» asks it now
 * (`POST /payments/{id}/check`, held for its Retry-After when asked too often). A gateway that gave a card may be paid
 * card to card instead, the exact sum, no receipt. A page whose time is up is opened no more: the gateway is asked what
 * came of it, or the order paid again — as is one the shop does not show (`link` null: closed, or one its checkout would
 * not offer again). A page closed unpaid is paid again as a new attempt. A gateway the shop could
 * not ask at all (`asked` false — or the payment's `unasked`, its page closed so —: it answers only with what the
 * customer's return from its page names, and none came) is never taken for its word: the customer is told so, and sent
 * to support should they have paid — «پرداخت دوباره» said to be only for one who has not. A payment held for support
 * (its `held`, as the order says it) is paid no more and asked about no more: it says so in the shop's words, with its
 * tracking code to quote and support's door — as does a check that finds it held meanwhile.
 */

/** What the customer is told while the gateway has nothing yet (the bot's words). */
const NOT_YET = 'هنوز پرداختی ثبت نشده است. اگر پرداخت کرده‌اید، چند لحظه بعد دوباره «بررسی پرداخت» را بزنید.'

/** What the customer is told when the gateway could not be asked at all (`asked` false): never its word of no money. */
const UNASKED =
  'معلوم نیست پرداخت شده است یا نه: این درگاه نتیجه را فقط وقتی به ما می‌دهد که بعد از پرداخت، از صفحه آن به فروشگاه برگردید، و بازگشتی ثبت نشد. اگر پرداخت کرده‌اید، دوباره پرداخت نکنید و به پشتیبانی پیام بدهید تا آن را در پنل درگاه بررسی کند.'

interface Said {
  tone: 'info' | 'warning' | 'danger'
  text: string
  /** The payment is with support (a 422 on `status`): their door beside it. */
  support: boolean
}

export function OnlinePayment({ order, payment }: { order: StoreOrder; payment: StorePayment }) {
  const toSupport = useSupportDoor(order)
  const link = payment.link
  const [opened, setOpened] = useState(false)
  const [closed, setClosed] = useState(false)
  // The gateway was not asked at all: its page's end is no word that nothing was paid.
  const [unasked, setUnasked] = useState(false)
  const [said, setSaid] = useState<Said | null>(null)
  const { held: resting, hold } = useHold()
  // The page's time up: it takes no money now, and is opened no more.
  const lapsed = useReached(link?.expires_at ?? null)
  const expired = link !== null && link.expires_at !== null && lapsed

  const check = useMutation({
    mutationFn: () => store.post(`/payments/${payment.id}/check`),
    meta: { quiet: true },
    onSuccess: ({ check: answer }) => {
      queryClient.setQueryData(keys.order(order.id), { order: answer.order })
      setUnasked(!answer.asked && answer.state !== 'paid')
      if (answer.state === 'paid') {
        result('success')
        setSaid(null)
      } else if (!answer.asked) {
        result('warning')
        if (answer.state === 'closed') setClosed(true)
        setSaid({ tone: 'warning', text: UNASKED, support: true })
      } else if (answer.state === 'closed') {
        result('warning')
        setClosed(true)
        setSaid(null)
      } else {
        result('warning')
        setSaid({ tone: 'info', text: NOT_YET, support: false })
      }
    },
    onError: (error) => {
      result('error')
      hold(error)
      // A 422 on `status`: held for support meanwhile — the order read again says so.
      const held = stateChanged(error)
      if (held) void queryClient.invalidateQueries({ queryKey: keys.order(order.id) })
      setSaid({ tone: held ? 'warning' : 'danger', text: problemOf(error), support: held })
    },
  })
  const { mutate: ask } = check

  // Back from the gateway's page — the page shown again, or the app back in front in Telegram: ask it what came of it
  // (not in a panel's preview, which asks nothing by itself, nor while the shop said to wait).
  const active = useAppActive()
  const wasActive = useRef(active)
  useEffect(() => {
    const back = active && !wasActive.current
    wasActive.current = active
    if (opened && back && !resting && !inPreview()) ask()
  }, [opened, active, resting, ask])

  const hear = (words: Said | null) =>
    words === null ? null : (
      <Refusal
        tone={words.tone}
        rise
        action={
          words.support && (
            <Button variant="secondary" block onClick={toSupport}>
              پیام به پشتیبانی
            </Button>
          )
        }
      >
        {words.text}
      </Refusal>
    )
  const heard = hear(said)

  if (payment.held) return <HeldForSupport order={order} payment={payment} toSupport={toSupport} />

  if (payment.status !== 'pending' || closed) {
    // Closed with its gateway never asked — as the payment says (closed by the shop's own ask, or read again later),
    // or as this screen's check said: never that nothing came, only that the gateway was not asked.
    const neverAsked = payment.status === 'pending' ? unasked : payment.unasked
    return (
      <>
        {neverAsked ? (
          <Outcome tone="warning" icon={TimerOff} title="مهلت پرداخت تمام شد" text="مهلت صفحه درگاه تمام شد، ولی نتیجه پرداخت از درگاه پرسیده نشد." />
        ) : (
          <Outcome tone="warning" icon={TimerOff} title="پرداخت انجام نشد" text="پرداختی در درگاه ثبت نشد. اگر هنوز می‌خواهید، دوباره پرداخت کنید." />
        )}
        {!neverAsked && payment.note !== null && <Notice tone="warning">{payment.note}</Notice>}
        {neverAsked ? hear({ tone: 'warning', text: UNASKED, support: true }) : said?.text !== UNASKED && heard}
        {/* Paying again stays — the payment may never have been made —, said to be for that alone. */}
        {neverAsked && orderAgain(order) !== null && <p className="text-hint text-center text-footnote">«پرداخت دوباره» فقط برای وقتی است که پرداخت نکرده‌اید.</p>}
        <PayAgain order={order} />
      </>
    )
  }

  if (link === null || expired) {
    // Its page closed, its time up, or one its checkout would not show again (opened in the other mode, or under the
    // gateway's old code or key): what came of it is the gateway's to say — or the order paid again, on a new page.
    return (
      <>
        {expired ? (
          <Outcome tone="warning" icon={TimerOff} title="مهلت پرداخت تمام شد" text="اگر پیش از پایان مهلت پرداخت کرده‌اید، «بررسی پرداخت» را بزنید؛ وگرنه دوباره پرداخت کنید." />
        ) : (
          <Outcome tone="accent" icon={Hourglass} title="در انتظار نتیجه پرداخت" text="اگر در درگاه پرداخت کرده‌اید، «بررسی پرداخت» را بزنید؛ وگرنه دوباره پرداخت کنید." />
        )}
        {payment.note !== null && <Notice tone="warning">{payment.note}</Notice>}
        {heard}
        {/* Its page withheld, it may have been paid: paying again said to be for one who has not. */}
        {!expired && orderAgain(order) !== null && <p className="text-hint text-center text-footnote">«پرداخت دوباره» فقط برای وقتی است که پرداخت نکرده‌اید.</p>}
        <PayAgain order={order} inline className="self-center" />
        <MainAction text="بررسی پرداخت" enabled={!resting} busy={check.isPending} onClick={() => ask()} />
      </>
    )
  }

  const gateway = () => {
    setOpened(true)
    openLink(link.url)
  }

  return (
    <>
      <section className="card animate-rise flex flex-col items-center p-5 text-center">
        <span className="text-hint text-footnote">مبلغ پرداخت · {payment.method.label}</span>
        <Price amount={link.amount} exact className="mt-1 text-display" />
        {link.fee !== null && Number(link.fee) > 0 && <span className="text-hint text-caption">شامل {formatPrice(link.fee, CANONICAL_PRICE_STYLE)} کارمزد درگاه</span>}
        {link.currency !== null && link.currency_amount !== null && (
          <span className="mt-1 text-footnote">
            <span className="text-hint">مبلغ در درگاه: </span>
            <bdi dir="ltr" className="font-semibold">
              {currencyAmount(link.currency_amount, link.currency)}
            </bdi>
          </span>
        )}
        {link.expires_at !== null && (
          <span className="mt-4 inline-flex h-8 items-center gap-2 rounded-full bg-fill px-3 text-footnote leading-none whitespace-nowrap">
            <Timer aria-hidden className="text-hint size-4 shrink-0" />
            <span>
              مهلت پرداخت: <Countdown to={link.expires_at} done="تمام شد" />
            </span>
          </span>
        )}
      </section>

      <div className="card flex items-center gap-3 p-4">
        <span aria-hidden className="relative flex size-3 shrink-0">
          <span className="bg-accent absolute inline-flex size-full animate-ping rounded-full opacity-60" />
          <span className="bg-accent relative inline-flex size-3 rounded-full" />
        </span>
        <span className="min-w-0 flex-1 text-footnote">پس از پرداخت، سفارش خودکار تحویل می‌شود و رسیدی لازم نیست؛ این صفحه منتظر تایید درگاه است.</span>
        <Button variant="secondary" size="sm" icon={<RefreshCw />} busy={check.isPending} disabled={resting} onClick={() => ask()}>
          بررسی پرداخت
        </Button>
      </div>
      {heard}

      {link.card !== null && (
        <Section title="یا کارت به کارت" footer="دقیقا همین مبلغ را به این کارت واریز کنید؛ درگاه واریز را با مبلغش می‌شناسد و رسیدی لازم نیست.">
          <div className="flex flex-col gap-4 p-4">
            <BankCard number={link.card.number} holder={link.card.holder} bank={link.card.bank} />
            <TransferAmount amount={link.amount} rial={link.amount_rial} />
          </div>
        </Section>
      )}

      <MainAction text="پرداخت در درگاه" shine onClick={gateway} />
    </>
  )
}

/** An online payment held for support: not to be paid again — the shop's words on it, its tracking code, support's door. */
function HeldForSupport({ order, payment, toSupport }: { order: StoreOrder; payment: StorePayment; toSupport: () => void }) {
  return (
    <>
      <Outcome tone="warning" icon={Headset} title="پرداخت در حال بررسی پشتیبانی است" text={payment.note ?? 'این پرداخت برای بررسی به پشتیبانی رسیده است؛ دوباره پرداخت نکنید.'} />
      {payment.reference !== null && (
        <div className="card p-4">
          <CopyValue label="کد رهگیری" value={payment.reference} done="کد رهگیری کپی شد" />
        </div>
      )}
      <OrderFacts order={order} />
      <MainAction text="پیام به پشتیبانی" onClick={toSupport} />
    </>
  )
}
