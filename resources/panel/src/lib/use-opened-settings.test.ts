import { act, renderHook } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { api } from '@/lib/api'
import { queryKeys } from '@/lib/query-keys'
import { useForm } from '@/lib/use-form'
import { useOpenedSettings } from '@/lib/use-opened-settings'
import { providers } from '@/test/render'
import { json, refusal, server } from '@/test/server'

/*
 * Someone else's change to a setting is never saved over unsaid (lib/use-opened-settings): every save says what the form
 * was opened on; the owner told — by the live view before the save, or by the server's refusal of it — sees their values
 * in the form's own fields, and takes them or saves over them, which the save then says.
 */

const SAVE = '/api/admin/website'
const REFUSED = 'بعد از باز شدن این صفحه، همین تنظیمات جای دیگری عوض شده است.'

const OPENED = { url: 'https://opened.example', google_client_id: '1-opened', telegram_client_secret: '' }
type Values = typeof OPENED

/** The card's form over the server's copy (`initial`), its secret sent only when typed. */
function opened() {
  const { client, wrapper } = providers()
  const invalidated = vi.spyOn(client, 'invalidateQueries')
  const hook = renderHook(
    ({ initial }: { initial: Values }) => {
      const form = useOpenedSettings(useForm(initial, { follow: true }), {
        request: ({ telegram_client_secret, ...rest }) => (telegram_client_secret === '' ? rest : { ...rest, telegram_client_secret }),
        read: queryKeys.website,
      })
      return { ...form, save: () => form.submit(() => api.patch('/website', form.body)) }
    },
    { initialProps: { initial: OPENED }, wrapper },
  )
  return {
    ...hook,
    invalidated,
    sent: () =>
      server()
        .sent('PATCH', SAVE)
        .map(({ body }) => body),
  }
}

describe('a settings form', () => {
  it('says what it was opened on, as its request would have sent it — a secret typed not among it', async () => {
    server().on('PATCH', SAVE, json({}))
    const { result, sent } = opened()
    act(() => result.current.patch({ url: 'https://mine.example', telegram_client_secret: 'abc' }))

    await act(() => result.current.save())

    expect(result.current.theirs).toBeNull()
    expect(sent()).toEqual([
      { url: 'https://mine.example', google_client_id: '1-opened', telegram_client_secret: 'abc', opened: { values: { url: 'https://opened.example', google_client_id: '1-opened' } } },
    ])
  })

  it('shows the new value at once while nobody typed', () => {
    const { result, rerender } = opened()

    rerender({ initial: { ...OPENED, google_client_id: '2-theirs' } })

    expect(result.current.values.google_client_id).toBe('2-theirs')
    expect(result.current.theirs).toBeNull()
  })

  it('told before the save, shows theirs in the fields and the draft again, taking no edit of theirs', () => {
    const { result, rerender } = opened()
    act(() => result.current.set('url', 'https://mine.example'))
    rerender({ initial: { ...OPENED, url: 'https://theirs.example', google_client_id: '2-theirs' } })
    expect(result.current.theirs).toMatchObject({ count: 2, shown: false })
    expect(result.current.values.url).toBe('https://mine.example')

    act(() => result.current.theirs?.toggle())
    act(() => result.current.set('url', 'https://x.example'))
    expect(result.current.values).toEqual({ ...OPENED, url: 'https://theirs.example', google_client_id: '2-theirs' })

    act(() => result.current.theirs?.toggle())
    expect(result.current.values.url).toBe('https://mine.example')
  })

  it('saves its own over theirs, made on the copy it was shown — whichever of the two is on screen', async () => {
    server().on('PATCH', SAVE, json({}))
    const { result, rerender, sent } = opened()
    act(() => result.current.set('url', 'https://mine.example'))
    rerender({ initial: { ...OPENED, url: 'https://theirs.example' } })
    act(() => result.current.theirs?.toggle())

    await act(() => result.current.save())

    expect(sent()).toEqual([{ url: 'https://mine.example', google_client_id: '1-opened', opened: { values: { url: 'https://theirs.example', google_client_id: '1-opened' } } }])
    expect(result.current.values.url).toBe('https://mine.example')
    expect(result.current.theirs).toBeNull()
  })

  it('refused over theirs for a third person’s change, says so, reads again, and its next save is over that one', async () => {
    server().on('PATCH', SAVE, refusal(422, REFUSED, { opened: [REFUSED] }))
    const { result, rerender, invalidated, sent } = opened()
    act(() => result.current.set('url', 'https://mine.example'))
    rerender({ initial: { ...OPENED, url: 'https://theirs.example' } })

    await act(() => result.current.save())
    expect(invalidated).toHaveBeenCalledWith({ queryKey: queryKeys.website })
    rerender({ initial: { ...OPENED, url: 'https://third.example' } })
    expect(result.current.formError).toBe(REFUSED)
    expect([result.current.values.url, result.current.theirs?.count]).toEqual(['https://mine.example', 1])

    server().on('PATCH', SAVE, json({}))
    await act(() => result.current.save())
    expect(sent()[1]).toEqual({ url: 'https://mine.example', google_client_id: '1-opened', opened: { values: { url: 'https://third.example', google_client_id: '1-opened' } } })
    expect([result.current.formError, result.current.theirs]).toEqual([null, null])
  })

  it('refused, and pressed again before the screen could read their copy, is saved over it on purpose', async () => {
    server().on('PATCH', SAVE, refusal(422, REFUSED, { opened: [REFUSED] }))
    const { result, sent } = opened()
    act(() => result.current.set('url', 'https://mine.example'))
    await act(() => result.current.save())

    server().on('PATCH', SAVE, json({}))
    await act(() => result.current.save())

    expect(sent()[1]).toMatchObject({ opened: { values: { url: 'https://opened.example' }, save_over: true } })
  })

  it('refused for a field while theirs is on screen, shows the draft again with what is wrong — said of the draft alone', async () => {
    server().on('PATCH', SAVE, refusal(422, 'آدرس درست نیست.', { url: ['آدرس درست نیست.'] }))
    const { result, rerender } = opened()
    act(() => result.current.set('url', 'mine'))
    rerender({ initial: { ...OPENED, url: 'https://theirs.example' } })
    act(() => result.current.theirs?.toggle())

    await act(() => result.current.save())

    expect(result.current.theirs).toMatchObject({ count: 1, shown: false })
    expect([result.current.values.url, result.current.error('url')]).toEqual(['mine', 'آدرس درست نیست.'])

    act(() => result.current.theirs?.toggle())
    expect([result.current.values.url, result.current.error('url'), result.current.errors]).toEqual(['https://theirs.example', undefined, {}])
  })

  it('refused, then given up for theirs, asks again at its next save', async () => {
    server().on('PATCH', SAVE, refusal(422, REFUSED, { opened: [REFUSED] }))
    const { result, rerender, sent } = opened()
    act(() => result.current.set('url', 'https://mine.example'))
    await act(() => result.current.save())
    rerender({ initial: { ...OPENED, url: 'https://theirs.example' } })
    act(() => result.current.revert())
    act(() => result.current.set('google_client_id', '3-mine'))

    server().on('PATCH', SAVE, json({}))
    await act(() => result.current.save())

    expect(sent()[1]).toEqual({ url: 'https://theirs.example', google_client_id: '3-mine', opened: { values: { url: 'https://theirs.example', google_client_id: '1-opened' } } })
  })

  it('takes theirs, and its next save is over nobody’s', async () => {
    server().on('PATCH', SAVE, json({}))
    const { result, rerender, sent } = opened()
    act(() => result.current.set('url', 'https://mine.example'))
    rerender({ initial: { ...OPENED, url: 'https://theirs.example' } })
    act(() => result.current.revert())
    expect(result.current.values.url).toBe('https://theirs.example')
    act(() => result.current.set('google_client_id', '3-mine'))

    await act(() => result.current.save())

    expect(sent()).toEqual([{ url: 'https://theirs.example', google_client_id: '3-mine', opened: { values: { url: 'https://theirs.example', google_client_id: '1-opened' } } }])
  })

  it('another change while theirs is on screen puts the draft back, and is told anew', () => {
    const { result, rerender } = opened()
    act(() => result.current.set('url', 'https://mine.example'))
    rerender({ initial: { ...OPENED, url: 'https://theirs.example' } })
    act(() => result.current.theirs?.toggle())

    rerender({ initial: { ...OPENED, url: 'https://later.example' } })

    expect(result.current.theirs?.shown).toBe(false)
    expect(result.current.values.url).toBe('https://mine.example')
  })

  it('told by the server’s refusal, reads the screen again, keeps the draft, and the next save is on purpose', async () => {
    server().on('PATCH', SAVE, refusal(422, REFUSED, { opened: [REFUSED] }))
    const { result, rerender, invalidated, sent } = opened()
    act(() => result.current.set('url', 'https://mine.example'))

    await act(() => result.current.save())
    expect(result.current.formError).toBe(REFUSED)
    expect(result.current.values.url).toBe('https://mine.example')
    expect(invalidated).toHaveBeenCalledWith({ queryKey: queryKeys.website })

    // The screen's read brought their copy: it is offered in the refusal's place.
    rerender({ initial: { ...OPENED, url: 'https://theirs.example' } })
    expect(result.current.formError).toBeNull()
    expect(result.current.theirs?.count).toBe(1)

    server().on('PATCH', SAVE, json({}))
    await act(() => result.current.save())
    expect(sent()[1]).toEqual({ url: 'https://mine.example', google_client_id: '1-opened', opened: { values: { url: 'https://theirs.example', google_client_id: '1-opened' } } })
  })
})
