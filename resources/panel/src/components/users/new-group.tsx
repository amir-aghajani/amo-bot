import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { focusOnceShown } from '@/components/form-footer'
import { useHoldOpen } from '@/components/modal'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { api } from '@/lib/api'
import type { CustomerGroupRow, CustomerGroupsResponse } from '@/lib/api-types'
import { blank } from '@/lib/blank'
import { isolate } from '@/lib/direction'
import { queryKeys } from '@/lib/query-keys'
import { useForm } from '@/lib/use-form'
import { useUnsavedGuard } from '@/lib/use-unsaved-guard'
import { cn } from '@/lib/utils'

/**
 * What else a group written refetches — the customers' rows, the card-to-card cards, the loyalty tiers and the cashback
 * rules name groups, and a group's delete takes its cashback rules with it: the groups section's (groups-list), the users
 * list's add, and «گروه تازه»'s.
 */
export const GROUP_WRITES = [queryKeys.users, queryKeys.paymentMethods, queryKeys.loyaltyTiers, queryKeys.cashbackRules]

/** What a save of the form around the row says while a name waits in it, not added. */
const waiting = (name: string) => `گروه «${isolate(name.trim())}» هنوز اضافه نشده؛ «افزودن» یا «انصراف» را بزنید.`

/** The tab that shows `panel` (page-tabs' tabPanel() names it); null when it is no tab's panel, or is itself out of sight. */
function tabOf(panel: HTMLElement): HTMLElement | null {
  if (panel.getAttribute('role') !== 'tabpanel' || panel.parentElement?.closest('[hidden], [inert]')) return null
  return document.getElementById(panel.getAttribute('aria-labelledby') ?? '')
}

/**
 * A group just made, into the cached list at once — in the list's order (`sort`, then id: a new one's `sort` is the
 * shop's highest, so it comes last) —, then the list read again. An unread list is left to its read.
 */
export function useGroupAdded(): (group: CustomerGroupRow) => void {
  const queryClient = useQueryClient()

  return (group) => {
    queryClient.setQueryData<CustomerGroupsResponse>(queryKeys.customerGroups, (current) => {
      if (!current) return current
      const groups = [...current.groups.filter((row) => row.id !== group.id), group]
      groups.sort((a, b) => a.sort - b.sort || a.id - b.id)
      return { ...current, groups }
    })
    void queryClient.invalidateQueries({ queryKey: queryKeys.customerGroups })
  }
}

interface NewGroupProps {
  /** Made: the group, already in the cached list — the picker selects it. */
  onCreated: (group: CustomerGroupRow) => void
  className?: string
}

/**
 * «گروه تازه» in a customer-group picker (before its boxes, under its select): a row to name a group and add it there
 * and then, without leaving the form for «گروه‌ها». Not a form of its own (it sits inside one): Enter in the name adds,
 * Escape anywhere in the row gives up — neither reaching the form or the dialog around it —, and while a name waits in
 * it, not added, the form's own save is held, the focus back in the name saying so — its tab shown first. Its switches start off. Closed
 * again, the focus goes back to the control. No toast: the group shows ticked or picked right there, and on a phone a
 * toast would cover the sheet's save; a hidden status line tells a screen reader instead.
 */
export function NewGroup({ onCreated, className }: NewGroupProps) {
  const [open, setOpen] = useState(false)
  const [said, setSaid] = useState('')
  const control = useRef<HTMLButtonElement>(null)
  // The row closed: the control, back in its place, takes the focus again.
  const back = useRef(false)
  useEffect(() => {
    if (open || !back.current) return
    back.current = false
    control.current?.focus()
  }, [open])
  const close = () => {
    back.current = true
    setOpen(false)
  }

  // First in both states, so the live region stays the same element while the row opens and closes.
  const status = (
    <span aria-live="polite" className="sr-only">
      {said}
    </span>
  )

  if (!open) {
    return (
      <>
        {status}
        <Button ref={control} variant="ghost" size="sm" icon={Plus} onClick={() => setOpen(true)} className={cn('justify-self-start', className)}>
          گروه تازه
        </Button>
      </>
    )
  }

  return (
    <>
      {status}
      <NewGroupRow
        className={className}
        onCancel={close}
        onCreated={(group) => {
          setSaid(`گروه «${group.name}» اضافه شد`)
          close()
          onCreated(group)
        }}
      />
    </>
  )
}

/**
 * The name, «افزودن» and «انصراف»; the server's refusal under the name, or that the form's save waits for it. A request
 * under way holds the dialog open.
 */
function NewGroupRow({ onCreated, onCancel, className }: { onCreated: (group: CustomerGroupRow) => void; onCancel: () => void; className?: string }) {
  const id = useId()
  const input = useRef<HTMLInputElement>(null)
  const added = useGroupAdded()
  const { values, set, error, formError, busy, submit } = useForm({ name: '' })
  // The latest host's handler once the answer comes: what it ticks may have changed meanwhile.
  const created = useRef(onCreated)
  useEffect(() => {
    created.current = onCreated
  })
  // Gone before the answer (its card removed meanwhile): the group is listed, but handed to no one — the last handler
  // holds the host's values from before, and would bring them back.
  const mounted = useRef(false)
  useEffect(() => {
    mounted.current = true
    return () => {
      mounted.current = false
    }
  }, [])
  const waits = !blank(values.name)
  // The form's save refused for the name waiting: said until it is typed on.
  const [held, setHeld] = useState(false)
  useHoldOpen(busy)
  useUnsavedGuard(waits && !busy)
  const refusal = held ? waiting(values.name) : (error('name') ?? formError)

  // While a name waits, the form around the row does not save — it would go without the group, the name dropped: the
  // focus comes back to the name instead, saying so. Caught on the form itself, before React's onSubmit (on the root),
  // and the browser's own submit with it. Of two rows waiting, the first caught takes the focus. In a tab not shown, its
  // tab is pressed first. A row out of sight otherwise could say nothing nor take the focus: the save goes as it would.
  useEffect(() => {
    const form = input.current?.form
    if (!waits || !form) return
    let stopWaiting = () => {}
    const hold = (event: Event) => {
      const name = input.current
      const panel = name?.closest<HTMLElement>('[hidden], [inert]') ?? null
      const tab = panel === null ? null : tabOf(panel)
      if (name === null || (panel !== null && tab === null)) return
      const first = !event.defaultPrevented
      event.preventDefault()
      event.stopPropagation()
      setHeld(true)
      if (!first) return
      tab?.click()
      stopWaiting = focusOnceShown(name, panel === null ? [] : [panel])
    }
    form.addEventListener('submit', hold)
    return () => {
      stopWaiting()
      form.removeEventListener('submit', hold)
    }
  }, [waits])

  const add = async () => {
    if (busy) return
    setHeld(false)
    const data = await submit(() => api.post('/customer-groups', { name: values.name }), { invalidates: GROUP_WRITES })
    if (!data) {
      // The server's words, not a save's pressed meanwhile.
      setHeld(false)
      input.current?.focus()
      return
    }
    added(data.group)
    if (mounted.current) created.current(data.group)
  }

  // Enter adds — not the surrounding form's submit.
  const onNameKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key !== 'Enter' || event.nativeEvent.isComposing) return
    event.preventDefault()
    void add()
  }
  // Escape anywhere in the row — the name or a button — gives up; taken, so the dialog around it is sent no cancel.
  const onRowKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
    if (event.key !== 'Escape' || event.nativeEvent.isComposing) return
    event.preventDefault()
    if (!busy) onCancel()
  }

  return (
    <div role="group" aria-labelledby={`${id}-label`} onKeyDown={onRowKeyDown} className={cn('grid gap-1.5 rounded-lg border border-border p-3', className)}>
      <Label id={`${id}-label`} htmlFor={`${id}-name`}>
        نام گروه تازه
      </Label>
      <div className="flex flex-wrap items-center gap-2">
        <Input
          ref={input}
          id={`${id}-name`}
          value={values.name}
          onChange={(event) => {
            setHeld(false)
            set('name', event.target.value)
          }}
          onKeyDown={onNameKeyDown}
          placeholder="VIP"
          autoComplete="off"
          aria-invalid={refusal !== null}
          aria-describedby={refusal ? `${id}-error ${id}-hint` : `${id}-hint`}
          className="flex-1 basis-40"
          autoFocus
        />
        <span className="flex gap-2">
          {/* As tall as the name on a phone. */}
          <Button size="sm" icon={Plus} busy={busy} onClick={() => void add()} className="max-md:h-11">
            افزودن
          </Button>
          <Button size="sm" variant="ghost" aria-disabled={busy || undefined} onClick={onCancel} className="max-md:h-11">
            انصراف
          </Button>
        </span>
      </div>
      {refusal && (
        <p id={`${id}-error`} className="text-footnote text-danger">
          {refusal}
        </p>
      )}
      <p id={`${id}-hint`} className="text-footnote text-muted-foreground">
        گروه تازه «همکار» نیست و «زیرمجموعه‌ها هم عضو شوند» هم برایش خاموش است؛ هر دو را بعدا در بخش «گروه‌ها» می‌شود روشن کرد.
      </p>
    </div>
  )
}
