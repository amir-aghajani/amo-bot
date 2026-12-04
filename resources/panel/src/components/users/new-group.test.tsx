import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { NewGroup } from '@/components/users/new-group'
import type { CustomerGroupResponse, CustomerGroupRow, CustomerGroupsResponse } from '@/lib/api-types'
import { customerGroupsQuery } from '@/lib/queries'
import { providers, until } from '@/test/render'
import { groupRow } from '@/test/rows'
import { json, refusal, server } from '@/test/server'

/*
 * «گروه تازه» (components/users/new-group), in every customer-group picker: a row to name a group, its switches said to
 * start off; Enter or «افزودن» adds it — never the form around it —, the group in the cached list at once, before the
 * list is read again, and handed to the picker, a hidden status line saying so — gone meanwhile, the row hands it to
 * nobody —; the server's refusal under the name, the row kept; «انصراف», or Escape anywhere in the row, gives up — never
 * the dialog around it. Closed, the focus is back on the control. A name typed and not added holds the form's own save,
 * saying so in the row — not while the row is out of sight —; a refusal coming after says the server's words instead.
 */

const VIP = groupRow()
const COLLEAGUES = groupRow({ id: 5, name: 'همکاران', sort: 2, counts: { users: 0 } })

/** What a save of the form around the row says while a name waits in it. */
const WAITS = 'گروه «همکاران» هنوز اضافه نشده؛ «افزودن» یا «انصراف» را بزنید.'

/**
 * A picker of the shop's groups (listed as read) with the control first, inside a form saved by «ذخیره» (`onSubmit`),
 * the control taken away by «حذف»; the shop holds VIP.
 */
function show(onCreated: (group: CustomerGroupRow) => void = vi.fn(), onSubmit: () => void = vi.fn()) {
  server().on('GET', '/api/admin/customer-groups', json({ groups: [VIP] } satisfies CustomerGroupsResponse))

  function Picker() {
    const { data } = useQuery(customerGroupsQuery)
    const [shown, setShown] = useState(true)
    return (
      <form
        onSubmit={(event) => {
          event.preventDefault()
          onSubmit()
        }}
      >
        {/* What a tab not shown would hide. */}
        <div data-part="tab">{shown && <NewGroup onCreated={onCreated} />}</div>
        <ul aria-label="گروه‌ها">
          {data?.groups.map((group) => (
            <li key={group.id}>{group.name}</li>
          ))}
        </ul>
        <button type="button" onClick={() => setShown(false)}>
          حذف
        </button>
        <button type="submit">ذخیره</button>
      </form>
    )
  }

  render(<Picker />, { wrapper: providers().wrapper })
}

const control = () => screen.getByRole('button', { name: 'گروه تازه' })
const name = () => screen.getByRole<HTMLInputElement>('textbox', { name: 'نام گروه تازه' })
const listed = () =>
  within(screen.getByRole('list', { name: 'گروه‌ها' }))
    .queryAllByRole('listitem')
    .map((item) => item.textContent)

describe('a new group made in a picker', () => {
  it('opens a row to name it, the focus in the name — its switches said to start off', async () => {
    show()
    await until(() => expect(listed()).toEqual(['VIP']))

    fireEvent.click(control())

    expect(document.activeElement).toBe(name())
    expect(screen.getByRole('group', { name: 'نام گروه تازه' })).toBeTruthy()
    expect(screen.getByText(/^گروه تازه «همکار» نیست و «زیرمجموعه‌ها هم عضو شوند» هم برایش خاموش است/)).toBeTruthy()
    expect(name().getAttribute('aria-describedby')).toBe(screen.getByText(/^گروه تازه «همکار» نیست/).id)
  })

  it('is added on Enter — not the form around it —, in the list at once, before the list is read again', async () => {
    const onCreated = vi.fn()
    const onSubmit = vi.fn()
    show(onCreated, onSubmit)
    await until(() => expect(listed()).toEqual(['VIP']))
    server().on('POST', '/api/admin/customer-groups', json({ group: COLLEAGUES } satisfies CustomerGroupResponse, 201))
    const reread = server().hold('GET', '/api/admin/customer-groups')

    fireEvent.click(control())
    fireEvent.change(name(), { target: { value: 'همکاران' } })
    expect(fireEvent.keyDown(name(), { key: 'Enter' })).toBe(false)

    await until(() => expect(onCreated).toHaveBeenCalledWith(COLLEAGUES))
    expect(
      server()
        .sent('POST', '/api/admin/customer-groups')
        .map((request) => request.body),
    ).toEqual([{ name: 'همکاران' }])
    // The list is read again, but the group is listed while that read is still out.
    expect(reread.waiting).toBe(1)
    expect(listed()).toEqual(['VIP', 'همکاران'])
    // No toast (it would cover a phone sheet's save): a hidden status line says it.
    expect(screen.getByText('گروه «همکاران» اضافه شد').getAttribute('aria-live')).toBe('polite')
    expect(screen.queryByRole('textbox', { name: 'نام گروه تازه' })).toBeNull()
    expect(document.activeElement).toBe(control())

    reread.answer(json({ groups: [VIP, COLLEAGUES] } satisfies CustomerGroupsResponse))
    await until(() => expect(reread.waiting).toBe(0))
    expect(listed()).toEqual(['VIP', 'همکاران'])
    expect(onSubmit).not.toHaveBeenCalled()
  })

  it('taken away before its answer (its card removed), is listed all the same — but handed to nobody', async () => {
    const onCreated = vi.fn()
    show(onCreated)
    await until(() => expect(listed()).toEqual(['VIP']))
    const made = server().hold('POST', '/api/admin/customer-groups')
    server().on('GET', '/api/admin/customer-groups', json({ groups: [VIP, COLLEAGUES] } satisfies CustomerGroupsResponse))

    fireEvent.click(control())
    fireEvent.change(name(), { target: { value: 'همکاران' } })
    fireEvent.click(screen.getByRole('button', { name: 'افزودن' }))
    await until(() => expect(made.waiting).toBe(1))
    fireEvent.click(screen.getByRole('button', { name: 'حذف' }))
    expect(screen.queryByRole('group', { name: 'نام گروه تازه' })).toBeNull()

    made.answer(json({ group: COLLEAGUES } satisfies CustomerGroupResponse, 201))
    await until(() => expect(listed()).toEqual(['VIP', 'همکاران']))
    expect(onCreated).not.toHaveBeenCalled()
  })

  it('refused, says the server’s words under the name — the row kept, the focus back in it', async () => {
    const onCreated = vi.fn()
    show(onCreated)
    await until(() => expect(listed()).toEqual(['VIP']))
    server().on('POST', '/api/admin/customer-groups', refusal(422, 'اطلاعات واردشده درست نیست.', { name: ['گروهی با این نام وجود دارد.'] }))

    fireEvent.click(control())
    fireEvent.change(name(), { target: { value: 'VIP' } })
    fireEvent.click(screen.getByRole('button', { name: 'افزودن' }))

    const said = await screen.findByText('گروهی با این نام وجود دارد.')
    expect(name().getAttribute('aria-invalid')).toBe('true')
    expect(name().getAttribute('aria-describedby')?.split(' ')).toContain(said.id)
    expect(document.activeElement).toBe(name())
    expect(onCreated).not.toHaveBeenCalled()
    expect(listed()).toEqual(['VIP'])

    // Typed again: the refusal goes.
    fireEvent.change(name(), { target: { value: 'VIP ۲' } })
    expect(screen.queryByText('گروهی با این نام وجود دارد.')).toBeNull()
  })

  it('is given up on «انصراف» or Escape — not the dialog around it —, the focus back on the control, nothing sent', async () => {
    show()
    await until(() => expect(listed()).toEqual(['VIP']))

    fireEvent.click(control())
    fireEvent.change(name(), { target: { value: 'همکاران' } })
    fireEvent.click(screen.getByRole('button', { name: 'انصراف' }))
    expect(screen.queryByRole('textbox', { name: 'نام گروه تازه' })).toBeNull()
    expect(document.activeElement).toBe(control())

    // Opened again, the name starts blank.
    fireEvent.click(control())
    expect(name().value).toBe('')
    expect(fireEvent.keyDown(name(), { key: 'Escape' })).toBe(false)
    expect(screen.queryByRole('textbox', { name: 'نام گروه تازه' })).toBeNull()
    expect(document.activeElement).toBe(control())

    expect(server().sent('POST', '/api/admin/customer-groups')).toEqual([])
  })

  it('is given up on Escape on its buttons too — the key taken, never the dialog’s', async () => {
    show()
    await until(() => expect(listed()).toEqual(['VIP']))

    for (const button of ['افزودن', 'انصراف']) {
      fireEvent.click(control())
      fireEvent.change(name(), { target: { value: 'همکاران' } })
      const pressed = screen.getByRole('button', { name: button })
      pressed.focus()
      // Taken (its default prevented): the browser's dialog gets no cancel from it.
      expect(fireEvent.keyDown(pressed, { key: 'Escape' })).toBe(false)
      expect(screen.queryByRole('group', { name: 'نام گروه تازه' })).toBeNull()
      expect(document.activeElement).toBe(control())
    }

    expect(server().sent('POST', '/api/admin/customer-groups')).toEqual([])
  })

  it('holds the form’s own save while a name is typed and not added — the focus back in the name, saying why', async () => {
    const onSubmit = vi.fn()
    show(vi.fn(), onSubmit)
    await until(() => expect(listed()).toEqual(['VIP']))
    const save = () => screen.getByRole('button', { name: 'ذخیره' })

    // Opened but blank: nothing waits.
    fireEvent.click(control())
    fireEvent.click(save())
    expect(onSubmit).toHaveBeenCalledTimes(1)

    fireEvent.change(name(), { target: { value: 'همکاران' } })
    save().focus()
    fireEvent.click(save())
    expect(onSubmit).toHaveBeenCalledTimes(1)
    expect(document.activeElement).toBe(name())
    const said = screen.getByText(WAITS)
    expect(name().getAttribute('aria-invalid')).toBe('true')
    expect(name().getAttribute('aria-describedby')?.split(' ')).toContain(said.id)
    // Nor does the browser submit it on its own.
    expect(fireEvent.submit(name().form!)).toBe(false)
    expect(onSubmit).toHaveBeenCalledTimes(1)

    // Typed on: the word goes.
    fireEvent.change(name(), { target: { value: 'همکاران ۲' } })
    expect(screen.queryByText(/هنوز اضافه نشده/)).toBeNull()
    expect(name().getAttribute('aria-invalid')).toBe('false')

    // Out of sight (a tab not shown), it could say nothing: the form saves as it would.
    const tab = document.querySelector<HTMLElement>('[data-part="tab"]')!
    tab.hidden = true
    fireEvent.click(save())
    expect(onSubmit).toHaveBeenCalledTimes(2)
    tab.hidden = false

    // Given up: the form saves.
    fireEvent.click(screen.getByRole('button', { name: 'انصراف' }))
    fireEvent.click(save())
    expect(onSubmit).toHaveBeenCalledTimes(3)
    expect(server().sent('POST', '/api/admin/customer-groups')).toEqual([])
  })

  it('refused after the form’s save was held meanwhile, says the server’s words — not the wait', async () => {
    const onSubmit = vi.fn()
    show(vi.fn(), onSubmit)
    await until(() => expect(listed()).toEqual(['VIP']))
    const made = server().hold('POST', '/api/admin/customer-groups')

    fireEvent.click(control())
    fireEvent.change(name(), { target: { value: 'همکاران' } })
    fireEvent.click(screen.getByRole('button', { name: 'افزودن' }))
    await until(() => expect(made.waiting).toBe(1))
    fireEvent.click(screen.getByRole('button', { name: 'ذخیره' }))
    expect(screen.getByText(WAITS)).toBeTruthy()
    expect(onSubmit).not.toHaveBeenCalled()

    made.answer(refusal(422, 'اطلاعات واردشده درست نیست.', { name: ['گروهی با این نام وجود دارد.'] }))
    expect(await screen.findByText('گروهی با این نام وجود دارد.')).toBeTruthy()
    expect(screen.queryByText(WAITS)).toBeNull()
  })
})
