import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Ban, Info, ShieldCheck, Trash2, TriangleAlert, UserPlus, type LucideIcon } from 'lucide-react'
import { toast } from 'sonner'
import { Callout } from '@/components/callout'
import { ConfirmActions } from '@/components/confirm-modal'
import { CustomerPicker } from '@/components/customer-picker'
import { FormError } from '@/components/form-footer'
import { IconButton } from '@/components/icon-button'
import { NoteLine } from '@/components/note-input'
import { ReadFailure, useReadFailure } from '@/components/page'
import { Pagination } from '@/components/pagination'
import { RULE_LISTS, RULE_NOTE_MAX } from '@/components/payments/access-rules'
import { Reviewer } from '@/components/reviewer'
import { SearchBox } from '@/components/search-box'
import { CountBadge } from '@/components/status-badge'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Skeleton } from '@/components/ui/skeleton'
import { distinctUserLabel, UserIdentity, userLabel } from '@/components/user-identity'
import { api, ApiError } from '@/lib/api'
import type { MethodRule, PaymentMethodRow, PaymentMethodUserRow, PaymentMethodUsersResponse, UserPaymentMethodsResponse, UserRow } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { focusLost } from '@/lib/focus'
import { formatDate, timeAgo } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { usePressHold } from '@/lib/use-press-hold'
import { useSettled } from '@/lib/use-settled'
import { useUnsavedGuard } from '@/lib/use-unsaved-guard'

/** Each list's mark beside its name. */
const ICONS: Record<MethodRule, LucideIcon> = { allow: ShieldCheck, block: Ban }

/** What is said of a customer on the very list they would be added to: in the picker, and once picked. */
const ALREADY = 'الان در همین لیست است'

/**
 * Enter in a field of the lists (the customer search, a note) never sends the method's form they sit in: a note's
 * Enter adds its customer (`onEnter`), the rest do nothing.
 */
function holdEnter(onEnter?: () => void) {
  return (event: KeyboardEvent) => {
    if (event.key !== 'Enter' || !(event.target instanceof HTMLInputElement)) return
    event.preventDefault()
    onEnter?.()
  }
}

/**
 * A method's two lists in its dialog («دسترسی»): its allow list and its block list, each saved the moment it changes —
 * apart from the method's form, which saves its age rule.
 */
export function AccessLists({ method }: { method: PaymentMethodRow }) {
  return (
    <div className="grid gap-6">
      <RuleList method={method} rule="allow" />
      <RuleList method={method} rule="block" />
    </div>
  )
}

/**
 * A refusal saying the customer is not where the screen showed them (`field`: a removal's `rule`, an add's
 * `expected_rule` — another admin moved them meanwhile), or no longer on a list at all (404): nothing changed.
 */
function movedMeanwhile(error: unknown, field: string): error is ApiError {
  return error instanceof ApiError && (error.field(field) !== undefined || error.status === 404)
}

/**
 * One list: who is on it — the latest changed first, searchable and paged once it is long —, each with why, who put them
 * there or last changed it and when, and a removal asked first on the row; a customer added by a search of the shop's
 * customers, with a note. A customer on the other list moves to this one (the server's rule). What it changes is read
 * again: both lists, the methods' counts and the customer's page. A removal names this list (`rule`): one moved to the
 * other list meanwhile is not taken off — said, and the lists read again as they are (a block is never lifted unseen).
 */
function RuleList({ method, rule }: { method: PaymentMethodRow; rule: MethodRule }) {
  const words = RULE_LISTS[rule]
  const Icon = ICONS[rule]
  const heading = useId()
  const queryClient = useQueryClient()
  const [typed, setTyped] = useState('')
  const search = useSettled(typed.trim())
  const [page, setPage] = useState(1)
  // A new search starts at its first page (state adjusted during render, React's way to follow a value).
  const [searched, setSearched] = useState(search)
  if (searched !== search) {
    setSearched(search)
    setPage(1)
  }
  const users = useQuery({
    queryKey: [...queryKeys.paymentMethodUsers(method.id), rule, { search, page }],
    queryFn: () =>
      api.get<PaymentMethodUsersResponse>(`/payment-methods/${method.id}/users`, new URLSearchParams({ rule, ...(search === '' ? {} : { search }), ...(page > 1 ? { page: String(page) } : {}) })),
    placeholderData: keepPreviousData,
  })
  const failure = useReadFailure(users)
  // How many are on the list, the search aside: the row's count until the list is read, then the list's own.
  const [count, setCount] = useState(rule === 'allow' ? method.counts.allowed : method.counts.blocked)
  const whole = search === '' && users.data !== undefined && !users.isPlaceholderData ? users.data.meta.total : null
  if (whole !== null && whole !== count) setCount(whole)

  const [adding, setAdding] = useState(false)
  const [removing, setRemoving] = useState<PaymentMethodUserRow | null>(null)
  // The form or the question put away, the focus lost with it goes back to the button that opened it — the row gone, to
  // «افزودن مشتری».
  const section = useRef<HTMLElement>(null)
  const opened = useRef<string | null>(null)
  const opens = adding ? '[data-add]' : removing !== null ? `[data-remove="${removing.user.id}"]` : null
  useEffect(() => {
    const was = opened.current
    opened.current = opens
    if (was === null || opens !== null || !focusLost()) return
    const button = section.current?.querySelector<HTMLElement>(was) ?? section.current?.querySelector<HTMLElement>('[data-add]')
    button?.focus()
  }, [opens])
  const remove = useMutation({
    mutationFn: (row: PaymentMethodUserRow) => api.delete(`/payment-methods/${method.id}/users/${row.user.id}`, new URLSearchParams({ rule })),
    meta: { quiet: true, invalidates: changedBy(method) },
    onSuccess: (_answer, row) => {
      setRemoving(null)
      toast.success(`${userLabel(row.user)} از ${words.title} «${method.label}» برداشته شد`)
    },
    onError: (error) => {
      // Not on this list any more: the row's question closes — its row may be gone from here once read again.
      if (!movedMeanwhile(error, 'rule')) return
      setRemoving(null)
      toast.error(messageOf(error, 'rule'))
      for (const queryKey of changedBy(method)) void queryClient.invalidateQueries({ queryKey })
    },
  })

  const rows = users.data?.users ?? []
  // Rows a later read failed to refresh stay under its failure — not the last view's, which stand in while this one is read.
  const readable = users.data !== undefined && !(failure.error !== null && users.isPlaceholderData)
  const meta = users.data?.meta
  // The last one of a later page taken off: back to the list's last page.
  if (meta !== undefined && !users.isPlaceholderData && page > 1 && page > meta.last_page) setPage(Math.max(1, meta.last_page))
  // Everyone on the list, when one page holds it unsearched: the picker marks them (one on a later page is said once picked).
  const listed = search === '' && meta !== undefined && meta.last_page === 1 && !users.isPlaceholderData ? new Set(rows.map((row) => row.user.id)) : null

  return (
    <section ref={section} aria-labelledby={heading} className="grid gap-3">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="grid gap-0.5">
          <h3 id={heading} className="flex items-center gap-2 text-body font-medium">
            <Icon aria-hidden className={rule === 'block' ? 'size-4 text-danger' : 'size-4 text-success'} />
            {words.title}
            <CountBadge count={count} tone={rule === 'block' && count > 0 ? 'danger' : 'neutral'} label="مشتری" />
          </h3>
          <p className="text-footnote text-muted-foreground">{words.about}</p>
        </div>
        {!adding && (
          <Button type="button" size="sm" variant="secondary" icon={UserPlus} data-add="" onClick={() => setAdding(true)}>
            افزودن مشتری
          </Button>
        )}
      </div>

      {adding && <AddToList method={method} rule={rule} listed={listed} onDone={() => setAdding(false)} />}

      {(search !== '' || (meta !== undefined && meta.last_page > 1)) && (
        <div onKeyDown={holdEnter()}>
          <SearchBox value={typed} onChange={setTyped} placeholder="نام، نام کاربری یا شناسه" aria-label={`جستجو در ${words.title}`} />
        </div>
      )}

      <ReadFailure what={words.title} failure={failure} />
      {!readable ? (
        !failure.error && <Skeleton className="h-14 w-full rounded-lg" aria-busy="true" aria-label={`در حال بارگذاری ${words.title}`} />
      ) : rows.length === 0 ? (
        <p className="rounded-lg border border-dashed border-border px-3 py-3 text-footnote text-muted-foreground">{search === '' ? words.empty : 'مشتری‌ای با این جستجو در این لیست نیست.'}</p>
      ) : (
        <ul aria-label={words.title} className="grid divide-y divide-border rounded-lg border border-border">
          {rows.map((row) => (
            <li key={row.user.id} className="grid gap-2 px-3 py-2.5">
              <div className="flex items-start gap-2">
                <div className="grid min-w-0 flex-1 gap-1">
                  <UserIdentity user={row.user} avatar />
                  {row.note !== null && <p className="text-footnote break-words text-foreground">{row.note}</p>}
                  <ChangedLine row={row} />
                </div>
                {removing?.user.id !== row.user.id && (
                  <IconButton
                    type="button"
                    icon={Trash2}
                    data-remove={row.user.id}
                    aria-label={`برداشتن ${distinctUserLabel(row.user)} از ${words.title}`}
                    onClick={() => {
                      remove.reset()
                      setRemoving(row)
                    }}
                  />
                )}
              </div>
              {/* Asked on the row itself, as a detail dialog's strip asks: no dialog over the method's. */}
              {removing?.user.id === row.user.id && (
                <div role="group" aria-label={`برداشتن از ${words.title}`} className="grid gap-2 rounded-lg border border-danger-line/70 bg-danger-soft/35 p-3">
                  <p className="text-footnote text-muted-foreground">
                    {userLabel(row.user)} از {words.title} «{method.label}» برداشته می‌شود.{' '}
                    {rule === 'allow'
                      ? 'از این به بعد روشن بودن روش و حداقل عمر حساب برای او هم شرط است.'
                      : 'دوباره می‌تواند با این روش پرداخت کند، اگر روش روشن باشد و حسابش به حداقل عمر رسیده باشد.'}
                  </p>
                  <FormError message={remove.error === null ? null : messageOf(remove.error)} failure={remove.error} />
                  <ConfirmActions
                    size="sm"
                    cancelLabel="انصراف"
                    confirmLabel="برداشتن"
                    icon={Trash2}
                    destructive
                    busy={remove.isPending}
                    focusCancel
                    onCancel={() => setRemoving(null)}
                    onConfirm={() => remove.mutate(row)}
                  />
                </div>
              )}
            </li>
          ))}
        </ul>
      )}

      {meta !== undefined && meta.last_page > 1 && <Pagination page={meta.page} lastPage={meta.last_page} total={meta.total} unit="مشتری" onChange={setPage} disabled={users.isPlaceholderData} />}
    </section>
  )
}

/** Who put a customer on the list or last changed their rule, and when: «admin · ۲ روز پیش». */
function ChangedLine({ row }: { row: PaymentMethodUserRow }) {
  const at = row.updated_at ?? row.created_at
  return (
    <p className="text-caption text-muted-foreground">
      {row.created_by === null ? 'نامشخص' : <Reviewer name={row.created_by} />}
      {at !== null && (
        <>
          {' · '}
          <time dateTime={at} title={formatDate(at)}>
            {timeAgo(at)}
          </time>
        </>
      )}
    </p>
  )
}

/** What a change to a method's lists moves elsewhere: both of its lists, the methods' counts, the customers' pages. */
function changedBy(method: PaymentMethodRow) {
  return [queryKeys.paymentMethodUsers(method.id), queryKeys.paymentMethods, queryKeys.everyUserPaymentMethods]
}

/**
 * A customer put on the list: picked from the shop's customers — the banned too, whom a block list is often for —, with
 * why. The add waits while their rules are read (`GET /users/{id}/payment-methods`, their page's own read), and while
 * that read failed (said, with a retry): one already on the method's other list is said before it (they move from it to
 * this one, their note replaced); one already on this list is said so — marked in the picker too while the whole list is
 * known (`listed`) — and their row opened instead of added again: their note in the field to change, kept as it is
 * unless changed. The add says what it saw of them (`expected_rule`): moved meanwhile, it is refused, said, and their
 * rules and the lists read again.
 */
function AddToList({ method, rule, listed, onDone }: { method: PaymentMethodRow; rule: MethodRule; listed: ReadonlySet<number> | null; onDone: () => void }) {
  const words = RULE_LISTS[rule]
  const ids = useId()
  const queryClient = useQueryClient()
  const [picked, setPicked] = useState<UserRow | null>(null)
  const [note, setNote] = useState('')
  const other: MethodRule = rule === 'allow' ? 'block' : 'allow'
  const theirs = useQuery({
    queryKey: queryKeys.userPaymentMethods(picked?.id ?? 0),
    queryFn: () => api.get<UserPaymentMethodsResponse>(`/users/${picked?.id ?? 0}/payment-methods`),
    enabled: picked !== null,
  })
  // Read anew whenever a list changes (their page's key): the add waits for the fresh answer, never an old one — nor
  // goes while it failed (said, with a retry): what it says it saw (`expected_rule`) is always their rule as read.
  const looking = picked !== null && theirs.isFetching
  const theirsFailure = useReadFailure(theirs, picked?.id ?? null)
  const known = picked !== null && !looking && !theirs.isError && theirs.data !== undefined
  const current = known ? theirs.data?.methods.find((row) => row.id === method.id) : undefined
  const moving = current?.rule === other ? current : undefined
  const already = current?.rule === rule ? current : undefined
  // One already on this list, once read: their note in the field, to change (state adjusted during render, per pick).
  const [filled, setFilled] = useState<number | null>(null)
  if (picked !== null && already !== undefined && filled !== picked.id) {
    setFilled(picked.id)
    setNote(already.note ?? '')
  }
  const unchanged = already !== undefined && note.trim() === (already.note ?? '')
  const add = useMutation({
    mutationFn: (customer: UserRow) => {
      const written = note.trim()
      // Their note sent only when written — for one already here, when changed (blank then takes it off).
      const sent = already !== undefined ? (unchanged ? {} : { note: written }) : written === '' ? {} : { note: written }
      return api.post(`/payment-methods/${method.id}/users`, { user_id: customer.id, rule, ...sent, expected_rule: current?.rule ?? null })
    },
    meta: { quiet: true, invalidates: changedBy(method) },
    onSuccess: ({ user }) => {
      toast.success(already === undefined ? `${userLabel(user.user)} به ${words.title} «${method.label}» اضافه شد` : `یادداشت ${userLabel(user.user)} در ${words.title} «${method.label}» ذخیره شد`)
      onDone()
    },
    onError: (error, customer) => {
      // Moved meanwhile: said under the form, their rules and the lists read again for another look.
      if (!movedMeanwhile(error, 'expected_rule')) return
      void queryClient.invalidateQueries({ queryKey: queryKeys.userPaymentMethods(customer.id) })
      for (const queryKey of changedBy(method)) void queryClient.invalidateQueries({ queryKey })
    },
  })
  // From the press on — «افزودن» or Enter: a second add sent before the first shows running would be refused as the customer moved.
  const { press } = usePressHold()
  // A note written and not saved is not dropped with the dialog without a question; one only filled in is no draft.
  useUnsavedGuard(!add.isPending && (already !== undefined ? !unchanged : picked !== null && note.trim() !== ''))
  const failure = add.error instanceof ApiError ? add.error : null
  const placed = failure?.field('user_id') ?? failure?.field('note')
  const send = () => {
    if (picked !== null && known && !unchanged) press(() => add.mutate(picked))
  }

  return (
    <div onKeyDown={holdEnter()} className="grid gap-3 rounded-lg border border-border bg-fill p-3">
      <CustomerPicker
        id={`${ids}-customer`}
        picked={picked}
        onPick={(customer) => {
          add.reset()
          setPicked(customer)
          // A note filled in from the one picked before is theirs, not the next one's.
          if (filled !== null) {
            setFilled(null)
            setNote('')
          }
        }}
        mark={(customer) => (listed?.has(customer.id) ? ALREADY : undefined)}
        error={failure?.field('user_id')}
      />
      {picked !== null && <ReadFailure what="قاعده‌های این مشتری" failure={theirsFailure} />}
      {picked !== null && already !== undefined && (
        <Callout tone="info" icon={Info} role="status" className="text-footnote">
          {userLabel(picked)} {ALREADY}؛ یادداشتش را اینجا عوض کنید، یا انصراف بزنید تا همان‌طور بماند.
        </Callout>
      )}
      {picked !== null && (
        <div className="grid gap-1.5" onKeyDown={holdEnter(send)}>
          <Label htmlFor={`${ids}-note`}>چرا</Label>
          <NoteLine
            id={`${ids}-note`}
            max={RULE_NOTE_MAX}
            value={note}
            onChange={(event) => setNote(event.target.value)}
            placeholder={words.placeholder}
            aria-invalid={failure?.field('note') !== undefined}
            aria-describedby={failure?.field('note') === undefined ? undefined : `${ids}-note-error`}
          />
          {failure?.field('note') !== undefined && (
            <p id={`${ids}-note-error`} className="text-footnote text-danger">
              {failure.field('note')}
            </p>
          )}
        </div>
      )}
      {picked !== null && moving !== undefined && (
        <Callout tone="warning" icon={TriangleAlert} role="status" className="text-footnote">
          {userLabel(picked)} الان در {RULE_LISTS[other].title} است و از آن به این لیست می‌رود{moving.note === null ? '.' : `؛ یادداشتش («${moving.note}») با یادداشت تازه عوض می‌شود.`}
        </Callout>
      )}
      <FormError message={add.error !== null && placed === undefined ? messageOf(add.error, 'expected_rule') : null} failure={add.error} />
      <div className="flex flex-wrap justify-end gap-2">
        <Button type="button" size="sm" variant="ghost" onClick={onDone} aria-disabled={add.isPending}>
          انصراف
        </Button>
        <Button type="button" size="sm" variant={rule === 'block' ? 'danger-outline' : 'default'} busy={add.isPending} aria-disabled={!known || unchanged} onClick={send}>
          {already === undefined ? `افزودن به ${words.title}` : 'ذخیره یادداشت'}
        </Button>
      </div>
    </div>
  )
}
