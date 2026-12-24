import { useState } from 'react'
import { useQueryClient, type QueryKey } from '@tanstack/react-query'
import { useForm, type Form } from '@/lib/use-form'

interface RowFormOptions<T> {
  /** The list the row is in: read again when a save finds someone else's. */
  list: QueryKey
  /** As useForm's. */
  reads?: (values: T) => unknown
}

interface RowForm<T extends object> extends Form<T> {
  /** What the save of an edit sends beside the form: which save of the row it was opened on. Nothing for a new row. */
  opened: { updated_at?: string | null }
}

/**
 * A form that creates or edits one row of a list, never over someone else's change. `row` is the row as the list has it
 * now (EditorModal's `rows`), `initial` its values: the form follows it (useForm's `follow`). A save says which copy it
 * was made on (`opened`, in an update's body); the server refuses one the row was saved after (under `updated_at`), the
 * list is read again, and `elsewhere` says the new copy is there — ChangedElsewhere offers it. What is typed stays, and
 * the admin chooses: theirs saved over it, or the new copy shown. Where the new copy differs in nothing the form holds,
 * there is nothing to choose: its time is taken without a word, and the next save goes.
 */
export function useRowForm<T extends object>(row: { updated_at: string | null } | null, initial: T, { list, reads }: RowFormOptions<T>): RowForm<T> {
  const queryClient = useQueryClient()
  const form = useForm<T>(initial, { follow: true, reads })
  const time = row?.updated_at
  // The copy the last refused save was made on.
  const [refused, setRefused] = useState(time)

  const submit: Form<T>['submit'] = (request, options = {}) =>
    form.submit(request, {
      ...options,
      onInvalid: (errors) => {
        options.onInvalid?.(errors)
        if (!errors.updated_at) return
        setRefused(time)
        void queryClient.invalidateQueries({ queryKey: list })
      },
    })

  return {
    ...form,
    submit,
    opened: row === null ? {} : { updated_at: row.updated_at },
    // That refusal says to open the form again: not once a newer copy than the refused save's is at hand.
    formError: form.error('updated_at') !== undefined && time !== refused ? null : form.formError,
  }
}
