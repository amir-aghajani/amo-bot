import { onlineManager, QueryObserver } from '@tanstack/react-query'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { queryClient } from '@/apps/app/lib/query'
import { ApiError } from '@/lib/api'

/* How the mini app reads without a connection (lib/query's defaults): it says so at once, and asks again by itself. */

const offline = () => new ApiError(0, 'No answer', {}, { offline: true, foreign: true })

/** A read watched as a screen watches one, with what lets go of it. */
function watch<T>(queryFn: () => Promise<T>) {
  const observer = new QueryObserver<T>(queryClient, { queryKey: ['a read'], queryFn })

  return { observer, leave: observer.subscribe(() => {}) }
}

afterEach(() => {
  onlineManager.setOnline(true)
  queryClient.clear()
})

describe('a read without a connection', () => {
  it('fails at once, so its screen has something to say, and is made as the connection is back', async () => {
    const answer = vi.fn<() => Promise<string>>().mockRejectedValueOnce(offline()).mockResolvedValue('read')
    queryClient.mount()
    onlineManager.setOnline(false)

    const { observer, leave } = watch(answer)
    await vi.waitFor(() => expect(observer.getCurrentResult().isError).toBe(true), { timeout: 500 })
    expect(answer).toHaveBeenCalledTimes(1)

    onlineManager.setOnline(true)
    await vi.waitFor(() => expect(observer.getCurrentResult().data).toBe('read'), { timeout: 500 })
    leave()
    queryClient.unmount()
  })

  it('keeps what was read before, and is made again though that is still fresh', async () => {
    const answer = vi.fn<() => Promise<string>>().mockResolvedValueOnce('before').mockRejectedValueOnce(offline()).mockResolvedValue('after')
    queryClient.mount()
    const { observer, leave } = watch(answer)
    await vi.waitFor(() => expect(observer.getCurrentResult().data).toBe('before'), { timeout: 500 })

    onlineManager.setOnline(false)
    void observer.refetch()
    await vi.waitFor(() => expect(observer.getCurrentResult().isError).toBe(true), { timeout: 500 })
    expect(observer.getCurrentResult().data).toBe('before')

    onlineManager.setOnline(true)
    await vi.waitFor(() => expect(observer.getCurrentResult().data).toBe('after'), { timeout: 500 })
    leave()
    queryClient.unmount()
  })
})

describe('a write', () => {
  it('that got no answer is never sent again by itself', async () => {
    const send = vi.fn<() => Promise<void>>().mockRejectedValue(offline())
    queryClient.mount()
    onlineManager.setOnline(false)
    const mutation = queryClient.getMutationCache().build(queryClient, { mutationFn: send, meta: { quiet: true } })
    await expect(mutation.execute(undefined)).rejects.toBeInstanceOf(ApiError)

    onlineManager.setOnline(true)
    await new Promise((resolve) => setTimeout(resolve, 20))
    expect(send).toHaveBeenCalledTimes(1)
    queryClient.unmount()
  })
})
