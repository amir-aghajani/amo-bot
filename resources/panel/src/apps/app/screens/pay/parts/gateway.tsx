import { useEffect, useRef, useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { Headset, Hourglass, RefreshCw, Timer, TimerOff, TriangleAlert } from 'lucide-react'
import {
  afterCheck,
  afterTurn,
  answered,
  checkedPayment,
  checkFailed,
  comeBack,
  mayPayAgain,
  moneyInWords,
  noNews,
  payPlace,
  SHORT_FIRST,
  stillSaid,
  takesHash,
  TIME_UP,
  type Answered,
} from '@/apps/app/lib/coin'
import { useHold } from '@/apps/app/lib/hold'
import { currencyAmount, formatPrice } from '@/apps/app/lib/prices'
import { keys, queryClient } from '@/apps/app/lib/query'
import { store } from '@/apps/app/lib/store'
import { payingAccepts } from '@/apps/app/lib/terms'
import { CoinToSend, HashForm } from '@/apps/app/screens/pay/parts/coin'
import { orderAgain } from '@/apps/app/screens/pay/parts/order-words'
import { OrderFacts, Outcome, PayAgain } from '@/apps/app/screens/pay/parts/outcome'
import { SaidWords } from '@/apps/app/screens/pay/parts/said'
import { useSupportDoor } from '@/apps/app/screens/pay/parts/support'
import { BankCard, TransferAmount } from '@/apps/app/screens/pay/parts/transfer'
import { useAppActive } from '@/apps/app/telegram/active'
import { result } from '@/apps/app/telegram/haptics'
import { inPreview, openPayment } from '@/apps/app/telegram/webapp'
import { Button, MainAction } from '@/apps/app/ui/button'
import { CopyValue } from '@/apps/app/ui/fields'
import { Section } from '@/apps/app/ui/section'
import { Notice } from '@/apps/app/ui/states'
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
 * tracking code to quote and support's door — as does a check that finds it held meanwhile. A payment made straight on a
 * blockchain has no gateway's page (its link's `coin`): what to send is shown in its place (parts/coin), and the hash of
 * the transfer may be given while the payment takes one (`takes_transaction`) — after its time too. A payment whose gateway
 * has money on it that is not settled yet (`money_in`: a receipt in its review, a transfer its network has not made
 * final) is only waited for, whatever became of its page — or of its order, cancelled or paid anew meanwhile (the screen
 * above) —: neither what to send is shown nor paying again, and its page, while open, only as the place to pay the rest
 * of a sum paid in part — but for a coin's transfer of less than the sum (`money_short`): transfers are not added up, so
 * what to send is shown again under a warning while its page is open, and it is support's after. What an ask came to is
 * said while the payment stands where it stood then (lib/coin's stillSaid()), and one who gave a transfer's hash is not
 * offered to pay again whatever is said after, its payment closed too; an ask that failed has the order read again, as the gateway may have said
 * that money is in before it failed.
 */

/** What the customer is told when the gateway could not be asked at all (`asked` false): never its word of no money. */
const UNASKED =
  'معلوم نیست پرداخت شده است یا نه: این درگاه نتیجه را فقط وقتی به ما می‌دهد که بعد از پرداخت، از صفحه آن به فروشگاه برگردید، و بازگشتی ثبت نشد. اگر پرداخت کرده‌اید، دوباره پرداخت نکنید و به پشتیبانی پیام بدهید تا آن را در پنل درگاه بررسی کند.'

/**
 * Over a transfer of less than the sum, its page open or over: no good news — nor untrue of a part and then the rest
 * (ReturnPage's title).
 */
const SHORT_TITLE = 'واریز شما کامل نیست'

/** An ask of the gateway: `quietly`, one the screen makes by itself, which says and does nothing when it found nothing new. */
interface Ask {
  quietly: boolean
}

export function OnlinePayment({ order, payment }: { order: StoreOrder; payment: StorePayment }) {
  const toSupport = useSupportDoor(order)
  const link = payment.link
  const coin = link?.coin ?? null
  // Whatever of its link is shown: only a payment made straight on a blockchain takes its transfer's hash.
  const onChain = coin !== null || payment.takes_transaction
  const [opened, setOpened] = useState(false)
  const [closed, setClosed] = useState(false)
  // The gateway was not asked at all: its page's end is no word that nothing was paid.
  const [unasked, setUnasked] = useState(false)
  const [answer, setAnswer] = useState<Answered | null>(null)
  const told = stillSaid(answer, payment)
  const { said, given } = told
  // A transfer of it came short during this visit: money in and not short after that is another transfer, not final yet.
  const [seenShort, setSeenShort] = useState(payment.money_short)
  const [short, setShort] = useState(payment.money_short)
  if (short !== payment.money_short) {
    setShort(payment.money_short)
    if (payment.money_short) setSeenShort(true)
    setAnswer((before) => afterTurn(before, payment.money_short))
  }
  // The hash's form, where the payment takes one now (lib/coin's rule); gone with it closed, so it never opens by itself.
  const givesHash = takesHash(payment, seenShort)
  const [hashOpen, setHashOpen] = useState(false)
  if (hashOpen && !givesHash) setHashOpen(false)
  const { held: resting, hold } = useHold()
  // The page's time up: it takes no money now, and is opened no more.
  const lapsed = useReached(link?.expires_at ?? null)
  const expired = link !== null && link.expires_at !== null && lapsed

  const check = useMutation({
    mutationFn: (_: Ask) => store.post(`/payments/${payment.id}/check`),
    meta: { quiet: true },
    onSuccess: ({ check: came }, { quietly }) => {
      const heard = (before: Answered | null) => afterCheck(before, came, payment, onChain)
      queryClient.setQueryData(keys.order(order.id), { order: came.order })
      setUnasked(!came.asked && came.state !== 'paid')
      if (quietly && noNews(came, payment)) {
        // But a kept hash's words, that the network is silent, are true no more: it answered.
        if (given?.hash === 'kept') setAnswer(heard)
        return
      }
      result(came.state === 'paid' ? 'success' : 'warning')
      if (came.state === 'closed') setClosed(true)
      if (came.state !== 'paid' && !came.asked) setAnswer(answered({ tone: 'warning', text: UNASKED, support: true }, checkedPayment(came, payment.id) ?? payment))
      else setAnswer(heard)
    },
    onError: (error, { quietly }) => {
      hold(error)
      // A 422 on `status`: held for support meanwhile. Any other failure may have come after the gateway said money is
      // in. The order read again says either.
      void queryClient.invalidateQueries({ queryKey: keys.order(order.id) })
      if (quietly && !stateChanged(error)) return
      const words = checkFailed(error, payment, given)
      result(words.tone === 'info' || words === given ? 'warning' : 'error')
      setAnswer((before) => answered(words, payment, before))
    },
  })
  const { mutate: ask } = check
  // Read as an invoice's sheet closes, long after the tap that opened it.
  const restingNow = useRef(resting)
  useEffect(() => {
    restingNow.current = resting
  }, [resting])

  // Back from the gateway's page — or the wallet the coin was sent from —, the page shown again, or the app back in front
  // in Telegram: ask it what came of it (not in a panel's preview, which asks nothing by itself, nor while the shop said
  // to wait) — quietly for a coin, whose customer goes to the wallet and back for each value to copy, and with money in,
  // which the screen says already.
  const active = useAppActive()
  const wasActive = useRef(active)
  useEffect(() => {
    const back = active && !wasActive.current
    wasActive.current = active
    if ((opened || coin !== null) && back && !resting && !inPreview()) ask({ quietly: coin !== null || payment.money_in })
  }, [opened, coin, payment.money_in, active, resting, ask])

  const openPage = (url: string) => {
    setOpened(true)
    // A Telegram invoice's sheet over the app: closed, the gateway is asked as when the customer comes back — not while
    // the shop said to wait.
    openPayment(url, () => {
      if (!restingNow.current) ask({ quietly: false })
    })
  }

  const heard = <SaidWords said={said} toSupport={toSupport} />
  // Its key carries it, and what is typed in it, from one part of this screen to the next: as the page's time ends, as a
  // short transfer is followed by another.
  const byHash = givesHash && <HashForm key="hash" orderId={order.id} payment={payment} open={hashOpen} onOpen={setHashOpen} kept={given?.hash === 'kept'} short={seenShort} onSaid={setAnswer} />
  // The hash's form, open, brings the screen's main action with it.
  const hashing = givesHash && hashOpen
  // Its transfer came short and its page is open: the whole sum is to be sent, so what to send is shown as for one waiting.
  const resend = payment.money_short && coin !== null && !expired
  const place = payPlace(payment)
  const support = (
    <Button variant="secondary" size="sm" onClick={toSupport} className="self-center">
      پیام به پشتیبانی
    </Button>
  )
  const checkAction = <MainAction text="بررسی پرداخت" enabled={!resting} busy={check.isPending} onClick={() => ask({ quietly: false })} />

  if (payment.held) return <HeldForSupport order={order} payment={payment} toSupport={toSupport} />

  if (payment.money_in && !resend) {
    // Its page still given: the one place the rest of a sum paid in parts is paid. Neither its card nor its sum is shown —
    // the whole sum is not what is left, and one whose receipt is in review would pay it twice.
    const page = onChain || expired ? null : (link?.url ?? null)
    return (
      <>
        {payment.money_short ? (
          <>
            <Outcome tone="warning" icon={TriangleAlert} title={SHORT_TITLE} text={moneyInWords({ onChain: true, short: true })} />
            {support}
          </>
        ) : (
          <Outcome
            tone="accent"
            icon={Hourglass}
            title={!onChain ? 'پرداخت در حال بررسی است' : seenShort ? 'واریز تازه‌ای پیدا شد' : 'واریز شما پیدا شد'}
            text={moneyInWords({ onChain, pageOpen: page !== null, seenShort, place })}
          />
        )}
        {page !== null && (
          <Button variant="secondary" size="sm" onClick={() => openPage(page)} className="self-center">
            باز کردن صفحه درگاه
          </Button>
        )}
        {heard}
        {byHash}
        <OrderFacts order={order} />
        {!hashing && checkAction}
      </>
    )
  }

  if (!resend && (payment.status !== 'pending' || closed)) {
    // Closed with its gateway never asked — as the payment says (closed by the shop's own ask, or read again later),
    // or as this screen's check said: never that nothing came, only that the gateway was not asked.
    const neverAsked = payment.status === 'pending' ? unasked : payment.unasked
    return (
      <>
        {neverAsked ? (
          <Outcome tone="warning" icon={TimerOff} title="مهلت پرداخت تمام شد" text="مهلت صفحه درگاه تمام شد، ولی نتیجه پرداخت از درگاه پرسیده نشد." />
        ) : (
          <Outcome
            tone="warning"
            icon={TimerOff}
            title={onChain ? 'مهلت پرداخت تمام شد' : 'پرداخت انجام نشد'}
            text={
              onChain
                ? 'واریزی با مقدار این پرداخت پیدا نشد. اگر نفرستاده‌اید و هنوز می‌خواهید، دوباره پرداخت کنید؛ اگر فرستاده‌اید، دوباره پرداخت نکنید و هش تراکنش را ثبت کنید.'
                : `پرداختی در ${place} ثبت نشد. اگر هنوز می‌خواهید، دوباره پرداخت کنید.`
            }
          />
        )}
        {!neverAsked && payment.note !== null && <Notice tone="warning">{payment.note}</Notice>}
        {neverAsked ? <SaidWords said={{ tone: 'warning', text: UNASKED, support: true }} toSupport={toSupport} /> : said?.text !== UNASKED && heard}
        {byHash}
        {/* Paying again stays — the payment may never have been made —, said to be for that alone. */}
        {neverAsked && orderAgain(order) !== null && <p className="text-center text-footnote">«پرداخت دوباره» فقط برای وقتی است که پرداخت نکرده‌اید.</p>}
        {mayPayAgain(told, hashing) && <PayAgain order={order} />}
      </>
    )
  }

  if (link === null || expired) {
    // Its page closed, its time up, or one its checkout would not show again (opened in the other mode, or under the
    // gateway's old code or key): what came of it is the gateway's to say — or the order paid again, on a new page.
    return (
      <>
        {onChain ? (
          <Outcome tone="warning" icon={TimerOff} title="مهلت پرداخت تمام شد" text={TIME_UP} />
        ) : expired ? (
          <Outcome tone="warning" icon={TimerOff} title="مهلت پرداخت تمام شد" text="اگر پیش از پایان مهلت پرداخت کرده‌اید، «بررسی پرداخت» را بزنید؛ وگرنه دوباره پرداخت کنید." />
        ) : (
          <Outcome tone="accent" icon={Hourglass} title="در انتظار نتیجه پرداخت" text={`اگر در ${place} پرداخت کرده‌اید، «بررسی پرداخت» را بزنید؛ وگرنه دوباره پرداخت کنید.`} />
        )}
        {payment.note !== null && <Notice tone="warning">{payment.note}</Notice>}
        {heard}
        {byHash}
        {/* Its page withheld, it may have been paid: paying again said to be for one who has not (TIME_UP says it of a coin). */}
        {!expired && !onChain && orderAgain(order) !== null && <p className="text-center text-footnote">«پرداخت دوباره» فقط برای وقتی است که پرداخت نکرده‌اید.</p>}
        {mayPayAgain(told, hashing) && <PayAgain order={order} inline className="self-center" />}
        {!hashing && checkAction}
      </>
    )
  }

  if (coin !== null) {
    return (
      <>
        {resend && (
          <>
            <Outcome
              tone="warning"
              icon={TriangleAlert}
              title={SHORT_TITLE}
              text={
                <>
                  <strong className="block pb-2 font-bold">{SHORT_FIRST}</strong>
                  {moneyInWords({ onChain: true, short: true, pageOpen: true })}
                </>
              }
            />
            {support}
          </>
        )}
        <section className="card animate-rise flex flex-col items-center p-5 text-center">
          <span className="text-hint text-footnote">مقدار پرداخت · {payment.method.label}</span>
          <bdi dir="ltr" className="mt-1 text-display font-bold">
            {currencyAmount(coin.amount, coin.currency)}
          </bdi>
          <span className="text-hint text-caption">بابت {formatPrice(link.amount, CANONICAL_PRICE_STYLE)}</span>
          {link.expires_at !== null && <PayUntil at={link.expires_at} />}
        </section>
        <CoinToSend coin={coin} />
        <p className="px-4 text-footnote">چند دقیقه بعد از رسیدن واریز، سفارش خودکار تحویل می‌شود و رسیدی لازم نیست؛ این صفحه خودش به‌روز می‌شود.</p>
        {heard}
        {byHash}
        {!hashing && checkAction}
      </>
    )
  }

  const accepts = payingAccepts(link)
  const back = comeBack(payment)
  return (
    <>
      <section className="card animate-rise flex flex-col items-center p-5 text-center">
        <span className="text-hint text-footnote">مبلغ پرداخت · {payment.method.label}</span>
        <Price amount={link.amount} exact className="mt-1 text-display" />
        {link.fee !== null && Number(link.fee) > 0 && <span className="text-hint text-caption">شامل {formatPrice(link.fee, CANONICAL_PRICE_STYLE)} کارمزد درگاه</span>}
        {link.currency !== null && link.currency_amount !== null && (
          <span className="mt-1 text-footnote">
            <span className="text-hint">مبلغ در {place}: </span>
            <bdi dir="ltr" className="font-semibold">
              {currencyAmount(link.currency_amount, link.currency)}
            </bdi>
          </span>
        )}
        {link.expires_at !== null && <PayUntil at={link.expires_at} />}
      </section>

      <div className="card flex items-center gap-3 p-4">
        <span aria-hidden className="relative flex size-3 shrink-0">
          <span className="bg-accent absolute inline-flex size-full animate-ping rounded-full opacity-60" />
          <span className="bg-accent relative inline-flex size-3 rounded-full" />
        </span>
        <span className="min-w-0 flex-1 text-footnote">
          پس از پرداخت، سفارش خودکار تحویل می‌شود و رسیدی لازم نیست؛ این صفحه منتظر تایید {place} است.
          {back !== null && <span className="mt-1 block font-medium">{back}</span>}
        </span>
        <Button variant="secondary" size="sm" icon={<RefreshCw />} busy={check.isPending} disabled={resting} onClick={() => ask({ quietly: false })}>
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

      {accepts !== null && <p className="text-hint px-4 text-center text-footnote">{accepts}</p>}
      <MainAction text={`پرداخت در ${place}`} shine onClick={() => openPage(link.url)} />
    </>
  )
}

/** How long the payment takes money yet, counted down. */
function PayUntil({ at }: { at: string }) {
  return (
    <span className="mt-4 inline-flex h-8 items-center gap-2 rounded-full bg-fill px-3 text-footnote leading-none whitespace-nowrap">
      <Timer aria-hidden className="text-hint size-4 shrink-0" />
      <span>
        مهلت پرداخت: <Countdown to={at} done="تمام شد" />
      </span>
    </span>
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
