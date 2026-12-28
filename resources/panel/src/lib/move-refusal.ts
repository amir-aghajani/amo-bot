import { ApiError } from '@/lib/api'
import { messageOf } from '@/lib/failure'

/**
 * Whose a refused move is, and why: `previous` its previous server failed (the admin is asked whether to leave it out),
 * `target` the server moved to (it takes no service, or failed), `limit` the shop's limit on panel work (a 429), `leave`
 * the previous server, which answers and so may not be left out, `service` that one service's own.
 */
export interface MoveRefusal {
  step: 'previous' | 'target' | 'limit' | 'leave' | 'service'
  message: string
}

/**
 * Reads a refused move by the field the server names (SubscriptionActions::move() on the PHP side): in a batch the
 * target's, the limit's and `leave` meet later services too and stop it, the service's own (`status`) never does.
 * `leavePrevious`: the move was asked with its previous server left out.
 */
export function moveRefusal(error: unknown, leavePrevious: boolean): MoveRefusal {
  const field = (name: string) => (error instanceof ApiError ? error.field(name) : undefined)
  const previous = field('previous')
  if (previous !== undefined && !leavePrevious) return { step: 'previous', message: previous }
  const target = field('server_id') ?? field('target')
  if (target !== undefined) return { step: 'target', message: target }
  const leave = field('leave_previous')
  if (leave !== undefined) return { step: 'leave', message: leave }
  return { step: error instanceof ApiError && error.status === 429 ? 'limit' : 'service', message: previous ?? messageOf(error, 'status') }
}
