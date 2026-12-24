import { useEffect, useRef, useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { api, ApiError, stateChanged, unanswered } from '@/lib/api'
import type { SubscriptionRow } from '@/lib/api-types'
import { messageOf } from '@/lib/failure'
import { queryKeys } from '@/lib/query-keys'
import { useUnloadGuard } from '@/lib/use-unsaved-guard'

/** How one service of the batch stands. */
export type Outcome =
  { state: 'moving' } | { state: 'asking' } | { state: 'moved'; server: string; left: boolean } | { state: 'failed'; message: string } | { state: 'unknown' } | { state: 'cancelled' }

/** The batch waits on the admin: a previous server failed. */
export interface Question {
  subscription: SubscriptionRow
  reason: string
  /** Services later in the batch on the same previous server — the answer covers them too. */
  others: number
}

/**
 * How one service's move went: moved, or the step that failed and why. `leave` is the server refusing to leave the
 * client on the old panel (an agent's shop may only while that panel is out of reach), `limit` its limit on panel work
 * (a 429). `unknown`: no answer came, and it may have moved all the same.
 */
type Result = { step: 'moved' | 'unknown' } | { step: 'previous' | 'target' | 'leave' | 'limit' | 'service'; message: string }

/** Reads refreshed once a batch is over: the list (a client found gone is marked deleted), the servers' counts, the dashboard. */
const BATCH_CHANGES = [queryKeys.subscriptions, queryKeys.serverChoices, queryKeys.dashboards]

/**
 * Runs a move batch — one request per service, in order — and is the single source of what the move dialog shows.
 *
 * - An old server that does not answer pauses the batch on `question` (answered with `reply`): carry on without
 *   deleting from it (the rest on that server follow suit) or cancel.
 * - A target that refuses a service stops the batch (`stopped`), as the limit on panel work does: the next would fail the
 *   same way.
 * - No answer stops it too: that service is not known to have moved (`unknown`), and those after it are left as they are.
 * - Leaving the page stops after the service under way (a pending question counts as «لغو»); closing the tab asks first.
 * - The batch is one mutation, so BATCH_CHANGES are read again once it is over. A new `subscriptions` starts afresh.
 */
export function useMoveBatch(subscriptions: SubscriptionRow[] | null, onMoved: (subscription: SubscriptionRow) => void) {
  const [opened, setOpened] = useState(subscriptions)
  const [target, setTarget] = useState('')
  const [outcomes, setOutcomes] = useState<Record<number, Outcome>>({})
  const [stopped, setStopped] = useState<SubscriptionRow | null>(null)
  const [question, setQuestion] = useState<Question | null>(null)
  // Read by the running loop between two services: a stop asked meanwhile, the admin's answer to the question.
  const stop = useRef(false)
  const answer = useRef<((skip: boolean) => void) | null>(null)
  useEffect(
    () => () => {
      stop.current = true
      answer.current?.(false)
      answer.current = null
    },
    [],
  )

  // A new opening (state adjusted during render, React's way to follow a prop).
  if (opened !== subscriptions) {
    setOpened(subscriptions)
    setTarget('')
    setOutcomes({})
    setStopped(null)
    setQuestion(null)
  }

  // The server says which may move (an active one, off a server that sells no packages), and one already on the target has
  // nowhere to go (unless its last move was cut short: it is made anew there): the rest of a selection stays put.
  const movable = (subscriptions ?? []).filter((s) => s.actions.move)
  const queue = movable.filter((s) => String(s.server.id) !== target || s.move_cut_short)

  const record = (id: number, outcome: Outcome) => setOutcomes((current) => ({ ...current, [id]: outcome }))

  /** Pause the batch until the admin answers: true = carry on without the previous server. */
  const ask = (next: Question) =>
    new Promise<boolean>((resolve) => {
      answer.current = resolve
      setQuestion(next)
    })

  /** One request. A previous server that failed is not recorded yet: the admin is asked first. */
  const moveOne = async (subscription: SubscriptionRow, leavePrevious: boolean): Promise<Result> => {
    record(subscription.id, { state: 'moving' })
    try {
      const { subscription: fresh } = await api.post(`/subscriptions/${subscription.id}/move`, { server_id: Number(target), leave_previous: leavePrevious })
      record(subscription.id, { state: 'moved', server: fresh.server.name, left: leavePrevious })
      onMoved(fresh)
      return { step: 'moved' }
    } catch (error) {
      if (unanswered(error)) {
        record(subscription.id, { state: 'unknown' })
        return { step: 'unknown' }
      }
      const field = (name: string) => (error instanceof ApiError ? error.field(name) : undefined)
      const previous = field('previous')
      if (previous !== undefined && !leavePrevious) return { step: 'previous', message: previous }
      // The target refusing it (or not answering) refuses the next one too, as the limit on panel work does (429), and a
      // refusal to leave the client on the previous server refuses the rest of that server's; anything else is this
      // service's own.
      const refused = field('server_id') ?? field('target')
      const message = refused ?? previous ?? messageOf(error, 'status')
      record(subscription.id, { state: 'failed', message })
      const limited = error instanceof ApiError && error.status === 429
      return { step: refused !== undefined ? 'target' : limited ? 'limit' : leavePrevious && stateChanged(error) ? 'leave' : 'service', message }
    }
  }

  // One batch at a time, from the press on: a second press before React shows the first held starts nothing.
  const flying = useRef(false)

  // The batch, start to end — done, stopped or cancelled there. Every service's failure is its outcome's: the batch
  // itself fails at nothing.
  const batch = useMutation({
    mutationFn: async () => {
      stop.current = false
      setStopped(null)
      // Previous servers the admin chose to leave out: the rest of the batch on them goes without asking again.
      const leftOut = new Set<number>()
      for (const [index, subscription] of queue.entries()) {
        if (stop.current) break
        const from = subscription.server.id
        let result = await moveOne(subscription, leftOut.has(from))
        if (result.step === 'previous') {
          record(subscription.id, { state: 'asking' })
          const others = queue.slice(index + 1).filter((s) => s.server.id === from).length
          if (!(await ask({ subscription, reason: result.message, others }))) {
            record(subscription.id, { state: 'cancelled' })
            break
          }
          leftOut.add(from)
          result = await moveOne(subscription, true)
        }
        if (result.step === 'unknown') break
        if (result.step === 'target' || result.step === 'limit' || result.step === 'leave') {
          setStopped(subscription)
          break
        }
      }
    },
    meta: { invalidates: BATCH_CHANGES },
    onSettled: () => {
      flying.current = false
    },
  })
  const running = batch.isPending
  useUnloadGuard(running)

  const tally = (state: Outcome['state']) => queue.filter((s) => outcomes[s.id]?.state === state).length

  return {
    target,
    setTarget,
    /** The services of the selection that may move, and those of them not on the target already. */
    movable,
    queue,
    outcomes,
    running,
    started: Object.keys(outcomes).length > 0,
    moved: tally('moved'),
    failed: tally('failed'),
    cancelled: tally('cancelled') > 0,
    /** The service whose refusal stopped the batch (the target's, the limit on panel work, or the previous server's to be left out): its outcome says why. */
    stopped,
    /** The service the batch stopped at because no answer came: nobody knows whether it moved. */
    unknown: queue.find((s) => outcomes[s.id]?.state === 'unknown') ?? null,
    question,
    start: () => {
      if (flying.current) return
      flying.current = true
      batch.mutate()
    },
    /** Stop after the service under way. */
    stopAfterThis: () => {
      stop.current = true
    },
    /** The answer to the question: true = carry on without the previous server. */
    reply: (skip: boolean) => {
      setQuestion(null)
      answer.current?.(skip)
      answer.current = null
    },
  }
}

export type MoveBatch = ReturnType<typeof useMoveBatch>
