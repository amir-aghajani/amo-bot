import type { ErrorResponse, PanelWrite } from '@/lib/api-types'
import { appConfig } from '@/lib/config'

/*
 * The panels' only way to the server: JSON requests to the panel's own API, typed by the API description
 * (lib/api-types). Every failure becomes an `ApiError`, which lib/failure turns into words.
 */

/** A 422's refusals, by field. */
export type FieldErrors = NonNullable<ErrorResponse['errors']>

/** What a failed request leaves besides its status and message: what lib/failure classifies it by and lists in its details. */
export interface FailureFacts {
  /** The server's id of the request (`request_id`, else `X-Request-Id`): its log lines carry it. */
  requestId?: string | null
  /** A 429's wait, in seconds (`Retry-After`). */
  retryAfter?: number | null
  /** «GET /api/admin/servers» — without the query, which may hold a customer's name. */
  endpoint?: string | null
  /** The answer was not the API's (a host's or a proxy's page, or none at all): `message` is a technical line. */
  foreign?: boolean
  /** No answer: the panel stopped waiting (TIMEOUT_MS, or the request's own `timeoutMs`). */
  timedOut?: boolean
  /** No answer while the browser said it was offline. */
  offline?: boolean
  /** It said so as the request was made, too: nothing left the device. Offline without it, the server may have had the request. */
  unsent?: boolean
  /** With APP_DEBUG, what the server threw: «RuntimeException: disk on fire». */
  debug?: string | null
  /**
   * The answer's `WWW-Authenticate`: on the Store API a 401's `Bearer` (the customer's session ended) or a 403's
   * `insufficient_user_authentication` (a sign-in more recent is needed first).
   */
  challenge?: string | null
  /**
   * A 503 to a transfer's hash (`POST /payments/{id}/transaction`): whether the hash was kept all the same, to be asked
   * with again. Null for any other failure, where nothing is known of it.
   */
  kept?: boolean | null
}

export class ApiError extends Error {
  /** When it happened: a failure on screen keeps its moment however often it is drawn. */
  readonly at = new Date()

  constructor(
    /** The HTTP status; 0 when no answer came (the network, the timeout). */
    public readonly status: number,
    /** The API's message — unless `facts.foreign`. Screens word failures through lib/failure, never this alone. */
    message: string,
    public readonly errors: FieldErrors = {},
    public readonly facts: FailureFacts = {},
  ) {
    super(message)
    this.name = 'ApiError'
  }

  /** The first refusal under a field, if any. */
  field(name: string): string | undefined {
    return this.errors[name]?.[0]
  }
}

/** No answer came at all (the network, or the server not answering in time): worth asking again. */
export function isTransportError(error: unknown): boolean {
  return error instanceof ApiError && error.status === 0
}

/**
 * No answer of the API's own came to a write — none at all, or a proxy's error page in its place, PHP maybe still at work
 * behind it —: it may have been done all the same.
 */
export function unanswered(error: unknown): boolean {
  return isTransportError(error) || (error instanceof ApiError && error.facts.foreign === true && error.status >= 500)
}

/** The server refused because the subject moved on: a 422 on `status` (paid, cancelled or decided meanwhile). */
export function stateChanged(error: unknown): boolean {
  return error instanceof ApiError && error.field('status') !== undefined
}

/** The shop the request named does not exist: a 404 on `shop` (the owner's tab is at a wrong `/s/<id>` address). */
export function shopMissing(error: unknown): boolean {
  return error instanceof ApiError && error.status === 404 && error.field('shop') !== undefined
}

/**
 * The agent's session in this browser is another agent's now: a 403 on `shop`. A second sign-in link, opened in another
 * tab, replaced the session both tabs share, and this tab's requests still name the shop it shows — so none is done in
 * the other's.
 */
export function sessionReplaced(error: unknown): boolean {
  return error instanceof ApiError && error.status === 403 && error.field('shop') !== undefined
}

/**
 * The longest the panel waits for an answer, its body included. PHP ends every request well within this, so only a
 * stalled connection reaches it — but for a backup's, which wait longer (`timeoutMs`): a large file going either way
 * over a slow connection, or a restore, can take minutes.
 */
const TIMEOUT_MS = 90_000

type Listener = (error: ApiError) => void
const sessionEndListeners = new Set<Listener>()

/** Subscribe to the answers that end the tab's session (lib/auth): a 401, or another agent's session in its place (sessionReplaced). */
export function onSessionEnd(listener: Listener): () => void {
  sessionEndListeners.add(listener)
  return () => sessionEndListeners.delete(listener)
}

interface RequestOptions {
  /** A sign-in (the owner's password, an agent's link): its 401 refuses the attempt only, and leaves an open session alone. */
  signIn?: boolean
  /**
   * The `Idempotency-Key` of a write that is not safe to send twice (useRequestKey: a wallet set right, a service
   * extended, a message to a customer): the same key again is answered by what it did, never done a second time.
   */
  idempotencyKey?: string
  /** How long to wait for the answer, its body included, when it is longer than TIMEOUT_MS (a backup's). */
  timeoutMs?: number
  /**
   * An upload's progress as its bytes go: the share sent, 0 to 1 (a tutorial's video). The request then goes by
   * XMLHttpRequest — the one way a browser tells an upload's progress —, answered as any other.
   */
  onUploadProgress?: (sent: number) => void
  /** Gives the request up once it aborts (an upload the admin cancelled): it fails as one with no answer. */
  signal?: AbortSignal
}

/** Whether a body carries a file (an upload): it then goes as multipart. */
function holdsFile(body: unknown): body is Record<string, unknown> {
  return typeof body === 'object' && body !== null && Object.values(body).some((value) => value instanceof Blob)
}

/** A body with a file as a multipart form, a part per field. */
function formOf(body: Record<string, unknown>): FormData {
  const form = new FormData()
  for (const [name, value] of Object.entries(body)) {
    if (value !== undefined) form.append(name, value instanceof Blob ? value : String(value))
  }
  return form
}

/** A file the panel saves for the admin (a backup): its bytes, and the name the server gave it, if any. */
interface Download {
  bytes: Blob
  name: string | null
}

/**
 * The name a `Content-Disposition` gives its file — RFC 6266's `filename*` (UTF-8, percent-encoded) over the plain
 * `filename` —, never a folder with it; null without one.
 */
function fileNameOf(disposition: string | null): string | null {
  if (disposition === null) return null
  let name: string | null = null
  const extended = /filename\*\s*=\s*utf-8''([^;\s]+)/i.exec(disposition)
  if (extended?.[1] !== undefined) {
    try {
      name = decodeURIComponent(extended[1])
    } catch {
      name = null
    }
  }
  if (name === null) {
    const plain = /filename\s*=\s*(?:"((?:[^"\\]|\\.)*)"|([^;\s]+))/i.exec(disposition)
    name = plain ? (plain[1]?.replace(/\\(.)/g, '$1') ?? plain[2] ?? null) : null
  }
  const base = name?.split(/[\\/]/).pop()?.trim() ?? ''

  return base === '' ? null : base
}

/**
 * What a request reads of a success: JSON, the bytes (a file the panel handles itself), the bytes with the file's name
 * (a file the panel saves), or nothing (is the file there?).
 */
type Reading = 'json' | 'blob' | 'file' | 'none'

/** The types a file the panel saves comes as (a backup: gzip); a page in its place is not the API's. */
const FILE_TYPES = new Set(['application/gzip', 'application/x-gzip', 'application/octet-stream'])

/** An answer's media type, without its parameters: «text/html; charset=UTF-8» is `text/html`. */
function mediaTypeOf(response: Response): string {
  return (response.headers.get('Content-Type') ?? '').split(';')[0]?.trim().toLowerCase() ?? ''
}

async function request<T>(
  url: string,
  method: string,
  headers: Record<string, string>,
  body?: unknown,
  { signIn = false, idempotencyKey, timeoutMs = TIMEOUT_MS, onUploadProgress, signal }: RequestOptions = {},
  reading: Reading = 'json',
): Promise<T> {
  const content = body === undefined ? undefined : holdsFile(body) ? formOf(body) : JSON.stringify(body)
  const endpoint = `${method} ${new URL(url, document.baseURI).pathname}`
  const controller = new AbortController()
  let timedOut = false
  const timer = setTimeout(() => {
    timedOut = true
    controller.abort()
  }, timeoutMs)
  const giveUp = () => controller.abort()
  if (signal?.aborted) giveUp()
  signal?.addEventListener('abort', giveUp, { once: true })
  const send = (address: string, init: RequestInit) => (onUploadProgress ? sendTracked(address, init, onUploadProgress) : fetch(address, init))

  const unsent = navigator.onLine === false
  let response: Response
  let text = ''
  let bytes: Blob | null = null
  try {
    response = await send(url, {
      method,
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        // The session API's CSRF guard: a browser cannot send a custom header cross-site.
        'X-Requested-With': 'XMLHttpRequest',
        ...(typeof content === 'string' ? { 'Content-Type': 'application/json' } : {}),
        ...(idempotencyKey === undefined ? {} : { 'Idempotency-Key': idempotencyKey }),
        ...headers,
      },
      body: content,
      signal: controller.signal,
    })
    // A failure is JSON whatever was asked for; a success is what was asked for.
    if (!response.ok || reading === 'json') text = response.status === 204 ? '' : await response.text()
    else if (reading === 'blob' || reading === 'file') bytes = await response.blob()
    else await response.body?.cancel()
  } catch {
    // The browser's own words ("Failed to fetch") mean nothing to the admin; lib/failure words what happened.
    const offline = navigator.onLine === false
    throw new ApiError(
      0,
      timedOut ? `No answer within ${timeoutMs / 1000} seconds` : 'No answer: the request did not reach the server',
      {},
      { endpoint, timedOut, offline, unsent: unsent && offline, foreign: true },
    )
  } finally {
    clearTimeout(timer)
    signal?.removeEventListener('abort', giveUp)
  }

  if (response.status === 204 || (response.ok && reading === 'none')) {
    return undefined as T
  }
  if (response.ok && reading === 'blob') {
    return bytes as T
  }
  if (response.ok && reading === 'file') {
    // A success that is no file — a host's login or a proxy's page answered 200 — is not saved as one.
    if (!FILE_TYPES.has(mediaTypeOf(response))) {
      throw new ApiError(response.status, `HTTP ${response.status} that is not a file`, {}, { endpoint, requestId: response.headers.get('X-Request-Id'), foreign: true })
    }
    return { bytes, name: fileNameOf(response.headers.get('Content-Disposition')) } as T
  }

  let payload: unknown = null
  let readable = true
  try {
    payload = JSON.parse(text)
  } catch {
    readable = false
  }
  const requestId = response.headers.get('X-Request-Id')

  if (!response.ok) {
    // Every failure PHP answers has the shape {message, errors?, request_id}; anything else came from between the panel
    // and PHP (a host's or a proxy's page).
    const data = (readable && payload !== null && typeof payload === 'object' ? payload : {}) as Partial<ErrorResponse>
    const message = typeof data.message === 'string' ? data.message : null
    const error = new ApiError(response.status, message ?? `HTTP ${response.status} without the API's answer`, data.errors ?? {}, {
      endpoint,
      requestId: data.request_id ?? requestId,
      retryAfter: retryAfterOf(response),
      foreign: message === null,
      debug: data.debug ? `${data.debug.exception}: ${data.debug.detail}` : null,
      challenge: response.headers.get('WWW-Authenticate'),
      kept: data.kept ?? null,
    })
    if (!signIn && (error.status === 401 || sessionReplaced(error))) {
      sessionEndListeners.forEach((listener) => listener(error))
    }
    throw error
  }

  // A success that is not JSON — an empty one too: PHP answers nothing as a 204 — came from something between the panel
  // and PHP.
  if (!readable) {
    throw new ApiError(response.status, `HTTP ${response.status} that is not JSON`, {}, { endpoint, requestId, foreign: true })
  }

  return payload as T
}

/** A `Retry-After` in seconds — sent as a number of seconds or as a date. */
function retryAfterOf(response: Response): number | null {
  const value = response.headers.get('Retry-After')
  if (value === null || value.trim() === '') return null
  const seconds = Number(value)
  const until = Number.isFinite(seconds) ? seconds * 1000 : Date.parse(value) - Date.now()

  return Number.isNaN(until) ? null : Math.max(0, Math.ceil(until / 1000))
}

/** The statuses whose answer has no body (a Response refuses one). */
const BODILESS = new Set([204, 205, 304])

/** An XMLHttpRequest's answer headers (its one block of `name: value` lines) as a fetch answer's. */
function headersOf(block: string): Headers {
  const headers = new Headers()
  for (const line of block.split(/\r?\n/)) {
    const colon = line.indexOf(':')
    if (colon > 0) headers.append(line.slice(0, colon).trim(), line.slice(colon + 1).trim())
  }
  return headers
}

/** What fetch rejects with once its signal aborts. */
const abortError = () => new DOMException('The operation was aborted.', 'AbortError')

/**
 * `fetch` for an upload whose progress is told (`onProgress`: the share of its bytes sent, 0 to 1), by XMLHttpRequest —
 * fetch tells none —, settled as fetch settles: with the answer, a TypeError when none came, an AbortError once
 * `init.signal` aborts.
 */
function sendTracked(url: string, init: RequestInit, onProgress: (sent: number) => void): Promise<Response> {
  return new Promise((resolve, reject) => {
    if (init.signal?.aborted) {
      reject(abortError())
      return
    }
    const xhr = new XMLHttpRequest()
    const abort = () => xhr.abort()
    const done = () => init.signal?.removeEventListener('abort', abort)
    xhr.open(init.method ?? 'GET', url)
    xhr.responseType = 'blob'
    new Headers(init.headers).forEach((value, name) => xhr.setRequestHeader(name, value))
    xhr.upload.addEventListener('progress', (event) => {
      if (event.lengthComputable && event.total > 0) onProgress(Math.min(1, event.loaded / event.total))
    })
    xhr.addEventListener('load', () => {
      done()
      const answer = BODILESS.has(xhr.status) ? null : (xhr.response as Blob | null)
      resolve(new Response(answer, { status: xhr.status, statusText: xhr.statusText, headers: headersOf(xhr.getAllResponseHeaders()) }))
    })
    xhr.addEventListener('error', () => {
      done()
      reject(new TypeError('Failed to fetch'))
    })
    xhr.addEventListener('abort', () => {
      done()
      reject(abortError())
    })
    init.signal?.addEventListener('abort', abort, { once: true })
    xhr.send((init.body ?? null) as XMLHttpRequestBodyInit | null)
  })
}

/** One write of an API, as lib/api-types lists them (PanelWrite, InstallWrite). */
interface Write {
  method: 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  /** Its path under the API's base, a parameter as the type of its value: `/plans/${number}`. */
  path: string
  /** What it takes: `undefined` for none. */
  body: unknown
  /** What it answers: `void` for nothing. */
  answer: unknown
}

type Method = Write['method']

/** The paths an API takes `method` at. */
type PathOf<W extends Write, M extends Method> = Extract<W, { method: M }>['path']

/** The write(s) a path matches — several for a path like `/orders/${number}/${action}`. */
type WriteAt<W extends Write, M extends Method, P extends string> = W extends { method: M; path: infer Pattern } ? (P extends Pattern ? W : never) : never

type BodyOf<W extends Write, M extends Method, P extends string> = WriteAt<W, M, P>['body']
type AnswerOf<W extends Write, M extends Method, P extends string> = WriteAt<W, M, P>['answer']

/** Every key a body may have: any member's of a oneOf. */
type KeysOf<T> = T extends unknown ? keyof T : never

/** A body with no field its write does not read: the API's objects are closed, so an extra field is a compile error. */
type Exact<B, Body> = B & { [K in Exclude<keyof B, KeysOf<Body>>]: never }

/**
 * The arguments after a write's path: its body — undefined for a write that takes none, optional when one of the writes
 * the path matches does — and the request's options.
 */
type BodyArgs<Body, B> = [Body] extends [undefined]
  ? [body?: undefined, options?: RequestOptions]
  : undefined extends Body
    ? [body?: Exact<B, NonNullable<Body>>, options?: RequestOptions]
    : [body: Exact<B, Body>, options?: RequestOptions]

/**
 * A client of the API at `base`. Writes are typed by their path (`W`: PanelWrite, InstallWrite): the path picks the body
 * and the answer, so a wrong field, a missing one or a body to a write that takes none is a compile error. A read names
 * its answer type. `headers` is called for every request (the installer's key can change).
 */
export function apiClient<W extends Write = never>(base: string, headers: () => Record<string, string> = () => ({})) {
  const write =
    <M extends Exclude<Method, 'DELETE'>>(method: M) =>
    <P extends PathOf<W, M>, B extends BodyOf<W, M, P>>(path: P, ...args: BodyArgs<BodyOf<W, M, P>, B>) =>
      request<AnswerOf<W, M, P>>(`${base}${path}`, method, headers(), ...args)

  return {
    /** A read; `query` (a list's search, filters, page) goes after a `?` when it holds anything. */
    get: <T>(path: string, query?: URLSearchParams) => request<T>(withQuery(`${base}${path}`, query), 'GET', headers()),
    /** Resolves when the file at `path` is there, else throws the API's failure (why a picture could not be drawn). */
    probe: (path: string) => request<void>(`${base}${path}`, 'GET', headers(), undefined, {}, 'none'),
    /** The bytes of the file at `path`. */
    blob: (path: string) => request<Blob>(`${base}${path}`, 'GET', headers(), undefined, {}, 'blob'),
    /** The file at `path` to save: its bytes and the name the server gives it (lib/save-file); a large one may wait longer (`timeoutMs`). */
    download: (path: string, { timeoutMs }: Pick<RequestOptions, 'timeoutMs'> = {}) => request<Download>(`${base}${path}`, 'GET', headers(), undefined, { timeoutMs }, 'file'),
    post: write('POST'),
    put: write('PUT'),
    patch: write('PATCH'),
    /** A removal; `query` (what the screen showed: a rule list's `rule`) goes after a `?` when it holds anything. */
    delete: <P extends PathOf<W, 'DELETE'>>(path: P, query?: URLSearchParams) => request<AnswerOf<W, 'DELETE', P>>(withQuery(`${base}${path}`, query), 'DELETE', headers()),
  }
}

/**
 * The shop every request names: the one the owner's tab shows, by its address; an agent's, the one the tab's session was
 * opened in — none until it is known. Every tab of a browser shares one session, so naming it is what keeps a tab's
 * requests out of a shop it does not show.
 */
let shownShop: number | null = appConfig.shop

/**
 * An agent's session was opened, or read, in the shop `id`: the tab's requests name it from now on. It stays named once
 * the session ended, so a request of a screen still closing is never done in the next one's shop.
 */
export function showShop(id: number): void {
  if (appConfig.shop === null) shownShop = id
}

/** This panel's API (/api/admin or /api/agent), session-authenticated, in the shop the tab shows. */
export const api = apiClient<PanelWrite>(appConfig.apiBase, (): Record<string, string> => (shownShop === null ? {} : { 'X-Shop': String(shownShop) }))

/**
 * The address of an API file the browser fetches itself (an <img>, a <video>, a download link), which carries no
 * header: the shop goes in the `shop` query parameter instead.
 */
export function mediaUrl(path: string, query: Record<string, string> = {}): string {
  return withQuery(`${appConfig.apiBase}${path}`, new URLSearchParams({ ...query, ...(shownShop === null ? {} : { shop: String(shownShop) }) }))
}

/** An address with its query after a `?` when it holds anything (read off its text: `URLSearchParams.size` is too new). */
function withQuery(address: string, query: URLSearchParams | undefined): string {
  const search = query?.toString() ?? ''

  return search === '' ? address : `${address}?${search}`
}

/** The API's root, for /api/app (the shop's name, whether it is installed). The installer has its own client (its key). */
export const rootApi = apiClient(appConfig.apiRoot)
