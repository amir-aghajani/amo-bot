import { useRef } from 'react'
import { randomToken } from '@/lib/random'
import { isShownField } from '@/lib/shown-field'
import { trimmed } from '@/lib/use-form'

/** One part of a change: a value compared as it is, a picked file by itself — never a list or a record, which is another each time it is made (requestParts()). */
type Part = string | number | boolean | null | undefined | Blob

/** A form's change by hand as it goes: its parts as the server reads them — texts trimmed. */
type Parts = readonly Part[]

/**
 * A request's fields as parts compared by value, a list or a record among them too: each its name with the JSON it goes
 * as — a file by itself. What the form only showed (`expected_…`, isShownField()) is no part of the change.
 */
export function requestParts(request: object): Part[] {
  return Object.entries(request)
    .filter(([name]) => !isShownField(name))
    .map(([name, value]) => (value instanceof Blob ? value : `${name}: ${JSON.stringify(trimmed(value))}`))
}

/** A change sent and not known to have gone through: its key, by what it was. */
interface Open {
  key: string
  parts: Parts
}

interface RequestKey {
  /** The key to send `parts` under: the one this change went under before, whatever was sent since; else a new one. */
  keyFor: (parts: Parts) => string
  /** The change keyed last went through: the same again is a change of its own. Any other still open keeps its key. */
  done: () => void
}

const same = (one: Parts, other: Parts) => one.length === other.length && one.every((part, index) => Object.is(part, other[index]))

/**
 * The `Idempotency-Key` of each change a form sends (lib/api's `idempotencyKey`): one a change until it went through
 * (`done`), so one sent again — a retry after no answer, or after a failure, another change sent in between or not — is
 * answered by what the first one did, never done twice. Each part is compared as it is. The keys go with the form.
 */
export function useRequestKey(): RequestKey {
  const open = useRef<Open[]>([])
  const last = useRef<Open | null>(null)

  return {
    keyFor: (parts) => {
      let change = open.current.find((sent) => same(sent.parts, parts))
      if (change === undefined) {
        change = { key: randomToken(16), parts }
        open.current.push(change)
      }
      last.current = change
      return change.key
    },
    done: () => {
      open.current = open.current.filter((change) => change !== last.current)
      last.current = null
    },
  }
}
