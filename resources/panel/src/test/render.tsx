import { performance } from 'node:perf_hooks'
import { setImmediate } from 'node:timers'
import type { ReactNode } from 'react'
import { QueryClientProvider, type QueryClient } from '@tanstack/react-query'
import { act } from '@testing-library/react'
import { MemoryRouter } from 'react-router'
import { createQueryClient } from '@/lib/query-client'

/**
 * Waits until `assertion` holds — what a hook or a component shows once the server has answered —, letting the event
 * loop turn in between (Node's own setImmediate: neither a timer, which ticks every 15 ms on Windows, nor one a test
 * faked). Fails with the assertion's own error after two seconds — on Node's own clock, which runs on while time is faked.
 */
export async function until(assertion: () => void): Promise<void> {
  const deadline = performance.now() + 2_000
  for (;;) {
    try {
      assertion()
      return
    } catch (error) {
      if (performance.now() > deadline) throw error
      await act(() => new Promise<void>((resolve) => setImmediate(resolve)))
    }
  }
}

/**
 * The panels' query client as the app makes it (lib/query-client) — except that a read with no answer is not asked
 * again: a test answers each request once, and lib/query-client's own test covers the retries.
 */
export function testQueryClient(): QueryClient {
  const client = createQueryClient()
  const defaults = client.getDefaultOptions()
  client.setDefaultOptions({ ...defaults, queries: { ...defaults.queries, retry: false } })
  return client
}

interface ProvidersOptions {
  client?: QueryClient
  /** The router's address (in memory: the address bar is left alone). */
  at?: string
}

/** What a hook or a component of the panel stands on — the query client and a router —, as a `wrapper` for render/renderHook. */
export function providers({ client = testQueryClient(), at = '/' }: ProvidersOptions = {}) {
  function Providers({ children }: { children: ReactNode }) {
    return (
      <QueryClientProvider client={client}>
        <MemoryRouter initialEntries={[at]}>{children}</MemoryRouter>
      </QueryClientProvider>
    )
  }

  return { client, wrapper: Providers }
}
