import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ConfirmModal } from '@/components/confirm-modal'
import { ErrorState } from '@/components/error-state'
import { useReadFailure } from '@/components/page'
import { methodState, RULE_LISTS, RULE_NOTE_MAX } from '@/components/payments/access-rules'
import { Reviewer } from '@/components/reviewer'
import { StatusBadge } from '@/components/status-badge'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { userLabel } from '@/components/user-identity'
import { api, ApiError } from '@/lib/api'
import type { MethodRule, UserPaymentMethod, UserPaymentMethodsResponse, UserRow } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { formatDate, formatNumber, timeAgo } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { cn } from '@/lib/utils'

/** A customer's rule on a method as the buttons under it hold it: none («پیش‌فرض») or one of the two lists. */
type Choice = MethodRule | 'none'

const CHOICES: { value: Choice; label: string }[] = [
  { value: 'none', label: 'پیش‌فرض' },
  { value: 'allow', label: 'مجاز' },
  { value: 'block', label: 'مسدود' },
]

/** A rule to set: the method — as the card shows it, its rule then sent as `expected_rule` —, the rule, and the note it goes with. */
interface RuleChange {
  method: UserPaymentMethod
  rule: MethodRule | null
  note?: string
}

/** A refusal saying the customer's rule changed since the card was read (another admin moved them): read again, not retried. */
function movedMeanwhile(error: unknown): boolean {
  return error instanceof ApiError && error.field('expected_rule') !== undefined
}

/** A choice asked first: «مسدود» (with a note), or leaving «مسدود» for «مجاز» or «پیش‌فرض». */
interface Asked {
  method: UserPaymentMethod
  choice: Choice
}

/**
 * «روش‌های پرداخت» on a customer's page: how old their account is, and each of the shop's methods (the wallet aside) with
 * whether it is offered to them now and why — switched off, their account too young, blocked, allowed (and what that
 * lets them past) — and their rule on it, set here by a press, never by moving along the buttons: «مجاز» puts them on
 * its allow list at once, «مسدود» on its block list once a note is asked (why: a fake receipt), «پیش‌فرض» takes them
 * off both; leaving «مسدود» is asked first (a fraud case let back in). Support spots a fake receipt here. Each change
 * says the rule the card showed (`expected_rule`): one another admin changed meanwhile is refused, said, and read again —
 * a block is never lifted unseen. Every panel may manage payments, so the card is always there.
 */
export function PaymentRulesCard({ customer }: { customer: UserRow }) {
  const queryClient = useQueryClient()
  const key = queryKeys.userPaymentMethods(customer.id)
  const read = useQuery({ queryKey: key, queryFn: () => api.get<UserPaymentMethodsResponse>(`/users/${customer.id}/payment-methods`) })
  const failure = useReadFailure(read)
  const [asked, setAsked] = useState<Asked | null>(null)
  const change = useMutation({
    mutationFn: ({ method, rule, note }: RuleChange) => api.put(`/users/${customer.id}/payment-methods/${method.id}`, { rule, ...(note ? { note } : {}), expected_rule: method.rule }),
    // The methods' counts and their lists in the methods' dialogs move with it.
    meta: { quiet: true, invalidates: [queryKeys.paymentMethods, queryKeys.everyPaymentMethodUsers] },
    onSuccess: (answer, { method, rule }) => {
      queryClient.setQueryData(key, answer)
      setAsked(null)
      const name = userLabel(customer)
      toast.success(rule === null ? `${name} از لیست‌های «${method.label}» برداشته شد` : `${name} به ${RULE_LISTS[rule].title} «${method.label}» اضافه شد`)
    },
    onError: (error) => {
      // Moved meanwhile: the question asked of the old rule closes, the card is read again and says why.
      if (movedMeanwhile(error)) {
        setAsked(null)
        toast.error(messageOf(error, 'expected_rule'))
        void queryClient.invalidateQueries({ queryKey: key })
        return
      }
      // The dialog asking says why; a choice made on the card, a toast.
      if (asked === null) toast.error(messageOf(error))
    },
  })

  const data = read.data
  const choose = (method: UserPaymentMethod, choice: Choice) => {
    if (change.isPending || choice === (method.rule ?? 'none')) return
    change.reset()
    if (choice === 'block' || method.rule === 'block') setAsked({ method, choice })
    else change.mutate({ method, rule: choice === 'none' ? null : choice })
  }
  const blocking = asked !== null && asked.choice === 'block' ? asked.method : null
  const unblocking = asked !== null && asked.choice !== 'block' ? asked : null
  const close = () => {
    setAsked(null)
    change.reset()
  }

  return (
    <Card>
      <CardHeader>
        <CardHeading>
          <CardTitle>روش‌های پرداخت</CardTitle>
          <CardDescription>
            {data ? `${accountAge(data.account_days)}«مجاز» روش را حتی خاموش یا با حساب جوان به او نشان می‌دهد؛ «مسدود» هیچ‌وقت.` : 'هر روش، این‌که الان به این مشتری پیشنهاد می‌شود یا نه، و چرا.'}
          </CardDescription>
        </CardHeading>
      </CardHeader>
      <CardContent>
        {failure.error ? (
          <ErrorState variant="inline" what="روش‌های پرداخت" error={failure.error} onRetry={() => void read.refetch()} retrying={failure.retrying} />
        ) : data === undefined ? (
          <Skeleton className="h-24 w-full rounded-lg" aria-busy="true" aria-label="در حال بارگذاری روش‌های پرداخت" />
        ) : data.methods.length === 0 ? (
          <p className="text-body text-muted-foreground">فروشگاه جز کیف پول روش پرداختی ندارد.</p>
        ) : (
          <ul className="grid divide-y divide-border">
            {data.methods.map((method) => {
              // The buttons show the rule being set while it saves.
              const pending = change.isPending && change.variables.method.id === method.id ? change.variables.rule : undefined
              const shown: Choice = (pending === undefined ? method.rule : pending) ?? 'none'
              return (
                <li key={method.id} className="grid gap-2 py-3 first:pt-0 last:pb-0">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="min-w-0 font-medium break-words text-foreground">{method.label}</span>
                    <StatusBadge status={methodState(method, data.account_days)} />
                  </div>
                  {method.rule !== null && <RuleLine method={method} />}
                  <RuleButtons label={`قاعده ${method.label} برای این مشتری`} shown={shown} busy={change.isPending} onChoose={(choice) => choose(method, choice)} />
                </li>
              )
            })}
          </ul>
        )}
      </CardContent>

      <ConfirmModal
        open={blocking !== null}
        onClose={close}
        title={`مسدود کردن «${blocking?.label ?? ''}»`}
        description={`${userLabel(customer)} به لیست سیاه این روش اضافه می‌شود: دیگر آن را نمی‌بیند، رسیدش برای پرداخت باز این روش پذیرفته نمی‌شود و هیچ رسید یا واریزی از او خودکار تایید نمی‌شود.`}
        confirmLabel="مسدود کردن"
        destructive
        pending={change.isPending}
        note={{ label: 'چرا', placeholder: RULE_LISTS.block.placeholder, max: RULE_NOTE_MAX }}
        error={change.error === null ? null : messageOf(change.error, 'note')}
        onConfirm={(note) => blocking && change.mutate({ method: blocking, rule: 'block', note })}
      />
      <ConfirmModal
        open={unblocking !== null}
        onClose={close}
        title={unblocking?.choice === 'allow' ? `مجاز کردن «${unblocking.method.label}»` : `برداشتن از لیست سیاه «${unblocking?.method.label ?? ''}»`}
        description={unblocking === null ? undefined : unblockWords(userLabel(customer), unblocking)}
        confirmLabel={unblocking?.choice === 'allow' ? 'مجاز کردن' : 'برداشتن از لیست سیاه'}
        pending={change.isPending}
        error={change.error === null ? null : messageOf(change.error)}
        onConfirm={() => unblocking && change.mutate({ method: unblocking.method, rule: unblocking.choice === 'allow' ? 'allow' : null })}
      />
    </Card>
  )
}

/** «عمر حساب: ۱۲ روز. », before the card's words; nothing for an account whose age is unknown (old enough for any rule). */
function accountAge(days: number | null): string {
  if (days === null) return ''
  return `عمر حساب: ${days === 0 ? 'کمتر از یک روز' : `${formatNumber(days)} روز`}. `
}

/** What leaving the block list lets the customer do again, with why they were put on it. */
function unblockWords(name: string, { method, choice }: Asked): string {
  const why = method.note === null ? '' : ` (چرا مسدود شده بود: «${method.note}»)`
  const after =
    choice === 'allow'
      ? 'به لیست سفید این روش می‌رود: روش را حتی وقتی خاموش است یا حسابش جوان‌تر از حداقل عمر است می‌بیند'
      : 'از لیست سیاه این روش برداشته می‌شود: اگر روش روشن باشد و حسابش به حداقل عمر رسیده باشد، دوباره آن را می‌بیند'
  return `${name}${why} ${after}، و رسیدها و واریزهای تازه‌اش دوباره می‌توانند خودکار تایید شوند؛ رسیدی که الان در بررسی است همچنان دستی بررسی می‌شود.`
}

interface RuleButtonsProps {
  label: string
  shown: Choice
  /** A rule saving: the buttons take no press meanwhile. */
  busy: boolean
  onChoose: (choice: Choice) => void
}

/**
 * The rule's three buttons, the one in force pressed (`aria-pressed`): a choice is made by a press alone — moving along
 * them with the keyboard changes nothing.
 */
function RuleButtons({ label, shown, busy, onChoose }: RuleButtonsProps) {
  return (
    <div role="group" aria-label={label} className="flex flex-wrap gap-1.5">
      {CHOICES.map(({ value, label: word }) => {
        const pressed = value === shown
        return (
          <button
            key={value}
            type="button"
            aria-pressed={pressed}
            aria-disabled={busy || undefined}
            onClick={() => !busy && onChoose(value)}
            className={cn(
              'h-7 rounded-full border px-3 text-footnote transition-colors duration-150 outline-none focus-visible:focus-ring aria-disabled:opacity-60 max-md:h-9',
              pressed
                ? value === 'block'
                  ? 'border-danger-line bg-danger-soft/60 font-medium text-danger'
                  : 'border-selected bg-info-soft/50 font-medium text-foreground'
                : 'border-border text-muted-foreground hover:bg-fill hover:text-foreground',
            )}
          >
            {word}
          </button>
        )
      })}
    </div>
  )
}

/** The customer's rule on a method: which list, why, who set it and when. */
function RuleLine({ method }: { method: UserPaymentMethod }) {
  return (
    <p className="text-footnote text-muted-foreground">
      {method.rule === 'block' ? 'در لیست سیاه' : 'در لیست سفید'}
      {method.note !== null && (
        <>
          {': '}
          <span className="break-words text-foreground">{method.note}</span>
        </>
      )}
      {method.created_by !== null && (
        <>
          {' · '}
          <Reviewer name={method.created_by} />
        </>
      )}
      {method.ruled_at !== null && (
        <>
          {' · '}
          <time dateTime={method.ruled_at} title={formatDate(method.ruled_at)}>
            {timeAgo(method.ruled_at)}
          </time>
        </>
      )}
    </p>
  )
}
