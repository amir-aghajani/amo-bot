import { useContext } from 'react'
import { MiniAppSavedContext } from '@/components/mini-app/mini-app-query'
import { api } from '@/lib/api'
import type { MiniAppSettings, MiniAppSettingsRequest, MiniAppSettingsResponse } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'
import { trimmed } from '@/lib/use-form'
import { useSettingsGroup, type SettingsGroup } from '@/lib/use-settings-group'

/**
 * One mini-app-settings card as a settings group: its save PATCHes the card's own fields (`request`), and `dirty` is
 * whatever that PATCH would change. The answer — the app, and why the bot's menu button was not set when it was not —
 * replaces the page's read, which the card follows; another card's save leaves this draft alone. The page is told a card
 * saved (MiniAppSavedContext).
 */
export function useMiniAppGroup<T extends object>(miniApp: MiniAppSettings, draftOf: (miniApp: MiniAppSettings) => T, request: (values: T) => MiniAppSettingsRequest): SettingsGroup<T> {
  const told = useContext(MiniAppSavedContext)
  const group = useSettingsGroup({
    save: (body) => api.patch('/mini-app', body),
    request,
    queryKey: queryKeys.miniApp,
    apply: (_current: MiniAppSettingsResponse | undefined, answer: MiniAppSettingsResponse) => answer,
    initial: draftOf(miniApp),
    saved: 'تنظیمات مینی‌اپ ذخیره شد',
    reads: (values) => trimmed(request(values)),
  })

  const save = async (): Promise<boolean> => {
    const saved = await group.save()
    if (saved) told()
    return saved
  }

  return { ...group, save }
}
