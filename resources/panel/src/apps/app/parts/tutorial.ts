import { useQuery } from '@tanstack/react-query'
import { keys } from '@/apps/app/lib/query'
import { store } from '@/apps/app/lib/store'
import { telegram } from '@/apps/app/telegram/webapp'
import type { StoreTutorialPlatform, StoreTutorialResponse, TutorialPlatformKind } from '@/lib/api-types'
import { fillImport, importProblem } from '@/lib/import-address'

/*
 * The shop's «آموزش» (`GET /tutorial`) as both of its screens read it — «آموزش» itself (screens/support/tutorial) and a
 * service's «اتصال سریع» (screens/services/parts/connect) —, one read under one key, fresh for five minutes; the
 * customer's own device, whose platforms come first; and a guide's import address filled in with a service's link.
 */

/** The shop's tutorial: its text, and its platforms with their guides. */
export function useTutorial() {
  return useQuery({ queryKey: keys.tutorial, queryFn: () => store.get<StoreTutorialResponse>('/tutorial'), staleTime: 5 * 60_000 })
}

/** The kinds of device the app can tell apart. */
export type DeviceKind = Extract<TutorialPlatformKind, 'android' | 'ios' | 'windows' | 'macos' | 'linux'>

/**
 * The customer's device: Telegram's word for its client where it names one (a phone, a Mac), else the browser's — Android
 * before Linux (an Android browser says both), an iPad before a Mac (its Safari says Macintosh, with a touch screen).
 * Null when neither tells.
 */
export function deviceKind(): DeviceKind | null {
  const platform = telegram()?.platform ?? ''
  if (platform.startsWith('android')) return 'android'
  if (platform === 'ios') return 'ios'
  if (platform === 'macos') return 'macos'
  if (platform === 'unigram') return 'windows'
  const agent = navigator.userAgent
  if (/Android/i.test(agent)) return 'android'
  if (/iPhone|iPad|iPod/i.test(agent) || (/Macintosh/i.test(agent) && navigator.maxTouchPoints > 1)) return 'ios'
  if (/Windows/i.test(agent)) return 'windows'
  if (/Macintosh|Mac OS X/i.test(agent)) return 'macos'
  if (/Linux|X11|CrOS/i.test(agent)) return 'linux'

  return null
}

/** The platforms for `device` first, the rest after them, each part in the shop's order. */
export function deviceFirst(platforms: StoreTutorialPlatform[], device: DeviceKind | null): StoreTutorialPlatform[] {
  return [...platforms.filter((platform) => platform.kind === device), ...platforms.filter((platform) => platform.kind !== device)]
}

/** A plain emoji leading a name («🤖 اندروید»), with the space after it. */
const LEADING_EMOJI = /^\p{Extended_Pictographic}(?:️|‍\p{Extended_Pictographic}|\p{Emoji_Modifier})*\s*/u

/** A name's leading emoji and the words after it; the emoji is '' for a name that starts with none. */
export function splitEmoji(name: string): { emoji: string; words: string } {
  const emoji = LEADING_EMOJI.exec(name)?.[0] ?? ''

  return { emoji: emoji.trim(), words: name.slice(emoji.length).trim() }
}

/**
 * Whether a guide's import address is one the app may fill in: the server's own rules (lib/import-address) — a lower-case
 * scheme that is no page's, no system handler's and starts or installs no app, the link handed over, no space —, held
 * here again whatever the server let through.
 */
export function importable(template: string): boolean {
  return importProblem(template) === null
}

/** A guide's import address filled in for a service (lib/import-address's fillImport()); null for one that is not importable(). */
export function importAddress(template: string, link: string, name: string): string | null {
  return importable(template) ? fillImport(template, link, name) : null
}
