import { useMutation } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { usePressHold } from '@/lib/use-press-hold'
import { providers, until } from '@/test/render'

/*
 * A confirm's button held from its press (lib/use-press-hold): a second press before the write settles sends nothing, one
 * after it — done or refused — does, and a press that starts no write holds nothing.
 */

/** A button whose press writes, each write settled by the test. */
function button() {
  const writes: { done: () => void; fail: () => void }[] = []
  const hook = renderHook(
    () => ({
      hold: usePressHold(),
      write: useMutation({ mutationFn: () => new Promise<void>((resolve, reject) => writes.push({ done: resolve, fail: () => reject(new Error('refused')) })), meta: { quiet: true } }),
    }),
    { wrapper: providers().wrapper },
  )
  const press = () => hook.result.current.hold.press(() => hook.result.current.write.mutate())
  return { ...hook, writes, press }
}

describe('a press that writes', () => {
  it('sends once however fast it is pressed again, and again once the write settled', async () => {
    const { result, writes, press } = button()

    act(() => {
      press()
      press()
    })
    await until(() => expect(writes).toHaveLength(1))
    expect(result.current.hold.held).toBe(true)

    await act(async () => writes[0]?.done())
    await until(() => expect(result.current.hold.held).toBe(false))
    act(press)
    await until(() => expect(writes).toHaveLength(2))
  })

  it('lets go after a refusal too', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => undefined)
    const { result, writes, press } = button()
    act(press)
    await until(() => expect(writes).toHaveLength(1))

    await act(async () => writes[0]?.fail())

    await until(() => expect(result.current.hold.held).toBe(false))
  })
})

describe('a press that writes nothing', () => {
  it('holds nothing', () => {
    const { result } = button()
    const run = vi.fn()

    act(() => {
      result.current.hold.press(run)
      result.current.hold.press(run)
    })

    expect(run).toHaveBeenCalledTimes(2)
    expect(result.current.hold.held).toBe(false)
  })
})
