import { useState, type ComponentProps } from 'react'
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { cardsDraft, cardsPayload, type CardDraft } from '@/components/payments/cards'
import { CardsEditor } from '@/components/payments/cards-editor'
import { TO_SUPPORT } from '@/components/payments/method-summary'
import type { CustomerGroupResponse, CustomerGroupsResponse } from '@/lib/api-types'
import { PAYMENT_CARDS } from '@/lib/limits'
import { queryKeys } from '@/lib/query-keys'
import { providers, until } from '@/test/render'
import { groupRow, paymentCardRow } from '@/test/rows'
import { json, server } from '@/test/server'

/*
 * CardsEditor (components/payments/cards-editor), a card method's cards: each named by its place, its number typed as
 * printed and kept as digits, switched off or on; a new card takes the focus on its number, a removed one hands it to
 * the card that takes its place — the last gone, to the add —; a card payments were shown has no remove and keeps its
 * number; full, adding is held and says why; and the list sent is the cards in their order, a kept one by its id — a new
 * card with the customer groups it is shown to (none for everyone), a kept one only once its ticks are not those it
 * opened with, so a card limited elsewhere meanwhile keeps its groups —; a group gone meanwhile kept, named so, until
 * unticked; the groups' read pending or failed said once, above the cards; every card switched on limited to groups
 * warned of as it comes to be (announced), not while card payments go to support's chat — said instead —; and each
 * card's «گروه تازه» once the groups are read — with no group in the shop, all its «نمایش به» offers (the group made,
 * ticked for that card alone: method-form's test) —, a card removed while its group is made staying gone.
 */

/** A list that keeps what it is handed, as a form would — with the shop's groups when given. */
function Kept({ start, groups, groupsRead, toSupport }: { start: CardDraft[] } & Pick<ComponentProps<typeof CardsEditor>, 'groups' | 'groupsRead' | 'toSupport'>) {
  const [cards, setCards] = useState(start)
  return (
    <>
      <CardsEditor cards={cards} onChange={setCards} idPrefix="test" groups={groups} groupsRead={groupsRead} toSupport={toSupport} />
      <pre data-sent="">{JSON.stringify(cardsPayload(cards))}</pre>
    </>
  )
}

/** What the form would send of the cards: the list as the editor keeps it (the page's one live region is the warning's). */
const sent = (): Record<string, unknown>[] => JSON.parse(document.querySelector('[data-sent]')?.textContent ?? '[]') as Record<string, unknown>[]
const add = () => screen.getByRole('button', { name: 'افزودن کارت' })

describe('a card method’s cards', () => {
  it('keep a number typed as printed as its digits, and a card switched off as off', () => {
    render(<Kept start={cardsDraft([paymentCardRow()])} />)

    fireEvent.change(screen.getByLabelText('شماره کارت'), { target: { value: '۵۸۹۲-۱۰۱۰ ۱۲۳۴ ۵۶۷۰' } })
    fireEvent.click(screen.getByRole('switch', { name: 'روشن بودن کارت ۱' }))

    // Its groups untouched, none go: the server keeps those it has.
    expect(sent()).toEqual([{ id: 11, number: '5892101012345670', holder: 'امیر رضایی', bank: '', enabled: false, daily_cap: '' }])
    expect(screen.getByLabelText<HTMLInputElement>('شماره کارت').value).toBe('5892 1010 1234 5670')
  })

  it('add a blank card with the focus on its number; removed, hand the focus on — the last gone, to adding one', () => {
    render(<Kept start={cardsDraft([paymentCardRow()])} />)

    fireEvent.click(add())
    expect(document.activeElement).toBe(screen.getAllByLabelText('شماره کارت')[1])
    expect(sent()).toEqual([expect.objectContaining({ id: 11 }), { number: '', holder: '', bank: '', enabled: true, daily_cap: '', group_ids: [] }])

    fireEvent.click(screen.getByRole('button', { name: 'حذف کارت ۱' }))
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'حذف کارت ۱' }))
    fireEvent.click(screen.getByRole('button', { name: 'حذف کارت ۱' }))
    expect(sent()).toEqual([])
    expect(document.activeElement).toBe(add())
    expect(screen.getByText('دست‌کم یک کارت لازم است.')).toBeTruthy()
  })

  it('keep a card payments were shown: no remove, its number as it is, what it took today against its cap', () => {
    render(<Kept start={cardsDraft([paymentCardRow({ payments: 2, daily_cap: '300000.00', today: '120000.00' })])} />)

    expect(screen.queryByRole('button', { name: 'حذف کارت ۱' })).toBeNull()
    expect(screen.getByLabelText('شماره کارت').hasAttribute('readonly')).toBe(true)
    expect(screen.getByLabelText<HTMLInputElement>(/^سقف روزانه/).value).toBe('300000')
    expect(screen.getByText('= ۳۰۰٬۰۰۰ تومان؛ امروز ۱۲۰٬۰۰۰ تومان از این سقف پر شده.')).toBeTruthy()

    fireEvent.change(screen.getByLabelText(/^سقف روزانه/), { target: { value: '' } })
    expect(screen.getByText('امروز ۱۲۰٬۰۰۰ تومان؛ خالی یعنی بدون سقف.')).toBeTruthy()
  })

  it('hold adding once the list is full, saying why', () => {
    render(<Kept start={cardsDraft(Array.from({ length: PAYMENT_CARDS.MOST }, (_, i) => paymentCardRow({ id: i + 1 })))} />)

    fireEvent.click(add())

    expect(add().getAttribute('aria-disabled')).toBe('true')
    expect(screen.getAllByLabelText('شماره کارت')).toHaveLength(PAYMENT_CARDS.MOST)
    expect(screen.getByText('حداکثر ۲۰ کارت؛ برای کارت تازه یکی را بردارید.')).toBeTruthy()
  })
})

/** The shop's groups: «VIP» and «همکاران». */
const GROUPS = [
  { id: 3, name: 'VIP' },
  { id: 4, name: 'همکاران' },
]

const ONLY_GROUPS = 'همه کارت‌های روشن فقط برای گروه‌اند؛ به مشتری‌ای که در هیچ‌کدام از این گروه‌ها نیست کارت به کارت پیشنهاد نمی‌شود.'

const FAILED = 'لیست گروه‌ها خوانده نشد: اتصال برقرار نشد.'

const READING = 'در حال خواندن گروه‌ها…'

/** Card `place`'s «نمایش به». */
const shownTo = (place: string) => within(screen.getByRole('group', { name: `کارت ${place} نمایش به` }))

describe('the groups a card is shown to', () => {
  it('are none to start with — everyone —, and go with it once ticked, the rule said above the cards', () => {
    render(<Kept start={cardsDraft([paymentCardRow()])} groups={GROUPS} />)

    expect(screen.getByText(/کارت‌های بدون گروه فقط وقتی که آن‌ها پر یا خاموش باشند؛ بقیه مشتری‌ها هیچ‌وقت آن را نمی‌بینند/)).toBeTruthy()
    expect(shownTo('۱').getByText('همه؛ با انتخاب گروه، فقط مشتری‌های آن گروه‌ها این کارت را می‌بینند.')).toBeTruthy()
    expect(sent()[0]).not.toHaveProperty('group_ids')

    fireEvent.click(shownTo('۱').getByRole('checkbox', { name: 'همکاران' }))
    expect(shownTo('۱').getByText('فقط مشتری‌های گروه «همکاران» این کارت را می‌بینند.')).toBeTruthy()
    fireEvent.click(shownTo('۱').getByRole('checkbox', { name: 'VIP' }))
    expect(shownTo('۱').getByText('فقط مشتری‌های این ۲ گروه این کارت را می‌بینند.')).toBeTruthy()

    // In the groups' order, whatever the order ticked.
    expect(sent()).toEqual([expect.objectContaining({ id: 11, group_ids: [3, 4] })])
  })

  it('of a kept card go only once its ticks are not those it opened with — left out, a card limited elsewhere meanwhile keeps its groups', () => {
    render(<Kept start={cardsDraft([paymentCardRow({ groups: GROUPS })])} groups={GROUPS} />)

    // Another field changed: the groups as they are on the server now, whatever the bot or another tab made them.
    fireEvent.change(screen.getByLabelText('نام صاحب کارت'), { target: { value: 'سارا احمدی' } })
    expect(sent()).toEqual([{ id: 11, number: '6037997700001119', holder: 'سارا احمدی', bank: '', enabled: true, daily_cap: '' }])

    fireEvent.click(shownTo('۱').getByRole('checkbox', { name: 'VIP' }))
    expect(sent()).toEqual([expect.objectContaining({ id: 11, group_ids: [4] })])
    // Ticked back: the set it opened with, so again none go.
    fireEvent.click(shownTo('۱').getByRole('checkbox', { name: 'VIP' }))
    expect(sent()[0]).not.toHaveProperty('group_ids')

    // Every box unticked is a change: for everyone.
    fireEvent.click(shownTo('۱').getByRole('checkbox', { name: 'VIP' }))
    fireEvent.click(shownTo('۱').getByRole('checkbox', { name: 'همکاران' }))
    expect(sent()).toEqual([expect.objectContaining({ id: 11, group_ids: [] })])
  })

  it('of a new card always go — none for everyone', () => {
    render(<Kept start={cardsDraft([paymentCardRow({ groups: [GROUPS[0]!] })])} groups={GROUPS} />)

    fireEvent.click(add())
    expect(sent()[0]).not.toHaveProperty('group_ids')
    expect(sent()[1]).toEqual({ number: '', holder: '', bank: '', enabled: true, daily_cap: '', group_ids: [] })

    fireEvent.click(shownTo('۲').getByRole('checkbox', { name: 'VIP' }))
    expect(sent()[1]).toEqual(expect.objectContaining({ group_ids: [3] }))
  })

  it('warn, announced, while every card switched on is limited to groups — not once one is for everyone, nor while none is on', () => {
    render(<Kept start={cardsDraft([paymentCardRow({ groups: [GROUPS[0]!] }), paymentCardRow({ id: 12, number: '5892101012345670' })])} groups={GROUPS} />)

    const live = screen.getByRole('status')
    expect(live.textContent).toBe('')
    fireEvent.click(shownTo('۲').getByRole('checkbox', { name: 'همکاران' }))
    expect(live.textContent).toBe(ONLY_GROUPS)

    fireEvent.click(screen.getByRole('switch', { name: 'روشن بودن کارت ۲' }))
    expect(screen.getByText(ONLY_GROUPS)).toBeTruthy()
    fireEvent.click(screen.getByRole('switch', { name: 'روشن بودن کارت ۱' }))
    expect(screen.queryByText(ONLY_GROUPS)).toBeNull()
  })

  it('warn of nothing while card payments go to support’s chat — no card is shown, said instead —, the groups still to pick', () => {
    render(<Kept start={cardsDraft([paymentCardRow({ groups: [GROUPS[0]!] })])} groups={GROUPS} toSupport />)

    expect(screen.queryByText(ONLY_GROUPS)).toBeNull()
    expect(screen.getByRole('status').textContent).toBe('')
    expect(screen.getByText(TO_SUPPORT)).toBeTruthy()
    expect(shownTo('۱').getByRole('checkbox', { name: 'VIP' }).getAttribute('aria-checked')).toBe('true')
  })

  it('keep a group the shop’s list no longer holds ticked, under its name and that it is gone, until it is unticked', () => {
    render(<Kept start={cardsDraft([paymentCardRow({ groups: [{ id: 9, name: 'کمپین' }] })])} groups={GROUPS} />)

    const gone = shownTo('۱').getByRole('checkbox', { name: 'کمپین (حذف‌شده)' })
    expect(gone.getAttribute('aria-checked')).toBe('true')
    expect(shownTo('۱').getByText('فقط مشتری‌های گروه «کمپین (حذف‌شده)» این کارت را می‌بینند.')).toBeTruthy()
    expect(sent()[0]).not.toHaveProperty('group_ids')

    fireEvent.click(gone)
    expect(sent()).toEqual([expect.objectContaining({ group_ids: [] })])
  })

  it('stay as they are while the groups could not be read — the failure said once, above the cards; each card’s named as it opened', () => {
    const cards = cardsDraft([paymentCardRow({ groups: [GROUPS[0]!] }), paymentCardRow({ id: 12, number: '5892101012345670', groups: GROUPS })])
    render(<Kept start={cards} groupsRead={{ failure: FAILED }} />)

    expect(screen.getAllByText(FAILED)).toHaveLength(1)
    expect(shownTo('۱').queryByText(FAILED)).toBeNull()
    expect(shownTo('۱').queryByRole('checkbox')).toBeNull()
    expect(shownTo('۱').getByText('فقط مشتری‌های گروه «VIP» این کارت را می‌بینند.')).toBeTruthy()
    expect(shownTo('۲').getByText('فقط مشتری‌های گروه‌های «VIP»، «همکاران» این کارت را می‌بینند.')).toBeTruthy()
    expect(sent().some((card) => 'group_ids' in card)).toBe(false)
  })

  it('say the read under way once, above the cards, where a card has groups — nothing where none has', () => {
    render(<Kept start={cardsDraft([paymentCardRow({ groups: [GROUPS[0]!] }), paymentCardRow({ id: 12, number: '5892101012345670' })])} groupsRead={{ pending: READING }} />)
    expect(screen.getAllByText(READING)).toHaveLength(1)
    cleanup()

    render(<Kept start={cardsDraft([paymentCardRow()])} groupsRead={{ pending: READING }} />)
    expect(screen.queryByText(READING)).toBeNull()
  })

  it('have nothing to pick in a shop with no group: each card offers one made there — everyone meanwhile', () => {
    render(<Kept start={cardsDraft([paymentCardRow()])} groups={[]} />, { wrapper: providers().wrapper })

    expect(shownTo('۱').queryByRole('checkbox')).toBeNull()
    expect(shownTo('۱').getByRole('button', { name: 'گروه تازه' })).toBeTruthy()
    expect(shownTo('۱').getByText('همه؛ برای نشان دادن این کارت فقط به گروهی از مشتری‌ها، با «گروه تازه» یک گروه بسازید.')).toBeTruthy()
    expect(screen.queryByRole('link', { name: '«گروه‌ها»' })).toBeNull()
    expect(screen.queryByText(/کارت‌های بدون گروه فقط وقتی که آن‌ها پر یا خاموش باشند/)).toBeNull()
    expect(sent()[0]).not.toHaveProperty('group_ids')
  })

  it('offer «گروه تازه» on each card, first in its «نمایش به» — not while the groups are not read', () => {
    render(<Kept start={cardsDraft([paymentCardRow(), paymentCardRow({ id: 12, number: '5892101012345670' })])} groups={GROUPS} />)

    for (const place of ['۱', '۲']) {
      const control = shownTo(place).getByRole('button', { name: 'گروه تازه' })
      // Before the boxes.
      expect(control.compareDocumentPosition(shownTo(place).getAllByRole('checkbox')[0]!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    }
    cleanup()

    render(<Kept start={cardsDraft([paymentCardRow({ groups: [GROUPS[0]!] })])} groupsRead={{ failure: FAILED }} />)
    expect(shownTo('۱').queryByRole('button', { name: 'گروه تازه' })).toBeNull()
  })

  it('made for a card removed before the answer, is listed — the card not brought back, nothing ticked elsewhere', async () => {
    const family = groupRow({ id: 5, name: 'خانواده', sort: 2, counts: { users: 0 } })
    const { client, wrapper } = providers()
    client.setQueryData<CustomerGroupsResponse>(queryKeys.customerGroups, { groups: [groupRow({ id: 3, name: 'VIP' }), groupRow({ id: 4, name: 'همکاران', sort: 1 })] })
    const made = server().hold('POST', '/api/admin/customer-groups')
    render(<Kept start={cardsDraft([paymentCardRow(), paymentCardRow({ id: 12, number: '5892101012345670' })])} groups={GROUPS} />, { wrapper })

    fireEvent.click(shownTo('۲').getByRole('button', { name: 'گروه تازه' }))
    fireEvent.change(shownTo('۲').getByRole('textbox', { name: 'نام گروه تازه' }), { target: { value: 'خانواده' } })
    fireEvent.click(shownTo('۲').getByRole('button', { name: 'افزودن' }))
    await until(() => expect(made.waiting).toBe(1))
    // The card's ✕ is not held by the request (the dialog's is): the card goes, its row with it.
    fireEvent.click(screen.getByRole('button', { name: 'حذف کارت ۲' }))
    // Edited after: kept.
    fireEvent.change(screen.getByLabelText('نام صاحب کارت'), { target: { value: 'سارا احمدی' } })

    made.answer(json({ group: family } satisfies CustomerGroupResponse, 201))
    await until(() => expect(client.getQueryData<CustomerGroupsResponse>(queryKeys.customerGroups)?.groups.map((group) => group.id)).toEqual([3, 4, 5]))
    expect(screen.queryByRole('group', { name: 'کارت ۲ نمایش به' })).toBeNull()
    expect(sent()).toEqual([expect.objectContaining({ id: 11, holder: 'سارا احمدی' })])
    expect(sent()[0]).not.toHaveProperty('group_ids')
  })
})
