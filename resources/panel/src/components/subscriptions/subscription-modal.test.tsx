import { useState } from 'react'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { toast } from 'sonner'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { SubscriptionModal } from '@/components/subscriptions/subscription-modal'
import type { Session, SubscriptionRefundQuote, SubscriptionRefundQuoteResponse, SubscriptionRow } from '@/lib/api-types'
import { idLabel } from '@/lib/direction'
import { formatDate } from '@/lib/format'
import { AGENT_SHOP, OWNER, signedIn, until } from '@/test/render'
import { CLAIMED_AT, claimedServiceRow, subscriptionRow } from '@/test/rows'
import { json, noContent, refusal, server, type Answer, type SentRequest } from '@/test/server'

/*
 * A service's dialog (components/subscriptions/subscription-modal): a delete whose panel fails, then «حذف فقط از
 * فروشگاه» and its refusal; a service added by its link, deleted from the shop alone at the admin's choice, its client
 * kept; a delete's refund — the quote read as it opens and waited for, its breakdown (the time left in days too), the
 * amount given back (typed within what was paid, or none), said in the toast, a refusal said above it; a delete that
 * leaves the client on the panel (the client kept, the delete without the panel) giving it back only once turned on —;
 * a dead link with nothing to copy; the focus after an operation; an hourly plan's terms; a free test's plan line,
 * and no auto-renewal; a claimed service's plan, picked when it is renewed, and when it was claimed; when an ended
 * service goes by itself, while the shop removes it; the device limit a renewal queued behind the period in use.
 */

const SERVICE = subscriptionRow()
const PANEL_DOWN = 'پنل «آلمان»: پاسخ نداد.'
const LEAVE_REFUSED = 'پنل سرور «آلمان» در دسترس است؛ کلاینت این سرویس فقط وقتی روی پنل می‌ماند که پنل جواب ندهد.'

const leaves = (request: SentRequest) => (request.body as { leave_panel?: boolean }).leave_panel === true

const props = () => ({ onClose: vi.fn(), onChanged: vi.fn(), onDeleted: vi.fn(), onStale: vi.fn(), onMove: vi.fn() })

/** The modal over `subscription`, in a panel signed in to the shop `session` shows. */
function show(subscription: SubscriptionRow = SERVICE, { gone = false, session = OWNER }: { gone?: boolean; session?: Session } = {}) {
  const handlers = props()
  render(<SubscriptionModal subscription={subscription} gone={gone} {...handlers} />, { wrapper: signedIn({ session }).wrapper })
  return handlers
}

/** The service's modal open, its delete answered by `withoutPanel` once the admin chooses to leave the panel out. */
function open(withoutPanel: Answer, session: Session = OWNER) {
  server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, (request) => (leaves(request) ? withoutPanel : refusal(502, PANEL_DOWN, { panel: [PANEL_DOWN] })))
  return show(SERVICE, { session })
}

/** What deleting the service gives back as the quote says it: by default nothing, nothing having been paid for it. */
const QUOTE = `/api/admin/subscriptions/${SERVICE.id}/refund-quote`

const NOTHING_PAID: SubscriptionRefundQuote = {
  paid: '0.00',
  traffic_left: 0.5,
  time_left: 0.5,
  fraction: 0,
  fee_percent: 0,
  amount: '0.00',
  basis: 'both',
  reason: 'nothing_paid',
  synced_at: '2026-10-06T09:00:00Z',
  fingerprint: '0n0th1ng00',
  orders: [],
}

/** «حذف سرویس»: its strip, once the quote of what it would give back is read (its confirm waits for it). */
async function openDelete() {
  fireEvent.click(await screen.findByRole('button', { name: 'حذف سرویس' }))
  await until(() => expect(screen.queryByLabelText('در حال محاسبه مبلغ قابل بازگشت')).toBeNull())
}

/** «حذف سرویس», then its strip's own «حذف سرویس»: the panel does not take it, and the modal asks. */
async function deleteOnPanel() {
  await openDelete()
  fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))
  await until(() => expect(screen.getByRole('button', { name: 'حذف فقط از فروشگاه' })).toBeTruthy())
  expect(screen.getByText(PANEL_DOWN)).toBeTruthy()
}

const deletes = () =>
  server()
    .sent('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`)
    .map((request) => request.body)

beforeEach(() => {
  vi.spyOn(toast, 'warning')
  vi.spyOn(toast, 'success')
  server().on('GET', QUOTE, json({ quote: NOTHING_PAID } satisfies SubscriptionRefundQuoteResponse))
})

describe('a delete the panel did not take', () => {
  it('deletes the service in the shop alone when the admin chooses so, and says its client stayed on the panel for them to remove', async () => {
    const { onDeleted, onClose } = open(noContent)
    await deleteOnPanel()
    expect(screen.getByText(/تا خودتان حذفش نکنید کار می‌کند/)).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'حذف فقط از فروشگاه' }))

    await until(() => expect(onDeleted).toHaveBeenCalledWith(SERVICE))
    expect(onClose).toHaveBeenCalled()
    expect(toast.warning).toHaveBeenCalledWith('سرویس amir_1 حذف شد؛ کلاینتش روی سرور «آلمان» ماند و باید خودتان حذفش کنید')
    expect(deletes()).toEqual([{ note: '' }, { note: '', leave_panel: true }])
  })

  it('leaves the client to support in an agent’s shop — the agent reaches no panel', async () => {
    open(noContent, AGENT_SHOP)
    await deleteOnPanel()
    expect(screen.getByText(/تا پشتیبانی حذفش نکند کار می‌کند/)).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'حذف فقط از فروشگاه' }))

    await until(() => expect(toast.warning).toHaveBeenCalledWith('سرویس amir_1 حذف شد؛ کلاینتش روی سرور «آلمان» ماند و حذفش از سرور با پشتیبانی است'))
    expect(screen.queryByText(/خودتان/)).toBeNull()
  })

  it('goes back to the delete with the server’s message when the server refuses to leave the client on the panel', async () => {
    const { onDeleted, onStale } = open(refusal(422, LEAVE_REFUSED, { status: [LEAVE_REFUSED] }))
    await deleteOnPanel()

    fireEvent.click(screen.getByRole('button', { name: 'حذف فقط از فروشگاه' }))

    await until(() => expect(screen.getByText(LEAVE_REFUSED)).toBeTruthy())
    expect(screen.queryByRole('button', { name: 'حذف فقط از فروشگاه' })).toBeNull()
    expect(screen.getByRole('button', { name: 'حذف سرویس' })).toBeTruthy()
    expect(onDeleted).not.toHaveBeenCalled()
    expect(onStale).toHaveBeenCalled()
    // Said once, the focus on it: the button pressed is gone.
    expect(screen.getAllByText(LEAVE_REFUSED)).toHaveLength(1)
    expect(document.activeElement?.textContent).toContain(LEAVE_REFUSED)
  })

  it('stays where it is when the admin cancels the question', async () => {
    const { onDeleted } = open(noContent)
    await deleteOnPanel()

    fireEvent.click(screen.getByRole('button', { name: 'لغو حذف' }))

    expect(screen.queryByRole('button', { name: 'حذف فقط از فروشگاه' })).toBeNull()
    expect(screen.getByRole('button', { name: 'غیرفعال کردن' })).toBeTruthy()
    expect(deletes()).toEqual([{ note: '' }])
    expect(onDeleted).not.toHaveBeenCalled()
    // Back on the operation it was asked of.
    await until(() => expect(document.activeElement?.textContent).toBe('حذف سرویس'))
  })
})

describe('a delete while an order of the service is open', () => {
  const OPEN_ORDER = 'سفارش #142 این سرویس هنوز تمام نشده است (در انتظار پرداخت، در حال تحویل یا تحویل ناموفق)؛ اول آن را تحویل، لغو یا بازپرداخت کنید، بعد سرویس را حذف کنید.'

  it('says which order holds it, once, and deletes nothing', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, refusal(422, OPEN_ORDER, { status: [OPEN_ORDER] }))
    const { onDeleted, onStale } = show()

    await openDelete()
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    // The order it names kept whole, right to left: «سفارش #142», never «142# سفارش».
    const said = OPEN_ORDER.replace('#142', idLabel(142))
    await until(() => expect(screen.getByText(said)).toBeTruthy())
    expect(screen.getAllByText(said)).toHaveLength(1)
    expect(screen.queryByRole('button', { name: 'حذف فقط از فروشگاه' })).toBeNull()
    expect(onDeleted).not.toHaveBeenCalled()
    expect(onStale).toHaveBeenCalled()
    expect(deletes()).toEqual([{ note: '' }])
  })
})

/** A service a customer added by its link, a client made by hand on its panel: no plan until a renewal gives it one. */
const CLAIMED = claimedServiceRow()
const KEEP_CLIENT = 'حذف فقط از فروشگاه (کلاینت روی پنل می‌ماند)'

describe('a service added by its link', () => {
  it('may be deleted from the shop alone, its client kept on the panel for the customer it belongs to to send the link again', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted, onClose } = show(CLAIMED)

    await openDelete()
    expect(screen.getByText(/صاحبش می‌تواند با فرستادن لینک دوباره اضافه‌اش کند/)).toBeTruthy()
    // A running one's customer hears of it, with the note, as from the delete itself.
    expect(screen.getByRole('button', { name: KEEP_CLIENT, description: /اگر سرویس فعال باشد، مشتری با توضیح شما از حذفش خبردار می‌شود/ })).toBeTruthy()
    expect(screen.getByRole('button', { name: 'حذف سرویس' })).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: KEEP_CLIENT }))

    await until(() => expect(onDeleted).toHaveBeenCalledWith(CLAIMED))
    expect(deletes()).toEqual([{ note: '', leave_panel: true }])
    expect(onClose).toHaveBeenCalled()
    expect(toast.success).toHaveBeenCalledWith('سرویس amir_1 فقط از فروشگاه حذف شد؛ کلاینتش روی سرور «آلمان» ماند تا صاحبش با لینکش اضافه‌اش کند')
    expect(toast.warning).not.toHaveBeenCalled()
  })

  it('is deleted from its panel too by the delete itself', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show(CLAIMED)

    await openDelete()
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalledWith(CLAIMED))
    expect(deletes()).toEqual([{ note: '' }])
  })

  it('is the only service whose delete offers to keep its client', async () => {
    show()

    fireEvent.click(await screen.findByRole('button', { name: 'حذف سرویس' }))

    expect(screen.getByRole('button', { name: 'برگشت' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: KEEP_CLIENT })).toBeNull()
    expect(screen.queryByText(/صاحبش می‌تواند/)).toBeNull()
  })

  it('offers no delete from the shop alone in an agent’s shop — leaving a client on a working panel is the main shop’s alone', async () => {
    show(CLAIMED, { session: AGENT_SHOP })

    fireEvent.click(await screen.findByRole('button', { name: 'حذف سرویس' }))

    expect(screen.getByRole('button', { name: 'برگشت' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: KEEP_CLIENT })).toBeNull()
    expect(screen.queryByText(/صاحبش می‌تواند/)).toBeNull()
  })
})

/** The modal as a list page holds it: the row an operation hands back is the one it shows. */
function Following({ first }: { first: SubscriptionRow }) {
  const [subscription, setSubscription] = useState(first)
  return <SubscriptionModal subscription={subscription} {...props()} onChanged={setSubscription} />
}

describe('an operation that takes its own button away', () => {
  it('leaves the focus on what the service offers now — never on the document', async () => {
    const gone = subscriptionRow({ status: 'deleted', actions: { sync: false, extend: false, enable: false, disable: false, move: false, transfer: false, delete: true } })
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/sync`, json({ subscription: gone }))
    render(<Following first={SERVICE} />, { wrapper: signedIn().wrapper })
    const sync = await screen.findByRole('button', { name: 'به‌روزرسانی از پنل' })

    sync.focus()
    fireEvent.click(sync)

    await until(() => expect(screen.queryByRole('button', { name: 'به‌روزرسانی از پنل' })).toBeNull())
    expect(document.activeElement?.textContent).toBe('حذف سرویس')
  })
})

describe('a service whose link no longer works', () => {
  it('keeps the link for what it was, says it is dead, and offers nothing to copy — its client gone from the panel', async () => {
    show(subscriptionRow({ status: 'deleted' }))

    expect(await screen.findByText('https://sub.example.com/s/Zx81')).toBeTruthy()
    expect(screen.getByText('این لینک دیگر کار نمی‌کند.')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'کپی' })).toBeNull()
  })

  it('— the service deleted from the shop meanwhile', async () => {
    show(SERVICE, { gone: true })

    expect(await screen.findByText('این لینک دیگر کار نمی‌کند.')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'کپی' })).toBeNull()
  })

  it('is copied while it works', async () => {
    show()

    expect(await screen.findByRole('button', { name: 'کپی' })).toBeTruthy()
    expect(screen.queryByText('این لینک دیگر کار نمی‌کند.')).toBeNull()
  })
})

/**
 * Paid 120٬000 for its current period — its purchase and extra traffic, each less its cashback —, 60٪ of its traffic and
 * 40٪ of its time left: by the shop's rule, the less of the two, less a 10٪ fee, 43٬200 Toman.
 */
const PAID: SubscriptionRefundQuote = {
  paid: '120000.00',
  traffic_left: 0.6,
  time_left: 0.4,
  fraction: 0.4,
  fee_percent: 10,
  amount: '43200.00',
  basis: 'both',
  reason: null,
  synced_at: '2026-10-06T09:00:00Z',
  fingerprint: 'p4id120000',
  orders: [
    { id: 12, type: 'purchase', amount: '100000.00', left: '0.4000', worth: '40000.00' },
    { id: 15, type: 'extra_traffic', amount: '20000.00', left: '0.4000', worth: '8000.00' },
  ],
}

const REFUND_SWITCH = 'بازگرداندن به کیف پول'

/** What the share given back is, under the counted orders (refund-part, the bot's words). */
const EACH_ORDER = 'هر سفارش به اندازه باقی‌مانده آنچه خودش آورده حساب می‌شود؛ جمع مبلغ‌های بعد از «=» مبلغ برگشتی پیش از کسر کارمزد است.'

/** The refund part of the delete's strip. */
const refundPart = () => within(screen.getByRole('region', { name: 'بازگشت وجه' }))

/** Each counted order's line: its share left of what it counts, and what that is worth. */
const orderLines = () =>
  refundPart()
    .getAllByRole('listitem')
    .map((line) => line.textContent)

/** What the refund part says beside one of its labels. */
const refundFact = (label: string) => refundPart().getByText(label).nextElementSibling?.textContent

describe('a delete that gives back what is left of the service', () => {
  beforeEach(() => {
    server().on('GET', QUOTE, json({ quote: PAID } satisfies SubscriptionRefundQuoteResponse))
  })

  it('shows what was paid, what is left and the shop’s rule, and gives back the amount they come to, said in the toast', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show()
    await openDelete()

    const part = within(screen.getByRole('region', { name: 'بازگشت وجه' }))
    expect(part.getByText('۱۲۰٬۰۰۰ تومان')).toBeTruthy()
    expect(orderLines()).toEqual([`${idLabel(12)} خرید: ۴۰٪ از ۱۰۰٬۰۰۰ تومان = ۴۰٬۰۰۰ تومان`, `${idLabel(15)} حجم اضافه: ۴۰٪ از ۲۰٬۰۰۰ تومان = ۸٬۰۰۰ تومان`])
    expect(part.getByText('۶۰٪')).toBeTruthy()
    expect(part.getByText('۴۰٪')).toBeTruthy()
    expect(refundFact('سهم برگشتی')).toContain('۴۰٪ (کمتر حجم و زمان باقی‌مانده)')
    expect(part.getByText(EACH_ORDER)).toBeTruthy()
    expect(part.getByText('۱۰٪')).toBeTruthy()
    expect(part.getByText('۴۳٬۲۰۰ تومان')).toBeTruthy()
    expect((part.getByRole('switch', { name: REFUND_SWITCH }) as HTMLButtonElement).getAttribute('aria-checked')).toBe('true')
    expect((part.getByLabelText('مبلغ بازگشت (تومان)') as HTMLInputElement).value).toBe('43200')

    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalledWith(SERVICE))
    expect(deletes()).toEqual([{ note: '', refund_amount: '43200', refund_fingerprint: 'p4id120000' }])
    expect(toast.success).toHaveBeenCalledWith('سرویس amir_1 حذف شد؛ ۴۳٬۲۰۰ تومان به کیف پول مشتری برگشت')
  })

  it('gives back the amount support typed instead, within what was paid', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show()
    await openDelete()

    const amount = screen.getByLabelText('مبلغ بازگشت (تومان)')
    fireEvent.change(amount, { target: { value: '200000' } })
    expect(screen.getByText('مبلغی تا ۱۲۰٬۰۰۰ تومان بنویسید؛ بیشتر از پرداخت دوره فعلی برنمی‌گردد.')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))
    expect(deletes()).toEqual([])

    fireEvent.change(amount, { target: { value: '۲۰٬۰۰۰' } })
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '', refund_amount: '20000', refund_fingerprint: 'p4id120000' }])
  })

  it('gives back nothing once its switch is off', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show()
    await openDelete()

    fireEvent.click(screen.getByRole('switch', { name: REFUND_SWITCH }))
    expect(screen.queryByLabelText('مبلغ بازگشت (تومان)')).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '' }])
    expect(toast.success).toHaveBeenCalledWith('سرویس amir_1 حذف شد')
  })

  it('waits for the quote before its delete goes', async () => {
    const quote = server().hold('GET', QUOTE)
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show()

    fireEvent.click(await screen.findByRole('button', { name: 'حذف سرویس' }))
    await until(() => expect(quote.waiting).toBe(1))
    const confirm = screen.getByRole('button', { name: 'حذف سرویس' })
    expect(confirm.getAttribute('aria-disabled')).toBe('true')
    fireEvent.click(confirm)
    expect(deletes()).toEqual([])

    quote.answer(json({ quote: PAID } satisfies SubscriptionRefundQuoteResponse))
    await until(() => expect(screen.getByRole('button', { name: 'حذف سرویس' }).getAttribute('aria-disabled')).toBeNull())
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '', refund_amount: '43200', refund_fingerprint: 'p4id120000' }])
  })

  it('deletes without a refund when the quote could not be read, saying so', async () => {
    server().on('GET', QUOTE, refusal(500, 'خطای سرور.')).on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show()

    fireEvent.click(await screen.findByRole('button', { name: 'حذف سرویس' }))
    expect(await screen.findByText('تا خوانده نشود، سرویس بدون بازگشت وجه حذف می‌شود.')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '' }])
  })

  it('says a service with nothing paid for it gives nothing back, and offers no switch', async () => {
    server().on('GET', QUOTE, json({ quote: { ...NOTHING_PAID, traffic_left: null } } satisfies SubscriptionRefundQuoteResponse))
    show()
    await openDelete()

    expect(screen.getByText(/پرداختی از مشتری فعلی‌اش ثبت نشده است/)).toBeTruthy()
    expect(screen.queryByRole('switch', { name: REFUND_SWITCH })).toBeNull()
  })

  it('says when the usage it is worked out from was last read from the panel, or that it never was', async () => {
    server().on('GET', QUOTE, json({ quote: { ...PAID, synced_at: null } } satisfies SubscriptionRefundQuoteResponse))
    show()
    await openDelete()

    expect(within(screen.getByRole('region', { name: 'بازگشت وجه' })).getByText(/آخرین خواندن مصرف: هنوز از پنل خوانده نشده/)).toBeTruthy()
  })

  it('says why the amount is nothing, its switch off — support may still give some back', async () => {
    server()
      .on('GET', QUOTE, json({ quote: { ...PAID, fraction: 0, amount: '0.00', reason: 'not_counted', basis: 'time', time_left: null } } satisfies SubscriptionRefundQuoteResponse))
      .on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show()
    await openDelete()

    const part = within(screen.getByRole('region', { name: 'بازگشت وجه' }))
    expect(part.getByText('قاعده فروشگاه چیزی از آنچه برای این سرویس پرداخت شده را حساب نمی‌کند')).toBeTruthy()
    expect(part.getByRole('switch', { name: REFUND_SWITCH }).getAttribute('aria-checked')).toBe('false')
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '' }])
  })

  it('offers nothing back for a service that ended, saying so', async () => {
    server()
      .on('GET', QUOTE, json({ quote: { ...PAID, fraction: 0, amount: '0.00', reason: 'ended', time_left: 0 } } satisfies SubscriptionRefundQuoteResponse))
      .on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show()
    await openDelete()

    expect(screen.getByText(/سرویس تمام شده است \(زمانش گذشته یا حجمش تمام شده\)؛ برای سرویس تمام‌شده چیزی به کیف پول مشتری برنمی‌گردد/)).toBeTruthy()
    expect(screen.getByText(/آخرین خواندن مصرف/)).toBeTruthy()
    expect(screen.queryByRole('switch', { name: REFUND_SWITCH })).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '' }])
  })

  it('says the time left in days beside its share', async () => {
    show(subscriptionRow({ expires_at: new Date(Date.now() + 12 * 86_400_000 - 60_000).toISOString() }))
    await openDelete()

    expect(within(screen.getByRole('region', { name: 'بازگشت وجه' })).getByText(/۱۲ روز مانده/)).toBeTruthy()
  })

  it('gives nothing back by default when the service is deleted without its panel — its client keeps working there', async () => {
    const { onDeleted } = open(noContent)
    await deleteOnPanel()
    const opt = screen.getByRole('switch', { name: 'بازگرداندن ۴۳٬۲۰۰ تومان به کیف پول' })
    expect(opt.getAttribute('aria-checked')).toBe('false')
    expect(screen.getByText(/کلاینت روی پنل می‌ماند و تا حذفش کار می‌کند/)).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'حذف فقط از فروشگاه' }))

    await until(() => expect(onDeleted).toHaveBeenCalledWith(SERVICE))
    expect(deletes()).toEqual([
      { note: '', refund_amount: '43200', refund_fingerprint: 'p4id120000' },
      { note: '', leave_panel: true },
    ])
    expect(toast.warning).toHaveBeenCalledWith('سرویس amir_1 حذف شد؛ کلاینتش روی سرور «آلمان» ماند و باید خودتان حذفش کنید')
  })

  it('gives the amount back with the delete without its panel once the admin turns that on', async () => {
    const { onDeleted } = open(noContent)
    await deleteOnPanel()

    fireEvent.click(screen.getByRole('switch', { name: 'بازگرداندن ۴۳٬۲۰۰ تومان به کیف پول' }))
    fireEvent.click(screen.getByRole('button', { name: 'حذف فقط از فروشگاه' }))

    await until(() => expect(onDeleted).toHaveBeenCalledWith(SERVICE))
    expect(deletes()).toEqual([
      { note: '', refund_amount: '43200', refund_fingerprint: 'p4id120000' },
      { note: '', leave_panel: true, refund_amount: '43200', refund_fingerprint: 'p4id120000' },
    ])
    expect(toast.warning).toHaveBeenCalledWith('سرویس amir_1 حذف شد؛ کلاینتش روی سرور «آلمان» ماند و باید خودتان حذفش کنید؛ ۴۳٬۲۰۰ تومان به کیف پول مشتری برگشت')
  })

  it('gives nothing back by default when a claimed service leaves the shop alone — its client keeps working', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show(claimedServiceRow())
    await openDelete()

    const kept = within(screen.getByRole('region', { name: 'بازگشت وجه' })).getByRole('switch', { name: 'با «حذف فقط از فروشگاه» هم برگردد' })
    expect(kept.getAttribute('aria-checked')).toBe('false')
    fireEvent.click(screen.getByRole('button', { name: 'حذف فقط از فروشگاه (کلاینت روی پنل می‌ماند)' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '', leave_panel: true }])
  })

  it('gives the amount back as a claimed service leaves the shop alone once the admin turns that on', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show(claimedServiceRow())
    await openDelete()

    fireEvent.click(screen.getByRole('switch', { name: 'با «حذف فقط از فروشگاه» هم برگردد' }))
    fireEvent.click(screen.getByRole('button', { name: 'حذف فقط از فروشگاه (کلاینت روی پنل می‌ماند)' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '', leave_panel: true, refund_amount: '43200', refund_fingerprint: 'p4id120000' }])
    expect(toast.success).toHaveBeenCalledWith('سرویس amir_1 فقط از فروشگاه حذف شد؛ کلاینتش روی سرور «آلمان» ماند تا صاحبش با لینکش اضافه‌اش کند؛ ۴۳٬۲۰۰ تومان به کیف پول مشتری برگشت')
  })

  it('says why the amount was refused — what was paid changed —, reads the quote again, and clears it once the amount read again may go', async () => {
    const above = 'مبلغ بازگشت بیشتر از پرداخت دوره فعلی این سرویس است.'
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, refusal(422, above, { refund_amount: [above] }))
    const { onDeleted } = show()
    await openDelete()

    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(toast.warning).toHaveBeenCalledWith(above))
    await until(() => expect(server().sent('GET', QUOTE)).toHaveLength(2))
    await until(() => expect(screen.queryByLabelText('در حال محاسبه مبلغ قابل بازگشت')).toBeNull())
    // The amount the quote read again suggests may go: neither marked nor refused any more.
    expect(screen.getByLabelText('مبلغ بازگشت (تومان)').getAttribute('aria-invalid')).toBe('false')
    expect(screen.queryByText(above)).toBeNull()
    expect(onDeleted).not.toHaveBeenCalled()
  })

  it('keeps the refusal above an amount typed that the quote read again still may not send, until it is changed', async () => {
    const above = 'مبلغ بازگشت بیشتر از پرداخت دوره فعلی این سرویس است.'
    const lower: SubscriptionRefundQuote = { ...PAID, paid: '100000.00', amount: '36000.00', fingerprint: 'l0w3r10000', orders: [{ ...PAID.orders[0]! }] }
    let quoted = 0
    server()
      .on('GET', QUOTE, () => json({ quote: ++quoted === 1 ? PAID : lower } satisfies SubscriptionRefundQuoteResponse))
      .on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, refusal(422, above, { refund_amount: [above] }))
    show()
    await openDelete()

    fireEvent.change(screen.getByLabelText('مبلغ بازگشت (تومان)'), { target: { value: '120000' } })
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(server().sent('GET', QUOTE)).toHaveLength(2))
    expect(await screen.findByText(above)).toBeTruthy()
    expect(screen.getByLabelText('مبلغ بازگشت (تومان)').getAttribute('aria-invalid')).toBe('true')
    expect(screen.getByRole('button', { name: 'حذف سرویس' }).getAttribute('aria-disabled')).toBe('true')

    fireEvent.change(screen.getByLabelText('مبلغ بازگشت (تومان)'), { target: { value: '90000' } })
    expect(screen.queryByText(above)).toBeNull()
  })

  it('sends the quote read again after a stale one was refused: its amount, and its fingerprint', async () => {
    const stale = 'محاسبه بازگشت وجه این سرویس از وقتی مبلغ را دیدید تغییر کرده است: پرداختی دوره فعلی الان ۱۵۰٬۰۰۰ تومان و مبلغ محاسبه‌شده ۵۴٬۰۰۰ تومان است. مبلغ را دوباره بررسی کنید.'
    const fresh: SubscriptionRefundQuote = {
      ...PAID,
      paid: '150000.00',
      amount: '54000.00',
      fingerprint: 'fr35h15000',
      orders: [...PAID.orders, { id: 18, type: 'extra_time', amount: '30000.00', left: '0.4000', worth: '12000.00' }],
    }
    let quoted = 0
    let deleted = 0
    server()
      .on('GET', QUOTE, () => json({ quote: ++quoted === 1 ? PAID : fresh } satisfies SubscriptionRefundQuoteResponse))
      .on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, () => (++deleted === 1 ? refusal(422, stale, { refund_amount: [stale] }) : noContent))
    const { onDeleted } = show()
    await openDelete()

    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))
    await until(() => expect(toast.warning).toHaveBeenCalledWith(stale))
    await until(() => expect((screen.getByLabelText('مبلغ بازگشت (تومان)') as HTMLInputElement).value).toBe('54000'))
    // The new amount may go: the refusal, said once, is not kept above it.
    expect(screen.queryByText(stale)).toBeNull()
    expect(orderLines()).toHaveLength(3)
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([
      { note: '', refund_amount: '43200', refund_fingerprint: 'p4id120000' },
      { note: '', refund_amount: '54000', refund_fingerprint: 'fr35h15000' },
    ])
  })

  it('gives nothing back when the quote read again after a refusal fails — never an amount the strip no longer shows', async () => {
    const above = 'مبلغ بازگشت بیشتر از پرداخت دوره فعلی این سرویس است.'
    let deleted = 0
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, () => (++deleted === 1 ? refusal(422, above, { refund_amount: [above] }) : noContent))
    const { onDeleted } = show()
    await openDelete()

    server().on('GET', QUOTE, refusal(500, 'خطای سرور.'))
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    expect(await screen.findByText('تا خوانده نشود، سرویس بدون بازگشت وجه حذف می‌شود.')).toBeTruthy()
    await until(() => expect(screen.getByRole('button', { name: 'حذف سرویس' }).getAttribute('aria-disabled')).toBeNull())
    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))

    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '', refund_amount: '43200', refund_fingerprint: 'p4id120000' }, { note: '' }])
  })

  it('lists each counted order’s own share left and worth — a share given back below both shares shown follows from them', async () => {
    // R7's case: a purchase with 27 of its 30 GB used on day 3, then 30 GB of extra traffic — 55٪ of the traffic and 90٪
    // of the time left overall, yet the purchase has 10٪ left by the less of its own two, the extra all of its traffic.
    const split: SubscriptionRefundQuote = {
      ...PAID,
      paid: '180000.00',
      traffic_left: 0.55,
      time_left: 0.9,
      fraction: 0.4,
      fee_percent: 0,
      amount: '72000.00',
      orders: [
        { id: 1, type: 'purchase', amount: '120000.00', left: '0.1000', worth: '12000.00' },
        { id: 2, type: 'extra_traffic', amount: '60000.00', left: '1.0000', worth: '60000.00' },
      ],
    }
    server().on('GET', QUOTE, json({ quote: split } satisfies SubscriptionRefundQuoteResponse))
    show()
    await openDelete()

    expect(orderLines()).toEqual([`${idLabel(1)} خرید: ۱۰٪ از ۱۲۰٬۰۰۰ تومان = ۱۲٬۰۰۰ تومان`, `${idLabel(2)} حجم اضافه: ۱۰۰٪ از ۶۰٬۰۰۰ تومان = ۶۰٬۰۰۰ تومان`])
    expect(refundFact('حجم پرداختی باقی‌مانده')).toBe('۵۵٪')
    expect(refundFact('سهم برگشتی')).toBe(`۴۰٪ (کمتر حجم و زمان باقی‌مانده)${EACH_ORDER}`)
    expect(refundPart().queryByText('قاعده فروشگاه')).toBeNull()
    expect(refundFact('مبلغ محاسبه‌شده')).toBe('۷۲٬۰۰۰ تومان')
  })

  it('lets a claimed service leave the shop alone while an amount it would not send may not go — its own switch off', async () => {
    server().on('POST', `/api/admin/subscriptions/${SERVICE.id}/delete`, noContent)
    const { onDeleted } = show(claimedServiceRow())
    await openDelete()

    fireEvent.change(screen.getByLabelText('مبلغ بازگشت (تومان)'), { target: { value: '200000' } })
    const keep = screen.getByRole('button', { name: 'حذف فقط از فروشگاه (کلاینت روی پنل می‌ماند)' })
    expect(screen.getByRole('button', { name: 'حذف سرویس' }).getAttribute('aria-disabled')).toBe('true')
    expect(keep.getAttribute('aria-disabled')).toBeNull()

    // Turned on, it would send that amount: it waits too.
    fireEvent.click(screen.getByRole('switch', { name: 'با «حذف فقط از فروشگاه» هم برگردد' }))
    expect(keep.getAttribute('aria-disabled')).toBe('true')
    fireEvent.click(keep)
    expect(deletes()).toEqual([])

    fireEvent.click(screen.getByRole('switch', { name: 'با «حذف فقط از فروشگاه» هم برگردد' }))
    fireEvent.click(keep)
    await until(() => expect(onDeleted).toHaveBeenCalled())
    expect(deletes()).toEqual([{ note: '', leave_panel: true }])
  })
})

describe('a service gone from its panel', () => {
  it('is deleted from the shop, said as it is — no client to remove, no customer told, no note to write', async () => {
    const gone = subscriptionRow({ status: 'deleted', actions: { sync: false, extend: false, enable: false, disable: false, move: false, transfer: false, delete: true } })
    server().on('POST', `/api/admin/subscriptions/${gone.id}/delete`, noContent)
    const handlers = show(gone)

    await openDelete()
    expect(screen.getByText(/کلاینت این سرویس دیگر روی پنل نیست/)).toBeTruthy()
    expect(screen.queryByText(/کلاینت از پنل و سرویس از فروشگاه کامل حذف می‌شود/)).toBeNull()
    expect(screen.queryByLabelText('توضیح برای مشتری')).toBeNull()

    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))
    await until(() => expect(handlers.onDeleted).toHaveBeenCalledWith(gone))
  })

  it('takes a note for the customer when money may go back to them — they hear of it then —, its field there once, never taking the focus as the refund is changed', async () => {
    const gone = subscriptionRow({ status: 'deleted', actions: { sync: false, extend: false, enable: false, disable: false, move: false, transfer: false, delete: true } })
    server()
      .on('GET', QUOTE, json({ quote: PAID } satisfies SubscriptionRefundQuoteResponse))
      .on('POST', `/api/admin/subscriptions/${gone.id}/delete`, noContent)
    const handlers = show(gone)
    await openDelete()

    const note = screen.getByLabelText('توضیح برای مشتری')
    expect(note.getAttribute('placeholder')).toBe('اختیاری؛ فقط وقتی مبلغی به کیف پول مشتری برگردد، با خبرش فرستاده می‌شود')
    fireEvent.change(note, { target: { value: 'سرور از دسترس خارج شد' } })

    // The refund switched and its amount retyped: the note stays where it is, and so does the focus.
    const toggle = screen.getByRole('switch', { name: REFUND_SWITCH })
    toggle.focus()
    fireEvent.click(toggle)
    fireEvent.click(toggle)
    expect(document.activeElement).toBe(toggle)
    const amount = screen.getByLabelText('مبلغ بازگشت (تومان)')
    amount.focus()
    for (const typed of ['0', '', '43200']) fireEvent.change(amount, { target: { value: typed } })
    expect(document.activeElement).toBe(amount)
    expect(screen.getByLabelText('توضیح برای مشتری')).toBe(note)

    fireEvent.click(screen.getByRole('button', { name: 'حذف سرویس' }))
    await until(() => expect(handlers.onDeleted).toHaveBeenCalledWith(gone))
    expect(deletes()).toEqual([{ note: 'سرور از دسترس خارج شد', refund_amount: '43200', refund_fingerprint: 'p4id120000' }])
  })
})

/** What a fact of the modal says, by its label. */
const fact = (label: string) => screen.getByText(label).nextElementSibling?.textContent

describe('its facts', () => {
  it('name the devices it may connect at once in one word, «هم‌زمان»', async () => {
    show()

    expect(await screen.findByText('کاربر هم‌زمان')).toBeTruthy()
    expect(fact('کاربر هم‌زمان')).toBe('۲ کاربر')
  })

  it('say from when the device limit a renewal queued behind the period in use holds — the devices bought last until then', async () => {
    const from = '2026-10-25T10:00:00Z'
    show(subscriptionRow({ ip_limit: 3, next_devices: { from, devices: 1 } }))

    expect(await screen.findByText('کاربر هم‌زمان')).toBeTruthy()
    expect(fact('کاربر هم‌زمان')).toBe(`۳ کاربراز ${formatDate(from, { dateStyle: 'medium' })}: ۱ کاربر`)
    // Its traffic counted at once: no next period beside it.
    expect(screen.queryByText('دوره بعدی')).toBeNull()
  })

  it('show an hourly plan’s term in hours, still waiting for the first connection', async () => {
    show(subscriptionRow({ duration_hours: 6, starts_at: null, expires_at: null }))

    expect(await screen.findByText('در انتظار اولین اتصال')).toBeTruthy()
    expect(screen.getByText('۶ ساعت از اولین اتصال')).toBeTruthy()
    expect(fact('مدت')).toBe('۶ ساعت')
  })

  it('say the hours left once less than a day is', async () => {
    show(subscriptionRow({ duration_hours: 6, expires_at: new Date(Date.now() + 3 * 3_600_000).toISOString() }))

    expect(await screen.findByText('۳ ساعت مانده')).toBeTruthy()
  })

  it('name a sold service’s plan, and whether it renews itself', async () => {
    show(subscriptionRow({ auto_renew: true }))

    expect(await screen.findByText('تمدید خودکار')).toBeTruthy()
    expect(fact('تمدید خودکار')).toBe('روشن')
    expect(fact('پلن')).toBe('طلایی')
  })

  it('say a value in one ink whatever it is — «خاموش» as «روشن» —, the quieter ink kept for the moments', async () => {
    show(subscriptionRow({ auto_renew: false }))

    const off = await screen.findByText('خاموش')
    expect(off.tagName).toBe('DD')
    expect(off.className).not.toContain('text-muted-foreground')
    expect(screen.getByText('خرید').nextElementSibling?.firstElementChild?.className).toContain('text-muted-foreground')
  })

  it('say when an ended service goes by itself, and how long is left', async () => {
    const at = new Date(Date.now() + 10 * 3_600_000).toISOString()
    show(subscriptionRow({ status: 'expired', ended_at: new Date(Date.now() - 2 * 3_600_000).toISOString(), removes_at: at }))

    expect(await screen.findByText('حذف خودکار')).toBeTruthy()
    expect(fact('حذف خودکار')).toBe(`${formatDate(at)}۱۰ ساعت مانده`)
  })

  it('say a removal whose moment passed waits its turn', async () => {
    show(subscriptionRow({ status: 'expired', ended_at: new Date(Date.now() - 30 * 3_600_000).toISOString(), removes_at: new Date(Date.now() - 60_000).toISOString() }))
    expect(await screen.findByText('در نوبت حذف')).toBeTruthy()
  })

  it('say nothing of a removal while no rule removes the service', async () => {
    show(subscriptionRow({ status: 'expired', ended_at: new Date(Date.now() - 2 * 3_600_000).toISOString() }))

    expect(await screen.findByText('پایان')).toBeTruthy()
    expect(screen.queryByText('حذف خودکار')).toBeNull()
  })

  it('say when a service added by its link was claimed, and that the customer picks its plan when renewing — not that it was lost', async () => {
    show(CLAIMED)

    // A moment, as «خرید» is: in the quieter ink of every sheet's moments.
    expect(await screen.findByText('افزودن با لینک')).toBeTruthy()
    expect(fact('افزودن با لینک')).toBe(formatDate(CLAIMED_AT))
    // No «first renewal»: a renewed one whose plan was deleted since says the same.
    expect(fact('پلن')).toBe('بدون پلنمشتری هنگام تمدید یکی از پلن‌هایی را که روی سرور این سرویس فروخته می‌شوند انتخاب می‌کند.')
    expect(screen.queryByText('پلن حذف شده')).toBeNull()
    expect(screen.queryByText('خرید')).toBeNull()
  })

  it('say when a sold one was bought', async () => {
    show()

    expect(await screen.findByText('خرید')).toBeTruthy()
    expect(screen.queryByText('افزودن با لینک')).toBeNull()
  })

  it('say a service its customer built is one, as the bot does — no plan was deleted from under it', async () => {
    show(subscriptionRow({ plan: null }))

    expect(await screen.findByText('خرید')).toBeTruthy()
    expect(fact('پلن')).toBe('سرویس دلخواه')
    expect(screen.queryByText('پلن حذف شده')).toBeNull()
  })

  it('say a free test is one, with no plan and no auto-renewal — a test is never renewed', async () => {
    show(subscriptionRow({ is_test: true, plan: null, duration_hours: 24 }))

    expect(await screen.findByText('اکانت تست رایگان')).toBeTruthy()
    expect(fact('پلن')).toBe('اکانت تست رایگان')
    expect(screen.queryByText('پلن حذف شده')).toBeNull()
    expect(screen.queryByText('تمدید خودکار')).toBeNull()
  })
})
