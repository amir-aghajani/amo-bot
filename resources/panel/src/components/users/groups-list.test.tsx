import { fireEvent, render, screen, within } from '@testing-library/react'
import { toast } from 'sonner'
import { describe, expect, it, vi } from 'vitest'
import { GroupsList } from '@/components/users/groups-list'
import type { CustomerGroupRow, CustomerGroupSavedResponse, CustomerGroupsResponse, LoyaltyTiersResponse } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'
import { providers, until } from '@/test/render'
import { groupRow } from '@/test/rows'
import { json, noContent, refusal, server } from '@/test/server'

/*
 * The admin's groups of customers (components/users/groups-list, components/users/group-form): deleting one says who is
 * in it — the verb by the count, one customer «است», more «هستند» — and that nobody's account is touched. A «همکار»
 * group — its customers pay plans' agent prices, as the agents do — is marked so beside its name, what that means
 * behind a press of the mark; its form's switch says it, and its save sends it. So is a group its members' referrals
 * join («زیرمجموعه‌ها هم عضو شوند»): its form says who comes in — switched on for a group that has members, theirs on
 * the save too, counted; the save asks first (the bot's words, a «همکار» group's agent prices with them), only while it
 * would still switch it on, and says how many came as the server counted them (`brought`) —, and both switches are always
 * sent. A save or a delete reloads the loyalty tiers (a «همکار» group's members may be on none). Deleting one says what
 * becomes of a card shown to it among others; a delete the server refuses (a card shown to that group alone) says the
 * server's words in its dialog, and the group stays.
 */

const group = (id: number, name: string, users: number): CustomerGroupRow => groupRow({ id, name, sort: id, counts: { users } })

const AGENT_PRICES = 'مشتری‌های این گروه مثل نماینده‌ها قیمت نماینده پلن‌ها را می‌پردازند.'

/** The list over `groups`; its query client, to see what a save or a delete reloads. */
function showGroups(groups: CustomerGroupRow[]) {
  server().on('GET', '/api/admin/customer-groups', json({ groups } satisfies CustomerGroupsResponse))
  const { client, wrapper } = providers()
  render(<GroupsList />, { wrapper })
  return client
}

/** The delete of `name` asked: its dialog. */
async function deleting(name: string) {
  fireEvent.pointerDown(await screen.findByRole('button', { name: `عملیات ${name}` }), { button: 0, ctrlKey: false, pointerType: 'mouse' })
  fireEvent.click(await screen.findByRole('menuitem', { name: 'حذف' }))
  return within(await screen.findByRole('dialog', { name: 'حذف گروه' }))
}

describe('deleting a group', () => {
  it('says who is in it, the verb by the count', async () => {
    showGroups([group(1, 'VIP', 1), group(2, 'همکاران', 4)])

    expect((await deleting('VIP')).getByText('یک مشتری در این گروه است؛ فقط از گروه بیرون می‌آید و حسابش دست نمی‌خورد.')).toBeTruthy()
  })

  it('— more than one', async () => {
    showGroups([group(2, 'همکاران', 4)])

    expect((await deleting('همکاران')).getByText('۴ مشتری در این گروه هستند؛ فقط از گروه بیرون می‌آیند و حسابشان دست نمی‌خورد.')).toBeTruthy()
  })

  it('says a card shown to it among others is then shown to the others alone — and one shown to it alone keeps it', async () => {
    showGroups([group(1, 'VIP', 0)])

    expect(
      (await deleting('VIP')).getByText(
        'کارتی از روش‌های کارت به کارت که برای این گروه و گروه‌های دیگر است، بعد از حذف فقط به مشتری‌های آن گروه‌های دیگر نشان داده می‌شود؛ گروهی که تنها گروه یک کارت است حذف نمی‌شود.',
      ),
    ).toBeTruthy()
  })
})

describe('a «همکار» group', () => {
  it('is marked so beside its name — what it means behind a press —, and no other group is', async () => {
    showGroups([groupRow({ id: 1, name: 'همکاران', agent_pricing: true }), groupRow({ id: 2, name: 'VIP', sort: 2 })])

    const mark = await screen.findByRole('button', { name: 'همکار' })
    expect(screen.getAllByRole('button', { name: 'همکار' })).toHaveLength(1)
    expect(mark.closest('tr')?.textContent).toContain('همکاران')

    fireEvent.click(mark)
    expect(await screen.findByText(AGENT_PRICES)).toBeTruthy()
  })

  it('made: its switch, off to start with, says what it is — and the save sends it', async () => {
    showGroups([])
    server().on('POST', '/api/admin/customer-groups', json({ group: groupRow({ id: 5, name: 'همکاران', agent_pricing: true }) }))

    fireEvent.click((await screen.findAllByRole('button', { name: 'افزودن گروه' }))[0]!)
    const dialog = within(await screen.findByRole('dialog', { name: 'افزودن گروه' }))
    const toggle = dialog.getByRole('switch', { name: 'همکار' })
    expect(toggle.getAttribute('aria-checked')).toBe('false')
    expect(dialog.getByText(AGENT_PRICES)).toBeTruthy()
    fireEvent.change(dialog.getByLabelText('نام گروه'), { target: { value: 'همکاران' } })
    fireEvent.click(toggle)
    fireEvent.click(dialog.getByRole('button', { name: 'افزودن گروه' }))

    await until(() => expect(server().sent('POST', '/api/admin/customer-groups')).toHaveLength(1))
    expect(server().sent('POST', '/api/admin/customer-groups')[0]?.body).toEqual({ name: 'همکاران', agent_pricing: true, with_referrals: false })
    expect(await screen.findByRole('button', { name: 'همکار' })).toBeTruthy()
  })

  it('switched off from its form goes as it is, its name with it', async () => {
    showGroups([groupRow({ id: 1, name: 'همکاران', agent_pricing: true })])
    server().on('PUT', '/api/admin/customer-groups/1', json({ group: groupRow({ id: 1, name: 'همکاران' }), brought: 0 } satisfies CustomerGroupSavedResponse))

    fireEvent.click(await screen.findByRole('button', { name: 'همکاران' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «همکاران»' }))
    const toggle = dialog.getByRole('switch', { name: 'همکار' })
    expect(toggle.getAttribute('aria-checked')).toBe('true')
    fireEvent.click(toggle)
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(server().sent('PUT', '/api/admin/customer-groups/1')).toHaveLength(1))
    expect(server().sent('PUT', '/api/admin/customer-groups/1')[0]?.body).toEqual({ name: 'همکاران', agent_pricing: false, with_referrals: false })
    await until(() => expect(screen.queryByRole('button', { name: 'همکار' })).toBeNull())
  })
})

const REFERRALS =
  /^کسی که با لینک یا کد دعوت یکی از اعضا ثبت‌نام کند به این گروه هم می‌آید، و مشتری‌ای که در گروه می‌گذارید زیرمجموعه‌هایی را که از قبل دارد، و زیرمجموعه‌های آن‌ها را، با خودش می‌آورد\. بیرون آوردن کسی از گروه زیرمجموعه‌هایش را بیرون نمی‌آورد، و مدیران ربات و نماینده‌ها هیچ‌وقت این‌طور عضو گروه نمی‌شوند و کسی هم از راه آن‌ها نمی‌آید\./

/** What the form says once switching it on would bring the 3 members' referrals in. */
const PULLS_IN = 'روشن کردنش با ذخیره، زیرمجموعه‌های ۳ عضو فعلی را هم به گروه می‌آورد.'

/** The question the save asks first, in the form's actions' place. */
const ASKED = '«زیرمجموعه‌ها هم عضو شوند» روشن شود؟'

/** What it says, for «VIP» with its 3 members. */
const PULLED_IN =
  'زیرمجموعه‌های ۳ عضو فعلی «VIP»، و زیرمجموعه‌های آن‌ها تا آخر زنجیره، همین حالا عضو گروه می‌شوند؛ خاموش کردنش بعدا کسی را بیرون نمی‌آورد. مدیران ربات و نماینده‌ها این‌طور عضو نمی‌شوند.'

const AGENT_PRICED = 'این گروه «همکار» است؛ آن‌ها هم قیمت نماینده می‌پردازند.'

describe('a group its members’ referrals join', () => {
  it('is marked so beside its name — what it means behind a press —, and no other group is', async () => {
    showGroups([groupRow({ id: 1, name: 'دعوتی‌ها', with_referrals: true }), groupRow({ id: 2, name: 'VIP', sort: 2, agent_pricing: true })])

    const mark = await screen.findByRole('button', { name: 'با زیرمجموعه‌ها' })
    expect(screen.getAllByRole('button', { name: 'با زیرمجموعه‌ها' })).toHaveLength(1)
    expect(mark.closest('tr')?.textContent).toContain('دعوتی‌ها')

    fireEvent.click(mark)
    expect(await screen.findByText(REFERRALS)).toBeTruthy()
  })

  it('made: its switch, off to start with, says who comes in — and the save sends it, beside «همکار»', async () => {
    showGroups([])
    server().on('POST', '/api/admin/customer-groups', json({ group: groupRow({ id: 5, name: 'دعوتی‌ها', with_referrals: true }) }))

    fireEvent.click((await screen.findAllByRole('button', { name: 'افزودن گروه' }))[0]!)
    const dialog = within(await screen.findByRole('dialog', { name: 'افزودن گروه' }))
    const toggle = dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' })
    expect(toggle.getAttribute('aria-checked')).toBe('false')
    expect(dialog.getByText(REFERRALS)).toBeTruthy()
    // A new group has no members to bring referrals in with.
    expect(dialog.queryByText(new RegExp(PULLS_IN))).toBeNull()
    fireEvent.change(dialog.getByLabelText('نام گروه'), { target: { value: 'دعوتی‌ها' } })
    fireEvent.click(toggle)
    fireEvent.click(dialog.getByRole('button', { name: 'افزودن گروه' }))

    await until(() => expect(server().sent('POST', '/api/admin/customer-groups')).toHaveLength(1))
    expect(server().sent('POST', '/api/admin/customer-groups')[0]?.body).toEqual({ name: 'دعوتی‌ها', agent_pricing: false, with_referrals: true })
    expect(await screen.findByRole('button', { name: 'با زیرمجموعه‌ها' })).toBeTruthy()
  })

  it('switched on for a group that has members says theirs come in on the save, asks first — then sends it and says how many came', async () => {
    vi.spyOn(toast, 'success')
    showGroups([groupRow({ id: 1, name: 'VIP', counts: { users: 3 } })])
    // 4 brought by the switch, 2 more joined meanwhile from elsewhere: the server's count is what is said.
    server().on('PUT', '/api/admin/customer-groups/1', json({ group: groupRow({ id: 1, name: 'VIP', with_referrals: true, counts: { users: 9 } }), brought: 4 } satisfies CustomerGroupSavedResponse))

    fireEvent.click(await screen.findByRole('button', { name: 'VIP' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «VIP»' }))
    // Said only once the form would do it.
    expect(dialog.queryByText(new RegExp(PULLS_IN))).toBeNull()
    fireEvent.click(dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' }))
    expect(dialog.getByText(new RegExp(PULLS_IN))).toBeTruthy()
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))

    // Asked on the form itself, in its actions' place — no dialog over the group's.
    const asked = within(await dialog.findByRole('group', { name: ASKED }))
    expect(dialog.queryByRole('button', { name: 'ذخیره تغییرات' })).toBeNull()
    expect(asked.getByText(PULLED_IN)).toBeTruthy()
    expect(asked.queryByText(AGENT_PRICED)).toBeNull()
    expect(document.activeElement).toBe(asked.getByRole('button', { name: 'برگشت' }))
    expect(server().sent('PUT', '/api/admin/customer-groups/1')).toHaveLength(0)
    fireEvent.click(asked.getByRole('button', { name: 'روشن شود' }))

    await until(() => expect(server().sent('PUT', '/api/admin/customer-groups/1')).toHaveLength(1))
    expect(server().sent('PUT', '/api/admin/customer-groups/1')[0]?.body).toEqual({ name: 'VIP', agent_pricing: false, with_referrals: true })
    expect(await screen.findByText('۹')).toBeTruthy()
    expect(toast.success).toHaveBeenCalledWith('گروه ذخیره شد', { description: '۴ زیرمجموعه هم به گروه آمدند.' })
  })

  it('says one referral in the singular', async () => {
    vi.spyOn(toast, 'success')
    showGroups([groupRow({ id: 1, name: 'VIP', counts: { users: 3 } })])
    server().on('PUT', '/api/admin/customer-groups/1', json({ group: groupRow({ id: 1, name: 'VIP', with_referrals: true, counts: { users: 4 } }), brought: 1 } satisfies CustomerGroupSavedResponse))

    fireEvent.click(await screen.findByRole('button', { name: 'VIP' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «VIP»' }))
    fireEvent.click(dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' }))
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))
    fireEvent.click(within(await dialog.findByRole('group', { name: ASKED })).getByRole('button', { name: 'روشن شود' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('گروه ذخیره شد', { description: 'یک زیرمجموعه هم به گروه آمد.' }))
  })

  it('refused from the question, says why with the focus on the submit beside it', async () => {
    showGroups([groupRow({ id: 1, name: 'VIP', counts: { users: 3 } })])
    server().on('PUT', '/api/admin/customer-groups/1', refusal(422, 'این نام را گروه دیگری دارد.', { name: ['این نام را گروه دیگری دارد.'] }))

    fireEvent.click(await screen.findByRole('button', { name: 'VIP' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «VIP»' }))
    fireEvent.click(dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' }))
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))
    fireEvent.click(within(await dialog.findByRole('group', { name: ASKED })).getByRole('button', { name: 'روشن شود' }))

    const submit = await dialog.findByRole('button', { name: 'ذخیره تغییرات' })
    await until(() => expect(document.activeElement).toBe(submit))
    expect(dialog.getAllByText('این نام را گروه دیگری دارد.').length).toBeGreaterThan(0)
  })

  it('switched back off while asked takes the question away — nothing sent —, and on again asks only with the next save', async () => {
    showGroups([groupRow({ id: 1, name: 'VIP', counts: { users: 3 } })])

    fireEvent.click(await screen.findByRole('button', { name: 'VIP' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «VIP»' }))
    const toggle = dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' })
    fireEvent.click(toggle)
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))
    await dialog.findByRole('group', { name: ASKED })

    fireEvent.click(toggle)
    await until(() => expect(dialog.queryByRole('group', { name: ASKED })).toBeNull())
    expect(dialog.queryByRole('button', { name: 'روشن شود' })).toBeNull()
    expect(dialog.getByRole('button', { name: 'ذخیره تغییرات' })).toBeTruthy()

    fireEvent.click(toggle)
    expect(toggle.getAttribute('aria-checked')).toBe('true')
    expect(dialog.queryByRole('group', { name: ASKED })).toBeNull()
    expect(dialog.getByRole('button', { name: 'ذخیره تغییرات' })).toBeTruthy()
    expect(server().sent('PUT', '/api/admin/customer-groups/1')).toHaveLength(0)
  })

  it('switched on, says nothing of referrals when the server brought nobody — whoever joined meanwhile from elsewhere', async () => {
    vi.spyOn(toast, 'success')
    showGroups([groupRow({ id: 1, name: 'VIP', counts: { users: 3 } })])
    server().on('PUT', '/api/admin/customer-groups/1', json({ group: groupRow({ id: 1, name: 'VIP', with_referrals: true, counts: { users: 5 } }), brought: 0 } satisfies CustomerGroupSavedResponse))

    fireEvent.click(await screen.findByRole('button', { name: 'VIP' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «VIP»' }))
    fireEvent.click(dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' }))
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))
    fireEvent.click(within(await dialog.findByRole('group', { name: ASKED })).getByRole('button', { name: 'روشن شود' }))

    await until(() => expect(toast.success).toHaveBeenCalled())
    expect(toast.success).toHaveBeenCalledWith('گروه ذخیره شد')
  })

  it('asked about for a «همکار» group says those who come pay agent prices; gone back from, nothing is sent and the form stays as typed', async () => {
    showGroups([groupRow({ id: 1, name: 'VIP', agent_pricing: true, counts: { users: 3 } })])

    fireEvent.click(await screen.findByRole('button', { name: 'VIP' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «VIP»' }))
    fireEvent.click(dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' }))
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))

    const asked = within(await dialog.findByRole('group', { name: ASKED }))
    expect(asked.getByText(AGENT_PRICED)).toBeTruthy()
    fireEvent.click(asked.getByRole('button', { name: 'برگشت' }))

    await until(() => expect(dialog.queryByRole('group', { name: ASKED })).toBeNull())
    expect(screen.getByRole('dialog', { name: 'ویرایش «VIP»' })).toBeTruthy()
    expect(dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' }).getAttribute('aria-checked')).toBe('true')
    expect(document.activeElement).toBe(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))
    expect(screen.queryByRole('dialog', { name: 'تغییرات ذخیره نشده‌اند' })).toBeNull()
    expect(server().sent('PUT', '/api/admin/customer-groups/1')).toHaveLength(0)
  })

  it('switched on for a group with no members is saved at once — nobody to bring in, nothing to ask', async () => {
    showGroups([groupRow({ id: 1, name: 'VIP', counts: { users: 0 } })])
    server().on('PUT', '/api/admin/customer-groups/1', json({ group: groupRow({ id: 1, name: 'VIP', with_referrals: true, counts: { users: 0 } }), brought: 0 } satisfies CustomerGroupSavedResponse))

    fireEvent.click(await screen.findByRole('button', { name: 'VIP' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «VIP»' }))
    fireEvent.click(dialog.getByRole('switch', { name: 'زیرمجموعه‌ها هم عضو شوند' }))
    expect(dialog.queryByText(new RegExp(PULLS_IN))).toBeNull()
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(server().sent('PUT', '/api/admin/customer-groups/1')).toHaveLength(1))
    expect(screen.queryByRole('group', { name: ASKED })).toBeNull()
  })
})

describe('a delete the server refuses', () => {
  it('says the server’s words in its dialog, and the group stays', async () => {
    // CustomerGroups::CARD_ALONE, the masked card set left to right.
    const refused =
      'یک کارت فقط به این گروه نشان داده می‌شود و اگر گروه حذف شود به همه نشان داده می‌شود؛ اول گروه دیگری به آن بدهید یا آن را برای همه بگذارید: «\u200E6037 •••• •••• 1119 · امیر رضایی\u200F»'
    showGroups([group(1, 'VIP', 2)])
    server().on('DELETE', '/api/admin/customer-groups/1', refusal(422, refused, { cards: [refused] }))

    const dialog = await deleting('VIP')
    fireEvent.click(dialog.getByRole('button', { name: 'حذف' }))

    expect(await dialog.findByText(refused)).toBeTruthy()
    expect(screen.getByRole('button', { name: 'VIP' })).toBeTruthy()
  })
})

describe('the loyalty tiers', () => {
  const TIERS: LoyaltyTiersResponse = { tiers: [] }

  it('are reloaded by a group’s save — a «همکار» group’s members may be on none', async () => {
    const client = showGroups([groupRow({ id: 1, name: 'VIP' })])
    client.setQueryData(queryKeys.loyaltyTiers, TIERS)
    server().on('PUT', '/api/admin/customer-groups/1', json({ group: groupRow({ id: 1, name: 'VIP', agent_pricing: true }), brought: 0 } satisfies CustomerGroupSavedResponse))

    fireEvent.click(await screen.findByRole('button', { name: 'VIP' }))
    const dialog = within(await screen.findByRole('dialog', { name: 'ویرایش «VIP»' }))
    fireEvent.click(dialog.getByRole('switch', { name: 'همکار' }))
    fireEvent.click(dialog.getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(client.getQueryState(queryKeys.loyaltyTiers)?.isInvalidated).toBe(true))
  })

  it('— and by its delete', async () => {
    const client = showGroups([group(1, 'VIP', 2)])
    client.setQueryData(queryKeys.loyaltyTiers, TIERS)
    server().on('DELETE', '/api/admin/customer-groups/1', noContent)

    const dialog = await deleting('VIP')
    fireEvent.click(dialog.getByRole('button', { name: 'حذف' }))

    await until(() => expect(client.getQueryState(queryKeys.loyaltyTiers)?.isInvalidated).toBe(true))
  })
})
