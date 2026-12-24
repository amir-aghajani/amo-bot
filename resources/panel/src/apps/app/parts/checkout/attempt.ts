import { useRef } from 'react'
import { useLocation } from 'react-router'
import { storeKey } from '@/apps/app/config'
import { attemptMark, judged, openAttempts, type OpenAttempt } from '@/apps/app/lib/attempt'
import { requestKey } from '@/apps/app/lib/store'
import { telegram } from '@/apps/app/telegram/webapp'
import { forgetStored, readStored, writeStored } from '@/lib/storage'

/*
 * One Idempotency-Key per attempt at a request that moves money — an order (a purchase, a built service, a renewal, an
 * extra, a top-up) or a wallet transfer: made as the customer first presses, sent again with the same request after no
 * answer came or one that does not say what became of it (a server failure, a 429: the first may have been made, and the
 * shop answers what it made), and ended by the shop's answer — made, or refused (lib/attempt's judged()). A request of
 * something else is another attempt, with a key of its own; one that differs only in what the screen showed (a price read
 * again) or in how it is paid and made is the same one (attemptMark()).
 *
 * An attempt still open outlives its screen and the app: kept on this device by the screen's address and the request, for
 * the shop and the Telegram account it is of (as the session's token is), so the screen opened again — a reload, the app
 * closed and opened — sends it with the same key: never a second charge for an answer that was lost. Storage may refuse:
 * the key then lives as long as the screen does.
 */

const PREFIX = 'amobot-app:attempts:'

interface Attempt {
  /** The key for `request`: its open attempt's while there is one, else a new attempt's. */
  key: (request: unknown) => string
  /** Whether `request` was sent before and nobody knows what became of it: its attempt is open. */
  open: (request: unknown) => boolean
  /** After a failure of `request`: its attempt ends once the shop judged it, and is kept while nobody knows (judged()). */
  failed: (error: unknown, request: unknown) => void
  /** `request` was answered (a 2xx): its attempt is over, and the same request again is a new one. */
  done: (request: unknown) => void
}

export function useAttempt(): Attempt {
  const { pathname } = useLocation()
  // The attempts while storage refuses; else storage's copy.
  const held = useRef(new Map<string, string>())
  // Its place: the screen's address and what the request is after, by value.
  const slot = (request: unknown) => `${pathname} ${attemptMark(request)}`
  const find = (name: string): string | undefined => kept()[name]?.key ?? held.current.get(name)
  const end = (request: unknown) => {
    const { [slot(request)]: _ended, ...others } = kept()
    held.current.delete(slot(request))
    keep(others)
  }

  return {
    key: (request) => {
      const name = slot(request)
      const open = find(name)
      if (open !== undefined) return open
      const key = requestKey()
      held.current.set(name, key)
      keep({ ...kept(), [name]: { key, at: Date.now() } })
      return key
    },
    open: (request) => find(slot(request)) !== undefined,
    failed: (error, request) => {
      if (judged(error)) end(request)
    },
    done: end,
  }
}

/** Where this account's open attempts at this shop are kept. */
function place(): string {
  return `${PREFIX}${storeKey ?? ''}:${telegram()?.initDataUnsafe.user?.id ?? ''}`
}

function kept(): Record<string, OpenAttempt> {
  return openAttempts(readStored(place()), Date.now())
}

function keep(attempts: Record<string, OpenAttempt>): void {
  if (Object.keys(attempts).length === 0) forgetStored(place())
  else writeStored(place(), JSON.stringify(attempts))
}
