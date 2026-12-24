import { createContext, createElement, useContext, useEffect, useState, useSyncExternalStore, type ReactElement } from 'react'
import { useBlocker, type BlockerFunction } from 'react-router'
import { pageOf } from '@/lib/config'
import { createListeners } from '@/lib/listeners'

/*
 * Unsaved changes are never lost without a question. Every edit surface (FormActions, SaveFooter) registers itself
 * while dirty (`useUnsavedGuard`); then:
 * - closing or reloading the tab gets the browser's own prompt (the only one browsers allow there);
 * - an upload under way (`useUploadGuard`) holds the same ways out — the tab, another page, an action that drops every
 *   draft —, and the question then speaks of the upload;
 * - a navigation to another page waits for the panel's dialog (`NavigationGuard`, the router's blocker; moving between
 *   the sections of one page asks nothing — their drafts stay mounted);
 * - an action that drops every draft (signing out, opening another shop) asks first (`confirmLeave`);
 * - a modal asks before its ✕, Escape or backdrop drops a draft of its own (`useUnsavedScope`) — a dirty card behind it
 *   does not count;
 * - a page that moves itself to another address waits while anything holds (`useHolding`).
 * The dialog itself is drawn once by the root route (components/leave-question); only one question is asked at a time, and
 * once what it would lose is safe (the upload ended while it was on screen) it goes, and what waited for it goes on.
 */

/** Every dirty surface of the panel. */
const dirty = new Set<symbol>()
/** Drafts the admin agreed to drop (`confirmLeave`): they no longer hold anything back. */
const dropped = new Set<symbol>()
/** Work under way that closing the tab would cut short (`useUnloadGuard`). */
const working = new Set<symbol>()
/** Uploads under way, which leaving the page would cut short (`useUploadGuard`). */
const uploads = new Set<symbol>()

/** What still holds the panel: unsaved drafts and uploads under way, not given up. */
const held = () => [...dirty, ...uploads].filter((token) => !dropped.has(token))
const holding = () => held().length > 0

/** What the question is about: an upload among what holds comes first (leaving cuts it short), else unsaved changes. */
export type LeaveReason = 'unsaved' | 'upload'
const reasonOf = (tokens: symbol[]): LeaveReason => (tokens.some((token) => uploads.has(token)) ? 'upload' : 'unsaved')
/** The last question's subject: the dialog keeps its words while it fades out. */
let asked: LeaveReason = 'unsaved'

/** Told whenever the set of holding drafts changes: the router's blocker is taken or let go. */
const holds = createListeners()

/** One way out that waits for the question's answer. */
interface Leaving {
  /** Whether something would still be lost by it. */
  losing: () => boolean
  /** Told the answer: true to go on, dropping the changes. */
  answered: (leave: boolean) => void
}

/** The question on screen, if one is asked: everything that waits for its answer. */
let question: Leaving[] | null = null
const questions = createListeners()

/**
 * Ask whether to leave — dropping the unsaved changes, cutting an upload short — or join the question already on screen;
 * go on at once when nothing holds it.
 */
function ask(reason: LeaveReason, leaving: Leaving): void {
  if (!leaving.losing()) {
    leaving.answered(true)
    return
  }
  if (question === null) asked = reason
  question = [...(question ?? []), leaving]
  questions.notify()
}

/** The admin's answer, to everything that waits for it. */
function answer(leave: boolean): void {
  const waiting = question ?? []
  question = null
  questions.notify()
  for (const { answered } of waiting) answered(leave)
}

/** Something stopped holding while the question is on screen: what nothing holds any more goes on without an answer. */
function released(): void {
  if (question === null) return
  const free = question.filter(({ losing }) => !losing())
  const left = question.filter(({ losing }) => losing())
  question = left.length > 0 ? left : null
  // The upload it spoke of ended, a draft still unsaved: it speaks of that now.
  if (question !== null && uploads.size === 0) asked = 'unsaved'
  questions.notify()
  for (const { answered } of free) answered(true)
}

/** For the one component that draws the question: whether it is asked, what about, and how to answer it (true leaves). */
export function useLeaveQuestion(): { asking: boolean; reason: LeaveReason; answer: (leave: boolean) => void } {
  const asking = useSyncExternalStore(questions.subscribe, () => question !== null)
  const reason = useSyncExternalStore(questions.subscribe, () => asked)

  return { asking, reason, answer }
}

function onBeforeUnload(event: BeforeUnloadEvent) {
  if (!holding() && working.size === 0) return
  event.preventDefault()
  // Older browsers ask only when this is set.
  event.returnValue = ''
}

let listening = false

/** Install the tab's `beforeunload` question, once, from the first surface that may need it. */
function listen() {
  if (listening) return
  window.addEventListener('beforeunload', onBeforeUnload)
  listening = true
}

/** A navigation to another page (not a section, a query or a fragment of this one) is held while a draft is unsaved. */
const blocks: BlockerFunction = ({ currentLocation, nextLocation }) => holding() && pageOf(currentLocation.pathname) !== pageOf(nextLocation.pathname)

/**
 * Whether anything holds the panel now — an unsaved draft anywhere, an upload under way —: for a page that would start
 * afresh (another address) only once nothing would be lost by it.
 */
export function useHolding(): boolean {
  return useSyncExternalStore(holds.subscribe, holding)
}

/**
 * The router's blocker, drawn once by the root route. It is mounted only while a draft is unsaved: a router with a
 * blocker warns about every browser-made move it cannot hold back, such as an agent's sign-in link's fragment.
 */
export function NavigationGuard(): ReactElement | null {
  return useHolding() ? createElement(Blocker) : null
}

/** The blocker itself: a held navigation waits for the admin's answer, then goes on or stays. */
function Blocker(): null {
  const blocker = useBlocker(blocks)

  useEffect(() => {
    if (blocker.state !== 'blocked') return
    let current = true
    ask(reasonOf(held()), {
      losing: holding,
      answered: (leave) => {
        if (!current) return
        if (leave) blocker.proceed()
        else blocker.reset()
      },
    })
    return () => {
      current = false
    }
  }, [blocker])

  return null
}

/**
 * Before an action that drops every draft (signing out, opening another shop): ask while one is unsaved. Resolves to
 * null when the admin stays; otherwise the drafts stop holding back the action's navigation and the tab's unloading,
 * and `keep()` gives them their hold back if the action failed.
 */
export async function confirmLeave(): Promise<{ keep: () => void } | null> {
  if (!(await new Promise<boolean>((resolve) => ask(reasonOf(held()), { losing: holding, answered: resolve })))) return null
  const drafts = held()
  drafts.forEach((token) => dropped.add(token))
  holds.notify()
  return {
    keep: () => {
      drafts.forEach((token) => dropped.delete(token))
      holds.notify()
    },
  }
}

/** The dirty surfaces inside one modal. */
const ScopeContext = createContext<Set<symbol> | null>(null)

/** What a modal provides to the forms inside it. */
export const UnsavedScope = ScopeContext.Provider

/** Register a surface with unsaved changes while `active`: leaving asks first, and so does closing its modal. */
export function useUnsavedGuard(active: boolean): void {
  const scope = useContext(ScopeContext)

  useEffect(() => {
    if (!active) return
    listen()
    const token = Symbol('unsaved')
    dirty.add(token)
    scope?.add(token)
    holds.notify()
    return () => {
      dirty.delete(token)
      dropped.delete(token)
      scope?.delete(token)
      // Before the router's hold is let go: a navigation it blocked can go on only while its blocker stands.
      released()
      holds.notify()
    }
  }, [active, scope])
}

/** Ask before the tab closes or reloads while `active`: work the page carries on (a move batch). */
export function useUnloadGuard(active: boolean): void {
  useEffect(() => {
    if (!active) return
    listen()
    const token = Symbol('working')
    working.add(token)
    return () => {
      working.delete(token)
    }
  }, [active])
}

/**
 * Hold every way out while `active`: an upload under way, which leaving cuts short. Closing the tab gets the browser's
 * prompt; another page, signing out or opening another shop wait for the question, which then speaks of the upload.
 */
export function useUploadGuard(active: boolean): void {
  useEffect(() => {
    if (!active) return
    listen()
    const token = Symbol('upload')
    uploads.add(token)
    holds.notify()
    return () => {
      uploads.delete(token)
      dropped.delete(token)
      released()
      holds.notify()
    }
  }, [active])
}

/** Run `discard` at once when the modal holds no unsaved draft, else once the admin agrees to drop it. */
function whenDiscarded(scope: Set<symbol> | null, discard: () => void): void {
  ask('unsaved', {
    losing: () => scope !== null && scope.size > 0,
    answered: (leave) => {
      if (leave) discard()
    },
  })
}

/** A modal's own scope (`UnsavedScope`), and the question it asks before its ✕, Escape or backdrop drops a draft. */
export function useUnsavedScope(): { scope: Set<symbol>; confirmDiscard: (discard: () => void) => void } {
  const [scope] = useState(() => new Set<symbol>())

  return { scope, confirmDiscard: (discard) => whenDiscarded(scope, discard) }
}

/** The same question for a control inside a modal that closes it (a form's «انصراف»); outside a modal it never asks. */
export function useConfirmDiscard(): (discard: () => void) => void {
  const scope = useContext(ScopeContext)

  return (discard) => whenDiscarded(scope, discard)
}
