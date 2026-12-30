import { CURRENCY_NAMES } from '@/apps/app/lib/prices'
import { fieldProblem, problemOf } from '@/apps/app/lib/store'
import { ApiError, stateChanged } from '@/lib/api'
import type { CurrencyCode, StoreOrder, StorePayment, StorePaymentCheck } from '@/lib/api-types'
import { currencyUnit } from '@/lib/currencies'

/*
 * A payment made straight on a blockchain (its link's `coin`): the coin's name, the wallet links the app opens, and what
 * its customer is told — of a check, and of the transfer's hash they gave (`POST /payments/{id}/transaction`) —, in the
 * bot's words where the bot has them. How long what was said of a payment stands, which payment an order waits on, what a
 * check says and the words of money in are any online payment's.
 */

/** What a payment's screen says under it: in which tone, and whether support's door goes beside it. */
export interface Said {
  tone: 'info' | 'warning' | 'danger'
  text: string
  support: boolean
  /**
   * Said of a transfer's hash its customer gave, where that stands: `on` the payment; `kept` on it while its network is
   * silent, so not to be given again — each time spends one of a few tries —; `unsure`, on it or not, nobody can tell; or
   * `dropped`, surely not on it.
   */
  hash?: 'on' | 'kept' | 'unsure' | 'dropped'
  /** True only while the transfer stays short (`money_short`). */
  whileShort?: true
}

/** Its transfer found, its network not done with it: never to be sent again. */
const CONFIRMING = 'تراکنش شما پیدا شد و شبکه هنوز آن را تایید می‌کند؛ دوباره پرداخت نکنید. این صفحه خودش به‌روز می‌شود.'

/**
 * … or final and less than the sum (`money_short`), which no waiting completes: while its page is open the whole sum is
 * to be sent again, to what the screen shows (CoinTransfers::CAME_SHORT) …
 */
const SHORT =
  'واریزی برای این پرداخت رسید که به اندازه کل مبلغ نیست و واریزها با هم جمع نمی‌شوند. تا پایان مهلت، کل مقدار را یک‌جا به همان آدرس و با همان کامنت بفرستید و باقی را جدا نفرستید؛ اگر کل آن را تازه فرستاده‌اید، چند دقیقه صبر کنید. اگر نمی‌خواهید دوباره بفرستید یا درباره واریز قبلی سوالی دارید، به پشتیبانی پیام بدهید.'

/**
 * What one reads first of it, over SHORT while its page is open: "incomplete" alone suggests sending the rest, the one
 * thing not to do. True, too, for one who has sent the whole sum since: it asks them for nothing.
 */
export const SHORT_FIRST = 'باقی مبلغ را جدا نفرستید: واریزها جمع نمی‌شوند و کل مبلغ باید یک‌جا برسد.'

/** … and once its time is over it is support's (PaymentConfirmingException::SHORT). */
const SHORT_OVER = 'واریزی برای این پرداخت رسید که به اندازه کل مبلغ نیست و مهلت این پرداخت تمام شده است. دیگر چیزی برای آن نفرستید و با شماره سفارش به پشتیبانی پیام بدهید.'

/** … or, on a screen that saw it short, another transfer after it, not final yet: it may be the whole sum, or another part. */
const NEW_TRANSFER =
  'واریز تازه‌ای برای این پرداخت پیدا شد و شبکه هنوز آن را تایید می‌کند. فعلا چیز دیگری نفرستید. اگر این واریز به اندازه کل مبلغ نباشد و هنوز مهلت باشد، آدرس دوباره همین‌جا نشان داده می‌شود. این صفحه خودش به‌روز می‌شود.'

/** Where a payment is made on a gateway's page, after «در» or «به» (payPlace()). */
const GATEWAY = 'درگاه'

/**
 * To one who may have the gateway's page open yet: some confirm a payment only with what the return from it brings. Others
 * bring nobody back, and the API does not tell which: said only of a page that does.
 */
const STILL_THERE = 'اگر هنوز در صفحه درگاه هستید و دکمه بازگشت به فروشگاه دارد، با همان برگردید.'

/** A gateway's payment (or, `place`, one in Telegram) with money in that is not settled: under review there. */
const reviewing = (place: string) => `پرداخت شما به ${place} رسیده و هنوز در حال بررسی است؛ دوباره پرداخت نکنید. ${place === GATEWAY ? `${STILL_THERE} ` : ''}این صفحه خودش به‌روز می‌شود.`

/** … while its page is still given: a gateway that takes a sum in parts may have a part of it, and the API does not tell whether it has. */
const REVIEWING_OR_PART =
  'پولی برای این پرداخت به درگاه رسیده و هنوز نهایی نشده است. اگر همه مبلغ را پرداخته‌اید، دوباره پرداخت نکنید و منتظر بمانید؛ اگر بخشی از آن مانده است، باقی را در همان صفحه درگاه بپردازید. این صفحه خودش به‌روز می‌شود.'

/** A check whose gateway or network gave no answer, of a payment with money in. */
const NO_ANSWER = 'الان جوابی نرسید؛ کمی بعد دوباره بررسی کنید.'

/** … or of one that came short, its address still shown: the whole sum may have come (CheckoutRefusedException::SHORT_UNREAD). */
const SHORT_UNREAD = 'الان معلوم نیست کل مبلغ رسیده است یا نه، چون شبکه جواب نمی‌دهد. اگر کل مبلغ را فرستاده‌اید دوباره نفرستید؛ چند دقیقه دیگر دوباره بررسی کنید.'

/** A check whose gateway has nothing yet (the bot's words). */
const NOT_YET = 'هنوز پرداختی ثبت نشده است. اگر پرداخت کرده‌اید، چند لحظه بعد دوباره «بررسی پرداخت» را بزنید.'

/** … or that found no transfer of its amount. */
export const NOT_SENT = 'هنوز واریزی با این مقدار پیدا نشده است؛ تایید شبکه چند دقیقه طول می‌کشد. اگر فرستاده‌اید، دوباره پرداخت نکنید و کمی بعد دوباره «بررسی پرداخت» را بزنید.'
const HASH_NOT_FOUND =
  'هش ثبت شد، ولی هنوز واریزی با آن برای این پرداخت پیدا نشده است. دوباره پرداخت نکنید. اگر تازه فرستاده‌اید، فروشگاه تا ۲۴ ساعت خودش دوباره بررسی می‌کند و اگر واریز را پیدا کند در ربات به شما پیام می‌دهد. اگر نه، ببینید هش کامل و درست باشد و روی همان شبکه فرستاده باشید. اگر تا آن موقع خبری نشد، با همین هش به پشتیبانی پیام بدهید.'
/** … and none by the end of its payment's time. */
const HASH_CLOSED: Said = {
  tone: 'warning',
  text: 'هش ثبت شد، ولی واریزی با آن برای این پرداخت پیدا نشد و مهلت آن تمام شده است. اگر فرستاده‌اید، دوباره پرداخت نکنید؛ هش و شبکه را بررسی کنید و به پشتیبانی پیام بدهید.',
  support: true,
  hash: 'on',
}
/** A hash given for a payment whose transfer came short: the whole sum may be under way. */
const HASH_SHORT = 'هش ثبت شد، ولی هنوز واریز کل مبلغ با آن پیدا نشده است. اگر کل مبلغ را یک‌جا فرستاده‌اید، چند دقیقه صبر کنید؛ این صفحه خودش به‌روز می‌شود.'
/**
 * … or one kept while the network is silent: CheckoutRefusedException::HASH_KEPT_SHORT without what to send and where,
 * which the screen says itself, and only while its page is open — these words may stand longer.
 */
const HASH_SHORT_KEPT =
  'شبکه الان جواب نمی‌دهد و معلوم نیست کل مبلغ رسیده است یا نه. هش ثبت شد و فروشگاه تا ۲۴ ساعت خودش دوباره بررسی می‌کند. اگر کل مبلغ را فرستاده‌اید دوباره نفرستید و چند دقیقه صبر کنید. اگر خبری نشد، با همین هش به پشتیبانی پیام بدهید.'

/** Its page's time up, nothing found yet: the hash of a transfer sent has the shop look for that very one. */
export const TIME_UP = 'اگر فرستاده‌اید، دوباره پرداخت نکنید و هش تراکنش را ثبت کنید. اگر نفرستاده‌اید و هنوز می‌خواهید، دوباره پرداخت کنید.'

/** The coin as a customer reads it: «تتر (USDT)». */
export function coinName(currency: CurrencyCode): string {
  return `${CURRENCY_NAMES[currency]} (${currencyUnit(currency)})`
}

/** Where an online payment is made, after «در»: Telegram for one in its Stars, which has no gateway its customer knows of. */
export function payPlace(payment: Pick<StorePayment, 'currency'>): string {
  return payment.currency === 'XTR' ? 'تلگرام' : GATEWAY
}

/**
 * What one about to pay on a gateway's page is told: to let it bring them back, should it do so (STILL_THERE), which
 * confirms the payment sooner — at some gateways nothing else does. Null where there is no such page: in Telegram, and for
 * a coin sent straight to the wallet.
 */
export function comeBack(payment: Pick<StorePayment, 'currency' | 'link' | 'takes_transaction'>): string | null {
  const onChain = payment.takes_transaction || (payment.link !== null && payment.link.coin !== null)

  return onChain || payPlace(payment) !== GATEWAY ? null : 'اگر صفحه درگاه بعد از پرداخت شما را به فروشگاه برمی‌گرداند، آن را نبندید تا پرداخت زودتر تایید شود.'
}

interface MoneyIn {
  /** Made straight on a blockchain. */
  onChain?: boolean
  /** Its page still takes money: a gateway's, the rest of a sum it takes in parts; a coin's (`short` alone), the whole sum. */
  pageOpen?: boolean
  /** Its `money_short`: a transfer of less than the sum. */
  short?: boolean
  /** The screen saw it short during this visit: not short now, another transfer was seen. */
  seenShort?: boolean
  /** payPlace() of it. */
  place?: string
}

/** What a payment whose money is in and not settled yet (`money_in`) says. */
export function moneyInWords({ onChain = false, pageOpen = false, short = false, seenShort = false, place = GATEWAY }: MoneyIn): string {
  if (onChain && short) return pageOpen ? SHORT : SHORT_OVER
  if (onChain) return seenShort ? NEW_TRANSFER : CONFIRMING

  return pageOpen ? REVIEWING_OR_PART : reviewing(place)
}

/**
 * Whether an open order's own deadline is shown over its `payment` (`over`: its page's time is up): not over an online
 * payment whose page takes no money any more, or one waited on — its screen says the time is over, or not to pay.
 */
export function showsDeadline(payment: StorePayment | undefined, over: boolean): boolean {
  if (payment === undefined || payment.method.kind === 'manual' || payment.method.kind === 'instant') return true

  return payment.link !== null && !over
}

/** The payment `id` as a check's answer has it; undefined should the order name it no more. */
export function checkedPayment(check: StorePaymentCheck, id: number): StorePayment | undefined {
  return check.order.payments.find((payment) => payment.id === id)
}

/**
 * Whether a screen of `payment` has the form for its transfer's hash: the shop takes one (`takes_transaction`), and there
 * is a transfer to look for — none found yet, or, once one came short (now, or `seenShort` during this visit), the whole
 * sum. Where it has none, the form goes closed.
 */
export function takesHash(payment: Pick<StorePayment, 'takes_transaction' | 'held' | 'money_in' | 'money_short'>, seenShort: boolean): boolean {
  return payment.takes_transaction && !payment.held && (!payment.money_in || payment.money_short || seenShort)
}

/** What came of the hash given for the payment `id`; null once it is paid, or its transfer found and not final: the screen says either by itself. */
export function hashSaid(check: StorePaymentCheck, id: number): Said | null {
  if (check.state === 'paid') return null
  const payment = checkedPayment(check, id)
  // Short still: the screen says nothing of this hash by itself.
  if (payment?.money_short === true) return { tone: 'info', text: HASH_SHORT, support: false, hash: 'on', whileShort: true }
  if (payment?.money_in === true) return null

  return check.state === 'closed' ? HASH_CLOSED : { tone: 'warning', text: HASH_NOT_FOUND, support: true, hash: 'on' }
}

/**
 * What a hash whose request failed says; null for one refused under its own field (no hash, or a silent network with
 * which it was not kept). One kept while the network is silent is no failure: the shop's words, which send to support
 * should nothing come of it — but words of the app's own for a payment that came `short`, whose screen asks for the whole
 * sum: the shop's say not to pay again. Only the answer's own `kept` says so, never its status or its words. Of any
 * other failure the shop either surely kept nothing (`dropped`: refused, a 4xx, or never sent), or may have (`unsure`: no
 * answer, a failure of its own, a page in its answer's place), which the customer cannot find out: support's.
 */
export function hashFailed(error: unknown, short: boolean): Said | null {
  if (error instanceof ApiError && error.facts.kept === true) {
    return { tone: 'warning', text: short ? HASH_SHORT_KEPT : error.message, support: true, hash: 'kept' }
  }
  if (fieldProblem(error, 'transaction') !== undefined) return null
  // A 422 on `status`: held for support meanwhile, or paid no more.
  if (stateChanged(error)) return { tone: 'warning', text: problemOf(error), support: true, hash: 'unsure' }
  const dropped = error instanceof ApiError && (error.status === 0 ? error.facts.unsent === true : error.status >= 400 && error.status < 500)

  return { tone: 'danger', text: problemOf(error), support: !dropped, hash: dropped ? 'dropped' : 'unsure' }
}

/**
 * What is said after «انصراف» on the hash's form: a try that kept nothing is forgotten, the customer back where they were —
 * told again what was said of a hash given before it, should that be on the payment, or may be.
 */
export function givenUp(answer: Answered | null): Answered | null {
  if (answer === null || (answer.said !== null && answer.said.hash !== 'dropped')) return answer

  return answer.given === null ? null : { ...answer, said: answer.given }
}

/**
 * Whether paying again may be offered beside what stands said (stillSaid()): never to one who gave the hash of their
 * transfer, whatever was said since, nor to one giving it (`hashing`: its form is open, the hash maybe on its way).
 */
export function mayPayAgain({ said, given }: Told, hashing: boolean): boolean {
  return !hashing && given === null && said?.hash === undefined
}

/** Whether a check of the payment `id` came to nothing new: its gateway or network asked, still waiting, no money in. */
export function foundNothing(check: StorePaymentCheck, id: number): boolean {
  return check.state === 'waiting' && check.asked && checkedPayment(check, id)?.money_in !== true
}

/**
 * What a check of `payment` that was answered leaves said, `before` it what was: that nothing came yet — with support
 * beside it for one whose hash may be on the payment —, or nothing, what the screen says by itself (paid, closed, money
 * in). The network answers for a hash on the payment too, so what is said is that hash's, not found: a kept one's words,
 * that the network is silent, are true no more.
 */
export function afterCheck(before: Answered | null, check: StorePaymentCheck, payment: StorePayment, onChain: boolean): Answered | null {
  const at = checkedPayment(check, payment.id) ?? payment
  const { given } = stillSaid(before, payment)
  if (given?.hash === 'on' || given?.hash === 'kept') return answered(hashSaid(check, payment.id), at)

  return answered(foundNothing(check, payment.id) ? { tone: 'info', text: onChain ? NOT_SENT : NOT_YET, support: given !== null } : null, at, before)
}

/** Whether an ask the screen made by itself of `payment`, as it was read before, has nothing to tell: nothing found, or only the money already in. */
export function noNews(check: StorePaymentCheck, payment: Pick<StorePayment, 'id' | 'money_in'>): boolean {
  return foundNothing(check, payment.id) || (check.state === 'waiting' && check.asked && payment.money_in)
}

/**
 * What a check of `payment` that failed says. A 422 on `status`: it moved on, held for support meanwhile. A 503 with its
 * money in already is no error: the screen says where it stands, so only that no answer came — but in the shop's own
 * words while a gateway's page is shown no more, which may be because its method has another credential now: those send
 * the customer to support, and no later check would answer. One that came short with its address shown is asked for the
 * whole sum: one who sent it is told not to send it again, until the network answers. `given`: what was last said of a
 * hash on it (stillSaid()); that one was kept stays said while the network is silent still.
 */
export function checkFailed(error: unknown, payment: Pick<StorePayment, 'money_in' | 'money_short' | 'link' | 'takes_transaction'>, given: Said | null = null): Said {
  if (stateChanged(error)) return { tone: 'warning', text: problemOf(error), support: true }
  if (error instanceof ApiError && error.status === 503) {
    if (given?.hash === 'kept') return given
    if (payment.money_short && payment.link !== null) return { tone: 'info', text: SHORT_UNREAD, support: false, whileShort: true }
    if (payment.money_in) {
      // No failure to look up: the shop's words without the request's id, but for a host's page in their place.
      const words = error.facts.foreign ? problemOf(error) : error.message
      return { tone: 'info', text: payment.link !== null || payment.takes_transaction ? NO_ANSWER : words, support: false }
    }
  }

  return { tone: 'danger', text: problemOf(error), support: false }
}

/** What stands said of a payment. */
interface Told {
  /** Said last; null while nothing is — a hash is being sent, say. */
  said: Said | null
  /** What was last said of a hash that is on the payment, or may be: it outlives whatever is said over it, and the payment's time (carried()). Null for none. */
  given: Said | null
}

/** Where a payment stands, as far as what is said of it goes. */
type Standing = Pick<StorePayment, 'status' | 'money_in'>

/** What was said of a payment, with where the payment stood then: the order is read again, and it moves on by itself. */
export interface Answered extends Told {
  of: Standing
}

const standsAs = (a: Standing, b: Standing) => a.status === b.status && a.money_in === b.money_in

/**
 * What was said of a hash (`given`) while its payment stood as `was`, as it stands `now`: the same while it stands so. A
 * payment that closed with nothing in took no hash off: one that is on it was not found in time, and is given anew if at
 * all — never kept any more, which would leave no form —; of one that may be on it no more is known. Any other move is the
 * screen's to say.
 */
function carried(given: Said | null, was: Standing, now: Standing): Said | null {
  if (given === null || standsAs(was, now)) return given
  if (was.status !== 'pending' || now.status !== 'failed' || was.money_in || now.money_in) return null

  return given.hash === 'unsure' ? given : HASH_CLOSED
}

/**
 * `said` of a payment as it stands, over what was said `before`: a hash given then is given still (carried()). Null for
 * nothing said.
 */
export function answered(said: Said | null, { status, money_in }: Standing, before: Answered | null = null): Answered | null {
  const of = { status, money_in }
  const ofHash = said?.hash !== undefined && said.hash !== 'dropped'
  const given = ofHash ? said : before === null ? null : carried(before.given, before.of, of)

  return said === null && given === null ? null : { said, given, of }
}

/**
 * What was said, while the payment still stands where it stood then; once it moved only what became of a hash on it, if it
 * closed (carried()): the rest the screen says. That its transfer is short, or not any more, takes away only what is true
 * while it is (`whileShort`): that no answer came is as true after.
 */
export function stillSaid(answer: Answered | null, payment: (Standing & Pick<StorePayment, 'money_short'>) | undefined): Told {
  if (answer === null || payment === undefined) return { said: null, given: null }
  const { said, of } = answer
  const given = carried(answer.given, of, payment)
  if (!standsAs(of, payment)) return { said: given?.hash === 'on' ? given : null, given }

  return { said: said?.whileShort === true && !payment.money_short ? null : said, given }
}

/**
 * What was said of a payment, as its transfer turns `short` or not any more: only an answer of the network turns it, so
 * what was true while it was short (`whileShort`), or while the network was silent (a hash `kept`), is forgotten once it
 * is not short, not to come back should another come short.
 */
export function afterTurn(answer: Answered | null, short: boolean): Answered | null {
  if (short || answer === null) return answer

  return answer.said?.whileShort === true || answer.given?.hash === 'kept' ? null : answer
}

/**
 * The payment an order is waited on for, whatever else it has — held for support, or its money in and not settled yet —,
 * so the order is not to be paid again meanwhile. Of an open order one held comes first (the shop takes no payment beside
 * it), then the newest with money in, a newer payment beside either passed over — but never an older one with money in
 * that support cancelled: the shop lets its order be paid anew. Of a cancelled one none once a payment's money went to
 * the wallet. Undefined for none, and for an order in any other state.
 */
export function awaitedOn(order: StoreOrder): StorePayment | undefined {
  if (order.status === 'pending') {
    return order.payments.find((payment) => payment.held) ?? order.payments.find((payment, index) => payment.money_in && (index === 0 || payment.status !== 'cancelled'))
  }
  if (order.status !== 'cancelled' || order.payments.some((payment) => payment.to_wallet)) return undefined

  return order.payments.find((payment) => payment.money_in || payment.held)
}

/**
 * The payment of a cancelled order that still takes the hash of its transfer: money that came late, or for another amount,
 * is found so. Undefined for none, and where the order says more than that it is cancelled: a payment it is waited on for
 * (awaitedOn()), or its money gone to the wallet.
 */
export function lateHashOf(order: StoreOrder): StorePayment | undefined {
  if (order.status !== 'cancelled' || awaitedOn(order) !== undefined || order.payments.some((payment) => payment.to_wallet)) return undefined

  return order.payments.find((payment) => takesHash(payment, false))
}

/** How a wallet's link is opened: a web address in a browser beside the app, a wallet's own scheme (`ton://`) by the device; null for any other. */
export function walletLink(uri: string | null): 'web' | 'device' | null {
  if (uri === null) return null
  if (/^https:\/\//i.test(uri)) return 'web'

  return /^ton:\/\//i.test(uri) ? 'device' : null
}
