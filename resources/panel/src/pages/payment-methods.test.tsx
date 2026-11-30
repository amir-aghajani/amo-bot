import { fireEvent, render, screen, within } from '@testing-library/react'
import { toast } from 'sonner'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type {
  CustomerGroupsResponse,
  DriverDescription,
  FieldDescription,
  GatewayWebhookState,
  PaymentMethodSavedResponse,
  PaymentMethodsResponse,
  PaymentMethodWebhookResponse,
  UnregisteredMethodRow,
  WalletMethodRow,
} from '@/lib/api-types'
import { PaymentMethodsPage } from '@/pages/payment-methods'
import { providers, until } from '@/test/render'
import { cardMethodRow, cubePayDriverRow, cubePayMethodRow, depositSettingsRow, groupRow, paymentCardRow, rialitDriverRow, rialitMethodRow, webhookState } from '@/test/rows'
import { json, refusal, server } from '@/test/server'

/*
 * The payment methods (pages/payment-methods): each row says what it is — a card method its cards, each left to right
 * with its holder and bank, one switched off or full for today said so —, a card's automatic approval and the amounts
 * a method is offered for under it; a method opens in its driver's form, drawn from the driver's description with its
 * settings as the API describes them, its bounds and a card method's cards beside them, and is saved as the driver's own
 * request; the wallet opens in its form too (its label, bounds and switch); a CubePay method says its gateway confirms
 * its payments, and its form keeps its token unless another is typed; one whose driver is no longer installed
 * says no customer is offered it, a card method no card is shown while card payments go to support's private chat (its
 * caps then beside the point); a card shown to some customer groups alone names them (a long name cut short, in full
 * behind it), and a method whose every card switched on is so — or whose every one for everyone took its cap today, beside
 * some for groups — says nobody outside them is offered it — its form ticks the groups and sends their ids; a method
 * payments were made with is not offered a delete it would be refused; a Rialit
 * method's save says what came of its webhook — registered just now, why it was not, or Rialit sending it to another
 * site's address, which opens (or keeps) the method's view where it is replaced —; and the page counts its methods once
 * their list was read — never a zero it does not know.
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

function field(name: string, overrides: Partial<FieldDescription>): FieldDescription {
  return {
    name,
    type: 'text',
    label: name,
    hint: null,
    placeholder: null,
    required: true,
    secret: false,
    bound_to: [],
    moved: null,
    advanced: false,
    options: [],
    when: {},
    unit: null,
    min: null,
    max: null,
    ltr: false,
    default: '',
    ...overrides,
  }
}

/** The wallet's driver as the server describes it: nothing to set. */
const WALLET_DRIVER: DriverDescription = { key: 'wallet', label: 'کیف پول', description: 'پرداخت از موجودی کیف پول.', notes: [], traits: { kind: 'instant', builtin: true }, fields: [] }

/** The card-to-card driver as the server describes it (Payments\Drivers\Manual\ManualDriver): its cards are a list of their own. */
const MANUAL: DriverDescription = {
  key: 'manual',
  label: 'کارت به کارت',
  description: 'مشتری مبلغ را به یکی از کارت‌های شما واریز می‌کند و رسید را می‌فرستد.',
  notes: [],
  traits: { kind: 'manual', builtin: false },
  fields: [
    field('instructions', { type: 'textarea', label: 'توضیحات برای مشتری', required: false }),
    field('auto_approve_after', { type: 'number', label: 'تایید خودکار', unit: 'دقیقه', required: false, min: 0, max: 10080, default: 0 }),
  ],
}

function showMethods(methods: PaymentMethodsResponse['methods']) {
  server().on('GET', '/api/admin/payment-methods', json({ methods } satisfies PaymentMethodsResponse))
  render(<PaymentMethodsPage />, { wrapper: providers().wrapper })
}

const openDialog = () => within(document.querySelector<HTMLElement>('dialog[open]') ?? document.body)

beforeEach(() => {
  vi.spyOn(toast, 'success')
  vi.spyOn(toast, 'warning')
  // «تایید خودکار واریز» under the list, off (components/payments/deposits has its own tests).
  server().on('GET', '/api/admin/deposits/settings', json(depositSettingsRow({ enabled: false, key: null, last_test_at: null })))
  // The groups a card may be shown to, which a card method's form reads: none.
  server().on('GET', '/api/admin/customer-groups', json({ groups: [] } satisfies CustomerGroupsResponse))
})

describe('the payment methods', () => {
  it('describe a card method by its cards (left to right), its automatic approval and the amounts it is offered for', async () => {
    showMethods([
      { ...WALLET, max_amount: '2000000.00' },
      cardMethodRow({
        config: { instructions: '', auto_approve_after: 30 },
        min_amount: '10000.00',
        cards: [paymentCardRow({ bank: 'ملت', daily_cap: '500000.00', today: '500000.00' }), paymentCardRow({ id: 12, number: '5892101012345670', holder: 'سارا احمدی', enabled: false })],
      }),
    ])

    const cards = await screen.findAllByText('6037 •••• •••• 1119')
    expect(cards[0]?.getAttribute('dir')).toBe('ltr')
    expect(screen.getAllByText('امیر رضایی').length).toBeGreaterThan(0)
    expect(screen.getAllByText('ملت').length).toBeGreaterThan(0)
    expect(screen.getAllByText(/امروز ۵۰۰٬۰۰۰ تومان از ۵۰۰٬۰۰۰ تومان؛ پر شده/).length).toBeGreaterThan(0)
    expect(screen.getAllByText(/\(خاموش\)/).length).toBeGreaterThan(0)
    expect(screen.getAllByText(/تایید خودکار بعد از ۳۰ دقیقه/).length).toBeGreaterThan(0)
    expect(screen.getAllByText('برای مبلغ‌های از ۱۰٬۰۰۰ تومان به بالا').length).toBeGreaterThan(0)
    expect(screen.getAllByText('برای مبلغ‌های تا ۲٬۰۰۰٬۰۰۰ تومان').length).toBeGreaterThan(0)
  })

  it('open a card method in its driver’s form, with its bounds and its cards', async () => {
    server().on('GET', '/api/admin/payment-methods/drivers', json({ drivers: [MANUAL] }))
    showMethods([WALLET, cardMethodRow({ max_amount: '500000.00' })])

    fireEvent.click(await screen.findByRole('button', { name: 'کارت به کارت (ملت)' }))

    expect((await openDialog().findByLabelText('شماره کارت')).getAttribute('value')).toBe('6037 9977 0000 1119')
    expect(openDialog().getByLabelText('نام صاحب کارت').getAttribute('value')).toBe('امیر رضایی')
    expect(
      openDialog()
        .getByLabelText(/^بیشترین مبلغ/)
        .getAttribute('value'),
    ).toBe('500000')
    expect(
      openDialog()
        .getByLabelText(/^کمترین مبلغ/)
        .getAttribute('value'),
    ).toBe('')
    expect(
      openDialog()
        .getByLabelText(/^تایید خودکار \(دقیقه\)/)
        .getAttribute('value'),
    ).toBe('0')
    expect(openDialog().getByLabelText('نام روش').getAttribute('value')).toBe('کارت به کارت (ملت)')
  })

  it('save a card method’s form as its driver’s own request: label, switch, bounds, settings and its cards in their order', async () => {
    server()
      .on('GET', '/api/admin/payment-methods/drivers', json({ drivers: [MANUAL] }))
      .on('PUT', '/api/admin/payment-methods/5', json({ method: cardMethodRow({ cards: [paymentCardRow({ holder: 'سارا احمدی' })] }), webhook: null } satisfies PaymentMethodSavedResponse))
    showMethods([WALLET, cardMethodRow()])

    fireEvent.click(await screen.findByRole('button', { name: 'کارت به کارت (ملت)' }))
    fireEvent.change(await openDialog().findByLabelText('نام صاحب کارت'), { target: { value: 'سارا احمدی' } })
    fireEvent.change(openDialog().getByLabelText(/^بیشترین مبلغ/), { target: { value: '500000' } })
    fireEvent.click(openDialog().getByRole('button', { name: 'افزودن کارت' }))
    fireEvent.change(openDialog().getAllByLabelText('شماره کارت')[1] as HTMLElement, { target: { value: '5892-1010-1234-5670' } })
    fireEvent.change(openDialog().getAllByLabelText('نام صاحب کارت')[1] as HTMLElement, { target: { value: 'رضا' } })
    fireEvent.click(openDialog().getByRole('button', { name: 'انتقال کارت ۲ به بالا' }))
    fireEvent.click(openDialog().getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('روش پرداخت ذخیره شد'))
    expect(server().sent('PUT', '/api/admin/payment-methods/5')[0]?.body).toEqual({
      label: 'کارت به کارت (ملت)',
      enabled: true,
      min_amount: '',
      max_amount: '500000',
      min_account_days: '',
      instructions: '',
      auto_approve_after: '0',
      cards: [
        // A new card with its groups (none: everyone); the kept one's untouched, so left for the server to keep.
        { number: '5892101012345670', holder: 'رضا', bank: '', enabled: true, daily_cap: '', group_ids: [] },
        { id: 11, number: '6037997700001119', holder: 'سارا احمدی', bank: '', enabled: true, daily_cap: '' },
      ],
    })
  })

  it('keep a card payments were shown: its number as it is, switched off rather than removed', async () => {
    server().on('GET', '/api/admin/payment-methods/drivers', json({ drivers: [MANUAL] }))
    showMethods([WALLET, cardMethodRow({ cards: [paymentCardRow({ payments: 4 }), paymentCardRow({ id: 12, number: '5892101012345670' })] })])

    fireEvent.click(await screen.findByRole('button', { name: 'کارت به کارت (ملت)' }))

    const [paid] = await openDialog().findAllByLabelText('شماره کارت')
    expect(paid?.hasAttribute('readonly')).toBe(true)
    expect(openDialog().getByText('با این کارت پرداخت شده؛ شماره‌اش عوض نمی‌شود.')).toBeTruthy()
    expect(openDialog().queryByRole('button', { name: 'حذف کارت ۱' })).toBeNull()
    expect(openDialog().getByRole('button', { name: 'حذف کارت ۲' })).toBeTruthy()
  })

  it('open the wallet in its form — its label, bounds and switch — and save them', async () => {
    server()
      .on('GET', '/api/admin/payment-methods/drivers', json({ drivers: [WALLET_DRIVER, MANUAL] }))
      .on('PUT', '/api/admin/payment-methods/1', json({ method: { ...WALLET, max_amount: '2000000.00' }, webhook: null } satisfies PaymentMethodSavedResponse))
    showMethods([WALLET])

    fireEvent.click(await screen.findByRole('button', { name: 'کیف پول' }))
    fireEvent.change(await openDialog().findByLabelText(/^بیشترین مبلغ/), { target: { value: '2000000' } })
    fireEvent.click(openDialog().getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('روش پرداخت ذخیره شد'))
    expect(server().sent('PUT', '/api/admin/payment-methods/1')[0]?.body).toEqual({ label: 'کیف پول', enabled: true, min_amount: '', max_amount: '2000000' })
  })

  it('say of a CubePay method that the gateway confirms its payments, an online gateway', async () => {
    showMethods([WALLET, cubePayMethodRow()])

    expect((await screen.findAllByText('پرداخت در صفحه CubePay، بدون رسید و با تایید خود درگاه')).length).toBeGreaterThan(0)
    expect(screen.getByText('درگاه آنلاین')).toBeTruthy()
  })

  it('open a CubePay method in its form: the token kept, never shown nor emptied, and left blank it is kept', async () => {
    server()
      .on('GET', '/api/admin/payment-methods/drivers', json({ drivers: [WALLET_DRIVER, MANUAL, cubePayDriverRow()] }))
      .on('PUT', '/api/admin/payment-methods/6', json({ method: cubePayMethodRow({ label: 'درگاه CubePay' }), webhook: null } satisfies PaymentMethodSavedResponse))
    showMethods([WALLET, cubePayMethodRow()])

    fireEvent.click(await screen.findByRole('button', { name: 'پرداخت آنلاین' }))
    const token = (await openDialog().findByLabelText('توکن API')) as HTMLInputElement
    expect([token.value, token.placeholder, token.closest('[dir]')?.getAttribute('dir')]).toEqual(['', '••••••1234', 'ltr'])
    expect(openDialog().queryByRole('button', { name: 'پاک کردن مقدار ذخیره‌شده' })).toBeNull()
    fireEvent.change(openDialog().getByLabelText('نام روش'), { target: { value: 'درگاه CubePay' } })
    fireEvent.click(openDialog().getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('روش پرداخت ذخیره شد'))
    expect(server().sent('PUT', '/api/admin/payment-methods/6')[0]?.body).toEqual({
      clear_token: false,
      fee_percent: '',
      fee_fixed: '0',
      label: 'درگاه CubePay',
      enabled: true,
      min_amount: '',
      max_amount: '',
      min_account_days: '',
    })
  })

  it('say of one whose driver is no longer installed that no customer is offered it', async () => {
    const gone: UnregisteredMethodRow = { ...WALLET, id: 9, driver: 'paypal', driver_label: 'paypal', kind: null, builtin: false, label: 'درگاه قدیمی' }
    showMethods([WALLET, gone])

    expect((await screen.findAllByText('به مشتری پیشنهاد نمی‌شود؛ درایورش نصب نیست.')).length).toBeGreaterThan(0)
  })

  it('say of a card method with no card left to show that no customer is offered it, and why', async () => {
    showMethods([
      WALLET,
      cardMethodRow({ id: 5, cards: [] }),
      cardMethodRow({ id: 6, label: 'کارت ملی', cards: [paymentCardRow({ enabled: false })] }),
      cardMethodRow({ id: 7, label: 'کارت سپه', cards: [paymentCardRow({ daily_cap: '500000.00', today: '500000.00' }), paymentCardRow({ id: 12, enabled: false })] }),
      cardMethodRow({ id: 8, label: 'کارت تجارت', cards: [paymentCardRow({ daily_cap: '500000.00', today: '500000.00' }), paymentCardRow({ id: 12 })] }),
    ])

    expect((await screen.findAllByText('کارتی ندارد؛ به مشتری پیشنهاد نمی‌شود.')).length).toBeGreaterThan(0)
    expect(screen.getAllByText('همه کارت‌ها خاموش‌اند؛ به مشتری پیشنهاد نمی‌شود.').length).toBeGreaterThan(0)
    // Two lines a method (narrow and wide screens): one method each says so — the last still has a card with room.
    expect(screen.getAllByText('سقف روزانه کارت‌های روشن پر شده؛ تا فردا به مشتری پیشنهاد نمی‌شود.')).toHaveLength(2)
  })

  it('name the groups a card is shown to alone, and say of a method whose every card switched on is so that nobody outside them is offered it', async () => {
    const vip = { id: 3, name: 'VIP' }
    showMethods([
      WALLET,
      cardMethodRow({ id: 5, cards: [paymentCardRow({ groups: [vip] }), paymentCardRow({ id: 12, enabled: false })] }),
      cardMethodRow({ id: 6, label: 'کارت سپه', cards: [paymentCardRow({ groups: [vip, { id: 4, name: 'همکاران' }] }), paymentCardRow({ id: 12 })] }),
    ])

    // Two lines a method (narrow and wide screens): the first method alone says so — the other has a card for everyone.
    expect(await screen.findAllByText('همه کارت‌های روشن فقط برای گروه‌اند؛ به مشتری بیرون از آن گروه‌ها پیشنهاد نمی‌شود.')).toHaveLength(2)
    expect(screen.getAllByText('VIP')).toHaveLength(4)
    expect(screen.getAllByText('همکاران')).toHaveLength(2)
  })

  it('cut a long group name short in its badge on a phone — the whole name its title, and in the method form', async () => {
    const name = 'مشتری‌های قدیمی و وفادار تهران'
    showMethods([WALLET, cardMethodRow({ cards: [paymentCardRow({ groups: [{ id: 3, name }] })] })])

    const shown = await screen.findAllByText(name)
    expect(shown).toHaveLength(2)
    for (const badge of shown) {
      expect(badge.className).toContain('truncate')
      expect(badge.closest('[data-slot="badge"]')?.getAttribute('title')).toBe(name)
    }
  })

  it('say of a card method whose every card for everyone took its cap today, beside cards for groups, that nobody outside them is offered it till tomorrow', async () => {
    const vip = { id: 3, name: 'VIP' }
    const full = { daily_cap: '500000.00', today: '500000.00' }
    showMethods([
      WALLET,
      cardMethodRow({ id: 5, cards: [paymentCardRow(full), paymentCardRow({ id: 12, groups: [vip] }), paymentCardRow({ id: 13, enabled: false })] }),
      // A card for everyone with room left: offered to everyone.
      cardMethodRow({ id: 6, label: 'کارت سپه', cards: [paymentCardRow(full), paymentCardRow({ id: 12, daily_cap: '500000.00', today: '100000.00' }), paymentCardRow({ id: 13, groups: [vip] })] }),
      // The cards for groups full too: every card switched on is, said as ever.
      cardMethodRow({ id: 7, label: 'کارت ملی', cards: [paymentCardRow(full), paymentCardRow({ id: 12, groups: [vip], ...full })] }),
    ])

    // Two lines a method (narrow and wide screens): the first method alone says so.
    expect(await screen.findAllByText('سقف روزانه کارت‌های بدون گروه پر شده؛ تا فردا به مشتری بیرون از گروه‌ها پیشنهاد نمی‌شود.')).toHaveLength(2)
    expect(screen.getAllByText('سقف روزانه کارت‌های روشن پر شده؛ تا فردا به مشتری پیشنهاد نمی‌شود.')).toHaveLength(2)
    expect(screen.queryByText(/فقط برای گروه‌اند/)).toBeNull()
  })

  it('name no group of a card while card payments go to support’s private chat, where no card is shown', async () => {
    showMethods([WALLET, cardMethodRow({ cards: [paymentCardRow({ groups: [{ id: 3, name: 'VIP' }] })], to_support: true })])

    expect((await screen.findAllByText(/پرداخت کارت به کارت به پیوی پشتیبانی می‌رود/)).length).toBeGreaterThan(0)
    expect(screen.queryByText('VIP')).toBeNull()
    expect(screen.queryByText(/فقط برای گروه/)).toBeNull()
  })

  it('show a card to some groups from its method’s form — every card switched on so is warned of —, sent as their ids', async () => {
    server()
      .on('GET', '/api/admin/payment-methods/drivers', json({ drivers: [MANUAL] }))
      .on('GET', '/api/admin/customer-groups', json({ groups: [groupRow({ id: 3, name: 'VIP' }), groupRow({ id: 4, name: 'همکاران', sort: 2 })] } satisfies CustomerGroupsResponse))
      .on('PUT', '/api/admin/payment-methods/5', json({ method: cardMethodRow(), webhook: null } satisfies PaymentMethodSavedResponse))
    showMethods([WALLET, cardMethodRow({ cards: [paymentCardRow({ groups: [{ id: 3, name: 'VIP' }] })] })])

    fireEvent.click(await screen.findByRole('button', { name: 'کارت به کارت (ملت)' }))
    const shownTo = within(await openDialog().findByRole('group', { name: 'کارت ۱ نمایش به' }))
    expect(shownTo.getByRole('checkbox', { name: 'VIP' }).getAttribute('aria-checked')).toBe('true')
    expect(openDialog().getByText(/همه کارت‌های روشن فقط برای گروه‌اند؛ به مشتری‌ای که در هیچ‌کدام از این گروه‌ها نیست/)).toBeTruthy()
    fireEvent.click(shownTo.getByRole('checkbox', { name: 'همکاران' }))
    fireEvent.click(openDialog().getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(server().sent('PUT', '/api/admin/payment-methods/5')).toHaveLength(1))
    expect(server().sent('PUT', '/api/admin/payment-methods/5')[0]?.body).toEqual(expect.objectContaining({ cards: [expect.objectContaining({ id: 11, group_ids: [3, 4] })] }))
  })

  it('say of a card method, while card payments go to support’s private chat, that no card is shown: no warning of its switches and caps', async () => {
    showMethods([WALLET, cardMethodRow({ cards: [paymentCardRow({ enabled: false }), paymentCardRow({ id: 12, daily_cap: '500000.00', today: '500000.00' })], to_support: true })])

    expect((await screen.findAllByText(/پرداخت کارت به کارت به پیوی پشتیبانی می‌رود؛ کارت‌ها به مشتری نشان داده نمی‌شوند/)).length).toBeGreaterThan(0)
    expect(screen.queryByText(/به مشتری پیشنهاد نمی‌شود/)).toBeNull()
    expect(screen.queryByText(/امروز/)).toBeNull()
  })

  it('offer no delete for a method payments were made with: it stays, switched off if need be', async () => {
    showMethods([WALLET, cardMethodRow({ counts: { payments: 9, allowed: 0, blocked: 0 } })])

    fireEvent.pointerDown(await screen.findByRole('button', { name: 'عملیات کارت به کارت (ملت)' }), { button: 0, ctrlKey: false, pointerType: 'mouse' })
    fireEvent.click(await screen.findByRole('menuitem', { name: 'حذف' }))

    expect(await openDialog().findByText(/۹ پرداخت ثبت شده و برای حفظ تاریخچه حذف نمی‌شود/)).toBeTruthy()
    expect(openDialog().queryByRole('button', { name: 'حذف' })).toBeNull()
  })
})

const WEBHOOK = '/api/admin/payment-methods/7/webhook'
const OTHER = 'https://old-bot.example/rialit/hook'
const RIALIT_DRIVERS = { drivers: [WALLET_DRIVER, MANUAL, rialitDriverRow()] }

/** A new Rialit method added from the picker, its key typed, the save answering `webhook`. */
async function addRialit(webhook: GatewayWebhookState) {
  server()
    .on('GET', '/api/admin/payment-methods/drivers', json(RIALIT_DRIVERS))
    .on('POST', '/api/admin/payment-methods', json({ method: rialitMethodRow(), webhook } satisfies PaymentMethodSavedResponse, 201))
  showMethods([WALLET])
  fireEvent.click(await screen.findByRole('button', { name: 'افزودن روش پرداخت' }))
  fireEvent.click(await openDialog().findByRole('button', { name: /ریالیت/ }))
  fireEvent.change(openDialog().getByLabelText('کلید API'), { target: { value: 'rl-test-key-12345678' } })
  fireEvent.click(openDialog().getByRole('button', { name: 'افزودن روش' }))
}

/** Rialit method 7's view, Rialit's webhook read as `read`, the save answering `saved`. */
async function editRialit(read: GatewayWebhookState, saved: GatewayWebhookState) {
  server()
    .on('GET', '/api/admin/payment-methods/drivers', json(RIALIT_DRIVERS))
    .on('GET', WEBHOOK, json({ webhook: read } satisfies PaymentMethodWebhookResponse))
    .on('PUT', '/api/admin/payment-methods/7', json({ method: rialitMethodRow({ label: 'ریالیت' }), webhook: saved } satisfies PaymentMethodSavedResponse))
  showMethods([WALLET, rialitMethodRow()])
  fireEvent.click(await screen.findByRole('button', { name: 'پرداخت با ریالیت' }))
  await openDialog().findByRole('region', { name: 'وب‌هوک ریالیت' })
  await until(() => expect(webhookBlock().getByText(read.state === 'ours' ? 'آدرس فروشگاه ثبت است' : 'به آدرس دیگری می‌رود')).toBeTruthy())
  fireEvent.change(openDialog().getByLabelText('نام روش'), { target: { value: 'ریالیت' } })
  fireEvent.click(openDialog().getByRole('button', { name: 'ذخیره تغییرات' }))
}

const webhookBlock = () => within(openDialog().getByRole('region', { name: 'وب‌هوک ریالیت' }))
const dialogOpen = () => document.querySelector('dialog[open]') !== null

describe('a Rialit method’s save', () => {
  it('says the shop’s address registered just now under it', async () => {
    const registered = 'آدرس وب‌هوک فروشگاه در ریالیت ثبت شد؛ ریالیت به صاحب حساب خبر داد.'
    await addRialit(webhookState({ message: registered }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('روش پرداخت اضافه شد', { description: registered }))
    expect(dialogOpen()).toBe(false)
  })

  it('opens the new method’s view on its webhook when Rialit sends it to another site’s address', async () => {
    await addRialit(webhookState({ state: 'elsewhere', url: OTHER }))

    await until(() => expect(screen.getByRole('heading', { name: 'ویرایش «پرداخت با ریالیت»' })).toBeTruthy())
    expect(webhookBlock().getByText('به آدرس دیگری می‌رود')).toBeTruthy()
    expect(webhookBlock().getByText(OTHER)).toBeTruthy()
    expect(webhookBlock().getByRole('button', { name: 'جایگزین کردن با آدرس فروشگاه' })).toBeTruthy()
    expect(document.activeElement).toBe(openDialog().getByRole('region', { name: 'وب‌هوک ریالیت' }))
    expect(toast.warning).toHaveBeenCalledWith('روش پرداخت اضافه شد، ولی وب‌هوک ریالیت به آدرس دیگری می‌رود', { description: 'در همین پنجره می‌توانید آن را با آدرس فروشگاه جایگزین کنید.' })
    // What the save said is what the view shows: Rialit is not asked again.
    expect(server().sent('GET', WEBHOOK)).toHaveLength(0)
  })

  it('says why the shop’s address was not registered', async () => {
    const refused = 'ریالیت در هر ساعت حداکثر ۲۰ تغییر امنیتی می‌پذیرد؛ کمی بعد دوباره امتحان کنید.'
    await addRialit(webhookState({ state: 'none', url: null, message: refused }))

    await until(() => expect(toast.warning).toHaveBeenCalledWith('روش پرداخت اضافه شد، ولی آدرس فروشگاه در ریالیت ثبت نشد', { description: refused }))
    expect(toast.success).not.toHaveBeenCalled()
    expect(dialogOpen()).toBe(false)
  })

  it('says why Rialit’s webhook could not be read', async () => {
    const unreachable = 'کلید API را ریالیت نپذیرفت.'
    await addRialit(webhookState({ state: 'unknown', url: null, message: unreachable }))

    await until(() => expect(toast.warning).toHaveBeenCalledWith('روش پرداخت اضافه شد، ولی وضعیت وب‌هوک ریالیت معلوم نشد', { description: unreachable }))
    expect(dialogOpen()).toBe(false)
  })

  it('keeps the view open on its webhook when it finds Rialit sending it to another address than the view showed', async () => {
    await editRialit(webhookState(), webhookState({ state: 'elsewhere', url: OTHER }))

    await until(() => expect(webhookBlock().getByText('به آدرس دیگری می‌رود')).toBeTruthy())
    expect(dialogOpen()).toBe(true)
    expect(document.activeElement).toBe(openDialog().getByRole('region', { name: 'وب‌هوک ریالیت' }))
    expect(toast.warning).toHaveBeenCalledWith('روش پرداخت ذخیره شد، ولی وب‌هوک ریالیت به آدرس دیگری می‌رود', { description: 'در همین پنجره می‌توانید آن را با آدرس فروشگاه جایگزین کنید.' })
    // Saved: nothing left unsaved.
    expect(openDialog().getByRole('button', { name: 'ذخیره تغییرات' }).getAttribute('aria-disabled')).toBe('true')
  })

  it('closes as ever when Rialit sends it to the address the view showed: the owner knows', async () => {
    await editRialit(webhookState({ state: 'elsewhere', url: OTHER }), webhookState({ state: 'elsewhere', url: OTHER }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('روش پرداخت ذخیره شد'))
    expect(toast.warning).not.toHaveBeenCalled()
    await until(() => expect(dialogOpen()).toBe(false))
  })

  it('closes with the save alone when the address was the shop’s already', async () => {
    await editRialit(webhookState(), webhookState())

    await until(() => expect(toast.success).toHaveBeenCalledWith('روش پرداخت ذخیره شد'))
    await until(() => expect(dialogOpen()).toBe(false))
  })
})

describe('the page’s count', () => {
  it('is shown once the list was read, never as an unknown zero', async () => {
    server().on('GET', '/api/admin/payment-methods', refusal(500, 'خطای سرور.'))
    render(<PaymentMethodsPage />, { wrapper: providers().wrapper })

    expect(await screen.findByText('لیست روش‌های پرداخت بارگذاری نشد.')).toBeTruthy()
    expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('روش‌های پرداخت')
  })

  it('counts what the list read', async () => {
    showMethods([WALLET, cardMethodRow()])

    await until(() => expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('روش‌های پرداخت۲'))
  })
})
