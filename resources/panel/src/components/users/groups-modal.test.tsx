import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { GroupsModal } from '@/components/users/groups-modal'
import type { CustomerGroupResponse, CustomerGroupRow, CustomerGroupsResponse, UserResponse } from '@/lib/api-types'
import { providers, until } from '@/test/render'
import { groupRow, userRow } from '@/test/rows'
import { json, server } from '@/test/server'

/*
 * The groups a customer is in (components/users/groups-modal): with no group yet, the dialog says so and leads to where
 * one is made — the users page's «گروه‌ها» —, its save held while there is nothing to choose. The groups are a set: one
 * ticked off and on again is no change, wherever it came back in the list. A group its members' referrals join is marked
 * so, as in the groups' list. A group is made there and then too («گروه تازه»), ticked for the customer at once — with
 * no group yet, the first.
 */

const VIP = groupRow()
const COLLEAGUES = groupRow({ id: 3, name: 'همکاران', sort: 2, counts: { users: 1 } })

/** The dialog over the customer — in VIP and «همکاران» —, the shop's groups as `groups`. */
function show(groups: CustomerGroupRow[]) {
  server().on('GET', '/api/admin/customer-groups', json({ groups } satisfies CustomerGroupsResponse))
  render(<GroupsModal user={userRow({ groups: [VIP, COLLEAGUES].map(({ id, name }) => ({ id, name })) })} invalidates={[]} onClose={vi.fn()} onSaved={vi.fn()} />, { wrapper: providers().wrapper })
}

const save = () => screen.getByRole('button', { name: 'ذخیره گروه‌ها' }) as HTMLButtonElement

/** The group «گروه تازه» makes: «خانواده», last in the shop's order. */
const FAMILY = groupRow({ id: 5, name: 'خانواده', sort: 3, counts: { users: 0 } })

/** «خانواده» made from the dialog, the server then listing `groups`. */
function make(groups: CustomerGroupRow[]) {
  server()
    .on('POST', '/api/admin/customer-groups', json({ group: FAMILY } satisfies CustomerGroupResponse, 201))
    .on('GET', '/api/admin/customer-groups', json({ groups } satisfies CustomerGroupsResponse))
  fireEvent.click(screen.getByRole('button', { name: 'گروه تازه' }))
  fireEvent.change(screen.getByRole('textbox', { name: 'نام گروه تازه' }), { target: { value: 'خانواده' } })
  fireEvent.keyDown(screen.getByRole('textbox', { name: 'نام گروه تازه' }), { key: 'Enter' })
}

describe('a customer’s groups', () => {
  it('with no group yet says so, leads to where one is made, and holds the save — there is nothing to choose', async () => {
    show([])

    const link = await screen.findByRole('link', { name: '«گروه‌ها»' })
    expect(link.getAttribute('href')).toBe('/users/groups')
    expect(save().disabled).toBe(true)
  })

  it('with groups to choose from lets the save go — once a group changes', async () => {
    show([VIP, COLLEAGUES])

    fireEvent.click(await screen.findByRole('checkbox', { name: 'VIP' }))
    expect(save().disabled).toBe(false)
    expect(save().getAttribute('aria-disabled')).toBeNull()
    expect(screen.queryByRole('link', { name: '«گروه‌ها»' })).toBeNull()
  })

  it('has nothing to save once a group is ticked off and on again, wherever it came back in the list', async () => {
    show([VIP, COLLEAGUES])

    fireEvent.click(await screen.findByRole('checkbox', { name: 'VIP' }))
    fireEvent.click(screen.getByRole('checkbox', { name: 'VIP' }))

    expect(save().getAttribute('aria-disabled')).toBe('true')
    expect(screen.getByRole('button', { name: 'بازگردانی تغییرات' }).getAttribute('aria-disabled')).toBe('true')
  })

  it('marks a group its members’ referrals join — who comes in behind a press, the group’s box left as it was', async () => {
    show([VIP, groupRow({ ...COLLEAGUES, with_referrals: true })])

    const mark = await screen.findByRole('button', { name: 'با زیرمجموعه‌ها' })
    expect(screen.getAllByRole('button', { name: 'با زیرمجموعه‌ها' })).toHaveLength(1)
    expect(mark.closest('li')?.textContent).toContain('همکاران')

    const box = screen.getByRole('checkbox', { name: 'همکاران' })
    expect(box.getAttribute('aria-checked')).toBe('true')
    fireEvent.click(mark)
    expect(await screen.findByText(/^کسی که با لینک یا کد دعوت یکی از اعضا ثبت‌نام کند به این گروه هم می‌آید/)).toBeTruthy()
    expect(box.getAttribute('aria-checked')).toBe('true')
    expect(save().getAttribute('aria-disabled')).toBe('true')
  })

  it('makes a group there and then, ticked for the customer at once — the save sends it with their others', async () => {
    show([VIP, COLLEAGUES])
    await screen.findByRole('checkbox', { name: 'VIP' })
    server().on('PUT', '/api/admin/users/10/groups', json({ user: userRow({ groups: [VIP, COLLEAGUES, FAMILY].map(({ id, name }) => ({ id, name })) }) } satisfies UserResponse))

    make([VIP, COLLEAGUES, FAMILY])

    const box = await screen.findByRole('checkbox', { name: 'خانواده' })
    expect(box.getAttribute('aria-checked')).toBe('true')
    expect(screen.getAllByRole('checkbox').map((item) => item.getAttribute('aria-label'))).toEqual(['VIP', 'همکاران', 'خانواده'])
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'گروه تازه' }))
    fireEvent.click(save())

    await until(() => expect(server().sent('PUT', '/api/admin/users/10/groups')).toHaveLength(1))
    expect(server().sent('PUT', '/api/admin/users/10/groups')[0]?.body).toEqual({ group_ids: [1, 3, 5] })
  })

  it('with no group yet makes the first there and then — ticked, the save let go', async () => {
    show([])
    await screen.findByRole('link', { name: '«گروه‌ها»' })

    make([FAMILY])

    expect((await screen.findByRole('checkbox', { name: 'خانواده' })).getAttribute('aria-checked')).toBe('true')
    expect(save().disabled).toBe(false)
    expect(save().getAttribute('aria-disabled')).toBeNull()
    expect(screen.queryByRole('link', { name: '«گروه‌ها»' })).toBeNull()
  })
})
