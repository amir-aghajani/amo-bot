import { useCallback, useEffect, useState } from 'react'
import { ApiError } from '@/lib/api'

/** How long to wait where a 429 names no time. */
const DEFAULT_SECONDS = 60

/**
 * A button held after the shop said "too often" (a 429), until its Retry-After passed: `hold(error)` starts the wait for
 * such a failure and does nothing for any other; a later one starts it afresh.
 */
export function useHold(): { held: boolean; hold: (error: unknown) => void } {
  const [wait, setWait] = useState<{ seconds: number } | null>(null)
  useEffect(() => {
    if (wait === null) return
    const timer = setTimeout(() => setWait(null), wait.seconds * 1000)
    return () => clearTimeout(timer)
  }, [wait])
  const hold = useCallback((error: unknown) => {
    if (error instanceof ApiError && error.status === 429) setWait({ seconds: error.facts.retryAfter ?? DEFAULT_SECONDS })
  }, [])

  return { held: wait !== null, hold }
}
