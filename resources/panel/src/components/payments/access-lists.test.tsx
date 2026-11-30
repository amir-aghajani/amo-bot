import { fireEvent, render, screen, within } from '@testing-library/react'
import { toast } from 'sonner'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type {
  CustomerGroupsResponse,
  DriverDescription,
  ManualMethodRow,
  PaymentMethodSavedResponse,
  PaymentMethodsResponse,
  PaymentMethodUserResponse,
  PaymentMethodUsersResponse,
  UserPaymentMethod,
  UserPaymentMethodsResponse,
  UsersResponse,
  WalletMethodRow,
} from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { PaymentMethodsPage } from '@/pages/payment-methods'
import { providers, until } from '@/test/render'
import { cardMethodRow, depositSettingsRow, paymentMethodUserRow, userRow } from '@/test/rows'
import { json, noContent, refusal, server, type SentRequest } from '@/test/server'

/*
 * Who may pay with a method (components/payments/access-lists, its «دسترسی» part): the list says each method's rules —
 * switched off, those its allow list still lets in; its age rule and how many are on each list —; a method that takes
 * rules opens in two parts, the second read only once shown: the age rule, saved with the method's form (a refusal of it
 * opens that part), and the allow and block lists, each changed at once — a customer found among the shop's (the banned
 * too) and added with a note, one on the other list said to move first, one removed once asked; each row names who last
 * changed it, in words, and when; the wallet takes no rules.
 */

const WALLET: WalletMethodRow = {
  id: 1,
  driver: 'wallet',
  driver_label: 'کیف پول',
  kind: 'instant',
  builtin: true,
  label: 'کیف پول',
  summary: null,
  config: {},
  min_amount: null,
  max_amount: null,
  min_account_days: null,
  enabled: true,
  sort: 1,
  counts: { payments: 3, allowed: 0, blocked: 0 },
  created_at: '2026-09-01T10:00:00Z',
  updated_at: '2026-10-06T09:00:00Z',
  registers_webhook: false,
}

const WALLET_DRIVER: DriverDescription = { key: 'wallet', label: 'کیف پول', description: 'پرداخت از موجودی کیف پول.', notes: [], traits: { kind: 'instant', builtin: true }, fields: [] }

/** The card-to-card driver, its own settings left out: the lists are what is under test. */
const MANUAL: DriverDescription = { key: 'manual', label: 'کارت به کارت', description: 'واریز به کارت و ارسال رسید.', notes: [], traits: { kind: 'manual', builtin: false }, fields: [] }

const USERS = '/api/admin/payment-methods/5/users'

const META = { page: 1, per_page: 20, total: 1, last_page: 1 }

/** The method's lists: the allow list empty, customer 10 on the block list for a fake receipt. */
function lists(blocked: PaymentMethodUsersResponse['users'] = [paymentMethodUserRow()]) {
  server().on('GET', USERS, (request: SentRequest) =>
    json((request.query.get('rule') === 'block' ? { users: blocked, meta: { ...META, total: blocked.length } } : { users: [], meta: { ...META, total: 0 } }) satisfies PaymentMethodUsersResponse),
  )
}

/** A customer's rules as their page reads them: on the card method's `rule` list (with why), or on neither. */
function rulesOf(id: number, rule: UserPaymentMethod['rule'] = null, note: string | null = null) {
  const card: UserPaymentMethod = {
    id: 5,
    label: 'کارت به کارت (ملت)',
    driver: 'manual',
    kind: 'manual',
    enabled: true,
    min_account_days: null,
    rule,
    note,
    created_by: rule === null ? null : 'admin',
    ruled_at: rule === null ? null : '2026-10-06T09:00:00Z',
    state: rule === 'block' ? 'blocked' : rule === 'allow' ? 'allowed' : 'on',
  }
  server().on('GET', `/api/admin/users/${id}/payment-methods`, json({ account_days: 40, methods: [card] } satisfies UserPaymentMethodsResponse))
}

function showMethods(methods: PaymentMethodsResponse['methods']) {
  server()
    .on('GET', '/api/admin/payment-methods', json({ methods } satisfies PaymentMethodsResponse))
    .on('GET', '/api/admin/payment-methods/drivers', json({ drivers: [WALLET_DRIVER, MANUAL] }))
  render(<PaymentMethodsPage />, { wrapper: providers().wrapper })
}

const dialog = () => within(document.querySelector<HTMLElement>('dialog[open]') ?? document.body)

/** The card method's dialog, on its «دسترسی» part. */
async function openAccess(method: ManualMethodRow = cardMethodRow()) {
  showMethods([WALLET, method])
  fireEvent.click(await screen.findByRole('button', { name: method.label }))
  fireEvent.click(await dialog().findByRole('tab', { name: /دسترسی/ }))
}

beforeEach(() => {
  vi.spyOn(toast, 'success')
  server().on('GET', '/api/admin/deposits/settings', json(depositSettingsRow({ enabled: false, key: null, last_test_at: null })))
  // The groups a card may be shown to, which a card method's form reads: none.
  server().on('GET', '/api/admin/customer-groups', json({ groups: [] } satisfies CustomerGroupsResponse))
})

describe('a method’s rules in the list', () => {
  it('say a method switched off that its allow list still sees, and its age rule and lists', async () => {
    showMethods([WALLET, cardMethodRow({ enabled: false, min_account_days: 30, counts: { payments: 0, allowed: 3, blocked: 1 } })])

    expect((await screen.findAllByText('خاموش · برای ۳ مشتری لیست سفید روشن')).length).toBeGreaterThan(0)
    expect(screen.getAllByText('فقط برای حساب‌های بالای ۳۰ روز · ۱ در لیست سیاه').length).toBeGreaterThan(0)
  })

  it('count a method’s allow list beside its other rules while it is switched on', async () => {
    showMethods([WALLET, cardMethodRow({ counts: { payments: 0, allowed: 2, blocked: 0 } })])

    expect((await screen.findAllByText('۲ در لیست سفید')).length).toBeGreaterThan(0)
    expect(screen.queryByText(/لیست سفید روشن/)).toBeNull()
  })
})

describe('a method’s «دسترسی»', () => {
  it('is no part of the wallet’s form', async () => {
    showMethods([WALLET])
    fireEvent.click(await screen.findByRole('button', { name: 'کیف پول' }))

    await dialog().findByLabelText('نام روش')
    expect(dialog().queryByRole('tab', { name: /دسترسی/ })).toBeNull()
    expect(dialog().queryByLabelText(/حداقل عمر حساب/)).toBeNull()
  })

  it('reads the lists only once shown, and says who is on each, why, and who put them there', async () => {
    lists()
    showMethods([WALLET, cardMethodRow()])
    fireEvent.click(await screen.findByRole('button', { name: 'کارت به کارت (ملت)' }))
    await dialog().findByLabelText('نام روش')
    expect(server().sent('GET', USERS)).toHaveLength(0)

    fireEvent.click(dialog().getByRole('tab', { name: /دسترسی/ }))

    const blocked = await dialog().findByRole('list', { name: 'لیست سیاه' })
    expect(within(blocked).getByText('امیر')).toBeTruthy()
    expect(within(blocked).getByText('رسید جعلی')).toBeTruthy()
    expect(within(blocked).getByText(/admin/)).toBeTruthy()
    expect(dialog().getByText('هنوز مشتری‌ای در لیست سفید نیست.')).toBeTruthy()
    expect(
      server()
        .sent('GET', USERS)
        .map((request) => request.query.get('rule')),
    ).toEqual(expect.arrayContaining(['allow', 'block']))
  })

  it('names who last changed a row in words, and when they did', async () => {
    lists([paymentMethodUserRow({ created_by: 'user#12', created_at: '2026-09-01T10:00:00Z', updated_at: '2026-10-05T08:00:00Z' })])
    await openAccess()

    const blocked = await dialog().findByRole('list', { name: 'لیست سیاه' })
    expect(within(blocked).getByText(/کاربر/).textContent).toContain('کاربر #12')
    expect(blocked.textContent).not.toContain('user#12')
    expect(blocked.querySelector('time')?.getAttribute('dateTime')).toBe('2026-10-05T08:00:00Z')
  })

  it('finds banned customers too, marked so, for the block list', async () => {
    lists([])
    const banned = userRow({ id: 15, name: 'رضا', username: 'reza', telegram_id: 555, status: 'banned' })
    server().on('GET', '/api/admin/users', json({ users: [banned], meta: { page: 1, per_page: 20, total: 1, last_page: 1, sort: 'joined', dir: 'desc' } } satisfies UsersResponse))
    await openAccess()

    const block = (await dialog().findByRole('heading', { name: /لیست سیاه/ })).closest('section') as HTMLElement
    fireEvent.click(within(block).getByRole('button', { name: 'افزودن مشتری' }))
    const found = within(await within(block).findByRole('list', { name: 'مشتری‌ها' })).getByRole('button', { name: /رضا/ })
    expect(found.textContent).toContain('مسدود')
    expect(server().sent('GET', '/api/admin/users')[0]?.query.get('status')).toBeNull()
  })

  it('says a customer on the other list moves from it before they are added', async () => {
    lists()
    rulesOf(10, 'block', 'رسید جعلی')
    server()
      .on('GET', '/api/admin/users', json({ users: [userRow()], meta: { page: 1, per_page: 20, total: 1, last_page: 1, sort: 'joined', dir: 'desc' } } satisfies UsersResponse))
      .on('POST', USERS, json({ user: paymentMethodUserRow({ rule: 'allow', note: null }) } satisfies PaymentMethodUserResponse, 201))
    await openAccess()

    const allow = (await dialog().findByRole('heading', { name: /لیست سفید/ })).closest('section') as HTMLElement
    fireEvent.click(within(allow).getByRole('button', { name: 'افزودن مشتری' }))
    fireEvent.click(within(await within(allow).findByRole('list', { name: 'مشتری‌ها' })).getByRole('button', { name: /امیر/ }))

    const warning = await within(allow).findByText(/الان در لیست سیاه است و از آن به این لیست می‌رود/)
    expect(warning.textContent).toContain('یادداشتش («رسید جعلی») با یادداشت تازه عوض می‌شود')
    fireEvent.click(within(allow).getByRole('button', { name: 'افزودن به لیست سفید' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith(`${isolate('امیر')} به لیست سفید «کارت به کارت (ملت)» اضافه شد`))
    expect(server().sent('POST', USERS)[0]?.body).toEqual({ user_id: 10, rule: 'allow', expected_rule: 'block' })
  })

  it('puts a customer found among the shop’s on the allow list, with why', async () => {
    lists()
    const sara = userRow({ id: 14, name: 'سارا', username: 'sara' })
    rulesOf(14)
    server()
      .on('GET', '/api/admin/users', json({ users: [sara], meta: { page: 1, per_page: 20, total: 1, last_page: 1, sort: 'joined', dir: 'desc' } } satisfies UsersResponse))
      .on('POST', USERS, json({ user: paymentMethodUserRow({ user: sara, rule: 'allow', note: 'مشتری قدیمی' }) } satisfies PaymentMethodUserResponse, 201))
    await openAccess()

    const allow = (await dialog().findByRole('heading', { name: /لیست سفید/ })).closest('section') as HTMLElement
    fireEvent.click(within(allow).getByRole('button', { name: 'افزودن مشتری' }))
    fireEvent.click(within(await within(allow).findByRole('list', { name: 'مشتری‌ها' })).getByRole('button', { name: /سارا/ }))
    fireEvent.change(within(allow).getByLabelText('چرا'), { target: { value: ' مشتری قدیمی ' } })
    // The add waits while her rules are read (she is on neither list: nothing said).
    const add = within(allow).getByRole('button', { name: 'افزودن به لیست سفید' }) as HTMLButtonElement
    await until(() => expect(add.disabled).toBe(false))
    expect(within(allow).queryByText(/الان در لیست سیاه است/)).toBeNull()
    fireEvent.click(add)

    await until(() => expect(toast.success).toHaveBeenCalledWith(`${isolate('سارا')} به لیست سفید «کارت به کارت (ملت)» اضافه شد`))
    expect(server().sent('POST', USERS)[0]?.body).toEqual({ user_id: 14, rule: 'allow', note: 'مشتری قدیمی', expected_rule: null })
    // Both lists, and the methods' counts, are read again.
    await until(() => expect(server().sent('GET', '/api/admin/payment-methods').length).toBeGreaterThan(1))
  })

  it('says a customer another admin moved meanwhile is not added over it, and reads their rules and the lists again', async () => {
    lists([])
    const moved = 'این مشتری در این فاصله جابه‌جا شده و الان در «لیست سفید» این روش است؛ چیزی تغییر نکرد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.'
    rulesOf(10)
    server()
      .on('GET', '/api/admin/users', json({ users: [userRow()], meta: { page: 1, per_page: 20, total: 1, last_page: 1, sort: 'joined', dir: 'desc' } } satisfies UsersResponse))
      .on('POST', USERS, refusal(422, moved, { expected_rule: [moved] }))
    await openAccess()

    const block = (await dialog().findByRole('heading', { name: /لیست سیاه/ })).closest('section') as HTMLElement
    fireEvent.click(within(block).getByRole('button', { name: 'افزودن مشتری' }))
    fireEvent.click(within(await within(block).findByRole('list', { name: 'مشتری‌ها' })).getByRole('button', { name: /امیر/ }))
    const add = within(block).getByRole('button', { name: 'افزودن به لیست سیاه' }) as HTMLButtonElement
    await until(() => expect(add.disabled).toBe(false))
    const read = server().sent('GET', '/api/admin/users/10/payment-methods').length
    fireEvent.click(add)

    expect(await within(block).findByText(moved)).toBeTruthy()
    expect(server().sent('POST', USERS)[0]?.body).toEqual({ user_id: 10, rule: 'block', expected_rule: null })
    await until(() => expect(server().sent('GET', '/api/admin/users/10/payment-methods').length).toBeGreaterThan(read))
    expect(toast.success).not.toHaveBeenCalled()
  })

  it('holds the add while the customer’s rules could not be read — said, with a retry — and sends what it read once it could', async () => {
    lists()
    server()
      .on('GET', '/api/admin/users', json({ users: [userRow()], meta: { page: 1, per_page: 20, total: 1, last_page: 1, sort: 'joined', dir: 'desc' } } satisfies UsersResponse))
      .on('GET', '/api/admin/users/10/payment-methods', refusal(500, 'خطای سرور.'))
      .on('POST', USERS, json({ user: paymentMethodUserRow({ rule: 'allow', note: null }) } satisfies PaymentMethodUserResponse, 201))
    await openAccess()

    const allow = (await dialog().findByRole('heading', { name: /لیست سفید/ })).closest('section') as HTMLElement
    fireEvent.click(within(allow).getByRole('button', { name: 'افزودن مشتری' }))
    fireEvent.click(within(await within(allow).findByRole('list', { name: 'مشتری‌ها' })).getByRole('button', { name: /امیر/ }))

    expect(await within(allow).findByText(/قاعده‌های این مشتری بارگذاری نشد/)).toBeTruthy()
    const add = within(allow).getByRole('button', { name: 'افزودن به لیست سفید' }) as HTMLButtonElement
    expect(add.disabled).toBe(true)
    fireEvent.keyDown(within(allow).getByLabelText('چرا'), { key: 'Enter' })
    expect(server().sent('POST', USERS)).toHaveLength(0)

    // Read at last: he is on the block list — said, and what the add saw goes with it.
    rulesOf(10, 'block', 'رسید جعلی')
    fireEvent.click(within(allow).getByRole('button', { name: 'تلاش دوباره' }))
    expect(await within(allow).findByText(/الان در لیست سیاه است و از آن به این لیست می‌رود/)).toBeTruthy()
    await until(() => expect(add.disabled).toBe(false))
    fireEvent.click(add)

    await until(() => expect(toast.success).toHaveBeenCalled())
    expect(server().sent('POST', USERS)[0]?.body).toEqual({ user_id: 10, rule: 'allow', expected_rule: 'block' })
  })

  it('takes a customer off a list once asked on its row', async () => {
    lists()
    server().on('DELETE', `${USERS}/10`, noContent)
    await openAccess()

    fireEvent.click(await dialog().findByRole('button', { name: /^برداشتن .*امیر.* از لیست سیاه$/ }))
    const asked = within(dialog().getByRole('group', { name: 'برداشتن از لیست سیاه' }))
    expect(asked.getByText(/دوباره می‌تواند با این روش پرداخت کند/)).toBeTruthy()
    expect(server().sent('DELETE', `${USERS}/10`)).toHaveLength(0)
    lists([])
    fireEvent.click(asked.getByRole('button', { name: 'برداشتن' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith(`${isolate('امیر')} از لیست سیاه «کارت به کارت (ملت)» برداشته شد`))
    expect(server().sent('DELETE', `${USERS}/10`)).toHaveLength(1)
    // Off the list it showed them on, alone (a block moved to the allow list meanwhile is never lifted unseen).
    expect(server().sent('DELETE', `${USERS}/10`)[0]?.query.get('rule')).toBe('block')
    expect(await dialog().findByText('هنوز مشتری‌ای در لیست سیاه نیست.')).toBeTruthy()
    // Nothing of the method's form was sent with it.
    expect(server().sent('PUT', '/api/admin/payment-methods/5')).toHaveLength(0)
  })

  it('keeps a customer on the list when asked no further, and says a refusal on the row', async () => {
    lists()
    const failed = 'درخواست‌ها زیاد است؛ کمی بعد دوباره امتحان کنید.'
    server().on('DELETE', `${USERS}/10`, refusal(429, failed))
    await openAccess()

    fireEvent.click(await dialog().findByRole('button', { name: /^برداشتن .*امیر.* از لیست سیاه$/ }))
    fireEvent.click(within(dialog().getByRole('group', { name: 'برداشتن از لیست سیاه' })).getByRole('button', { name: 'برداشتن' }))
    expect(await dialog().findByText(failed)).toBeTruthy()

    fireEvent.click(within(dialog().getByRole('group', { name: 'برداشتن از لیست سیاه' })).getByRole('button', { name: 'انصراف' }))
    expect(dialog().queryByRole('group', { name: 'برداشتن از لیست سیاه' })).toBeNull()
    expect(within(dialog().getByRole('list', { name: 'لیست سیاه' })).getByText('رسید جعلی')).toBeTruthy()
  })

  it('takes nobody off when the customer was moved to the other list meanwhile — says so and reads the lists again', async () => {
    lists()
    const moved = 'این مشتری در این فاصله جابه‌جا شده و الان در «لیست سفید» این روش است؛ چیزی تغییر نکرد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.'
    server().on('DELETE', `${USERS}/10`, refusal(422, moved, { rule: [moved] }))
    vi.spyOn(toast, 'error')
    await openAccess()

    fireEvent.click(await dialog().findByRole('button', { name: /^برداشتن .*امیر.* از لیست سیاه$/ }))
    const read = server().sent('GET', USERS).length
    // Read again, he is on the allow list now.
    server().on('GET', USERS, (request: SentRequest) =>
      json(
        (request.query.get('rule') === 'allow'
          ? { users: [paymentMethodUserRow({ rule: 'allow', note: null })], meta: META }
          : { users: [], meta: { ...META, total: 0 } }) satisfies PaymentMethodUsersResponse,
      ),
    )
    fireEvent.click(within(dialog().getByRole('group', { name: 'برداشتن از لیست سیاه' })).getByRole('button', { name: 'برداشتن' }))

    await until(() => expect(toast.error).toHaveBeenCalledWith(moved))
    expect(server().sent('DELETE', `${USERS}/10`)[0]?.query.get('rule')).toBe('block')
    await until(() => expect(server().sent('GET', USERS).length).toBeGreaterThan(read))
    expect(await dialog().findByText('هنوز مشتری‌ای در لیست سیاه نیست.')).toBeTruthy()
    expect(within(dialog().getByRole('list', { name: 'لیست سفید' })).getByText('امیر')).toBeTruthy()
    expect(dialog().queryByRole('group', { name: 'برداشتن از لیست سیاه' })).toBeNull()
    expect(toast.success).not.toHaveBeenCalled()
  })

  it('marks a customer already on this list in the picker, and opens their row — their note kept unless changed — instead of adding them again', async () => {
    const sara = userRow({ id: 14, name: 'سارا', username: 'sara' })
    const onAllow = paymentMethodUserRow({ user: sara, rule: 'allow', note: 'مشتری قدیمی' })
    server().on('GET', USERS, (request: SentRequest) =>
      json((request.query.get('rule') === 'allow' ? { users: [onAllow], meta: META } : { users: [], meta: { ...META, total: 0 } }) satisfies PaymentMethodUsersResponse),
    )
    rulesOf(14, 'allow', 'مشتری قدیمی')
    server()
      .on('GET', '/api/admin/users', json({ users: [sara, userRow()], meta: { page: 1, per_page: 20, total: 2, last_page: 1, sort: 'joined', dir: 'desc' } } satisfies UsersResponse))
      .on('POST', USERS, json({ user: { ...onAllow, note: 'مشتری قدیمی و خوش‌حساب' } } satisfies PaymentMethodUserResponse, 201))
    await openAccess()

    const allow = (await dialog().findByRole('heading', { name: /لیست سفید/ })).closest('section') as HTMLElement
    await within(allow).findByText('مشتری قدیمی')
    fireEvent.click(within(allow).getByRole('button', { name: 'افزودن مشتری' }))
    const found = within(await within(allow).findByRole('list', { name: 'مشتری‌ها' }))
    expect(found.getByRole('button', { name: /سارا/ }).textContent).toContain('الان در همین لیست است')
    expect(found.getByRole('button', { name: /امیر/ }).textContent).not.toContain('الان در همین لیست است')
    fireEvent.click(found.getByRole('button', { name: /سارا/ }))

    expect((await within(allow).findByRole('status')).textContent).toContain('الان در همین لیست است')
    const note = within(allow).getByLabelText('چرا') as HTMLInputElement
    expect(note.value).toBe('مشتری قدیمی')
    const save = within(allow).getByRole('button', { name: 'ذخیره یادداشت' }) as HTMLButtonElement
    expect(save.disabled).toBe(true)
    expect(within(allow).queryByRole('button', { name: 'افزودن به لیست سفید' })).toBeNull()

    fireEvent.change(note, { target: { value: 'مشتری قدیمی و خوش‌حساب' } })
    expect(save.disabled).toBe(false)
    fireEvent.click(save)

    await until(() => expect(toast.success).toHaveBeenCalledWith(`یادداشت ${isolate('سارا')} در لیست سفید «کارت به کارت (ملت)» ذخیره شد`))
    expect(server().sent('POST', USERS)[0]?.body).toEqual({ user_id: 14, rule: 'allow', note: 'مشتری قدیمی و خوش‌حساب', expected_rule: 'allow' })
  })

  it('saves the age rule with the method’s form, and opens «دسترسی» on its refusal', async () => {
    lists([])
    const refused = 'حداقل عمر حساب باید بین ۰ تا ۳۶۵۰ روز باشد.'
    server().on('PUT', '/api/admin/payment-methods/5', refusal(422, refused, { min_account_days: [refused] }))
    await openAccess()

    fireEvent.change(dialog().getByLabelText(/^حداقل عمر حساب/), { target: { value: '5000' } })
    fireEvent.click(dialog().getByRole('tab', { name: /تنظیمات/ }))
    fireEvent.click(dialog().getByRole('button', { name: 'ذخیره تغییرات' }))

    expect(await dialog().findByText(refused)).toBeTruthy()
    expect(
      dialog()
        .getByRole('tab', { name: /دسترسی/ })
        .getAttribute('aria-selected'),
    ).toBe('true')
    expect(server().sent('PUT', '/api/admin/payment-methods/5')[0]?.body).toMatchObject({ min_account_days: '5000' })

    server().on('PUT', '/api/admin/payment-methods/5', json({ method: cardMethodRow({ min_account_days: 30 }), webhook: null } satisfies PaymentMethodSavedResponse))
    fireEvent.change(dialog().getByLabelText(/^حداقل عمر حساب/), { target: { value: '۳۰' } })
    expect(dialog().getByText(/فقط مشتری‌هایی که دست‌کم ۳۰ روز از عضویتشان گذشته/)).toBeTruthy()
    fireEvent.click(dialog().getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('روش پرداخت ذخیره شد'))
    expect(server().sent('PUT', '/api/admin/payment-methods/5')[1]?.body).toMatchObject({ min_account_days: '۳۰' })
  })
})
