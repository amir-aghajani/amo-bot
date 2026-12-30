import { useId, useState } from 'react'
import { Ban, BellRing, Check, ChevronRight, Hash, Paperclip, RotateCcw, SearchCheck, TriangleAlert, Undo2, X } from 'lucide-react'
import { toast } from 'sonner'
import { ApiPicture, PictureNote } from '@/components/api-picture'
import { Callout } from '@/components/callout'
import { DetailFooter, DetailModal } from '@/components/detail-modal'
import { Fact, FactList } from '@/components/fact-list'
import { useHeld } from '@/components/modal'
import { LEDGER_NOTE_MAX } from '@/components/note-input'
import { OperationsSection, useOperations, type OperationSpec } from '@/components/operations'
import { DiscountFact } from '@/components/orders/order-discounts'
import { orderBrings, ReplacedMoney } from '@/components/orders/order-subject'
import { MethodSummary } from '@/components/payments/method-summary'
import { DecidedBy } from '@/components/payments/payment-status-cell'
import { RikhtamAttach } from '@/components/payments/rikhtam-attach'
import { TransactionForm } from '@/components/payments/transaction-form'
import { StatusBadge } from '@/components/status-badge'
import { searchLink, TextLink } from '@/components/text-link'
import { Button } from '@/components/ui/button'
import { CustomerFacts } from '@/components/user-identity'
import { api } from '@/lib/api'
import type { OnlineState, OrderType, PaymentCheckResponse, PaymentCurrencyCode, PaymentGifts, PaymentRikhtamAttachResponse, PaymentRow } from '@/lib/api-types'
import { currencyUnit, formatForeign, formatRate } from '@/lib/currencies'
import { idLabel, isolate } from '@/lib/direction'
import { formatDate, formatMoney, timeAgo } from '@/lib/format'
import { cancellingHeld, hasGateway, heldFirst, moneyInNote, namedApart, settlingHeld, tellerOf, unpaidSaid } from '@/lib/online-payments'
import { queryKeys } from '@/lib/query-keys'
import { commissionBack, giftOnRefund, UNDELIVERED_REFUND } from '@/lib/refunds'
import { EMAILED, HELD, isDelivered, NOT_DELIVERED, ORDER_STATUS, ORDER_TYPE, PAYMENT_STATUS, sentUnsure } from '@/lib/statuses'
import { USAGE_REFUND } from '@/lib/subscriptions'
import type { NextRow } from '@/lib/use-next-row'
import { useRequestKey } from '@/lib/use-request-key'

type Action = keyof PaymentRow['actions']

/** What each operation is called, what it does, and whether it asks first. */
const ACTIONS: Record<Action, OperationSpec> = {
  approve: { label: 'تایید و تحویل', icon: Check, tone: 'primary', done: 'تایید شد و تحویل داده شد' },
  // An open card payment's while Rikhtam is connected: its strip is a form (RikhtamAttach), a deposit of Rikhtam's picked.
  rikhtam: {
    label: 'پیوست واریز ریختم',
    icon: Paperclip,
    tone: 'neutral',
    confirm: 'پرداختی که مشتری مبلغش را گرد کرده خودکار تایید نمی‌شود: واریزش را از میان واریزهای ریختم که به پرداختی وصل نشده‌اند انتخاب کنید تا این پرداخت با آن تایید شود.',
    form: true,
  },
  // An online payment's, in place of an approval: its outcome — and its toast — is the gateway's word (checked()), not the
  // admin's. Named by who is asked (checkOf()).
  check: { label: 'استعلام از درگاه', icon: SearchCheck, tone: 'primary' },
  // A gateway that answers only with what the customer's return names (BitPay.ir): the transaction id its panel shows,
  // for a customer who paid and never came back — its strip a form (TransactionForm), its answer the gateway's as check's.
  transaction: { label: 'ثبت شماره تراکنش', icon: Hash, tone: 'neutral', form: true },
  reject: { label: 'رد کردن', icon: X, tone: 'danger', done: 'رد شد', note: { label: 'دلیل رد کردن', placeholder: 'مثلا: مبلغ رسید با سفارش نمی‌خواند — مشتری این متن را می‌بیند' } },
  cancel: {
    label: 'لغو پرداخت',
    icon: Ban,
    tone: 'danger',
    done: 'لغو شد',
    // Not the order while another of its payments waits on its receipt's review: that one is still support's to decide.
    confirm: 'این پرداخت لغو می‌شود؛ سفارشش هم لغو می‌شود و مشتری خبردار می‌شود، مگر رسید پرداخت دیگری از همین سفارش در انتظار بررسی باشد.',
    note: { label: 'توضیح برای مشتری', placeholder: 'اختیاری؛ مثلا: سفارش تکراری بود' },
  },
  remind: { label: 'یادآوری به مشتری', icon: BellRing, tone: 'neutral', done: 'یادآوری فرستاده شد', keyed: true },
  retry: { label: 'تلاش دوباره برای تحویل', icon: RotateCcw, tone: 'primary', done: 'تحویل دوباره انجام شد' },
  refund: {
    label: 'بازپرداخت به کیف پول',
    icon: Undo2,
    tone: 'danger',
    done: 'به کیف پول بازپرداخت شد',
    // A purchase's: its service goes with it (refused while its panel fails, or another order holds the service).
    confirm:
      'مبلغ به کیف پول مشتری برمی‌گردد و سرویسی که با این خرید ساخته شده از پنل و فروشگاه حذف می‌شود. اگر پنل جواب ندهد یا سفارش دیگری (تمدید، حجم، زمان یا کاربر اضافه) روی سرویس باشد، بازپرداخت انجام نمی‌شود.',
    // Its wallet line carries it: held to a ledger line's note.
    note: { label: 'توضیح', placeholder: 'اختیاری؛ در تراکنش کیف پول مشتری ثبت می‌شود', max: LEDGER_NOTE_MAX },
  },
}

/** What approving a payment brings, by what it paid for: the service, the wallet's charge, the agent's traffic, a service's extra traffic, time or devices. */
const BRINGS: Record<OrderType, { does: string; done: string }> = {
  purchase: { does: 'تحویل', done: 'تحویل داده شد' },
  renewal: { does: 'تحویل', done: 'تحویل داده شد' },
  wallet_topup: { does: 'شارژ کیف پول', done: 'کیف پول شارژ شد' },
  traffic: { does: 'افزودن حجم', done: 'حجم به ربات نماینده اضافه شد' },
  extra_traffic: { does: 'افزودن حجم', done: 'حجم به سرویس اضافه شد' },
  extra_time: { does: 'افزودن زمان', done: 'زمان به سرویس اضافه شد' },
  extra_devices: { does: 'افزودن کاربر', done: 'کاربر به سرویس اضافه شد' },
  usage: { does: 'ثبت مصرف', done: 'مصرف ثبت شد' },
}

/**
 * The gateway was not asked at all: it answers only with what the customer's return names, and none came — the toast's
 * words after the payment's number, and what to do under them.
 */
const UNASKED = {
  words: 'از درگاه پرسیده نشد',
  description:
    'این درگاه فقط با شماره تراکنشی که هنگام بازگشت مشتری می‌دهد جواب می‌دهد و بازگشتی به فروشگاه نرسید. اگر مشتری پرداخت کرده است، شماره تراکنش را از پنل درگاه بردارید و «ثبت شماره تراکنش» را بزنید.',
}

/**
 * What an online payment's gateway said when asked («استعلام از درگاه»), after the payment's number, and how it is told:
 * paid — into its order, or into the customer's wallet, why under it (the payment's own note: its order closed meanwhile,
 * PaymentService::NOTE_TO_WALLET; a renewal it paid that was not delivered, said as an approval's is — a warning, never
 * success —) —, or not (unpaidSaid()); or that it could not be asked at all (`asked` false), what to do then said under it
 * (`description`). Of a payment made straight on a blockchain it is its network's word, of one in Stars Telegram's
 * (tellerOf()). The bot's same words (PaymentScreen::checked()).
 */
function checked(payment: PaymentRow, state: OnlineState, asked: boolean): { tone: 'success' | 'info' | 'warning'; words: string; description?: string } {
  if (!asked && state !== 'paid') return { tone: 'warning', ...UNASKED }
  if (state !== 'paid') return unpaidSaid(payment, state)
  const paid = `در ${tellerOf(payment)} پرداخت شده بود`
  if (payment.not_renewed) return { tone: 'warning', ...landed(payment, paid) }

  return payment.to_wallet
    ? { tone: 'success', words: `${paid} و مبلغ به کیف پول مشتری رفت`, description: payment.description ?? undefined }
    : { tone: 'success', words: `${paid}؛ تایید شد و ${BRINGS[payment.order.type].done}` }
}

/** Why, should the payment not carry its note yet: the core's own words (RenewalAheadUnseenException::REASON). */
const NOT_RENEWED = 'پیش از تحویل این تمدید، تمدید دیگری برای این سرویس ثبت شد که در پیش‌فاکتور آن نبود؛ سفارش لغو شد و مبلغ به کیف پول مشتری رفت.'

/**
 * A renewal its payment, just settled (approved, retried, a deposit attached, its gateway asked), paid that was not
 * delivered (`not_renewed`: another renewal of the service came ahead of it that its checkout had not shown — its order
 * cancelled, the money in the customer's wallet) — or another order the shop's own rule refused at its delivery, its money
 * there the same way (`to_wallet`) —: the words after the payment's number (`how` it was settled), why under them — never
 * «تحویل داده شد»; the dialog stays on it.
 */
function landed(payment: PaymentRow, how: string): { words: string; description?: string } {
  if (!payment.not_renewed) return { words: `${how} ولی سفارش انجام نشد`, description: payment.description ?? undefined }
  return { words: `${how} ولی تمدید انجام نشد`, description: payment.description ?? NOT_RENEWED }
}

/** The toast of a renewal settled that went to the wallet instead (landed()). */
function sayLanded(payment: PaymentRow, how: string) {
  const { words, description } = landed(payment, how)
  toast.warning(`پرداخت ${idLabel(payment.id)} ${words}`, { description })
}

/**
 * Whether a payment just settled into its order is not delivered: its delivery failed — or is not over, another process
 * having taken it. Never one whose money went to the wallet (landed(), checked()).
 */
const isUndelivered = ({ order, to_wallet: inWallet }: PaymentRow): boolean => !inWallet && (order.status === 'failed' || order.status === 'paid' || order.status === 'processing')

/** The toast of a payment settled and not delivered (isUndelivered()): that it failed, with why, or is not over yet. `again`: a delivery tried again. */
function sayUndelivered({ id, order }: PaymentRow, again = false) {
  const payment = `پرداخت ${idLabel(id)}`
  if (order.status === 'failed') toast.error(`${payment} ${again ? 'باز هم تحویل نشد' : 'تایید شد ولی تحویل انجام نشد'}`, { description: order.notes ?? undefined })
  else toast.warning(`${payment} ${again ? 'هنوز تحویل نشده است' : 'تایید شد ولی تحویلش هنوز تمام نشده است'}`, { description: 'کمی بعد دوباره نگاه کنید.' })
}

/** Approving, worded by what it brings — and, without a receipt to approve, as the admin's own call («تایید دستی»). */
function approveOf(payment: PaymentRow): OperationSpec {
  const { does, done } = BRINGS[payment.order.type]
  return { ...ACTIONS.approve, label: `${payment.status === 'awaiting_review' ? 'تایید' : 'تایید دستی'} و ${does}`, done: `تایید شد و ${done}` }
}

/** Asking what came of it, by who is asked: the gateway, a blockchain's network, or Telegram. */
const checkOf = (payment: PaymentRow): OperationSpec => ({ ...ACTIONS.check, label: `استعلام از ${tellerOf(payment)}` })

/** Giving the gateway a transaction: the id its panel shows — or, made straight on a blockchain (`coin`), the transfer's hash. */
const transactionOf = ({ coin }: PaymentRow): OperationSpec => (coin === null ? ACTIONS.transaction : { ...ACTIONS.transaction, label: 'ثبت هش تراکنش' })

/**
 * Cancelling a payment: one held for support asks for its customer's due first (cancellingHeld()). Of an online payment
 * held after its order closed (cancelled already, held, nobody's word on it yet) it is support's word that they settled
 * it — nothing cancelled or moved, nobody told, their name and note kept on it, off the held queue
 * (PaymentService::cancel(), settlingHeld()).
 */
function cancelOf(payment: PaymentRow): OperationSpec {
  if (payment.status !== 'cancelled' || !payment.held) {
    const first = cancellingHeld(payment)
    return first === null ? ACTIONS.cancel : { ...ACTIONS.cancel, confirm: `${first} ${ACTIONS.cancel.confirm}` }
  }
  return {
    ...ACTIONS.cancel,
    title: `پرداخت ${idLabel(payment.id)} تسویه‌شده ثبت شود؟`,
    confirmLabel: 'ثبت تسویه',
    done: 'تسویه‌شده ثبت شد',
    confirm: settlingHeld(payment),
    note: { label: 'توضیح', placeholder: 'اختیاری؛ روی پرداخت ثبت می‌شود و مشتری آن را کنار پرداخت در حسابش می‌بیند؛ پیامی برایش فرستاده نمی‌شود' },
  }
}

/** The rate a payment was asked at in `currency`: «به نرخ هر USD ۲۹۰٬۶۰۰ تومان»; one Star is «ستاره», its unit («Stars») a plural. */
function atRate(currency: PaymentCurrencyCode, rate: string): string {
  return `به نرخ هر ${currency === 'XTR' ? 'ستاره' : isolate(currencyUnit(currency))} ${formatRate(rate)} تومان`
}

/**
 * A payment asked in another currency than Toman, as a sentence names it: its sum there, Latin and set apart, and the
 * rate it was asked at («5.00 USD به نرخ هر USD ۲۹۰٬۶۰۰ تومان»); null for one in Toman.
 */
function foreignSum(payment: PaymentRow): string | null {
  const { currency, currency_amount: amount, currency_rate: rate } = payment
  if (currency === null || amount === null) return null
  const sum = isolate(formatForeign(amount, currency))
  return rate === null ? sum : `${sum} ${atRate(currency, rate)}`
}

/** Whether a refund puts money in a wallet: none for a top-up, a free order, or one whose cashback and gifts took it all. */
const givesBack = ({ refund_amount: amount }: PaymentRow): boolean => amount !== null && Number(amount) > 0

/**
 * What a refund gives back to `wallet` («کیف پول مشتری», «کیف پول نماینده»), with its figures, as a clause its
 * confirmation goes on from: what the payment was worth — its Toman, or for one in another currency its sum there at
 * its rate (never the order's Toman) —, less the cashback its order earned and the wallet credit its gifts gave
 * (nothing said of either while there is none), which is what goes back (`refund_amount`, the server's sum) — or, for one
 * worth nothing (a free order), that nothing was paid and nothing goes back.
 */
function refundClause(payment: PaymentRow, wallet: string): string {
  if (Number(payment.worth) === 0) return `برای این سفارش پولی پرداخت نشده است و چیزی به ${wallet} برنمی‌گردد`
  const sum = foreignSum(payment)
  const worth = `${sum === null ? '' : 'ارزش آن، '}${formatMoney(payment.worth)}`
  const intro = sum === null ? '' : `این پرداخت ${sum} بود: `
  const cashback = payment.cashback ?? '0'
  const gifts = payment.gifts?.wallet ?? '0'
  const taken = [Number(cashback) > 0 && `${formatMoney(cashback)} کش‌بکی که سفارش گرفته`, Number(gifts) > 0 && `${formatMoney(gifts)} شارژ کیف پولی که هدیه گرفته بود`].filter(
    (part) => part !== false,
  )
  if (taken.length === 0) return `${intro}${worth}${sum === null ? '' : '،'} به ${wallet} برمی‌گردد`
  const less = `${worth}، منهای ${taken.join(' و ')}`
  return givesBack(payment) ? `${intro}${less}، یعنی ${formatMoney(payment.refund_amount ?? '0')}، به ${wallet} برمی‌گردد` : `${intro}از ${less} چیزی نمی‌ماند و پولی به ${wallet} برنمی‌گردد`
}

/** A refund's words where it takes back what the order gave a service — refused while its panel fails or it is disabled. */
const takesBack = (payment: PaymentRow, what: string) => `${refundClause(payment, 'کیف پول مشتری')} و ${what} پس گرفته می‌شود. اگر پنل جواب ندهد، بازپرداخت انجام نمی‌شود.`

/**
 * What a renewal's refund leaves of the renewals it replaced (`replaced`): they stay replaced — their days and traffic do
 * not come back, and a refund of one gives its money alone —; "" for none. The bot's same words.
 */
function staysReplaced(replaced: number[]): string {
  if (replaced.length === 0) return ''
  const ids = replaced.map((id) => idLabel(id)).join('، ')
  return replaced.length === 1
    ? ` سفارش ${ids} که این تمدید جایش را گرفت جایگزین‌شده می‌ماند: روزها و حجمش به سرویس برنمی‌گردد و بازپرداخت آن هم فقط مبلغش را برمی‌گرداند.`
    : ` سفارش‌های ${ids} که این تمدید جایشان را گرفت جایگزین‌شده می‌مانند: روزها و حجمشان به سرویس برنمی‌گردد و بازپرداخت آن‌ها هم فقط مبلغشان را برمی‌گرداند.`
}

/**
 * A refund means a different thing for what the payment paid for: a service (it goes), a renewal or a service's extra
 * (what it gave is taken back — a renewal replaced by a newer one gave nothing left to take: the money alone; those a
 * renewal replaced stay replaced either way), an agent's traffic, a wallet top-up. Each says with figures what goes back
 * (refundClause()): what the payment was worth — for one in another currency its sum at its rate, never the order's
 * Toman — less the cashback its order earned and the wallet credit its gifts gave. What comes of each gift is listed
 * under it (GiftsBack). A free service that came with an order as its gift is said to be one: no money goes back for it.
 * An order never delivered gave nothing, whatever it was for, and nothing is taken back (UNDELIVERED_REFUND). A top-up's
 * ends with the commission its refund takes back from the referrer (commissionBack()), delivered or not.
 */
function refundOf(payment: PaymentRow): OperationSpec {
  const { order } = payment
  const refund: OperationSpec = {
    ...ACTIONS.refund,
    ...(order.type === 'wallet_topup' && { label: 'بازپرداخت شارژ' }),
    // Nothing goes to a wallet: the toast claims none did.
    ...(!givesBack(payment) && { done: 'بازپرداخت شد' }),
  }
  const delivered = order.status === 'fulfilled'
  const commission = commissionBack(payment.commission_back)
  if (order.gift_of !== null) {
    return {
      ...refund,
      confirm: `این سرویس هدیه سفارش ${idLabel(order.gift_of)} است و برایش پولی پرداخت نشده؛ چیزی به کیف پول برنمی‌گردد و آن سفارش سر جایش می‌ماند. ${
        delivered ? 'سرویس از پنل و فروشگاه حذف می‌شود. اگر پنل جواب ندهد یا سفارش دیگری (تمدید، حجم، زمان یا کاربر اضافه) روی سرویس باشد، بازپرداخت انجام نمی‌شود.' : UNDELIVERED_REFUND
      }`,
    }
  }
  if (!delivered) {
    const money =
      order.type === 'wallet_topup'
        ? `${foreignSum(payment) ?? formatMoney(payment.worth)} را خودتان بیرون از فروشگاه به مشتری برگردانید`
        : refundClause(payment, order.type === 'traffic' ? 'کیف پول نماینده' : 'کیف پول مشتری')
    return { ...refund, confirm: `${money}. ${UNDELIVERED_REFUND}${commission}` }
  }
  switch (payment.order.type) {
    case 'renewal':
      return {
        ...refund,
        confirm:
          (payment.order.replaced_by === null
            ? takesBack(payment, 'زمان و حجمی که این تمدید به سرویس داده')
            : `${refundClause(payment, 'کیف پول مشتری')}. روزها و حجم این تمدید وقتی سفارش ${idLabel(payment.order.replaced_by)} جایش را گرفت از سرویس برداشته شده بود؛ با بازپرداخت چیزی در سرویس عوض نمی‌شود.`) +
          staysReplaced(payment.order.replaced),
      }
    case 'traffic':
      return {
        ...refund,
        confirm: `${refundClause(payment, 'کیف پول نماینده')} و حجمی که با آن خریده بود از حجم رباتش کم می‌شود؛ اگر از آن حجم فروخته باشد، بازپرداخت انجام نمی‌شود.`,
      }
    case 'extra_traffic':
      return { ...refund, confirm: takesBack(payment, 'حجمی که به سرویس اضافه شده') }
    case 'extra_time':
      return { ...refund, confirm: takesBack(payment, 'زمانی که به سرویس اضافه شده') }
    case 'extra_devices':
      return { ...refund, confirm: takesBack(payment, 'کاربرهایی که به سرویس اضافه شده') }
    case 'wallet_topup': {
      // The wallet took what the payment was worth: that much comes off it.
      const sum = foreignSum(payment)
      return {
        ...refund,
        confirm:
          (sum === null
            ? `${formatMoney(payment.worth)} را خودتان بیرون از فروشگاه به مشتری برگردانید؛ همین مبلغ از کیف پولش کم می‌شود. اگر خرجش کرده باشد، بازپرداخت انجام نمی‌شود.`
            : `این پرداخت ${sum} بود و کیف پول مشتری ارزش آن، ${formatMoney(payment.worth)}، را گرفت: پولش را خودتان بیرون از فروشگاه به مشتری برگردانید؛ همین ${formatMoney(payment.worth)} از کیف پولش کم می‌شود. اگر خرجش کرده باشد، بازپرداخت انجام نمی‌شود.`) +
          commission,
      }
    }
    default:
      return {
        ...refund,
        confirm: `${refundClause(payment, 'کیف پول مشتری')} و سرویسی که با این خرید ساخته شده از پنل و فروشگاه حذف می‌شود. اگر پنل جواب ندهد یا سفارش دیگری (تمدید، حجم، زمان یا کاربر اضافه) روی سرویس باشد، بازپرداخت انجام نمی‌شود.`,
      }
  }
}

/**
 * Under a refund's words, what it does with each gift its order came with («هدیه همراه خرید»): giftOnRefund().
 */
function GiftsBack({ gifts }: { gifts: PaymentGifts }) {
  const heading = useId()
  return (
    <div className="grid gap-1.5 rounded-lg border border-border bg-card px-3 py-2.5 text-footnote">
      <p id={heading} className="font-medium">
        هدیه‌های این سفارش
      </p>
      <ul aria-labelledby={heading} className="grid gap-1">
        {gifts.items.map((gift) => (
          <li key={gift.id}>
            {gift.words}: <span className={gift.back ? 'text-muted-foreground' : 'text-warning'}>{giftOnRefund(gift)}</span>
          </li>
        ))}
      </ul>
    </div>
  )
}

interface ReviewModalProps {
  payment: PaymentRow | null
  /** The payment was deleted meanwhile (an unpaid one went with its expired order): nothing more can be done to it. */
  gone?: boolean
  onClose: () => void
  /** The payment came back in a new state: into its list (what else it moved is read again — the operations' `invalidates`). */
  onReviewed: (payment: PaymentRow) => void
  /** The server says the row is out of date (someone — or the timer — got there first): reload it and the list. */
  onStale: () => void
  /** «بعدی»: the next payment of the list the admin is working through (useNextRow). */
  next: NextRow
}

/**
 * A payment's dialog: the receipt, the facts and the operations its state allows. «بعدی» walks the list so a queue of
 * receipts is reviewed in a row: after a decision the dialog stays (with «بعدی» focused) while a next payment exists, and
 * closes after the last.
 */
export function ReviewModal({ payment, gone, onClose, onReviewed, onStale, next }: ReviewModalProps) {
  // A decision draws the payment afresh (`round`): its operations as for a payment just opened.
  const [round, setRound] = useState(0)
  // Moving on through the list: the next payment's «بعدی» takes the focus.
  const [onward, setOnward] = useState(false)
  // Closed, the dialog opens next time as it did the first (state adjusted during render).
  if (payment === null && (round !== 0 || onward)) {
    setRound(0)
    setOnward(false)
  }

  const decided = () => {
    if (!next.available) {
      onClose()
      return
    }
    setOnward(true)
    setRound((current) => current + 1)
  }
  const onwards: NextRow = {
    ...next,
    go: () => {
      setOnward(true)
      next.go()
    },
  }

  return (
    <DetailModal subject={payment} gone={gone} title={(subject) => `پرداخت ${idLabel(subject.id)}`} onClose={onClose}>
      {(subject) => <ReviewBody key={round} payment={subject} onClose={onClose} onReviewed={onReviewed} onDecided={decided} onStale={onStale} next={onwards} focusNext={onward} />}
    </DetailModal>
  )
}

interface ReviewBodyProps {
  payment: PaymentRow
  onClose: () => void
  onReviewed: (payment: PaymentRow) => void
  /** A decision was made (approved, rejected, cancelled, refunded, delivered): the dialog moves on or closes. */
  onDecided: () => void
  onStale: () => void
  next: NextRow
  /** «بعدی» takes the focus as the body is drawn. */
  focusNext: boolean
}

/** Reads a payment's operation changes besides the payment: orders, services, the dashboard and the customer's page and wallet. */
const CHANGES = [queryKeys.orders, queryKeys.subscriptions, queryKeys.dashboards, queryKeys.everyUser, queryKeys.everyUserWallet]

/** A Rikhtam deposit attached changes the deposits too: their list, and the week's count that approved nothing. */
const ATTACH_CHANGES = [...CHANGES, queryKeys.deposits, queryKeys.depositSettings]

/** An operation's body: its note, and what the dialog showed of the payment for the operations held to it. */
function bodyOf(payment: PaymentRow, action: string, note: string | undefined) {
  const seen = action === 'approve' || action === 'cancel' ? { expected_status: payment.status } : action === 'refund' ? { refund_fingerprint: payment.refund_fingerprint } : undefined
  return note === undefined ? seen : { note, ...seen }
}

function ReviewBody({ payment, onClose, onReviewed, onDecided, onStale, next, focusNext }: ReviewBodyProps) {
  const specs = { ...ACTIONS, check: checkOf(payment), transaction: transactionOf(payment), approve: approveOf(payment), cancel: cancelOf(payment), refund: refundOf(payment) }
  const requestKey = useRequestKey()
  const ops = useOperations({
    specs,
    allowed: payment.actions,
    // A reminder's answer says whether the customer was told, too (`delivery`) — pressed again after no answer, it goes
    // under the same key, and reaches them once; any other operation moves the payment on, so a second finds it moved.
    // Approving, cancelling and refunding say what the dialog showed: a payment that changed since is a 409, drawn afresh.
    perform: ({ action, note }) => api.post(`/payments/${payment.id}/${action}`, bodyOf(payment, action, note), action === 'remind' ? { idempotencyKey: requestKey.keyFor([payment.id]) } : {}),
    invalidates: CHANGES,
    onDone: (answer, { action }) => {
      if (action === 'remind') requestKey.done()
      const reviewed = answer.payment
      onReviewed(reviewed)
      // The gateway's word, when it was asked: paid settles the payment as an approval does.
      const state = 'state' in answer ? answer.state : null
      const settled = action === 'approve' || action === 'retry' || state === 'paid'
      const undelivered = settled && isUndelivered(reviewed)
      // Approved or retried, and its order went to the wallet instead — or a renewal found paid at its gateway —: said so
      // (checked() words the gateway's), the dialog kept on it.
      const inWallet = settled && (reviewed.not_renewed || (state === null && reviewed.to_wallet))
      const delivery = 'delivery' in answer ? answer.delivery : null
      if (inWallet && state === null) {
        sayLanded(reviewed, action === 'retry' ? 'دوباره امتحان شد' : 'تایید شد')
      } else if (undelivered) {
        sayUndelivered(reviewed, action === 'retry')
      } else if (state !== null) {
        const { tone, words, description } = checked(reviewed, state, 'asked' in answer ? answer.asked : true)
        toast[tone](`پرداخت ${idLabel(reviewed.id)} ${words}`, { description })
      } else if (delivery === 'unsure') {
        toast.warning(sentUnsure('یادآوری', 'مشتری'))
      } else if (delivery !== null && !isDelivered(delivery)) {
        toast.warning('یادآوری فرستاده نشد', { description: NOT_DELIVERED[delivery]('مشتری', reviewed.user.telegram_id !== null) })
      } else {
        // A customer without Telegram was reminded by email.
        toast.success(`پرداخت ${idLabel(reviewed.id)} ${delivery === 'emailed' ? `یادآوری ${EMAILED}` : specs[action].done}`)
      }
      // A reminder, a gateway that has not been paid, a delivery that failed (the retry is right there), or a renewal
      // that went to the wallet instead, keeps the dialog as it is.
      if (action === 'remind' || (state !== null && state !== 'paid') || undelivered || inWallet) ops.close()
      else onDecided()
    },
    onStale,
  })
  // A transaction id given (TransactionForm's own form): the gateway's word, said as «استعلام از درگاه»'s — paid, the
  // dialog moves on as after a decision (a delivery that failed, or a renewal that went to the wallet instead, keeps it);
  // else it stays.
  const askedWith = ({ payment: reviewed, state, asked }: PaymentCheckResponse) => {
    onReviewed(reviewed)
    const undelivered = state === 'paid' && isUndelivered(reviewed)
    if (undelivered) {
      sayUndelivered(reviewed)
    } else {
      const { tone, words, description } = checked(reviewed, state, asked)
      toast[tone](`پرداخت ${idLabel(reviewed.id)} ${words}`, { description })
    }
    if (state === 'paid' && !undelivered && !reviewed.not_renewed) onDecided()
    else ops.close()
  }
  // A Rikhtam deposit attached (RikhtamAttach's own form): said as an approval is, with Rikhtam's words and its fee.
  const attached = ({ payment: reviewed, message, fee }: PaymentRikhtamAttachResponse) => {
    onReviewed(reviewed)
    // Rikhtam took it, but the payment is not paid by it (a deposit short of its order, or not decided yet): said as it
    // stands, the dialog kept on it.
    if (reviewed.status !== 'paid') {
      toast.warning(`پرداخت ${idLabel(reviewed.id)} هنوز تایید نشده است`, { description: message || undefined })
      ops.close()
      return
    }
    // Approved, and its order went to the wallet instead: said so, the dialog kept on it.
    if (reviewed.to_wallet) {
      sayLanded(reviewed, 'با واریز ریختم تایید شد')
      ops.close()
      return
    }
    // Approved: a delivery that failed keeps the dialog, its retry right there.
    if (isUndelivered(reviewed)) {
      sayUndelivered(reviewed)
      ops.close()
      return
    }
    const charged = fee === null ? null : `کارمزد ریختم: ${formatMoney(fee)}`
    toast.success(`پرداخت ${idLabel(reviewed.id)} با واریز ریختم تایید شد و ${BRINGS[reviewed.order.type].done}`, {
      description: [message, charged].filter((line) => line !== null && line !== '').join(' · ') || undefined,
    })
    onDecided()
  }
  // Not while an operation runs — one of the operations', or a strip's own form (a Rikhtam deposit attached), which
  // holds the dialog open: its answer belongs to this payment.
  const held = useHeld()
  const onward = next.available && ops.running === null && !held

  return (
    <div className="grid gap-5">
      {/* The server's words (Receipts::SAME_PICTURE), as the bot and the report group say them. */}
      {payment.same_receipt !== null && (
        <Callout tone="warning" icon={TriangleAlert}>
          همین تصویر رسید برای پرداخت <TextLink to={searchLink('/payments', payment.same_receipt)}>{idLabel(payment.same_receipt)}</TextLink> هم فرستاده شده است؛ مطمئن شوید که برای هر دو جدا واریز شده
          است.
        </Callout>
      )}
      <div className="grid gap-5 lg:grid-cols-[1.2fr_1fr]">
        <ReceiptView payment={payment} />
        <Facts payment={payment} />
      </div>
      {/* The review is the dialog's business: on a phone, its decisions stay at the sheet's foot under a tall receipt. */}
      <OperationsSection
        ops={ops}
        specs={specs}
        subject="این پرداخت"
        foot
        extra={(action) => action === 'refund' && payment.gifts !== null && <GiftsBack gifts={payment.gifts} />}
        form={(action) =>
          action === 'transaction' ? (
            <TransactionForm payment={payment} invalidates={CHANGES} onCancel={ops.close} onAsked={askedWith} onStale={onStale} />
          ) : (
            <RikhtamAttach payment={payment} invalidates={ATTACH_CHANGES} onCancel={ops.close} onAttached={attached} onStale={onStale} />
          )
        }
      />
      <DetailFooter user={payment.user} busy={ops.running !== null} onClose={onClose}>
        {/* Held (aria-disabled), not disabled: with no next payment it keeps the focus it was given, and a press does nothing. */}
        <Button variant="secondary" size="sm" busy={next.busy} aria-disabled={!onward} autoFocus={focusNext} onClick={next.go} className="max-md:h-11">
          بعدی
          <ChevronRight className="rtl:rotate-180" aria-hidden />
        </Button>
      </DetailFooter>
    </div>
  )
}

/**
 * Everything known about the payment — an online one's gateway, its id there, its page's end, when it was last asked, and
 * why it is held for support if it is, with what came for it and what was named on it. One made straight on a blockchain,
 * or in Telegram Stars, has no gateway to name: the first one's id is its transfer's hash, the other's is in Telegram.
 */
function Facts({ payment }: { payment: PaymentRow }) {
  const brings = orderBrings(payment.order)
  const online = payment.kind === 'online'
  const onChain = payment.coin !== null
  const moneyIn = moneyInNote(payment)

  return (
    <FactList>
      {/* A space, not a margin alone, between the badge and the words beside it: two words for assistive tech, not one. */}
      <Fact label="وضعیت">
        <StatusBadge status={PAYMENT_STATUS[payment.status]} /> {payment.auto_approved && <span className="ms-1 text-footnote text-muted-foreground">خودکار، بعد از مهلت بررسی</span>}
        {payment.held && <span className="ms-1 text-footnote text-warning">{HELD}</span>} {moneyIn !== null && <span className="ms-1 text-footnote text-warning">{moneyIn}</span>}{' '}
        {payment.reviewer && !payment.auto_approved && (
          <span className="ms-1 text-footnote text-muted-foreground">
            <DecidedBy reviewer={payment.reviewer} person={payment.reviewer_name} />
          </span>
        )}
      </Fact>
      <Fact label="مبلغ">
        <span className="font-medium tabular">{formatMoney(payment.amount)}</span>
      </Fact>
      <ForeignFacts payment={payment} />
      <CoinFacts payment={payment} />
      <DiscountFact order={payment.order} />
      <CustomerFacts user={payment.user} />
      {/* A plan's or server's name may be Latin: each set apart, so the dots stay between them. */}
      <Fact label="بابت">
        {ORDER_TYPE[payment.order.type]}
        {brings && ` · ${brings.amount}`}
        {payment.order.plan && (
          <>
            {' · '}
            {/* A renewal onto another plan: the one it left, then its own («A ← B»). */}
            {payment.order.plan_was && (
              <>
                <bdi>{payment.order.plan_was}</bdi> ←{' '}
              </>
            )}
            <bdi>{payment.order.plan}</bdi>
          </>
        )}
        {payment.order.server && (
          <>
            {' · '}
            <bdi>{payment.order.server}</bdi>
          </>
        )}
      </Fact>
      <Fact label="سفارش">
        <TextLink to={searchLink('/orders', payment.order.id)}>
          <span dir="ltr">#{payment.order.id}</span>
        </TextLink>{' '}
        <StatusBadge status={ORDER_STATUS[payment.order.status]} className="ms-1" />{' '}
        {payment.order.subscription_id && (
          <TextLink to={searchLink('/subscriptions', payment.order.subscription_id)} className="ms-1 text-footnote">
            اشتراک <span dir="ltr">#{payment.order.subscription_id}</span>
          </TextLink>
        )}
      </Fact>
      {/* A free service that came with another order as its gift: that order. */}
      {payment.order.gift_of !== null && (
        <Fact label="هدیه همراه">
          <TextLink to={searchLink('/orders', payment.order.gift_of)}>سفارش {idLabel(payment.order.gift_of)}</TextLink>
        </Fact>
      )}
      {/* A renewal whose period had not begun when a newer one was delivered: its days and traffic went, its money stayed — unless refunded since. */}
      {payment.order.replaced_by !== null && (
        <Fact label="جایگزین‌شده با">
          <TextLink to={searchLink('/orders', payment.order.replaced_by)}>سفارش {idLabel(payment.order.replaced_by)}</TextLink> <ReplacedMoney status={payment.order.status} />
        </Fact>
      )}
      {payment.order.notes && payment.order.status === 'failed' && (
        <Fact label="خطای تحویل">
          <span className="text-danger">{payment.order.notes}</span>
        </Fact>
      )}
      <Fact label="روش">
        {payment.method}
        {payment.summary && <MethodSummary summary={payment.summary} className="block text-footnote text-muted-foreground" />}
        {online && payment.gateway_label && <span className="block text-footnote text-muted-foreground">{hasGateway(payment) ? <>درگاه {payment.gateway_label}</> : payment.gateway_label}</span>}
        {payment.kind === null && <span className="block text-footnote text-warning">درایور این روش نصب نیست</span>}
      </Fact>
      {payment.reference && (
        <Fact label={onChain ? 'هش تراکنش' : online ? `شناسه در ${tellerOf(payment)}` : 'مرجع'}>
          <bdi dir="ltr" className="text-footnote">
            {payment.reference}
          </bdi>
        </Fact>
      )}
      {/* The page the customer pays on takes money until then («۲۵ دقیقه دیگر»): a pending payment's alone, what it waits on — a held one waits on support. */}
      {payment.status === 'pending' && !payment.held && payment.link_expires_at && (
        <Fact label={hasGateway(payment) ? 'مهلت پرداخت در درگاه' : 'مهلت پرداخت'}>
          <span className="text-muted-foreground">
            {formatDate(payment.link_expires_at)} ({timeAgo(payment.link_expires_at)})
          </span>
        </Fact>
      )}
      {payment.checked_at && (
        <Fact label="آخرین استعلام">
          <span className="text-muted-foreground">{timeAgo(payment.checked_at)}</span>
        </Fact>
      )}
      <Fact label="ثبت">
        <span className="text-muted-foreground">{formatDate(payment.created_at)}</span>
      </Fact>
      {payment.receipt?.sent_at && (
        <Fact label="رسید">
          <span className="text-muted-foreground">{formatDate(payment.receipt.sent_at)}</span>
        </Fact>
      )}
      {payment.paid_at && (
        <Fact label="پرداخت">
          <span className="text-muted-foreground">{formatDate(payment.paid_at)}</span>
        </Fact>
      )}
      {payment.receipt?.note && (
        <Fact label="پیام مشتری">
          {/* One box around however many lines, each in its own direction. */}
          <p dir="auto" className="rounded-lg border border-border bg-fill px-2.5 py-1.5 whitespace-pre-line">
            {payment.receipt.note}
          </p>
        </Fact>
      )}
      {/* Held for support: why (its gateway's answer does not fit it, or it kept money on it unsettled for 48 hours) — or support's note once it was cancelled. */}
      {payment.held && payment.description && (
        <Fact label="بررسی پشتیبانی">
          <span className="text-warning">{payment.description}</span>
        </Fact>
      )}
      <LookedUpFacts payment={payment} />
      {!payment.held && (payment.status === 'failed' || payment.status === 'cancelled') && payment.description && <Fact label="دلیل">{payment.description}</Fact>}
      {/* Paid after its order closed: the money is the customer's, in their wallet — it paid nothing of the order. */}
      {payment.to_wallet && (
        <Fact label="کیف پول">
          <span className="text-warning">{payment.description}</span>
        </Fact>
      )}
      {payment.refund_note && <Fact label="توضیح بازپرداخت">{payment.refund_note}</Fact>}
      {/* A month's usage order: the wallet paid it as the services were used — no refund is offered (MeteredGates::USAGE_REFUND). */}
      {payment.order.type === 'usage' && (
        <Fact label="بازپرداخت">
          <span className="text-muted-foreground">{USAGE_REFUND}</span>
        </Fact>
      )}
    </FactList>
  )
}

/** A value of a transfer's, whole and left to right, selected by a click. */
function Latin({ children }: { children: string }) {
  return (
    <bdi dir="ltr" className="text-footnote break-all select-all">
      {children}
    </bdi>
  )
}

/**
 * What a payment made straight on a blockchain asked its customer to send — the exact amount that had to arrive (a little
 * over the order's sum in the coin), the network, the address, the comment —: what support looks the transfer up by.
 * Nothing for any other payment.
 */
function CoinFacts({ payment: { coin } }: { payment: PaymentRow }) {
  if (coin === null) return null

  return (
    <>
      <Fact label="مقدار دقیق">
        <Latin>{coin.amount}</Latin>
      </Fact>
      <Fact label="شبکه">
        <Latin>{coin.network}</Latin>
      </Fact>
      <Fact label="آدرس">
        <Latin>{coin.address}</Latin>
      </Fact>
      {coin.memo !== null && (
        <Fact label="کامنت">
          <Latin>{coin.memo}</Latin>
        </Fact>
      )}
    </>
  )
}

/**
 * What support looks up of an online payment: the transfers on a blockchain it is held for, the oldest first — how much
 * came, when, its hash, and whether another payment was held for the same one first —, then the hashes or transaction
 * numbers its customer's returns, its payer or support named on it (namedApart()). Nothing for a payment with neither.
 */
function LookedUpFacts({ payment }: { payment: PaymentRow }) {
  const { held_transfers: transfers } = payment
  const named = namedApart(payment)

  return (
    <>
      {transfers.length > 0 && (
        <Fact label="آنچه رسیده است">
          <ul className="grid gap-2">
            {transfers.map((transfer, index) => (
              <li key={`${index}:${transfer.transaction}`} className="grid gap-0.5">
                <span>
                  <bdi dir="ltr" className="font-medium tabular">
                    {formatForeign(transfer.amount, transfer.currency)}
                  </bdi>{' '}
                  <span className="text-footnote text-muted-foreground">{formatDate(transfer.at)}</span>
                </span>
                <Latin>{transfer.transaction}</Latin>
                {transfer.held_first !== null && <span className="text-footnote text-warning">{heldFirst(transfer.held_first)}</span>}
              </li>
            ))}
          </ul>
        </Fact>
      )}
      {named.length > 0 && (
        <Fact label={payment.coin !== null ? 'هش ثبت‌شده' : 'شماره تراکنش ثبت‌شده'}>
          <ul className="grid gap-0.5">
            {named.map((transaction) => (
              <li key={transaction}>
                <Latin>{transaction}</Latin>
              </li>
            ))}
          </ul>
        </Fact>
      )}
    </>
  )
}

/**
 * A payment asked in another currency than Toman (NOWPayments' dollars): the sum its gateway was asked, Latin and set
 * apart, the rate it was asked at, and what it was worth in Toman — its sum at that rate, never above the order's Toman:
 * what a refund, a credit to the wallet, cashback and commission are counted from. Of one held for support, said to be
 * its worth as it was opened: what came may be worth another sum by now. Nothing for a payment in Toman.
 */
function ForeignFacts({ payment }: { payment: PaymentRow }) {
  const { currency, currency_amount: amount, currency_rate: rate } = payment
  if (currency === null || amount === null) return null

  return (
    <>
      <Fact label="مبلغ ارزی">
        <bdi dir="ltr" className="font-medium tabular">
          {formatForeign(amount, currency)}
        </bdi>
        {rate !== null && <span className="block text-footnote text-muted-foreground">{atRate(currency, rate)}</span>}
      </Fact>
      <Fact label={payment.held ? 'ارزش هنگام باز شدن' : 'ارزش'}>
        <span className="tabular">{formatMoney(payment.worth)}</span>
        <span className="block text-footnote text-muted-foreground">مبلغ ارزی به همین نرخ، نه بیشتر از مبلغ سفارش؛ بازپرداخت، برگشت پول به کیف پول، کش‌بک و پورسانت از همین حساب می‌شود.</span>
      </Fact>
    </>
  )
}

/** A picture every browser draws, by its file name; a photo Telegram sent as a photo has none and is a JPEG. */
const DRAWABLE = /\.(jpe?g|png|webp|gif)$/i

/** Support's own record of money paid outside the shop, for an order it made by hand (Payments\Drivers\Outside). */
const OUTSIDE = 'outside'

/** The receipt picture (ApiPicture), or why the payment has none. */
function ReceiptView({ payment }: { payment: PaymentRow }) {
  if (!payment.receipt) {
    // The outside method settles at once as the wallet does — but no wallet paid it. A driver no longer installed (its
    // kind unknown) took no receipt: the card's, which might, is built in.
    const why =
      payment.gateway === OUTSIDE
        ? 'پرداخت خارج از فروشگاه که پشتیبانی ثبت کرده؛ رسیدی در کار نیست'
        : payment.kind === null
          ? 'درایور روش این پرداخت نصب نیست؛ رسیدی در کار نیست'
          : payment.kind === 'instant'
            ? 'پرداخت از کیف پول؛ رسیدی در کار نیست'
            : payment.coin !== null
              ? 'پرداخت مستقیم در شبکه؛ رسیدی در کار نیست و فروشگاه واریز را خودش در شبکه پیدا می‌کند'
              : payment.kind === 'online'
                ? `پرداخت آنلاین در ${hasGateway(payment) ? 'صفحه درگاه' : tellerOf(payment)}؛ رسیدی در کار نیست و نتیجه‌اش را ${tellerOf(payment)} می‌گوید`
                : payment.status === 'pending'
                  ? 'مشتری هنوز رسیدی نفرستاده است'
                  : 'این پرداخت رسیدی ندارد'
    return <PictureNote place="column">{why}</PictureNote>
  }

  const { name } = payment.receipt
  return (
    <ApiPicture
      path={`/payments/${payment.id}/receipt`}
      alt={`رسید پرداخت ${idLabel(payment.id)}`}
      name={name ?? `receipt-${payment.id}.jpg`}
      what="رسید"
      undrawable={name !== null && !DRAWABLE.test(name)}
      place="column"
    />
  )
}
