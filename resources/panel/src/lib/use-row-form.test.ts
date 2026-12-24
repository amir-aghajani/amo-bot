import { act, renderHook } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { ApiError } from '@/lib/api'
import { queryKeys } from '@/lib/query-keys'
import { useRowForm } from '@/lib/use-row-form'
import { providers } from '@/test/render'

/**
 * A row's edit form (lib/use-row-form): its save says which copy it was made on, and one the server refuses because
 * someone else saved the row since reads the list again, for the form to offer the new copy.
 */

const SALE = { name: 'Nowruz', updated_at: '2026-12-01T09:00:00+00:00' }
const CHANGED = new ApiError(422, 'Changed since.', { updated_at: ['Changed since.'] })

function renderSale(sale: { name: string; updated_at: string | null } | null) {
  const { wrapper, client } = providers()
  const read = vi.spyOn(client, 'invalidateQueries')
  const form = renderHook((row: typeof sale) => useRowForm(row, { name: row?.name ?? '' }, { list: queryKeys.sales }), { wrapper, initialProps: sale })
  return { ...form, read }
}

describe('a row’s edit form', () => {
  it('sends with an edit when the row was last saved — none ever, null too —, and nothing for a new row', () => {
    expect(renderSale(SALE).result.current.opened).toEqual({ updated_at: SALE.updated_at })
    expect(renderSale({ ...SALE, updated_at: null }).result.current.opened).toEqual({ updated_at: null })
    expect(renderSale(null).result.current.opened).toEqual({})
  })

  it('refused for someone else’s save, reads the list again; the draft stays and the new copy is offered in place of the refusal', async () => {
    const { result, rerender, read } = renderSale(SALE)
    act(() => result.current.set('name', 'Yalda'))
    await act(() => result.current.submit(() => Promise.reject(CHANGED)))
    expect(result.current.formError).toBe('Changed since.')
    expect(read).toHaveBeenCalledWith({ queryKey: queryKeys.sales })

    const theirs = { name: 'Black Friday', updated_at: '2026-12-01T09:05:00+00:00' }
    rerender(theirs)
    expect([result.current.values.name, result.current.elsewhere, result.current.formError]).toEqual(['Yalda', true, null])
    expect(result.current.opened).toEqual({ updated_at: theirs.updated_at })

    act(() => result.current.revert())
    expect([result.current.values.name, result.current.elsewhere]).toEqual(['Black Friday', false])
  })

  it('refused for a change that is none of its fields, takes the row’s new time without a word: the next save goes', async () => {
    const { result, rerender } = renderSale(SALE)
    act(() => result.current.set('name', 'Yalda'))
    await act(() => result.current.submit(() => Promise.reject(CHANGED)))
    expect(result.current.formError).toBe('Changed since.')

    const moved = { ...SALE, updated_at: '2026-12-01T09:05:00+00:00' }
    rerender(moved)
    expect([result.current.values.name, result.current.elsewhere, result.current.formError]).toEqual(['Yalda', false, null])
    expect(result.current.opened).toEqual({ updated_at: moved.updated_at })
  })

  it('refused once more — the row saved again since —, says so until that copy is read, a notice on screen or not', async () => {
    const { result, rerender } = renderSale(SALE)
    act(() => result.current.set('name', 'Yalda'))
    rerender({ name: 'Black Friday', updated_at: '2026-12-01T09:05:00+00:00' })
    await act(() => result.current.submit(() => Promise.reject(CHANGED)))
    expect([result.current.elsewhere, result.current.formError]).toEqual([true, 'Changed since.'])

    rerender({ name: 'Black Friday', updated_at: '2026-12-01T09:06:00+00:00' })
    expect([result.current.elsewhere, result.current.formError]).toEqual([true, null])
  })

  it('refused after the live view had brought the newer copy already, says nothing of it', async () => {
    const { result, rerender } = renderSale(SALE)
    act(() => result.current.set('name', 'Yalda'))
    let refuse: (error: ApiError) => void = () => undefined
    const answer = new Promise<never>((_, reject) => {
      refuse = reject
    })
    let saving: Promise<unknown> = Promise.resolve()
    act(() => {
      saving = result.current.submit(() => answer)
    })
    rerender({ ...SALE, updated_at: '2026-12-01T09:05:00+00:00' })
    await act(async () => {
      refuse(CHANGED)
      await saving
    })
    expect([result.current.values.name, result.current.formError]).toEqual(['Yalda', null])
  })

  it('is of the row as it is now while nothing is typed, or when a change since is none of its fields', () => {
    const { result, rerender } = renderSale(SALE)
    rerender({ name: 'Black Friday', updated_at: '2026-12-01T09:05:00+00:00' })
    expect([result.current.values.name, result.current.elsewhere]).toEqual(['Black Friday', false])

    act(() => result.current.set('name', 'Yalda'))
    rerender({ name: 'Black Friday', updated_at: '2026-12-01T09:06:00+00:00' })
    expect([result.current.values.name, result.current.elsewhere]).toEqual(['Yalda', false])
    expect(result.current.opened).toEqual({ updated_at: '2026-12-01T09:06:00+00:00' })
  })

  it('refused for anything else, reads nothing again', async () => {
    const { result, read } = renderSale(SALE)
    const onInvalid = vi.fn()
    await act(() => result.current.submit(() => Promise.reject(new ApiError(422, 'Refused.', { name: ['Too long.'] })), { onInvalid }))
    expect(onInvalid).toHaveBeenCalledWith({ name: ['Too long.'] })
    expect(read).not.toHaveBeenCalled()
  })
})
