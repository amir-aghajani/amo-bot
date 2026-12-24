import { onlineManager } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { queryClient } from '@/apps/app/lib/query'
import { SessionProvider, useSession } from '@/apps/app/lib/session'
import { problemOf, setSignInRefusal, store } from '@/apps/app/lib/store'
import { ApiError } from '@/lib/api'
import type { StoreSignInResponse } from '@/lib/api-types'

/* The mini app's sign-in that failed (lib/session): made again by itself as the connection is back, where that may help. */

const offline = () => new ApiError(0, 'No answer', {}, { offline: true, foreign: true })
const WEB_APP = { initData: 'launch', initDataUnsafe: { user: { id: 7 } }, version: '8.0', platform: 'ios', isVersionAtLeast: () => true }

beforeEach(() => {
  vi.stubGlobal('Telegram', { WebApp: WEB_APP })
  vi.spyOn(store, 'get').mockResolvedValue({ customer: { telegram: { id: 7 } } })
})

afterEach(() => {
  onlineManager.setOnline(true)
  queryClient.clear()
  setSignInRefusal(null)
  localStorage.clear()
  vi.unstubAllGlobals()
})

describe('a sign-in', () => {
  it('without a connection says that it waits for one, and is made as it is back', async () => {
    const signIn = vi
      .spyOn(store, 'post')
      .mockRejectedValueOnce(offline())
      .mockResolvedValue({ token: 'a token' } as StoreSignInResponse)
    onlineManager.setOnline(false)
    const { result } = renderHook(() => useSession(), { wrapper: SessionProvider })
    await vi.waitFor(() => expect(result.current.session).toMatchObject({ state: 'failed', message: expect.stringContaining('خودکار دوباره امتحان می‌شود') }))

    act(() => onlineManager.setOnline(true))
    await vi.waitFor(() => expect(result.current.session).toEqual({ state: 'signed-in' }))
    expect(signIn).toHaveBeenCalledTimes(2)
  })

  describe('again, beneath a screen whose session ended', () => {
    const ended = () => new ApiError(401, 'Sign in.', {}, { challenge: 'Bearer' })
    /** Signed in, then a request answered that the session ended. */
    async function signedInThenEnded(next: ApiError) {
      const signIn = vi
        .spyOn(store, 'post')
        .mockResolvedValueOnce({ token: 'a token' } as StoreSignInResponse)
        .mockRejectedValueOnce(next)
        .mockResolvedValue({ token: 'another' } as StoreSignInResponse)
      const { result } = renderHook(() => useSession(), { wrapper: SessionProvider })
      await vi.waitFor(() => expect(result.current.session).toEqual({ state: 'signed-in' }))
      // The kept token opens nothing now.
      vi.spyOn(store, 'get').mockRejectedValueOnce(ended())
      await act(() => queryClient.fetchQuery({ queryKey: ['tickets'], queryFn: () => Promise.reject(ended()), retry: false }).catch(() => undefined))
      await vi.waitFor(() => expect(signIn).toHaveBeenCalledTimes(2))
      await act(() => Promise.resolve())
      return { result, signIn }
    }

    it('leaves the screen where it fails for a moment, and is made as the connection is back', async () => {
      const { result, signIn } = await signedInThenEnded(offline())
      expect(result.current.session).toEqual({ state: 'signed-in' })

      act(() => onlineManager.setOnline(false))
      act(() => onlineManager.setOnline(true))
      await vi.waitFor(() => expect(signIn).toHaveBeenCalledTimes(3))
      expect(result.current.session).toEqual({ state: 'signed-in' })
    })

    it('leaves the screen where it is refused for good, the next request saying why', async () => {
      const { result, signIn } = await signedInThenEnded(new ApiError(401, 'اپ را دوباره از ربات باز کنید.'))
      expect(result.current.session).toEqual({ state: 'signed-in' })
      expect(problemOf(ended())).toBe('اپ را دوباره از ربات باز کنید.')

      act(() => onlineManager.setOnline(false))
      act(() => onlineManager.setOnline(true))
      expect(signIn).toHaveBeenCalledTimes(2)
    })
  })

  it('refused for good is not made again', async () => {
    const signIn = vi.spyOn(store, 'post').mockRejectedValue(new ApiError(401, 'Too old.'))
    const { result } = renderHook(() => useSession(), { wrapper: SessionProvider })
    await vi.waitFor(() => expect(result.current.session).toMatchObject({ state: 'failed', retry: false }))

    act(() => onlineManager.setOnline(false))
    act(() => onlineManager.setOnline(true))
    expect(signIn).toHaveBeenCalledTimes(1)
  })
})
