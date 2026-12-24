import { CONFIRM_MOST, fitText } from '@/apps/app/telegram/webapp'
import type { StoreRenewal } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatBytes, formatDays, formatNumber } from '@/lib/format'

/* A renewal's words outside its screen's markup: what the pay tap asks first when it replaces renewals ahead. */

/** What a renewal replaces (the preview's `replaces`): the renewals ahead it drops. */
type Replaces = NonNullable<StoreRenewal['replaces']>

/** What the renewals ahead give the service that goes with them: their days and their traffic, each when there is any. */
export function replacedGives(replaces: Replaces): string {
  return [...(replaces.days > 0 ? [formatDays(replaces.days)] : []), ...(replaces.bytes > 0 ? [formatBytes(replaces.bytes)] : [])].join(' و ')
}

/**
 * The question the pay tap asks of a renewal that replaces renewals ahead, as plain words for a confirm box
 * (telegram/webapp's confirmBox): what it replaces — their plans, each set apart (a Latin name whole in a Persian
 * sentence), and what they give —, that their time and traffic go and their money is not given back. Within `most`
 * characters: the plans' names are cut to fit, never the rest of it.
 */
export function replacesQuestion(replaces: Replaces, most: number = CONFIRM_MOST): string {
  const several = replaces.count > 1
  const gives = replacedGives(replaces)
  const head = `این تمدید جایگزین ${several ? `${formatNumber(replaces.count)} تمدید قبلی` : 'تمدید قبلی'} (`
  const tail = `${gives === '' ? '' : `؛ ${gives}`}) می‌شود؛ زمان و حجم ${several ? 'آن‌ها' : 'آن'} حذف می‌شود و ${several ? 'مبلغشان' : 'مبلغش'} برنمی‌گردد. ادامه می‌دهید؟`

  return `${head}${planNames(replaces.plans, most - head.length - tail.length)}${tail}`
}

/** The plans' names joined, each in its isolate, within `room` characters: the one that does not fit cut, the rest left out. */
function planNames(plans: string[], room: number): string {
  // Two characters of each name are its isolate's marks; one is kept for a closing «…».
  const fits = room - 1
  let shown = ''
  for (const [index, plan] of plans.entries()) {
    const separator = index === 0 ? '' : '، '
    const whole = `${separator}${isolate(plan)}`
    if (shown.length + whole.length <= fits) {
      shown += whole
      continue
    }
    const left = fits - shown.length - separator.length - 2

    return left > 1 ? `${shown}${separator}${isolate(fitText(plan, left))}` : `${shown}…`
  }

  return shown
}
