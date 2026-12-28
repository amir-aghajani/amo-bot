import { describe, expect, it } from 'vitest'
import { ApiError } from '@/lib/api'
import { moveRefusal } from '@/lib/move-refusal'

/** What the server refuses a move with: its status, and its words under a field (none: about nothing in particular). */
const refusal = (status: number, field?: string) => new ApiError(status, 'خطا', field === undefined ? {} : { [field]: [`دلیل ${field}`] })

describe('a refused move in a batch', () => {
  it('is the target’s or the panel work’s limit, and stops the batch, when every later service would meet it', () => {
    expect(moveRefusal(refusal(422, 'server_id'), false)).toEqual({ step: 'target', message: 'دلیل server_id' })
    expect(moveRefusal(refusal(502, 'target'), true)).toEqual({ step: 'target', message: 'دلیل target' })
    expect(moveRefusal(refusal(429), false).step).toBe('limit')
  })

  it('is the previous server’s, not to be left out, only under its own field', () => {
    expect(moveRefusal(refusal(422, 'leave_previous'), true)).toEqual({ step: 'leave', message: 'دلیل leave_previous' })
  })

  it('is the service’s own under `status`, whether or not its previous server is left out: the batch goes on', () => {
    for (const left of [false, true]) expect(moveRefusal(refusal(422, 'status'), left)).toEqual({ step: 'service', message: 'دلیل status' })
    expect(moveRefusal(refusal(404), true).step).toBe('service')
  })

  it('asks about a previous server that failed, once: one left out already is not asked about again', () => {
    expect(moveRefusal(refusal(502, 'previous'), false)).toEqual({ step: 'previous', message: 'دلیل previous' })
    expect(moveRefusal(refusal(502, 'previous'), true)).toEqual({ step: 'service', message: 'دلیل previous' })
  })
})
