import { describe, expect, it } from 'vitest'
import { problemOf, readProblemOf } from '@/apps/app/lib/store'
import { ApiError } from '@/lib/api'

/* What the mini app tells a customer of a failure (lib/store's problemOf, and readProblemOf for a read). */

describe('the words of a read that failed', () => {
  it('say it waits for the connection while offline, where a write asks to be sent again', () => {
    const offline = new ApiError(0, 'No answer', {}, { offline: true, foreign: true })

    expect(readProblemOf(offline)).toBe('اینترنت وصل نیست؛ وصل که شد، خودکار دوباره امتحان می‌شود.')
    expect(problemOf(offline)).toBe('اینترنت وصل نیست؛ اتصال را بررسی کنید و دوباره تلاش کنید.')
  })

  it('are those of any other failure otherwise', () => {
    const silent = new ApiError(0, 'No answer', {}, { offline: false, foreign: true })

    expect(readProblemOf(silent)).toBe(problemOf(silent))
    expect(readProblemOf(new ApiError(422, 'این پلن فروخته نمی‌شود.'))).toBe('این پلن فروخته نمی‌شود.')
  })
})

describe('the words of a failure', () => {
  it('never send a customer whose session ended to a sign-in page the app has none of', () => {
    const ended = problemOf(new ApiError(401, 'برای دسترسی باید وارد شوید.', {}, { challenge: 'Bearer' }))

    expect(ended).toBe('ورود شما به فروشگاه تازه می‌شود؛ چند لحظه دیگر دوباره امتحان کنید.')
  })

  it('are the shop’s own for a refusal: launch data it did not take is no ended session', () => {
    expect(problemOf(new ApiError(401, 'ورود تایید نشد.'))).toBe('ورود تایید نشد.')
    expect(problemOf(new ApiError(422, 'این پلن فروخته نمی‌شود.'))).toBe('این پلن فروخته نمی‌شود.')
  })

  it('carry the request’s id beside a failure of the server alone', () => {
    expect(problemOf(new ApiError(500, 'خطا', {}, { requestId: 'ab12' }))).toBe('خطا (کد پیگیری: ab12)')
    expect(problemOf(new ApiError(409, 'خطا', {}, { requestId: 'ab12' }))).toBe('خطا')
  })
})
