import { fireEvent, render, screen, within } from '@testing-library/react'
import { toast } from 'sonner'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { PaymentRulesCard } from '@/components/customer/payment-rules-card'
import type { UserPaymentMethod, UserPaymentMethodsResponse } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { providers, until } from '@/test/render'
import { userRow } from '@/test/rows'
import { json, refusal, server } from '@/test/server'

/*
 * «روش‌های پرداخت» on a customer's page (components/customer/payment-rules-card): how old their account is, each method
 * with whether it is offered to them now and why (an allowed one, what the allow list lets them past), their rule on it —
 * which list, why, who set it —, and the rule set there by a press alone: «مجاز» at once, «مسدود» once a note is asked,
 * «پیش‌فرض» off both lists, leaving «مسدود» asked first — the answer, every method, put in place. Arrow keys save
 * nothing. Each change says the rule the card showed: one moved meanwhile is refused, said and read again; a refusal is said.
 */

const URL = '/api/admin/users/10/payment-methods'

function method(overrides: Partial<UserPaymentMethod>): UserPaymentMethod {
  return {
    id: 5,
    label: 'کارت به کارت',
    driver: 'manual',
    kind: 'manual',
    enabled: true,
    min_account_days: null,
    rule: null,
    note: null,
    created_by: null,
    ruled_at: null,
    state: 'on',
    ...overrides,
  }
}

const CARD = method({})
const ZARINPAL = method({ id: 6, label: 'زرین‌پال', driver: 'zarinpal', kind: 'online', enabled: false, state: 'off' })
const CRYPTO = method({ id: 7, label: 'رمزارز', driver: 'plisio', kind: 'online', min_account_days: 30, state: 'young' })
const BLOCKED = method({ ...CARD, rule: 'block', note: 'رسید جعلی', created_by: 'admin', ruled_at: '2026-10-06T09:00:00Z', state: 'blocked' })

function show(methods: UserPaymentMethod[] = [CARD, ZARINPAL, CRYPTO]) {
  server().on('GET', URL, json({ account_days: 12, methods } satisfies UserPaymentMethodsResponse))
  render(<PaymentRulesCard customer={userRow()} />, { wrapper: providers().wrapper })
}

/** A method's row in the card, by its name. */
const row = (label: string) => screen.getByText(label).closest('li') as HTMLElement

/** The state a method's row says it is in (its badge). */
const state = (label: string) => row(label).querySelector('[data-slot="badge"]')?.textContent

/** A method's rule buttons, by the method's name. */
const rules = async (label: string) => within(await screen.findByRole('group', { name: `قاعده ${label} برای این مشتری` }))

/** Whether a rule's button shows it in force. */
const pressed = (label: string, rule: string) => within(row(label)).getByRole('button', { name: rule }).getAttribute('aria-pressed')

beforeEach(() => {
  vi.spyOn(toast, 'success')
  vi.spyOn(toast, 'error')
})

describe('the customer’s payment methods', () => {
  it('say how old the account is, and why each method is or is not offered to them now', async () => {
    show([
      CARD,
      ZARINPAL,
      CRYPTO,
      method({ id: 8, label: 'آقای پرداخت', enabled: false, rule: 'allow', state: 'allowed' }),
      method({ id: 9, label: 'تتر', min_account_days: 30, rule: 'allow', state: 'allowed' }),
      method({ id: 11, label: 'ریالیت', rule: 'allow', state: 'allowed' }),
    ])

    expect(await screen.findByText(/عمر حساب: ۱۲ روز/)).toBeTruthy()
    expect([state('کارت به کارت'), state('زرین‌پال'), state('رمزارز')]).toEqual(['روشن', 'خاموش', 'حساب جوان‌تر از ۳۰ روز'])
    // Allowed: what the allow list lets them past, if anything.
    expect([state('آقای پرداخت'), state('تتر'), state('ریالیت')]).toEqual(['مجاز · با این‌که روش خاموش است', 'مجاز · با این‌که حسابش جوان‌تر از ۳۰ روز است', 'مجاز'])
    expect(pressed('آقای پرداخت', 'مجاز')).toBe('true')
    expect(pressed('آقای پرداخت', 'پیش‌فرض')).toBe('false')
  })

  it('show no age for an account whose age is unknown — old enough for any rule', async () => {
    server().on('GET', URL, json({ account_days: null, methods: [method({ id: 9, label: 'تتر', min_account_days: 30, rule: 'allow', state: 'allowed' })] } satisfies UserPaymentMethodsResponse))
    render(<PaymentRulesCard customer={userRow()} />, { wrapper: providers().wrapper })

    expect(await screen.findByText(/^«مجاز» روش را/)).toBeTruthy()
    expect(screen.queryByText(/عمر حساب/)).toBeNull()
    expect(state('تتر')).toBe('مجاز')
  })

  it('say a block’s reason and who set it', async () => {
    show([BLOCKED])

    const blocked = await screen.findByText(/در لیست سیاه/)
    expect(blocked.textContent).toContain('رسید جعلی')
    expect(blocked.textContent).toContain('admin')
    expect(state('کارت به کارت')).toBe('مسدود')
  })

  it('name an admin kept by a number in words, never as the raw id', async () => {
    show([{ ...BLOCKED, created_by: 'tg:5550001' }])

    const blocked = await screen.findByText(/در لیست سیاه/)
    expect(blocked.textContent).toContain('شناسه تلگرام 5550001')
    expect(blocked.textContent).not.toContain('tg:')
  })

  it('allow a method switched off for them at once, the answer put in place', async () => {
    show()
    server().on('PUT', `${URL}/6`, json({ account_days: 12, methods: [CARD, { ...ZARINPAL, rule: 'allow', state: 'allowed' }, CRYPTO] } satisfies UserPaymentMethodsResponse))

    fireEvent.click((await rules('زرین‌پال')).getByRole('button', { name: 'مجاز' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith(`${isolate('امیر')} به لیست سفید «زرین‌پال» اضافه شد`))
    expect(server().sent('PUT', `${URL}/6`)[0]?.body).toEqual({ rule: 'allow', expected_rule: null })
    expect(state('زرین‌پال')).toBe('مجاز · با این‌که روش خاموش است')
  })

  it('block a method once its note is asked', async () => {
    show()
    server().on('PUT', `${URL}/5`, json({ account_days: 12, methods: [BLOCKED, ZARINPAL, CRYPTO] } satisfies UserPaymentMethodsResponse))

    fireEvent.click((await rules('کارت به کارت')).getByRole('button', { name: 'مسدود' }))
    const asked = within(await screen.findByRole('dialog', { name: 'مسدود کردن «کارت به کارت»' }))
    expect(server().sent('PUT', `${URL}/5`)).toHaveLength(0)
    fireEvent.change(asked.getByLabelText('چرا'), { target: { value: 'رسید جعلی' } })
    fireEvent.click(asked.getByRole('button', { name: 'مسدود کردن' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith(`${isolate('امیر')} به لیست سیاه «کارت به کارت» اضافه شد`))
    expect(server().sent('PUT', `${URL}/5`)[0]?.body).toEqual({ rule: 'block', note: 'رسید جعلی', expected_rule: null })
  })

  it('take them off the block list with «پیش‌فرض» once asked, saying why they were blocked', async () => {
    show([BLOCKED])
    server().on('PUT', `${URL}/5`, json({ account_days: 12, methods: [CARD] } satisfies UserPaymentMethodsResponse))

    fireEvent.click((await rules('کارت به کارت')).getByRole('button', { name: 'پیش‌فرض' }))
    const asked = within(await screen.findByRole('dialog', { name: 'برداشتن از لیست سیاه «کارت به کارت»' }))
    expect(asked.getByText(/رسید جعلی/)).toBeTruthy()
    expect(asked.getByText(/دوباره می‌توانند خودکار تایید شوند/)).toBeTruthy()
    expect(server().sent('PUT', `${URL}/5`)).toHaveLength(0)
    fireEvent.click(asked.getByRole('button', { name: 'برداشتن از لیست سیاه' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith(`${isolate('امیر')} از لیست‌های «کارت به کارت» برداشته شد`))
    expect(server().sent('PUT', `${URL}/5`)[0]?.body).toEqual({ rule: null, expected_rule: 'block' })
    expect(screen.queryByText(/در لیست سیاه/)).toBeNull()
  })

  it('move them from the block list to the allow list only once asked, and keep the block when not', async () => {
    show([BLOCKED])
    server().on('PUT', `${URL}/5`, json({ account_days: 12, methods: [{ ...BLOCKED, rule: 'allow', note: null, state: 'allowed' }] } satisfies UserPaymentMethodsResponse))

    fireEvent.click((await rules('کارت به کارت')).getByRole('button', { name: 'مجاز' }))
    fireEvent.click(within(await screen.findByRole('dialog', { name: 'مجاز کردن «کارت به کارت»' })).getByRole('button', { name: 'انصراف' }))
    await until(() => expect(screen.queryByRole('dialog')).toBeNull())
    expect(server().sent('PUT', `${URL}/5`)).toHaveLength(0)
    expect(pressed('کارت به کارت', 'مسدود')).toBe('true')

    fireEvent.click((await rules('کارت به کارت')).getByRole('button', { name: 'مجاز' }))
    fireEvent.click(within(await screen.findByRole('dialog', { name: 'مجاز کردن «کارت به کارت»' })).getByRole('button', { name: 'مجاز کردن' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith(`${isolate('امیر')} به لیست سفید «کارت به کارت» اضافه شد`))
    expect(server().sent('PUT', `${URL}/5`)[0]?.body).toEqual({ rule: 'allow', expected_rule: 'block' })
  })

  it('save nothing as the keyboard moves along the buttons — only a press decides', async () => {
    show([BLOCKED])

    const blocked = (await rules('کارت به کارت')).getByRole('button', { name: 'مسدود' })
    blocked.focus()
    for (const key of ['ArrowRight', 'ArrowLeft', 'ArrowDown', 'ArrowUp', 'Home', 'End']) fireEvent.keyDown(document.activeElement ?? blocked, { key })

    expect(screen.queryByRole('dialog')).toBeNull()
    expect(server().sent('PUT', `${URL}/5`)).toHaveLength(0)
    expect(pressed('کارت به کارت', 'مسدود')).toBe('true')
  })

  it('say a rule another admin changed meanwhile, and read the card again — nothing set over it', async () => {
    show()
    const moved = 'این مشتری در این فاصله جابه‌جا شده و الان در «لیست سیاه» این روش است؛ چیزی تغییر نکرد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.'
    server().on('PUT', `${URL}/6`, refusal(422, moved, { expected_rule: [moved] }))

    fireEvent.click((await rules('زرین‌پال')).getByRole('button', { name: 'مجاز' }))

    await until(() => expect(toast.error).toHaveBeenCalledWith(moved))
    expect(server().sent('PUT', `${URL}/6`)[0]?.body).toEqual({ rule: 'allow', expected_rule: null })
    await until(() => expect(server().sent('GET', URL)).toHaveLength(2))
  })

  it('close the question of a block lifted when another admin changed it meanwhile, and say so', async () => {
    show([BLOCKED])
    const gone = 'این مشتری در این فاصله از لیست‌های این روش برداشته شده است؛ چیزی تغییر نکرد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.'
    server().on('PUT', `${URL}/5`, refusal(422, gone, { expected_rule: [gone] }))

    fireEvent.click((await rules('کارت به کارت')).getByRole('button', { name: 'پیش‌فرض' }))
    fireEvent.click(within(await screen.findByRole('dialog', { name: 'برداشتن از لیست سیاه «کارت به کارت»' })).getByRole('button', { name: 'برداشتن از لیست سیاه' }))

    await until(() => expect(toast.error).toHaveBeenCalledWith(gone))
    await until(() => expect(screen.queryByRole('dialog')).toBeNull())
    expect(server().sent('PUT', `${URL}/5`)[0]?.body).toEqual({ rule: null, expected_rule: 'block' })
    await until(() => expect(server().sent('GET', URL)).toHaveLength(2))
  })

  it('say any other refusal of a choice made on the card', async () => {
    show()
    const refused = 'این روش پرداخت دیگر در فروشگاه نیست.'
    server().on('PUT', `${URL}/6`, refusal(404, refused))

    fireEvent.click((await rules('زرین‌پال')).getByRole('button', { name: 'مجاز' }))

    await until(() => expect(toast.error).toHaveBeenCalledWith(refused))
    expect(pressed('زرین‌پال', 'پیش‌فرض')).toBe('true')
  })
})
