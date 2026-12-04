import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { UsersList } from '@/components/users/users-list'
import type { CustomerGroupResponse, CustomerGroupsResponse, LoyaltyTierRow, LoyaltyTiersResponse, UserRow, UsersResponse } from '@/lib/api-types'
import { UsersPage } from '@/pages/users'
import { AGENT_SHOP, signedIn, until } from '@/test/render'
import { botSettingsResponse, botSettingsRow, groupRow, userRow } from '@/test/rows'
import { json, server } from '@/test/server'

/*
 * The customers' list (components/users/users-list): each customer's number beside them — what «#12» in the search box
 * finds alone, as every list takes it —, «ارسال پیام» in a row's menu, one excused from the phone rule marked where
 * their number would be, the bot's admin role asked about first (an agent's shop handed over with the agent's access),
 * the bot's admins alone by the role's pill (where the website's settings send the owner to see who its admins are), a search or a filter that found nobody says what to change: the search, the filters, or both;
 * each customer's loyalty tier in a column — who is on none while «همکارها فقط با قیمت همکاری بخرند» is on behind its ⓘ —,
 * and a pill that narrows the list to a tier — in threshold order — or to those on none, kept in the address, a tier
 * deleted since said so (in a shop with no tier, neither column nor pill, unless the list is narrowed by one);
 * «گروه تازه» beside the group's pill — with no group yet too — opening the groups' form, the group made offered by the
 * pill at once, the list not narrowed by it; and a row's dialog goes with the list when its section goes out of sight.
 */

const META = { page: 1, per_page: 25, sort: 'joined', dir: 'desc' } as const

/** The list at `at`, the server answering `users`. */
function open(at: string, users = [userRow()]) {
  server()
    .on('GET', '/api/admin/users', json({ users, meta: { ...META, total: users.length, last_page: 1 } } satisfies UsersResponse))
    .on('GET', '/api/admin/customer-groups', json({ groups: [] } satisfies CustomerGroupsResponse))
    .on('GET', '/api/admin/loyalty/tiers', json({ tiers: [] } satisfies LoyaltyTiersResponse))
  render(<UsersList />, { wrapper: signedIn({ at }).wrapper })
}

describe('the customers’ list', () => {
  it('shows each customer’s number', async () => {
    open('/users')

    expect(await screen.findByText('#10')).toBeTruthy()
  })

  it('shows a website customer’s email where the handle would be, and offers no chat in Telegram they do not have', async () => {
    open('/users', [userRow({ id: 11, name: 'سارا', username: null, telegram_id: null, email: 'sara@example.com' })])

    expect((await screen.findByText('sara@example.com')).getAttribute('dir')).toBe('ltr')
    fireEvent.pointerDown(screen.getByRole('button', { name: /^عملیات / }), { button: 0, ctrlKey: false, pointerType: 'mouse' })
    expect(await screen.findByRole('menuitem', { name: 'کیف پول' })).toBeTruthy()
    expect(screen.queryByRole('menuitem', { name: 'گفتگو در تلگرام' })).toBeNull()
  })

  it('writes to a customer from the row’s menu — one without Telegram too, the message kept on their website', async () => {
    open('/users', [userRow({ id: 11, telegram_id: null, email: 'sara@example.com' })])
    server()
      .on('GET', '/api/admin/bot/settings', json(botSettingsResponse(botSettingsRow())))
      .on('POST', '/api/admin/users/11/message', json({ delivery: 'emailed' }))

    fireEvent.pointerDown(await screen.findByRole('button', { name: /^عملیات / }), { button: 0, ctrlKey: false, pointerType: 'mouse' })
    fireEvent.click(await screen.findByRole('menuitem', { name: 'ارسال پیام' }))
    const dialog = await screen.findByRole('dialog', { name: 'ارسال پیام' })
    fireEvent.change(within(dialog).getByLabelText('متن پیام'), { target: { value: 'سلام' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'ارسال پیام' }))

    await until(() => expect(server().sent('POST', '/api/admin/users/11/message')[0]?.body).toEqual({ text: 'سلام' }))
  })

  it('marks in the phone’s column a customer excused from the phone rule who sent none — never a bot admin, asked anyway never', async () => {
    open('/users', [userRow({ id: 11, phone: null, phone_exempt: true }), userRow({ id: 12, phone: null, phone_exempt: true, role: 'admin' }), userRow({ id: 13, phone_exempt: true })])

    expect(await screen.findByText('#11')).toBeTruthy()
    expect(screen.getAllByText('معاف').map((mark) => mark.closest('tr')?.textContent)).toEqual([expect.stringContaining('#11')])
  })
})

describe('the bot’s admin role', () => {
  it('hands an agent’s shop over whole with the agent’s access, asked first', async () => {
    server()
      .on('GET', '/api/admin/users', json({ users: [userRow()], meta: { ...META, total: 1, last_page: 1 } } satisfies UsersResponse))
      .on('GET', '/api/admin/customer-groups', json({ groups: [] } satisfies CustomerGroupsResponse))
      .on('GET', '/api/admin/loyalty/tiers', json({ tiers: [] } satisfies LoyaltyTiersResponse))
    render(<UsersList />, { wrapper: signedIn({ at: '/users', session: AGENT_SHOP }).wrapper })

    fireEvent.pointerDown(await screen.findByRole('button', { name: /^عملیات / }), { button: 0, ctrlKey: false, pointerType: 'mouse' })
    fireEvent.click(await screen.findByRole('menuitem', { name: 'مدیر ربات کردن' }))
    const asked = await screen.findByRole('dialog', { name: 'مدیر ربات کردن' })

    expect(within(asked).getByText(/کل مدیریت ربات به او سپرده می‌شود/)).toBeTruthy()
    expect(within(asked).getByText(/کل این فروشگاه را با دسترسی نماینده مدیریت می‌کند/)).toBeTruthy()
    expect(within(asked).queryByText(/دسترسی مالک/)).toBeNull()
  })
})

/** The role each read of the list asked for — null for none. */
const roles = () =>
  server()
    .sent('GET', '/api/admin/users')
    .map((request) => request.query.get('role'))

describe('the role’s pill', () => {
  it('narrows the list to the bot’s admins from the address the website’s settings link to', async () => {
    open('/users?role=admin', [userRow({ role: 'admin' })])

    await screen.findByText('#10')
    expect(roles()).toEqual(['admin'])
    expect(screen.getByRole('combobox', { name: 'نقش مدیران ربات' })).toBeTruthy()
  })

  it('reads a role it does not offer as no filter', async () => {
    open('/users?role=owner')

    await screen.findByText('#10')
    expect(roles()).toEqual([null])
    expect(screen.getByRole('combobox', { name: 'نقش همه' })).toBeTruthy()
  })
})

describe('the group’s pill', () => {
  it('stays over a list narrowed to a group deleted since — said so, not «همه» —, and lets it go', async () => {
    open('/users?group=7', [])

    const pill = await screen.findByRole('combobox', { name: 'گروه گروه حذف‌شده' })
    expect(server().sent('GET', '/api/admin/users')[0]?.query.get('group')).toBe('7')
    fireEvent.keyDown(pill, { key: 'Enter' })
    fireEvent.click(await screen.findByRole('option', { name: 'همه' }))

    await until(() => expect(server().sent('GET', '/api/admin/users').at(-1)?.query.get('group')).toBeNull())
    expect(screen.queryByRole('combobox', { name: /^گروه / })).toBeNull()
  })
})

describe('a list that found nobody', () => {
  it('asks for a shorter search when the search found nobody', async () => {
    open('/users', [])

    fireEvent.change(await screen.findByRole('searchbox', { name: 'جستجوی کاربر' }), { target: { value: 'کسی' } })

    expect(await screen.findByText('با این جستجو کسی نیست. عبارت را کوتاه‌تر کنید.')).toBeTruthy()
  })

  it('asks for the filters off when a filter alone found nobody — no search to shorten', async () => {
    open('/users?status=banned', [])

    expect(await screen.findByText('با این فیلتر کسی نیست.')).toBeTruthy()
    expect(screen.queryByText(/کوتاه‌تر/)).toBeNull()
  })

  it('asks for either when both narrow it', async () => {
    open('/users?status=banned&search=amir', [])

    await until(() => expect(screen.getByText('با این جستجو و فیلتر کسی نیست. عبارت را کوتاه‌تر کنید یا فیلترها را بردارید.')).toBeTruthy())
  })
})

describe('a group made from the list', () => {
  it('opens the groups’ form — with no group yet too —, and the group’s pill offers it at once, the list not narrowed by it', async () => {
    open('/users')
    await screen.findByText('#10')
    expect(screen.queryByRole('combobox', { name: /^گروه / })).toBeNull()
    const family = groupRow({ id: 5, name: 'خانواده', counts: { users: 0 } })
    server()
      .on('POST', '/api/admin/customer-groups', json({ group: family } satisfies CustomerGroupResponse, 201))
      .on('GET', '/api/admin/customer-groups', json({ groups: [family] } satisfies CustomerGroupsResponse))

    fireEvent.click(screen.getByRole('button', { name: 'گروه تازه' }))
    const dialog = (await screen.findByRole('dialog', { name: 'افزودن گروه' })) as HTMLDialogElement
    expect(within(dialog).getByRole('switch', { name: 'همکار' }).getAttribute('aria-checked')).toBe('false')
    fireEvent.change(within(dialog).getByLabelText('نام گروه'), { target: { value: 'خانواده' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'افزودن گروه' }))

    await until(() => expect(dialog.open).toBe(false))
    expect(server().sent('POST', '/api/admin/customer-groups')[0]?.body).toEqual({ name: 'خانواده', agent_pricing: false, with_referrals: false })
    const pill = await screen.findByRole('combobox', { name: 'گروه همه' })
    fireEvent.keyDown(pill, { key: 'Enter' })
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual(['همه', 'خانواده'])
    expect(
      server()
        .sent('GET', '/api/admin/users')
        .map((request) => request.query.get('group')),
    ).not.toContain('5')
  })
})

describe('a row’s dialog', () => {
  it('closes as a link in it leads to the page’s other section — never left open over it', async () => {
    server()
      .on('GET', '/api/admin/users', json({ users: [userRow()], meta: { ...META, total: 1, last_page: 1 } } satisfies UsersResponse))
      .on('GET', '/api/admin/customer-groups', json({ groups: [] } satisfies CustomerGroupsResponse))
      .on('GET', '/api/admin/loyalty/tiers', json({ tiers: [] } satisfies LoyaltyTiersResponse))
    render(<UsersPage />, { wrapper: signedIn({ at: '/users' }).wrapper })
    fireEvent.pointerDown(await screen.findByRole('button', { name: /^عملیات / }), { button: 0, ctrlKey: false, pointerType: 'mouse' })
    fireEvent.click(await screen.findByRole('menuitem', { name: 'گروه‌ها' }))
    const dialog = (await screen.findByRole('dialog', { name: /^گروه‌های / })) as HTMLDialogElement

    fireEvent.click(await within(dialog).findByRole('link', { name: '«گروه‌ها»' }))

    await until(() => expect(dialog.open).toBe(false))
    expect(screen.getByRole('region', { name: 'گروه‌ها' }).hidden).toBe(false)
  })
})

/** Loyalty tier `id` «name», from `min_spent` Toman. */
const tier = (id: number, name: string, min_spent: string): LoyaltyTierRow => ({ id, name, min_spent, discount_percent: 5, cashback_percent: 0, customers: 1 })

/** The shop's tiers, lowest threshold first, as the server lists them. */
const TIERS = [tier(1, 'برنزی', '0.00'), tier(2, 'طلایی', '2000000.00')]

/** The list at `at` in a shop with `tiers`, the server answering `users`. */
function openTiered(at: string, users: UserRow[] = [userRow()], tiers = TIERS) {
  server()
    .on('GET', '/api/admin/users', json({ users, meta: { ...META, total: users.length, last_page: 1 } } satisfies UsersResponse))
    .on('GET', '/api/admin/customer-groups', json({ groups: [] } satisfies CustomerGroupsResponse))
    .on('GET', '/api/admin/loyalty/tiers', json({ tiers } satisfies LoyaltyTiersResponse))
  render(<UsersList />, { wrapper: signedIn({ at }).wrapper })
}

/** The tier each read of the list asked for — null for none. */
const loyalties = () =>
  server()
    .sent('GET', '/api/admin/users')
    .map((request) => request.query.get('loyalty'))

describe('the loyalty tiers', () => {
  it('show each customer’s tier in a column of its own, the tier’s name — nothing for one on none', async () => {
    openTiered('/users', [userRow({ id: 11, loyalty: { id: 2, name: 'طلایی' } }), userRow({ id: 12 })])

    expect(await screen.findByRole('columnheader', { name: /^سطح وفاداری/ })).toBeTruthy()
    expect(screen.getByText('طلایی').closest('tr')?.textContent).toContain('#11')
    expect(screen.getByText('#12').closest('tr')?.textContent).not.toMatch(/طلایی|برنزی/)
  })

  it('say behind the column’s ⓘ who is on none while «همکارها فقط با قیمت همکاری بخرند» is on — the agents too in the main shop', async () => {
    openTiered('/users')

    fireEvent.click(await screen.findByRole('button', { name: 'درباره سطح وفاداری' }))
    expect(await screen.findByText('تا وقتی «همکارها فقط با قیمت همکاری بخرند» روشن است، نماینده‌ها و کاربرهای گروه‌های «همکار» سطحی ندارند.')).toBeTruthy()
  })

  it('have no column in a shop with no tier — nor while the list is not narrowed by one', async () => {
    openTiered('/users', [userRow()], [])

    await screen.findByText('#10')
    expect(screen.queryByRole('columnheader', { name: /^سطح وفاداری/ })).toBeNull()
  })

  it('keep the column of a list narrowed by a tier in a shop with none left', async () => {
    openTiered('/users?loyalty=none', [userRow()], [])

    await screen.findByText('#10')
    expect(screen.getByRole('columnheader', { name: /^سطح وفاداری/ })).toBeTruthy()
  })

  it('narrow the list to a tier — offered in threshold order — or to the customers on none', async () => {
    openTiered('/users')

    const pill = await screen.findByRole('combobox', { name: 'سطح وفاداری همه' })
    fireEvent.keyDown(pill, { key: 'Enter' })
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual(['همه', 'برنزی', 'طلایی', 'بدون سطح'])
    fireEvent.click(screen.getByRole('option', { name: 'بدون سطح' }))

    await until(() => expect(loyalties().at(-1)).toBe('none'))
    expect(screen.getByRole('combobox', { name: 'سطح وفاداری بدون سطح' })).toBeTruthy()
  })

  it.each([
    ['/users?loyalty=2', '2', 'طلایی'],
    ['/users?loyalty=none', 'none', 'بدون سطح'],
    ['/users?loyalty=gold', null, 'همه'],
    ['/users?loyalty=0', null, 'همه'],
  ])('take a tier or none from the address (%s) — anything else is no filter', async (at, sent, shown) => {
    openTiered(at)

    expect(await screen.findByRole('combobox', { name: `سطح وفاداری ${shown}` })).toBeTruthy()
    expect(loyalties()).toEqual([sent])
  })

  it('keep a tier deleted since over a list narrowed to it — said so, not «همه» —, and let it go', async () => {
    openTiered('/users?loyalty=7', [])

    const pill = await screen.findByRole('combobox', { name: 'سطح وفاداری سطح حذف‌شده' })
    expect(loyalties()).toEqual(['7'])
    expect(await screen.findByText('با این فیلتر کسی نیست.')).toBeTruthy()
    fireEvent.keyDown(pill, { key: 'Enter' })
    fireEvent.click(await screen.findByRole('option', { name: 'همه' }))

    await until(() => expect(loyalties().at(-1)).toBeNull())
  })

  it('offer no pill in a shop with no tier', async () => {
    openTiered('/users', [userRow()], [])

    await screen.findByText('#10')
    expect(screen.queryByRole('combobox', { name: /^سطح وفاداری/ })).toBeNull()
  })

  it('in a shop with no tier, keep the pill of a list narrowed to those on none', async () => {
    openTiered('/users?loyalty=none', [userRow()], [])

    expect(await screen.findByRole('combobox', { name: 'سطح وفاداری بدون سطح' })).toBeTruthy()
    expect(loyalties()).toEqual(['none'])
  })
})
