import { useState } from 'react'
import { useQueryClient, type QueryKey } from '@tanstack/react-query'
import type { Form } from '@/lib/use-form'
import { sameData } from '@/lib/utils'

/** What a settings save sends beside its fields (the API's OpenedSettings): the copy its reader knows of, or that it saves over one the screen has not read yet. */
export interface Asked {
  opened: { values: Record<string, unknown>; save_over?: true }
}

/** The change someone else made under a draft, for ChangedElsewhere to offer: how many of the form's values, and whether the form shows theirs now. */
export interface Theirs {
  count: number
  shown: boolean
  /** Their values on screen in place of the draft's — which stays — and back. */
  toggle: () => void
}

/** A settings form that knows what it was opened on. While `theirs.shown`, `values` are theirs: to look at, no edit is taken. */
export interface OpenedSettings<T extends object, Body extends object> extends Form<T> {
  /** The save's request: the draft — whatever is on screen — and what it was opened on. */
  body: Body & Asked
  /** Null while nobody changed anything under the draft. */
  theirs: Theirs | null
}

interface OpenedSettingsOptions<T extends object, Body extends object> {
  /** The form as its save sends it, a secret only when typed. */
  request: (values: T) => Body
  /** The screen's read, asked again when the server refuses a save for a change the screen did not know of. */
  read: QueryKey
}

/** While their values are on screen: an edit is not taken, and a refusal — of the draft's values — is not said under theirs. */
const nothing = () => undefined

/**
 * The settings' rule over a form that follows the server's copy (useForm's `follow`): nobody's change is saved over
 * unsaid. Each save says what the form would have sent untouched; changed since, the server refuses it under `opened` and
 * the screen is read again. Once told — by that refusal, or before any save, as the live view brings the change
 * (`theirs`) —, the owner looks at their values in the form's own fields, and takes them (`revert`) or saves over them:
 * the next save says it was made on their copy, so a third person's change since is refused and told as the first was.
 * Only while the screen has no copy to name, the refusal alone having told, does the save say to go over whatever is
 * there (`save_over`).
 */
export function useOpenedSettings<T extends object, Body extends object>(form: Form<T>, { request, read }: OpenedSettingsOptions<T, Body>): OpenedSettings<T, Body> {
  const queryClient = useQueryClient()
  // Which of their copies is on screen: once a newer one comes, or none is left, the draft is back.
  const [looked, setLooked] = useState<T | null>(null)
  const { newer, baseline } = form
  const shown = newer !== null && looked === newer
  const refused = form.error('opened') !== undefined
  // The copy the last refused save was made over: null when it was made on the form as opened.
  const [over, setOver] = useState<T | null>(null)

  const submit: Form<T>['submit'] = (send, options = {}) => {
    // The draft is what is sent: it is on screen from here on, for a refusal to be read beside it.
    setLooked(null)
    return form.submit(send, {
      ...options,
      onInvalid: (errors) => {
        options.onInvalid?.(errors)
        if (!errors.opened) return
        setOver(newer)
        void queryClient.invalidateQueries({ queryKey: read })
      },
    })
  }

  return {
    ...form,
    ...(shown ? { values: newer, set: nothing, patch: nothing, errors: {}, error: nothing } : {}),
    submit,
    body: { ...request(form.values), opened: { values: Object.fromEntries(Object.entries(request(newer ?? baseline))), ...(newer === null && refused ? { save_over: true } : {}) } },
    theirs: newer === null ? null : { count: countChanged(newer, baseline), shown, toggle: () => setLooked(shown ? null : newer) },
    // The refusal says to look and choose: not once `theirs` is at hand to do it with. Of a save over their copy it stays:
    // the choice was on screen already, and nothing else would say that the save did not go.
    formError: newer !== null && refused && over === null ? null : form.formError,
  }
}

/** How many of the form's values differ between two copies. */
function countChanged<T extends object>(a: T, b: T): number {
  let count = 0
  for (const name in a) if (!sameData(a[name], b[name])) count++
  return count
}
