import { useQueryClient, type QueryKey } from '@tanstack/react-query'
import { toast } from 'sonner'
import { putSaved } from '@/lib/query-client'
import { secretsBlank, useForm } from '@/lib/use-form'
import { useOpenedSettings, type Asked, type OpenedSettings } from '@/lib/use-opened-settings'

/** What a group's screen says of its save: the form's values as its request (`Body`; the values as they are by default), and the request sent. */
export interface GroupRequest<T extends object, Body extends object, Result> {
  /** Sends the request (`(body) => api.put(...)`), what the form was opened on in it. */
  save: (body: Body & Asked) => Promise<Result>
  /** The values as the request has them, where that is not as they are: a secret only when typed. */
  request?: (values: T) => Body
}

interface UseSettingsGroupOptions<T extends object, Cached, Result, Body extends object> extends GroupRequest<T, Body, Result> {
  /** The screen's query; the saved copy goes back into its cached data. */
  queryKey: QueryKey
  /** Fold the save's answer into the screen's cached data. */
  apply: (current: Cached | undefined, result: Result) => Cached | undefined
  /** The group's values as the server has them: the draft starts from them and follows them. */
  initial: T
  /** The toast once saved. */
  saved: string
  /** Other reads that show the group's values (the shop's name in the brand), refetched once it is saved. */
  invalidates?: readonly QueryKey[]
  /** The values as the server reads them, when that is not "every text trimmed" (useForm's `reads`). */
  reads?: (values: T) => unknown
}

/** A settings group's form with its save: what a settings card (SectionCard) is drawn from. */
export interface SettingsGroup<T extends object> extends OpenedSettings<T, object> {
  /** Saves the group; true once saved. */
  save: () => Promise<boolean>
}

/** The values as they are: the request of a screen that gives none, whose Body is then T. */
function asTheyAre<T extends object, Body extends object>(values: T): Body {
  return values as unknown as Body
}

/**
 * One settings card: a form whose `save()` PUTs the group and puts the answer into the screen's cache, so every card on
 * the page sees the saved state without a read. The draft follows its own group's values only, so another card's save
 * leaves it alone; the group changed by someone else is never saved over unsaid (useOpenedSettings). Saved, a secret
 * typed — or its «پاک کردن» — is the server's: its field is blank again (secretsBlank), never kept to be revealed or sent
 * with the next save.
 */
export function useSettingsGroup<T extends object, Cached, Result, Body extends object = T>({
  save: send,
  request = asTheyAre<T, Body>,
  queryKey,
  apply,
  initial,
  saved,
  invalidates,
  reads,
}: UseSettingsGroupOptions<T, Cached, Result, Body>): SettingsGroup<T> {
  const queryClient = useQueryClient()
  const group = useOpenedSettings(useForm(initial, { follow: true, reads }), { request, read: queryKey })

  const save = async (): Promise<boolean> => {
    const result = await group.submit(() => send(group.body), { invalidates, saved: secretsBlank })
    if (result === undefined) return false
    putSaved<Cached>(queryClient, queryKey, (current) => apply(current, result))
    toast.success(saved)
    return true
  }

  return { ...group, save }
}
