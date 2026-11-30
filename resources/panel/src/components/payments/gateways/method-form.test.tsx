import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { MethodForm } from '@/components/payments/gateways/method-form'
import { TO_SUPPORT } from '@/components/payments/method-summary'
import type { CustomerGroupsResponse, DriverDescription, PaymentMethodSavedResponse, PaymentMethodsResponse } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'
import { providers, until } from '@/test/render'
import { cardDriverRow, cardMethodRow, cubePayDriverRow, cubePayMethodRow, groupRow, paymentCardRow } from '@/test/rows'
import { json, server } from '@/test/server'

/*
 * A payment method's form (components/payments/gateways/method-form), as an edit opens it: `dirty` reads its bounds and
 * its cards' caps as the server does — typed back with their thousands set apart, or in Persian digits, they are no
 * change —, and an online gateway's form says what its driver says of setting it up — the address it is to call among
 * it, left to right — where a card method's says none. A card method's warns of cards all limited to groups, but not
 * while card payments go to support's chat (its own word, or a new one's from the methods read), and sends a kept card's
 * groups only once they are ticked otherwise.
 */

const ONLY_GROUPS = 'همه کارت‌های روشن فقط برای گروه‌اند؛ به مشتری‌ای که در هیچ‌کدام از این گروه‌ها نیست کارت به کارت پیشنهاد نمی‌شود.'

/** The form over `method` of `driver`. */
function edit(driver: DriverDescription, method: Parameters<typeof MethodForm>[0]['method']) {
  // The groups a card may be shown to, which a card method's form reads: none.
  server().on('GET', '/api/admin/customer-groups', json({ groups: [] } satisfies CustomerGroupsResponse))
  render(<MethodForm driver={driver} method={method} onSaved={vi.fn()} onCancel={vi.fn()} />, { wrapper: providers().wrapper })
}

const save = () => screen.getByRole('button', { name: 'ذخیره تغییرات' })
const type = (label: string | RegExp, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } })

describe('a method’s form', () => {
  it('is no change while its bounds and its cards’ caps are typed back as the server reads them', () => {
    edit(cardDriverRow(), cardMethodRow({ min_amount: '50000.00', max_amount: '5000000.00', cards: [paymentCardRow({ daily_cap: '300000.00' })] }))

    type(/^کمترین مبلغ/, '۵۰٬۰۰۰')
    type(/^بیشترین مبلغ/, '5,000,000')
    type(/^سقف روزانه/, '۳۰۰٬۰۰۰ تومان')
    expect(save().getAttribute('aria-disabled')).toBe('true')

    type(/^سقف روزانه/, '250000')
    expect(save().getAttribute('aria-disabled')).toBeNull()
  })

  it('of an online gateway says what its driver says of setting it up, an address in it left to right', () => {
    const webhook = 'https://shop.example/payments/webhooks/variza'
    const driver: DriverDescription = { ...cubePayDriverRow(), notes: [`در پروفایل پنل واریزا، آدرس callback_url را ${webhook} بگذارید`, 'هر صفحه پرداخت ۳۰ دقیقه مهلت دارد'] }
    edit(driver, cubePayMethodRow())

    const notes = within(screen.getByRole('list', { name: 'درباره این درگاه' }))
    expect(notes.getAllByRole('listitem')).toHaveLength(2)
    expect(notes.getByText(webhook).getAttribute('dir')).toBe('ltr')
  })

  it('of a card method says nothing of a gateway', () => {
    edit(cardDriverRow(), cardMethodRow())
    expect(screen.queryByRole('list', { name: 'درباره این درگاه' })).toBeNull()
  })

  it('of a card method warns of cards all limited to groups — not while card payments go to support’s chat, which it says instead', async () => {
    const limited = [paymentCardRow({ groups: [{ id: 3, name: 'VIP' }] })]
    edit(cardDriverRow(), cardMethodRow({ cards: limited }))
    expect(await screen.findByText(ONLY_GROUPS)).toBeTruthy()
    expect(screen.queryByText(TO_SUPPORT)).toBeNull()
    cleanup()

    edit(cardDriverRow(), cardMethodRow({ cards: limited, to_support: true }))
    expect(await screen.findByText(TO_SUPPORT)).toBeTruthy()
    expect(screen.queryByText(ONLY_GROUPS)).toBeNull()
  })

  it('of a new card method takes whether card payments go to support’s chat from the methods already read', async () => {
    server().on('GET', '/api/admin/customer-groups', json({ groups: [] } satisfies CustomerGroupsResponse))
    const { client, wrapper } = providers()
    client.setQueryData<PaymentMethodsResponse>(queryKeys.paymentMethods, { methods: [cardMethodRow({ to_support: true })] })
    render(<MethodForm driver={cardDriverRow()} onSaved={vi.fn()} onCancel={vi.fn()} />, { wrapper })

    expect(await screen.findByText(TO_SUPPORT)).toBeTruthy()
  })

  it('sends a kept card without its groups while they are as it opened — with them once ticked otherwise', async () => {
    server()
      .on('GET', '/api/admin/customer-groups', json({ groups: [groupRow({ id: 3, name: 'VIP' }), groupRow({ id: 4, name: 'همکاران', sort: 2 })] } satisfies CustomerGroupsResponse))
      .on('PUT', '/api/admin/payment-methods/5', json({ method: cardMethodRow(), webhook: null } satisfies PaymentMethodSavedResponse))
    render(<MethodForm driver={cardDriverRow()} method={cardMethodRow({ cards: [paymentCardRow({ groups: [{ id: 3, name: 'VIP' }] })] })} onSaved={vi.fn()} onCancel={vi.fn()} />, {
      wrapper: providers().wrapper,
    })

    const shownTo = within(await screen.findByRole('group', { name: 'کارت ۱ نمایش به' }))
    const sentCard = (index: number) => (server().sent('PUT', '/api/admin/payment-methods/5')[index]?.body as { cards: Record<string, unknown>[] } | undefined)?.cards[0]

    type('نام روش', 'کارت ملت')
    fireEvent.click(save())
    await until(() => expect(server().sent('PUT', '/api/admin/payment-methods/5')).toHaveLength(1))
    expect(sentCard(0)).toEqual(expect.objectContaining({ id: 11 }))
    expect(sentCard(0)).not.toHaveProperty('group_ids')

    fireEvent.click(shownTo.getByRole('checkbox', { name: 'همکاران' }))
    fireEvent.click(save())
    await until(() => expect(server().sent('PUT', '/api/admin/payment-methods/5')).toHaveLength(2))
    expect(sentCard(1)).toEqual(expect.objectContaining({ id: 11, group_ids: [3, 4] }))
  })

  it('gives its name field an example of its own kind: a bank beside a card method’s, a gateway’s own name else', () => {
    edit(cardDriverRow(), cardMethodRow())
    expect(screen.getByLabelText('نام روش').getAttribute('placeholder')).toBe('کارت به کارت (ملت)')
    cleanup()

    const gateway = cubePayDriverRow()
    edit(gateway, cubePayMethodRow())
    expect(screen.getByLabelText('نام روش').getAttribute('placeholder')).toBe(gateway.label)
  })
})
