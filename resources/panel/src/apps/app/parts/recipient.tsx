import { useState, type ReactNode } from 'react'
import { useMutation } from '@tanstack/react-query'
import { store } from '@/apps/app/lib/store'
import { result } from '@/apps/app/telegram/haptics'
import { Field, TextInput } from '@/apps/app/ui/fields'
import type { StoreRecipient, StoreTransferRecipientResponse } from '@/lib/api-types'
import { initials, toLatinDigits } from '@/lib/format'

/*
 * Whom the customer sends something of theirs to — a service, money of their wallet —, found as the bot finds them: by
 * the numeric Telegram id typed (Persian digits too), and shown by their name to be sure of them before anything goes.
 */

/** The recipient the shop found, with the id they were found by. */
interface Found {
  id: string
  recipient: StoreRecipient
}

interface RecipientLookup {
  typed: string
  type: (text: string) => void
  /**
   * What is typed, its digits Latin; '' for nothing. The shop judges whether it is an id: the digits alone of a handle
   * («@ali123») would be someone else's.
   */
  id: string
  /** Look the typed id up: nothing while there is none, or one is looked up. */
  find: () => void
  busy: boolean
  /** Why the shop refused the id, or could not say. */
  error: Error | null
  /** The one the shop found for the very id on screen; null until then. */
  found: Found | null
  /** Let go of the one found: another is to be looked up, starting from the id typed. */
  forget: () => void
}

/** The recipient looked up at `path` (`GET …/transfer?telegram_id=`: nothing changes there). */
export function useRecipient(path: string): RecipientLookup {
  const [typed, setTyped] = useState('')
  const id = toLatinDigits(typed).trim()
  const lookup = useMutation({
    mutationFn: (telegramId: string) => store.get<StoreTransferRecipientResponse>(path, new URLSearchParams({ telegram_id: telegramId })),
    meta: { quiet: true },
    onSuccess: () => result('success'),
    onError: () => result('error'),
  })

  return {
    typed,
    type: (text) => {
      setTyped(text)
      lookup.reset()
    },
    id,
    find: () => {
      if (id !== '' && !lookup.isPending) lookup.mutate(id)
    },
    busy: lookup.isPending,
    error: lookup.error,
    found: lookup.isSuccess ? { id: lookup.variables, recipient: lookup.data.recipient } : null,
    forget: lookup.reset,
  }
}

/** The field their id is typed in; Enter looks it up. `held`: what it named is on its way, so the id stays the one shown. */
export function RecipientField({ lookup, error, held = false }: { lookup: RecipientLookup; error?: string; held?: boolean }) {
  return (
    <form
      onSubmit={(event) => {
        event.preventDefault()
        if (!held) lookup.find()
      }}
    >
      <Field label="شناسه عددی تلگرام گیرنده" hint="گیرنده باید دست‌کم یک بار ربات فروشگاه را باز کرده باشد." error={error}>
        {(fieldId) => (
          <TextInput
            id={fieldId}
            ltr
            inputMode="numeric"
            autoComplete="off"
            placeholder="123456789"
            value={lookup.typed}
            // Not while it is looked up either: the recipient found is the one of the id shown.
            readOnly={held || lookup.busy}
            invalid={error !== undefined}
            onChange={(event) => lookup.type(event.target.value)}
          />
        )}
      </Field>
    </form>
  )
}

/** Whom the customer reads the recipient as: their Telegram name, else their handle. */
export function recipientName(recipient: StoreRecipient): string {
  return recipient.name ?? (recipient.username === null ? 'کاربر بدون نام' : `@${recipient.username}`)
}

/** The recipient found, as a card: their initials, their name, and their handle — their id for one with no name or no handle —, `action` beside them. */
export function RecipientCard({ found: { id, recipient }, action }: { found: Found; action?: ReactNode }) {
  return (
    <div className="card animate-rise flex items-center gap-3 p-4">
      {/* Their own name's or handle's letters: never «کاربر بدون نام»'s. */}
      <span aria-hidden className="bg-accent text-on-accent grid size-12 shrink-0 place-items-center rounded-full text-heading font-bold">
        {initials(recipient.name ?? recipient.username ?? '') || '؟'}
      </span>
      {/* It appears by itself once the shop found them: read out. */}
      <span role="status" className="flex min-w-0 flex-1 flex-col">
        <span className="text-hint text-caption">گیرنده</span>
        <span className="truncate text-body font-semibold">
          <bdi>{recipientName(recipient)}</bdi>
        </span>
        <span className="ltr text-hint truncate text-right text-footnote">{recipient.name !== null && recipient.username !== null ? `@${recipient.username}` : id}</span>
      </span>
      {action}
    </div>
  )
}
