import { useLayoutEffect, useRef, useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Search } from 'lucide-react'
import { ReadFailure, useReadFailure } from '@/components/page'
import { useSectionShown } from '@/components/sectioned-page'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { UserIdentity } from '@/components/user-identity'
import { api } from '@/lib/api'
import type { UserRow, UsersResponse, UserStatus } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { PHONE } from '@/lib/use-media-query'
import { useSettled } from '@/lib/use-settled'
import { cn } from '@/lib/utils'

/** How many customers the picker lists: a search narrows the rest. */
const SHOWN = 6

interface CustomerPickerProps {
  id: string
  picked: UserRow | null
  onPick: (customer: UserRow | null) => void
  /** Only the customers of this status (the mini app's preview: `active`, no banned one); left out, all of them, the banned marked. */
  status?: UserStatus
  /** Why the server would not take the customer picked (not this shop's, banned, their own account). */
  error?: string
  /** A word beside a customer listed, where it is known to matter (a method's list: one on it already); none by default. */
  mark?: (customer: UserRow) => string | undefined
}

/**
 * «مشتری», one of the shop's customers picked for something (the mini app's preview, a payment method's lists): the
 * newest while nothing is typed, else those the search finds by name, @username, Telegram id or email (the users list's
 * own search, `GET /users`) — of `status` alone where it is given —, one picked with a press, then shown with «تغییر»
 * to pick another, each listed with `mark`'s word if it has one. Read only while its section is on screen. The control
 * pressed goes with the press — a customer listed, «تغییر» —, so the focus goes to what takes its place: «تغییر», or
 * the search field — on a phone the picker itself, whose keyboard would cover the customers listed (it comes on a tap).
 */
export function CustomerPicker({ id, picked, onPick, status, error, mark }: CustomerPickerProps) {
  const [typed, setTyped] = useState('')
  const search = useSettled(typed.trim())
  const shown = useSectionShown()
  const found = useQuery({
    queryKey: queryKeys.customerPicker(status ?? null, search),
    queryFn: () => api.get<UsersResponse>('/users', new URLSearchParams({ ...(status === undefined ? {} : { status }), ...(search === '' ? {} : { search }) })),
    enabled: shown && picked === null,
    placeholderData: keepPreviousData,
  })
  const failure = useReadFailure(found, search)
  const change = useRef<HTMLButtonElement>(null)
  const searching = useRef<HTMLDivElement>(null)
  const field = useRef<HTMLInputElement>(null)
  // A press here changed the pick: once drawn, the focus goes to what took the pressed control's place.
  const pressed = useRef(false)
  useLayoutEffect(() => {
    if (!pressed.current) return
    pressed.current = false
    ;(picked !== null ? change : window.matchMedia(PHONE).matches ? searching : field).current?.focus()
  }, [picked])
  const pick = (customer: UserRow | null) => {
    pressed.current = true
    onPick(customer)
  }
  const line = error ? (
    <p id={`${id}-error`} className="text-footnote text-danger">
      {error}
    </p>
  ) : null

  if (picked !== null) {
    return (
      <div className="grid gap-1.5">
        <span className="text-body font-medium">مشتری</span>
        <div className="flex items-center gap-2 rounded-lg border border-border bg-fill p-2 ps-2.5">
          <UserIdentity user={picked} avatar status={picked.status} className="flex-1" />
          <Button ref={change} variant="ghost" size="sm" onClick={() => pick(null)}>
            تغییر
          </Button>
        </div>
        {line}
      </div>
    )
  }

  const users = found.data?.users ?? []
  const more = (found.data?.meta.total ?? 0) - Math.min(users.length, SHOWN)

  return (
    <div ref={searching} role="group" aria-labelledby={`${id}-label`} tabIndex={-1} className="grid gap-1.5 outline-none">
      <Label id={`${id}-label`} htmlFor={id}>
        مشتری
      </Label>
      <div className="relative">
        <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-faint" aria-hidden />
        <Input
          ref={field}
          id={id}
          type="search"
          dir={typed === '' ? 'rtl' : 'auto'}
          value={typed}
          onChange={(event) => setTyped(event.target.value)}
          placeholder="نام، نام کاربری یا شناسه"
          autoComplete="off"
          spellCheck={false}
          aria-invalid={Boolean(error)}
          aria-describedby={error ? `${id}-error` : undefined}
          className="pl-8"
        />
      </div>
      {line}
      {/* Of a search with an answer already, a later read that failed keeps the customers it listed under the failure. */}
      <ReadFailure what="لیست مشتری‌ها" failure={failure} />
      {found.data === undefined ? (
        !failure.error && <p className="text-footnote text-muted-foreground">در حال خواندن مشتری‌ها…</p>
      ) : users.length === 0 ? (
        <p className="text-footnote text-muted-foreground">{search === '' ? 'این فروشگاه هنوز مشتری‌ای ندارد.' : 'مشتری‌ای با این جستجو پیدا نشد.'}</p>
      ) : (
        // The last search's customers while the next one's are read: dimmed, as a list's rows are.
        <div aria-busy={found.isPlaceholderData || undefined} className={cn('grid gap-1 transition-opacity duration-150', found.isPlaceholderData && 'opacity-60')}>
          <span className="text-caption text-faint">{search === '' ? 'تازه‌ترین مشتری‌ها' : 'مشتری‌های پیداشده'}</span>
          <ul aria-label="مشتری‌ها" className="grid gap-0.5 rounded-lg border border-border p-1">
            {users.slice(0, SHOWN).map((user) => {
              const word = mark?.(user)
              return (
                <li key={user.id}>
                  <button
                    type="button"
                    onClick={() => pick(user)}
                    className="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-start transition-colors outline-none hover:bg-fill-hover focus-visible:focus-ring"
                  >
                    <UserIdentity user={user} avatar status={user.status} className="min-w-0 flex-1" />
                    {word !== undefined && <span className="shrink-0 text-caption text-muted-foreground">{word}</span>}
                  </button>
                </li>
              )
            })}
          </ul>
          {more > 0 && <span className="text-caption text-faint">{`و ${formatNumber(more)} مشتری دیگر؛ برای پیدا کردنشان جستجو کنید.`}</span>}
        </div>
      )}
    </div>
  )
}
