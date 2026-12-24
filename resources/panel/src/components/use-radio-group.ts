import { useRef, type KeyboardEvent } from 'react'
import { isRtl } from '@/lib/direction'
import { keyedTo } from '@/lib/keyed-to'

interface RadioGroupOptions<V> {
  /** Every choice, in the order drawn. */
  values: readonly V[]
  /** The one picked; one that is none of them (nothing picked yet) checks none. */
  value: V | null
  onChange: (value: V) => void
  /** A choice drawn that cannot be picked now: `aria-disabled`, never checked, passed by the arrows. */
  held?: (value: V) => boolean
}

/**
 * A radio group of cards, each a button of its own look: `group` goes on the element around them (its name is the
 * screen's), `radio(value)` on each button. The keyboard is the WAI-ARIA radio group's: Tab stops once, on the pick — or
 * on the first that can be picked while nothing is —, and the arrows, Home and End move the pick and the focus with it.
 */
export function useRadioGroup<V extends string | number | null>({ values, value, onChange, held = () => false }: RadioGroupOptions<V>) {
  const buttons = useRef(new Map<V, HTMLButtonElement>())
  const pickable = values.filter((each) => !held(each))
  const picked = pickable.findIndex((each) => each === value)
  // None can be picked: the first takes the Tab stop all the same, to be read.
  const stop = pickable.length > 0 ? pickable[Math.max(picked, 0)] : values[0]

  return {
    group: {
      role: 'radiogroup',
      onKeyDown: (event: KeyboardEvent<HTMLElement>) => {
        // A key pressed on a card's own link, beside its button, is the browser's.
        if (![...buttons.current.values()].some((button) => button === event.target)) return
        const to = keyedTo(event, Math.max(picked, 0), pickable.length, { rtl: isRtl(), vertical: true })
        if (to === null) return
        event.preventDefault()
        const next = pickable[to]
        if (next === undefined) return
        onChange(next)
        buttons.current.get(next)?.focus()
      },
    },
    radio: (each: V) => ({
      ref: (element: HTMLButtonElement | null) => {
        if (element) buttons.current.set(each, element)
        else buttons.current.delete(each)
      },
      type: 'button' as const,
      role: 'radio',
      'aria-checked': each === value && !held(each),
      'aria-disabled': held(each) || undefined,
      tabIndex: each === stop ? 0 : -1,
      onClick: () => {
        if (!held(each)) onChange(each)
      },
    }),
    /** Put the focus where Tab would: a group drawn while a focus waits for it. */
    focus: () => {
      if (stop !== undefined) buttons.current.get(stop)?.focus()
    },
  }
}
