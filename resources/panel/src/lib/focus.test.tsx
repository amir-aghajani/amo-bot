import { act, render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { useFocusReturn } from '@/lib/focus'
import { resizeWindow } from '@/test/browser'

/*
 * Where the focus goes when a notice leaves the page with it (lib/focus useFocusReturn): back to what had it as the notice
 * came, else to the form's first field, else to the page's main column — and nowhere when the focus was not in it.
 */

function Notice() {
  return (
    <div ref={useFocusReturn()}>
      <button type="button">نگه داشتن</button>
    </div>
  )
}

/** A card in the main column: a form's switch and field, a notice over them, and its save. */
function Card({ notice, form = true, locked = false }: { notice: boolean; form?: boolean; locked?: boolean }) {
  const fields = (
    <>
      {notice && <Notice />}
      <input type="checkbox" aria-label="فعال" />
      <input aria-label="نام" disabled={locked} />
    </>
  )
  return <main tabIndex={-1}>{form ? <form>{fields}</form> : fields}</main>
}

const focused = () => document.activeElement
const press = () => act(() => screen.getByRole('button', { name: 'نگه داشتن' }).focus())

describe('a notice that goes with the focus in it', () => {
  it('gives it back to what had it as the notice came', async () => {
    const { rerender } = render(<Card notice={false} />)
    screen.getByLabelText('نام').focus()
    rerender(<Card notice />)
    press()
    await act(async () => rerender(<Card notice={false} />))

    expect(focused()).toBe(screen.getByLabelText('نام'))
  })

  it('gives it to the form’s first field when nothing had it, or what had it can take it no more', async () => {
    const { rerender } = render(<Card notice />)
    press()
    await act(async () => rerender(<Card notice={false} />))
    expect(focused()).toBe(screen.getByLabelText('فعال'))

    screen.getByLabelText('نام').focus()
    rerender(<Card notice />)
    press()
    await act(async () => rerender(<Card notice={false} locked />))
    expect(focused()).toBe(screen.getByLabelText('فعال'))
  })

  it('on a phone goes to no field typed into: its keyboard would cover the form', async () => {
    resizeWindow(375)
    const { rerender } = render(<Card notice={false} />)
    screen.getByLabelText('نام').focus()
    rerender(<Card notice />)
    press()
    await act(async () => rerender(<Card notice={false} />))

    expect(focused()).toBe(screen.getByLabelText('فعال'))
  })

  it('outside a form gives it to the main column', async () => {
    const { rerender } = render(<Card notice form={false} />)
    press()
    await act(async () => rerender(<Card notice={false} form={false} />))

    expect(focused()).toBe(screen.getByRole('main'))
  })
})

describe('a notice that goes without the focus', () => {
  it('leaves the focus where it is, on nothing too', async () => {
    const { rerender } = render(<Card notice />)
    await act(async () => rerender(<Card notice={false} />))
    expect(focused()).toBe(document.body)

    rerender(<Card notice />)
    screen.getByLabelText('نام').focus()
    await act(async () => rerender(<Card notice={false} />))
    expect(focused()).toBe(screen.getByLabelText('نام'))
  })
})
