import { api } from '@/lib/api'
import type { SecretState, Website, WebsiteRequest, WebsiteResponse } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'
import { trimmed } from '@/lib/use-form'
import { useSettingsGroup, type SettingsGroup } from '@/lib/use-settings-group'

/**
 * A secret the website keeps, as its field (SecretField) shows it: nothing of it comes back, so its placeholder only says
 * one is stored, masked as the server masks a password it never shows (SecretField says what leaving it blank does).
 */
export function keptSecret(kept: boolean): SecretState {
  return { set: kept, hint: kept ? '••••••••' : '' }
}

/**
 * One website-settings card as a settings group: its save PATCHes the card's own fields (`request`), and `dirty` is
 * whatever that PATCH would change. The answered website replaces the page's read, which the card follows; another
 * card's save leaves this draft alone.
 */
export function useWebsiteGroup<T extends object>(website: Website, draftOf: (website: Website) => T, request: (values: T) => WebsiteRequest): SettingsGroup<T> {
  return useSettingsGroup({
    save: (body) => api.patch('/website', body),
    request,
    queryKey: queryKeys.website,
    apply: (_current: WebsiteResponse | undefined, answer: WebsiteResponse) => answer,
    initial: draftOf(website),
    saved: 'تنظیمات وب‌سایت ذخیره شد',
    reads: (values) => trimmed(request(values)),
  })
}
