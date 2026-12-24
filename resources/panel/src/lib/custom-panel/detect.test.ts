import { describe, expect, it } from 'vitest'
import { ApiError } from '@/lib/api'
import {
  addressToOffer,
  applyQuestion,
  canApply,
  detectFailureWords,
  detectRequest,
  DOCUMENT_MOST,
  documentProblem,
  documentText,
  failedChecks,
  findingGroups,
  holdsOwnRecipe,
  panelLine,
  unconfirmed,
  type DetectDraft,
  type DetectFinding,
  type DetectResult,
} from '@/lib/custom-panel/detect'
import { newRecipe, readRecipe } from '@/lib/custom-panel/recipe'
import { isolate } from '@/lib/direction'
import { messageOf } from '@/lib/failure'

/** A finding of a state, named by its part. */
const finding = (part: string, state: string): DetectFinding => ({ part, label: part, state: state as DetectFinding['state'], note: '', source: null })

/** An answer with these findings and suggestion, a recipe built. */
const result = (findings: DetectFinding[] = [], suggested: string | null = null): DetectResult => ({
  source: { kind: 'file', url: null },
  panel: { title: 'Seller API', version: '1.2.0', standard: 'OpenAPI 3.0.3' },
  connector: null,
  address: { suggested, note: '' },
  recipe: { ...newRecipe() },
  findings,
  checks: null,
  notes: [],
})

describe('the request', () => {
  const draft: DetectDraft = {
    driver: 'custom',
    id: 7,
    name: 'آلمان',
    base_url: 'https://panel.example.com',
    api_token: 'secret-token',
    username: 'admin',
    password: 'pass',
    clear_password: false,
    recipe: newRecipe(),
    recipe_pass: 'abc',
    verify_tls: true,
    timeout: 30,
    subscription_url: '',
    proxy_enabled: true,
    proxy_host: '10.0.0.1',
    proxy_port: 1080,
    proxy_username: 'p',
    proxy_password: 'q',
    delivery: 'subscription',
    is_active: true,
  }

  it('sends the draft’s connection — its credentials and the saved server’s id — and none of what it sells', () => {
    const sent = detectRequest(draft, { source: 'address', check: true })
    expect(sent).toEqual({
      driver: 'custom',
      id: 7,
      base_url: 'https://panel.example.com',
      api_token: 'secret-token',
      username: 'admin',
      password: 'pass',
      clear_password: false,
      verify_tls: true,
      timeout: 30,
      proxy_enabled: true,
      proxy_host: '10.0.0.1',
      proxy_port: 1080,
      proxy_username: 'p',
      proxy_password: 'q',
      source: 'address',
      check: true,
    })
  })

  it('never sends the draft’s recipe, which a half-written one would have refused, nor a pass', () => {
    const sent = detectRequest(draft, { source: 'address', check: true })
    expect(sent).not.toHaveProperty('recipe')
    expect(sent).not.toHaveProperty('recipe_pass')
    expect(sent).not.toHaveProperty('name')
    expect(sent).not.toHaveProperty('delivery')
  })

  it('sends a file’s text with a file alone, and the checks as asked', () => {
    expect(detectRequest(draft, { source: 'file', document: '{"openapi":"3.0.3"}', check: false })).toMatchObject({ source: 'file', document: '{"openapi":"3.0.3"}', check: false })
    expect(detectRequest(draft, { source: 'address', check: false })).not.toHaveProperty('document')
  })

  it('sends a file built without checks only what it reads: no credential or proxy field, which it never uses, can refuse it', () => {
    const halfTyped: DetectDraft = { ...draft, proxy_host: '', proxy_port: 'x', timeout: '' }
    expect(detectRequest(halfTyped, { source: 'file', document: 'openapi: 3.0.3', check: false })).toEqual({
      driver: 'custom',
      base_url: 'https://panel.example.com',
      verify_tls: true,
      timeout: 30,
      proxy_enabled: false,
      source: 'file',
      document: 'openapi: 3.0.3',
      check: false,
    })
    // A half-typed address is left out with them; the form's own timeout goes while it is one.
    expect(detectRequest({ ...draft, base_url: 'panel.exa' }, { source: 'file', document: 'x', check: false })).not.toHaveProperty('base_url')
    expect(detectRequest(draft, { source: 'file', document: 'x', check: false }).timeout).toBe(30)
    expect(detectRequest({ ...draft, timeout: '45' }, { source: 'file', document: 'x', check: false }).timeout).toBe(45)
    expect(detectRequest({ ...draft, timeout: '۴۵' }, { source: 'file', document: 'x', check: false }).timeout).toBe(45)
  })

  it('sends a file checked on the panel the whole connection, which the checks use', () => {
    expect(detectRequest(draft, { source: 'file', document: 'x', check: true })).toMatchObject({ api_token: 'secret-token', proxy_host: '10.0.0.1', id: 7 })
  })

  it('leaves out what the draft does not have (a new server’s id)', () => {
    const { id: _id, ...unsaved } = draft
    expect(detectRequest(unsaved, { source: 'address', check: true })).not.toHaveProperty('id')
  })
})

describe('a picked file', () => {
  it('is taken by its extension, in any case', () => {
    expect(documentProblem({ name: 'openapi.json', size: 10 })).toBeNull()
    expect(documentProblem({ name: 'API.YAML', size: 10 })).toBeNull()
    expect(documentProblem({ name: 'swagger.yml', size: 10 })).toBeNull()
  })

  it('is refused when it is no JSON or YAML by its name', () => {
    expect(documentProblem({ name: 'openapi.txt', size: 10 })).toEqual(expect.stringContaining('JSON'))
    expect(documentProblem({ name: 'openapi', size: 10 })).not.toBeNull()
    expect(documentProblem({ name: 'json', size: 10 })).not.toBeNull()
  })

  it('is refused when empty', () => {
    expect(documentProblem({ name: 'a.json', size: 0 })).toEqual(expect.stringContaining('خالی'))
  })

  it('is taken up to 2 MiB in bytes, refused past it', () => {
    expect(DOCUMENT_MOST).toBe(2_097_152)
    expect(documentProblem({ name: 'a.json', size: 2_097_152 })).toBeNull()
    expect(documentProblem({ name: 'a.json', size: 2_097_153 })).toEqual(expect.stringContaining('۲ مگابایت'))
  })
})

describe('a picked file’s text', () => {
  const bytes = (...values: number[]) => new Uint8Array(values)
  const utf8 = (text: string) => new TextEncoder().encode(text)

  it('is read as UTF-8, a byte order mark dropped', () => {
    expect(documentText(utf8('openapi: 3.0.3'))).toEqual({ text: 'openapi: 3.0.3' })
    expect(documentText(bytes(0xef, 0xbb, 0xbf, ...utf8('{"openapi":"3.1.0"}')))).toEqual({ text: '{"openapi":"3.1.0"}' })
    expect(documentText(utf8('title: پنل'))).toEqual({ text: 'title: پنل' })
  })

  it('is refused in words when the file is UTF-16, with or without its byte order mark', () => {
    for (const file of [bytes(0xff, 0xfe, 0x7b, 0x00), bytes(0xfe, 0xff, 0x00, 0x7b), bytes(0x7b, 0x00, 0x22, 0x00)]) {
      expect(documentText(file)).toEqual({ problem: expect.stringContaining('UTF-16') })
    }
  })

  it('is refused when it is no UTF-8 text at all', () => {
    expect(documentText(bytes(0x7b, 0xc3, 0x28, 0x7d))).toEqual({ problem: expect.stringContaining('UTF-8') })
  })
})

describe('a build not made, in words', () => {
  const file = { source: 'file' as const, check: false }

  it('says a body too large for the host never reached the shop, and what to do', () => {
    const words = detectFailureWords(new ApiError(413, 'درخواست بزرگ‌تر از حد مجاز است.'), file)
    expect(words).toContain('فایل به فروشگاه نرسید')
    expect(words).toContain('«پیدا کردن در آدرس پنل»')
  })

  it('says a refusal of the description itself as the server words it', () => {
    const failure = new ApiError(422, 'x', { source: ['در ۲۴ جای معمول توضیح API پیدا نشد؛ فایل آن را بارگذاری کنید.'] })
    expect(detectFailureWords(failure, { source: 'address', check: true })).toBe('در ۲۴ جای معمول توضیح API پیدا نشد؛ فایل آن را بارگذاری کنید.')
  })

  it('leads the form’s fields refused with a line saying so, each by its name unless its message names it', () => {
    const failure = new ApiError(422, 'x', { proxy_host: ['خالی است.'], timeout: ['تایم‌اوت اتصال باید بین ۵ تا ۱۲۰ ثانیه باشد.'] })
    expect(detectFailureWords(failure, { source: 'address', check: true }).split('\n')).toEqual([
      'ساخت انجام نشد؛ این‌ها را در فرم درست کنید:',
      'آدرس پراکسی: خالی است.',
      'تایم‌اوت اتصال باید بین ۵ تا ۱۲۰ ثانیه باشد.',
    ])
  })

  it('tells a file checked on the panel that it may go without the checks', () => {
    const failure = new ApiError(422, 'x', { proxy_host: ['خالی است.'] })
    expect(detectFailureWords(failure, { source: 'file', check: true })).toContain('تیک «امتحان روی خود پنل» را بردارید')
  })

  it('words any other failure as the panels do', () => {
    const failure = new ApiError(500, 'boom')
    expect(detectFailureWords(failure, file)).toBe(messageOf(failure))
  })
})

describe('the findings', () => {
  it('come in the order the owner acts on them — to confirm, not found, guessed, found —, the server’s order within each', () => {
    const groups = findingGroups([finding('auth', 'found'), finding('user.used.unit', 'confirm'), finding('requests.list', 'missing'), finding('names', 'confirm'), finding('user.used', 'guessed')])
    expect(groups.map((group) => group.state)).toEqual(['confirm', 'missing', 'guessed', 'found'])
    expect(groups[0]?.items).toEqual([
      { finding: finding('user.used.unit', 'confirm'), index: 1 },
      { finding: finding('names', 'confirm'), index: 3 },
    ])
    expect(groups.map((group) => group.title)).toEqual(['باید تایید کنید', 'پیدا نشد', 'حدس زده شد', 'پیدا شد'])
  })

  it('leave out a group without any', () => {
    expect(findingGroups([finding('auth', 'found')]).map((group) => group.state)).toEqual(['found'])
    expect(findingGroups([])).toEqual([])
  })

  it('never drop one of a state not known yet: it is looked over with the guesses', () => {
    const groups = findingGroups([finding('auth', 'unsure'), finding('names', 'guessed')])
    expect(groups).toHaveLength(1)
    expect(groups[0]?.state).toBe('guessed')
    expect(groups[0]?.items.map(({ index }) => index)).toEqual([0, 1])
  })

  it('keep a tick by its place, a part named twice ticked once each', () => {
    const findings = [finding('user.expire.unit', 'confirm'), finding('user.expire.unit', 'confirm')]
    expect(unconfirmed(findings, new Set([0]))).toBe(1)
    expect(unconfirmed(findings, new Set([0, 1]))).toBe(0)
  })
})

describe('taking the recipe', () => {
  const findings = [finding('auth', 'found'), finding('user.used.unit', 'confirm'), finding('values.unlimited_traffic', 'confirm'), finding('requests.list', 'missing')]

  it('waits for every finding to confirm, ticked', () => {
    expect(canApply(result(findings), new Set())).toBe(false)
    expect(canApply(result(findings), new Set([1]))).toBe(false)
    expect(canApply(result(findings), new Set([1, 2]))).toBe(true)
  })

  it('needs nothing ticked when nothing is to confirm — what is missing is filled in after', () => {
    expect(canApply(result([finding('requests.list', 'missing')]), new Set())).toBe(true)
  })

  it('counts the checks on the panel that failed — a warning beside it, never a hold', () => {
    const check = (ok: boolean) => ({ step: 'test' as const, label: 'تست اتصال', ok, note: '', request: null, status: null, excerpt: null })
    expect(failedChecks({ ...result(), checks: [check(true), check(false), check(false)] })).toBe(2)
    expect(failedChecks(result())).toBe(0)
    expect(canApply({ ...result(), checks: [check(false)] }, new Set())).toBe(true)
  })

  it('is never offered without a recipe', () => {
    expect(canApply({ ...result(), recipe: null }, new Set())).toBe(false)
  })

  it('asks first only when the editor holds a recipe of the owner’s, not a new one’s example', () => {
    expect(holdsOwnRecipe(newRecipe())).toBe(false)
    // As a new server's draft holds it: read back from nothing kept.
    expect(holdsOwnRecipe(readRecipe(null))).toBe(false)
    const own = newRecipe()
    own.requests.get.path = '/api/v1/users/{{username}}'
    expect(holdsOwnRecipe(own)).toBe(true)
  })
})

describe('what taking the recipe asks first', () => {
  const own = newRecipe()
  own.requests.get.path = '/api/v1/users/{{username}}'

  it('is nothing when the editor holds a new recipe and the form the address', () => {
    expect(applyQuestion(result([], null), newRecipe(), 'https://panel.example.com')).toBeNull()
    expect(applyQuestion(result([], 'https://panel.example.com/api/v1'), newRecipe(), 'https://panel.example.com/api/v1/')).toBeNull()
  })

  it('is the owner’s recipe put aside', () => {
    expect(applyQuestion(result([], null), own, 'https://panel.example.com')).toEqual({ replaces: true, address: null })
  })

  it('is the suggested address the form does not hold yet — with the recipe put aside too, when it is one of the owner’s', () => {
    expect(applyQuestion(result([], 'https://panel.example.com/api/v1'), newRecipe(), 'https://panel.example.com')).toEqual({ replaces: false, address: 'https://panel.example.com/api/v1' })
    expect(applyQuestion(result([], 'https://panel.example.com/api/v1'), own, 'https://panel.example.com')).toEqual({ replaces: true, address: 'https://panel.example.com/api/v1' })
  })
})

describe('the suggested address', () => {
  it('is offered while the form holds another', () => {
    expect(addressToOffer(result([], 'https://panel.example.com/api/v1'), 'https://panel.example.com')).toBe('https://panel.example.com/api/v1')
  })

  it('is not offered when the form holds it already, a trailing slash or the host’s case aside', () => {
    expect(addressToOffer(result([], 'https://panel.example.com/api/v1'), 'https://Panel.Example.com/api/v1/')).toBeNull()
    expect(addressToOffer(result([], 'https://panel.example.com/api/v1/'), ' https://panel.example.com/api/v1 ')).toBeNull()
  })

  it('is not offered when there is none', () => {
    expect(addressToOffer(result([], null), 'https://panel.example.com')).toBeNull()
    expect(addressToOffer(result([], '  '), 'https://panel.example.com')).toBeNull()
  })

  it('is offered to an empty form', () => {
    expect(addressToOffer(result([], 'https://panel.example.com/api'), '')).toBe('https://panel.example.com/api')
  })
})

describe('the panel’s line', () => {
  it('says its title, version and standard, each Latin run isolated', () => {
    expect(panelLine({ title: 'Seller API', version: '1.2.0', standard: 'OpenAPI 3.0.3' })).toBe(`${isolate('Seller API')} · نسخه ${isolate('1.2.0')} · ${isolate('OpenAPI 3.0.3')}`)
  })

  it('names a panel without a title, and leaves out what is blank', () => {
    expect(panelLine({ title: '', version: '', standard: 'Swagger 2.0' })).toBe(`پنل بدون نام · ${isolate('Swagger 2.0')}`)
  })
})
