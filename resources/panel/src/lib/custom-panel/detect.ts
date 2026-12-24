import type { ApiError } from '@/lib/api'
import type { CustomPanelDetectCheck, CustomPanelDetectFinding, CustomPanelDetectRequest, CustomPanelDetectResponse, ServerCustomRequest } from '@/lib/api-types'
import { newRecipe, recipeToSend, type Recipe } from '@/lib/custom-panel/recipe'
import { isolate } from '@/lib/direction'
import { messageOf } from '@/lib/failure'
import { wholeNumberOf } from '@/lib/format'
import { sameData } from '@/lib/utils'

/*
 * «ساخت خودکار»: a «پنل سفارشی» recipe built by the server from the panel's API description (OpenAPI or Swagger) — a
 * file the owner picks, or one found at the panel's address —, what it found, guessed and could not find, and the
 * read-only checks it ran on the panel with the form's credentials. The owner confirms what the description does not
 * say, then the recipe goes into the editor.
 */

/** How long the dialog waits for the answer: the server looks for the description (25 seconds at most), then checks. */
export const DETECT_MS = 120_000

/** The largest description read: the server's own limit (ApiDescription::MOST_BYTES), in the file's bytes. */
export const DOCUMENT_MOST = 2_097_152

/** The extensions a description is read from. */
const DOCUMENT_EXTENSIONS = ['.json', '.yaml', '.yml']

/**
 * What the file picker offers: the extensions, and their types for a phone's picker, which filters by type — a YAML
 * file has none there or a plain text one. What is picked is held to the extensions all the same (documentProblem).
 */
export const DOCUMENT_ACCEPT = [...DOCUMENT_EXTENSIONS, 'application/json', 'application/yaml', 'application/x-yaml', 'text/yaml', 'text/x-yaml', 'text/plain'].join(',')

/** Why a picked file is not sent: not JSON or YAML by its name, empty, or past the server's limit. Null: it goes. */
export function documentProblem(file: { name: string; size: number }): string | null {
  const name = file.name.toLowerCase()
  if (!DOCUMENT_EXTENSIONS.some((extension) => name.endsWith(extension))) return 'فقط فایل JSON یا YAML خوانده می‌شود.'
  if (file.size === 0) return 'این فایل خالی است.'
  if (file.size > DOCUMENT_MOST) return 'این فایل از ۲ مگابایت بزرگ‌تر است؛ توضیح API یک پنل معمولا خیلی کوچک‌تر است.'
  return null
}

/**
 * A picked file's bytes as the text sent: UTF-8 (its byte order mark dropped). One in UTF-16 — a byte order mark of
 * its own, or a NUL among its first bytes, as UTF-16's Latin letters carry — or not text at all is refused in words.
 */
export function documentText(bytes: Uint8Array): { text: string } | { problem: string } {
  const utf16 = (bytes[0] === 0xff && bytes[1] === 0xfe) || (bytes[0] === 0xfe && bytes[1] === 0xff) || bytes.subarray(0, 1024).includes(0)
  if (utf16) return { problem: `این فایل با کدگذاری ${isolate('UTF-16')} ذخیره شده است؛ آن را با ${isolate('UTF-8')} ذخیره و دوباره انتخاب کنید.` }
  try {
    return { text: new TextDecoder('utf-8', { fatal: true }).decode(bytes) }
  } catch {
    return { problem: `این فایل متن ${isolate('UTF-8')} نیست؛ فایل JSON یا YAML توضیح API را انتخاب کنید.` }
  }
}

/** Where the description comes from: a file the owner picked, or the panel's address. */
export type DetectSource = CustomPanelDetectRequest['source']

/** What the owner asked: the source (a file's text with it), and whether the read-only checks run on the panel. */
export type DetectAsk = { source: 'file'; document: string; check: boolean } | { source: 'address'; check: boolean }

/** The server form's draft as a try sends it: the custom connector's form, and the saved server's id when editing. */
export type DetectDraft = ServerCustomRequest & { id?: number }

/**
 * What «ساخت خودکار» needs of the server form around the editor, beside RecipeHost: the draft as a try sends it (its
 * credentials go with the request, never shown), and a way to put the suggested address in its «آدرس پنل».
 */
export interface DetectHost {
  draft: () => DetectDraft
  takeAddress: (address: string) => void
}

/**
 * The fields that say how the panel is reached beside its address — its credentials and the way there — as
 * CustomWaiver::sameWay() reads them: a change to any of them checks the panel again before the server sells untried.
 */
export const WAY_THERE = [
  'api_token',
  'clear_api_token',
  'username',
  'password',
  'clear_password',
  'verify_tls',
  'timeout',
  'proxy_enabled',
  'proxy_host',
  'proxy_port',
  'proxy_username',
  'proxy_password',
  'clear_proxy_password',
] as const satisfies readonly (keyof DetectDraft)[]

/**
 * The draft's connection — what reaches the panel and how: its address, credentials (a kept one filled in by the saved
 * server's id), TLS, timeout and proxy. Neither its recipe, which a half-written draft would have refused, nor what it
 * sells (its name, delivery, capacity…) goes.
 */
const CONNECTION = ['driver', 'id', 'base_url', ...WAY_THERE] as const satisfies readonly (keyof DetectDraft)[]

/** The timeout a request takes when the form's is not one (the server's default), for a build that sends nothing. */
const TIMEOUT = { default: 30, min: 5, max: 120 }

/** Whether a typed address is a web address the server reads (http or https). */
function webAddress(text: string): boolean {
  try {
    return ['http:', 'https:'].includes(new URL(text.trim()).protocol)
  } catch {
    return false
  }
}

/**
 * The request for a draft and what was asked: the draft's connection alone, a file's text only with a file. A file
 * built without checks on the panel reaches no panel: only what it reads goes — the address (for the one the paths go
 * after) while it is one, and the timeout and TLS a request needs —, so a half-typed credential or proxy field the build
 * never uses cannot refuse it.
 */
export function detectRequest(draft: DetectDraft, ask: DetectAsk): CustomPanelDetectRequest {
  if (ask.source === 'file' && !ask.check) {
    const timeout = wholeNumberOf(String(draft.timeout))
    return {
      driver: 'custom',
      ...(webAddress(draft.base_url) ? { base_url: draft.base_url.trim() } : {}),
      verify_tls: draft.verify_tls,
      timeout: timeout !== null && timeout >= TIMEOUT.min && timeout <= TIMEOUT.max ? timeout : TIMEOUT.default,
      proxy_enabled: false,
      source: 'file',
      document: ask.document,
      check: false,
    }
  }
  const connection = Object.fromEntries(CONNECTION.flatMap((key) => (draft[key] === undefined ? [] : [[key, draft[key]]]))) as Pick<DetectDraft, (typeof CONNECTION)[number]>
  return ask.source === 'file' ? { ...connection, source: 'file', document: ask.document, check: ask.check } : { ...connection, source: 'address', check: ask.check }
}

/** The form's fields a refusal names, in the form's words: a field's message is said beside its name. */
const FIELD_LABELS: Record<string, string> = {
  base_url: 'آدرس پنل',
  api_token: `توکن ${isolate('API')}`,
  username: 'نام کاربری',
  password: 'رمز عبور',
  verify_tls: `بررسی گواهی ${isolate('TLS')}`,
  timeout: 'تایم‌اوت اتصال',
  proxy_enabled: 'اتصال از طریق پراکسی',
  proxy_host: 'آدرس پراکسی',
  proxy_port: 'پورت پراکسی',
  proxy_username: 'نام کاربری پراکسی',
  proxy_password: 'رمز پراکسی',
}

/** What «ساخت خودکار» itself sends: its refusals are about the description, not the form. */
const OWN_FIELDS = ['source', 'document', 'check']

/** A body past what the host takes: the file never reached the shop. */
const TOO_LARGE = 'فایل به فروشگاه نرسید: از حد بارگذاری هاست بزرگ‌تر است. «پیدا کردن در آدرس پنل» را امتحان کنید، یا از پشتیبانی هاست بخواهید این حد را بالا ببرد.'

/**
 * Why a build was not made, in words: a body too large for the host; a refusal of the description itself (none found at
 * the address, a file that is no description) as said; the form's fields refused, each by its name, under a line saying
 * so — a file checked on the panel may also go without the checks —; anything else as the panels word failures.
 */
export function detectFailureWords(failure: ApiError, ask: Pick<DetectAsk, 'source' | 'check'>): string {
  if (failure.status === 413) return TOO_LARGE
  const errors = Object.entries(failure.errors)
  if (failure.status !== 422 || errors.length === 0) return messageOf(failure)
  const own = errors.filter(([field]) => OWN_FIELDS.includes(field)).flatMap(([, messages]) => messages)
  const form = errors
    .filter(([field]) => !OWN_FIELDS.includes(field))
    .flatMap(([field, messages]) => messages.map((message) => (FIELD_LABELS[field] === undefined || message.includes(FIELD_LABELS[field]) ? message : `${FIELD_LABELS[field]}: ${message}`)))
  if (form.length === 0) return own.join('\n')
  const lead = ask.source === 'file' && ask.check ? 'ساخت انجام نشد؛ این‌ها را در فرم درست کنید، یا تیک «امتحان روی خود پنل» را بردارید:' : 'ساخت انجام نشد؛ این‌ها را در فرم درست کنید:'
  return [...own, lead, ...form].join('\n')
}

/** How sure the server is of a part: said plainly, chosen by its names and shapes, the owner's to confirm, or not found. */
type FindingState = CustomPanelDetectFinding['state']

/** One part of the recipe as the server built it: where, in the editor's words, how sure, why, and from what. */
export type DetectFinding = CustomPanelDetectFinding

/** One read-only request the server tried on the panel: what, whether it passed, and what the panel answered (masked). */
export type DetectCheck = CustomPanelDetectCheck

/**
 * What «ساخت خودکار» answers: the panel, a connector of the shop's own that speaks it, the address the recipe's paths go
 * after when it is not the one given, the recipe (null when the description has no users to sell at all), the
 * findings, the checks (null when none ran) and the notes.
 */
export type DetectResult = CustomPanelDetectResponse

/** A group of findings: its state, its title and what the owner does with it. */
interface GroupSpec {
  state: FindingState
  title: string
  about: string
}

/**
 * The groups in the order the owner acts on them: what to confirm before the recipe is taken, what to fill in after,
 * what to look over, and what is settled.
 */
const GROUPS: readonly GroupSpec[] = [
  { state: 'confirm', title: 'باید تایید کنید', about: 'توضیح API این‌ها را نگفته است. هر کدام را با پنل خودتان مقایسه و تیک بزنید؛ اگر درست نیست، بعد از ساخت در ویرایشگر عوضش کنید.' },
  { state: 'missing', title: 'پیدا نشد', about: 'این‌ها در توضیح API نبود؛ بعد از ساخت، در بخش‌های ویرایشگر کاملشان کنید.' },
  { state: 'guessed', title: 'حدس زده شد', about: 'از روی نام‌ها و شکل جواب‌ها انتخاب شد؛ آزمایش کامل درستی‌شان را نشان می‌دهد.' },
  { state: 'found', title: 'پیدا شد', about: 'توضیح API این‌ها را روشن گفته است.' },
]

/** A finding with its place in the answer: what its tick is kept by (a part may be named twice). */
interface Placed {
  finding: DetectFinding
  index: number
}

export interface FindingGroup extends GroupSpec {
  items: Placed[]
}

/** The state a finding is drawn in: one this panel does not know yet is looked over, as a guess is — never dropped. */
function stateOf(finding: DetectFinding): FindingState {
  return GROUPS.some((group) => group.state === finding.state) ? finding.state : 'guessed'
}

/** The findings by group, in GROUPS' order and the server's within each; a group without any left out. */
export function findingGroups(findings: readonly DetectFinding[]): FindingGroup[] {
  return GROUPS.map((group) => ({ ...group, items: findings.flatMap((finding, index) => (stateOf(finding) === group.state ? [{ finding, index }] : [])) })).filter((group) => group.items.length > 0)
}

/** How many of the findings to confirm are not ticked yet. */
export function unconfirmed(findings: readonly DetectFinding[], ticked: ReadonlySet<number>): number {
  return findings.filter((finding, index) => finding.state === 'confirm' && !ticked.has(index)).length
}

/** How many of the checks on the panel failed: said beside taking the recipe — a warning, never a hold. */
export function failedChecks(result: DetectResult): number {
  return (result.checks ?? []).filter((check) => !check.ok).length
}

/** Whether the recipe may go into the editor: there is one, and every finding to confirm is ticked. */
export function canApply(result: DetectResult, ticked: ReadonlySet<number>): boolean {
  return result.recipe !== null && unconfirmed(result.findings, ticked) === 0
}

/** An address as the server compares it: trimmed, without a trailing slash, its scheme and host in small letters. */
function addressKey(address: string): string {
  const text = address.trim().replace(/\/+$/, '')
  try {
    const url = new URL(text)
    return `${url.protocol}//${url.host}${url.pathname.replace(/\/+$/, '')}${url.search}`
  } catch {
    return text
  }
}

/** The address to offer for «آدرس پنل»: the server's suggestion while the form does not hold it already; else none. */
export function addressToOffer(result: DetectResult, current: string): string | null {
  const suggested = result.address.suggested?.trim() ?? ''
  if (suggested === '' || addressKey(suggested) === addressKey(current)) return null
  return suggested
}

/**
 * Whether the editor holds a recipe of the owner's — anything but a new recipe's example, which a new server starts
 * from —: taking the built one in its place is asked first.
 */
export function holdsOwnRecipe(recipe: Recipe): boolean {
  return !sameData(recipeToSend(recipe), recipeToSend(newRecipe()))
}

/** What taking the recipe asks first: the editor's own recipe put aside, and the address its paths go after not in the form yet. */
export interface ApplyQuestion {
  replaces: boolean
  /** The suggested address, while the form holds another: offered with the recipe, which does not work without it. */
  address: string | null
}

/** Whether taking the built recipe asks first — and what —; null when it is taken at once. */
export function applyQuestion(result: DetectResult, current: Recipe, address: string): ApplyQuestion | null {
  const question = { replaces: holdsOwnRecipe(current), address: addressToOffer(result, address) }
  return question.replaces || question.address !== null ? question : null
}

/** The panel the description is of, in a line: its title, version and standard, each Latin run isolated. */
export function panelLine(panel: DetectResult['panel']): string {
  const title = panel.title.trim() === '' ? 'پنل بدون نام' : isolate(panel.title.trim())
  const version = panel.version.trim() === '' ? [] : [`نسخه ${isolate(panel.version.trim())}`]
  const standard = panel.standard.trim() === '' ? [] : [isolate(panel.standard.trim())]
  return [title, ...version, ...standard].join(' · ')
}
