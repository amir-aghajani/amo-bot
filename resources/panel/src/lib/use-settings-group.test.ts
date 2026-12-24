import { QueryObserver } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import { toast } from 'sonner'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/lib/api'
import { queryKeys } from '@/lib/query-keys'
import { useSettingsGroup } from '@/lib/use-settings-group'
import { providers, until } from '@/test/render'
import { json, refusal, server } from '@/test/server'

/*
 * A settings card (lib/use-settings-group): its save PUTs the group and folds the answer into the screen's cache, so
 * every card sees the saved state without a read; what else shows the values is read again; a refusal stays on the card.
 * Saved, a secret is the server's: its field is blank again, its «پاک کردن» off, and the owner's password that proved
 * the save forgotten — what was typed during the save aside.
 */

interface Screen {
  settings: Record<string, unknown>
}

const WALLET = { topup_min: '50000', topup_presets: '100000,200000', topup_random_count: '0', topup_random_min: '50000', topup_random_max: '500000', topup_random_round: '1000', topup_unique_max: '0' }

function card() {
  const { client, wrapper } = providers()
  client.setQueryData<Screen>(queryKeys.botSettings, { settings: { ...WALLET, enabled: 'yes' } })
  const invalidated = vi.spyOn(client, 'invalidateQueries')
  const hook = renderHook(
    ({ initial }) =>
      useSettingsGroup({
        save: (values: typeof WALLET) => api.put('/bot/settings/wallet', values),
        queryKey: queryKeys.botSettings,
        apply: (current: Screen | undefined, result) => current && { settings: { ...current.settings, ...result.settings } },
        initial,
        saved: 'تنظیمات کیف پول ذخیره شد',
        invalidates: [queryKeys.dashboards],
      }),
    { initialProps: { initial: WALLET }, wrapper },
  )
  return { ...hook, client, invalidated }
}

beforeEach(() => {
  vi.spyOn(toast, 'success')
})

describe('a settings card', () => {
  it('saves its group, into the screen’s cache, reading again what else shows it', async () => {
    server().on('PUT', '/api/admin/bot/settings/wallet', json({ settings: { topup_min: '60000', topup_presets: '100000,200000' } }))
    const { result, client, invalidated } = card()
    act(() => result.current.set('topup_min', '60000'))

    let saved: boolean | undefined
    await act(async () => {
      saved = await result.current.save()
    })

    expect(saved).toBe(true)
    expect(server().sent('PUT', '/api/admin/bot/settings/wallet')[0]?.body).toEqual({ ...WALLET, topup_min: '60000', opened: { values: WALLET } })
    expect(client.getQueryData<Screen>(queryKeys.botSettings)?.settings).toEqual({ ...WALLET, topup_min: '60000', enabled: 'yes' })
    expect(invalidated.mock.calls.map(([filters]) => filters?.queryKey)).toEqual([queryKeys.dashboards])
    expect(toast.success).toHaveBeenCalledWith('تنظیمات کیف پول ذخیره شد')
    expect(result.current.dirty).toBe(false)
  })

  it('saved while the screen was being read again, never goes back to what that read had seen before the save', async () => {
    server().on('PUT', '/api/admin/bot/settings/wallet', json({ settings: { topup_min: '60000' } }))
    const { result, client } = card()
    // The screen's read, asked again: its first answer was made before the save, and comes after it.
    const answers = ['50000', '60000']
    const land: (() => void)[] = []
    const leave = new QueryObserver<Screen>(client, {
      queryKey: queryKeys.botSettings,
      queryFn: () => {
        const topup_min = answers.shift()
        return new Promise((resolve) => land.push(() => resolve({ settings: { ...WALLET, topup_min } })))
      },
      staleTime: 0,
    }).subscribe(() => undefined)
    act(() => result.current.set('topup_min', '60000'))
    await act(async () => {
      await result.current.save()
    })
    await act(async () => {
      for (const answer of land) answer()
    })

    await until(() => expect(client.isFetching()).toBe(0))
    expect(client.getQueryData<Screen>(queryKeys.botSettings)?.settings.topup_min).toBe('60000')
    expect(answers).toEqual([])
    leave()
  })

  it('keeps a refusal on the card and the screen’s cache as it was — nothing else read again, and no toast of the refusal', async () => {
    vi.spyOn(toast, 'error')
    server().on('PUT', '/api/admin/bot/settings/wallet', refusal(422, 'Refused.', { topup_min: ['حداقل شارژ باید بیشتر از صفر باشد.'] }))
    const { result, client, invalidated } = card()
    act(() => result.current.set('topup_min', '0'))

    let saved: boolean | undefined
    await act(async () => {
      saved = await result.current.save()
    })

    expect(saved).toBe(false)
    expect(result.current.error('topup_min')).toBe('حداقل شارژ باید بیشتر از صفر باشد.')
    expect(client.getQueryData<Screen>(queryKeys.botSettings)?.settings.topup_min).toBe('50000')
    expect(toast.success).not.toHaveBeenCalled()
    expect(toast.error).not.toHaveBeenCalled()
    expect(invalidated).not.toHaveBeenCalled()
  })

  it('keeps its draft when another card’s save hands it the same values again', () => {
    const { result, rerender } = card()
    act(() => result.current.set('topup_min', '70000'))

    rerender({ initial: { ...WALLET } })

    expect(result.current.values.topup_min).toBe('70000')
  })
})

/** A group with a secret (config.php's «پیشرفته»): the server keeps the cron token and never shows it again. */
const ADVANCED = { log_level: 'error', session_lifetime: '120', session_secure_cookie: false, http_timeout: '30', cron_token: '', clear_cron_token: false }

const ADVANCED_PUT = '/api/admin/settings/config/advanced'

function secretCard() {
  const { wrapper } = providers()
  return renderHook(
    () =>
      useSettingsGroup({
        save: (body) => api.put('/settings/config/advanced', body),
        // As the screens send a secret: only when typed.
        request: ({ cron_token, ...rest }: typeof ADVANCED) => (cron_token === '' ? rest : { ...rest, cron_token }),
        queryKey: queryKeys.configSettings,
        apply: (_current: unknown, result: unknown) => result,
        // The server's copy holds no secret, before the save and after it alike.
        initial: ADVANCED,
        saved: 'تنظیمات پیشرفته ذخیره شد',
      }),
    { wrapper },
  )
}

describe('a settings card with a secret', () => {
  it('blanks the secret once it is saved: never kept to be shown again, nor sent with the next save', async () => {
    server().on('PUT', ADVANCED_PUT, json({}))
    const { result } = secretCard()
    act(() => result.current.set('cron_token', 'a1b2c3d4e5f6'))

    await act(async () => {
      await result.current.save()
    })

    expect(server().sent('PUT', ADVANCED_PUT)[0]?.body).toMatchObject({ cron_token: 'a1b2c3d4e5f6' })
    expect(result.current.values.cron_token).toBe('')
    expect(result.current.dirty).toBe(false)

    act(() => result.current.set('log_level', 'debug'))
    await act(async () => {
      await result.current.save()
    })

    expect(server().sent('PUT', ADVANCED_PUT)[1]?.body).not.toHaveProperty('cron_token')
  })

  it('takes a secret’s «پاک کردن» back once it is saved', async () => {
    server().on('PUT', ADVANCED_PUT, json({}))
    const { result } = secretCard()
    act(() => result.current.set('clear_cron_token', true))

    await act(async () => {
      await result.current.save()
    })

    expect(server().sent('PUT', ADVANCED_PUT)[0]?.body).toMatchObject({ clear_cron_token: true })
    expect(result.current.values.clear_cron_token).toBe(false)
    expect(result.current.dirty).toBe(false)
  })

  it('forgets the owner’s password that proved the save', async () => {
    server().on('PUT', '/api/admin/settings/config/telegram', json({}))
    const initial = { username: 'shop_bot', api_url: 'https://api.telegram.org', poll_timeout: '30', current_password: '' }
    const { wrapper } = providers()
    const { result } = renderHook(
      () =>
        useSettingsGroup({
          save: (values: typeof initial) => api.put('/settings/config/telegram', values),
          queryKey: queryKeys.configSettings,
          apply: (_current: unknown, answer: unknown) => answer,
          initial,
          saved: 'تنظیمات ربات ذخیره شد',
        }),
      { wrapper },
    )
    act(() => result.current.patch({ api_url: 'https://bot-api.example.com', current_password: 'owner-password' }))

    await act(async () => {
      await result.current.save()
    })

    expect(server().sent('PUT', '/api/admin/settings/config/telegram')[0]?.body).toMatchObject({ current_password: 'owner-password' })
    expect(result.current.values).toEqual({ ...initial, api_url: 'https://bot-api.example.com' })
  })

  it('keeps what was typed while the save was on its way, a secret typed again among it', async () => {
    const put = server().hold('PUT', ADVANCED_PUT)
    const { result } = secretCard()
    act(() => result.current.set('cron_token', 'a1b2c3d4e5f6'))

    let saving: Promise<boolean> | undefined
    act(() => {
      saving = result.current.save()
    })
    await until(() => expect(put.waiting).toBe(1))
    act(() => result.current.set('http_timeout', '60'))
    await act(async () => {
      put.answer(json({}))
      await saving
    })

    expect(result.current.values).toEqual({ ...ADVANCED, http_timeout: '60' })
    expect(result.current.dirty).toBe(true)

    act(() => result.current.set('cron_token', 'f6e5d4c3b2a1'))
    const again = server().hold('PUT', ADVANCED_PUT)
    act(() => {
      saving = result.current.save()
    })
    await until(() => expect(again.waiting).toBe(1))
    act(() => result.current.set('cron_token', 'z9y8x7w6v5u4'))
    await act(async () => {
      again.answer(json({}))
      await saving
    })

    expect(result.current.values.cron_token).toBe('z9y8x7w6v5u4')
    expect(result.current.dirty).toBe(true)
  })
})
