import { describe, expect, it } from 'vitest'
import { faultsOf, recipeHints } from '@/lib/custom-panel/check'
import {
  addedRequest,
  keptMatch,
  lacksEquals,
  lostWith,
  newLogin,
  newRecipe,
  newRequest,
  newSecret,
  newToken,
  optionalRequests,
  readRecipe,
  readsConfigs,
  readsCredentials,
  recipeToSend,
  requestLabel,
  sellsPackages,
  stringsOf,
  withoutPackages,
  withPackages,
} from '@/lib/custom-panel/recipe'
import { fixture } from '@/test/php'

/** A recipe the server's own tests use (tests/Fixtures), as its file holds it. */
const kept = (name: string) => fixture(name) as Record<string, unknown>

describe('a new recipe', () => {
  it('holds every required part: the four requests, the user’s required readings and the not-found match', () => {
    const recipe = newRecipe()
    expect(recipe.version).toBe(1)
    expect(Object.keys(recipe.requests)).toEqual(['create', 'get', 'update', 'delete'])
    expect(recipe.user.limit.path).not.toBe('')
    expect(recipe.user.expire.path).not.toBe('')
    expect(recipe.user.enabled.on).toEqual(['active'])
    expect(recipe.errors.not_found.status).toEqual([404])
  })

  it('sends its JSON bodies as valid JSON with the placeholders inside strings', () => {
    const body = newRecipe().requests.create.body
    expect(body.type).toBe('json')
    expect(JSON.parse(body.json)).toMatchObject({ username: '{{username}}', data_limit: '{{traffic_bytes}}' })
  })
})

describe('a request added in the editor', () => {
  it('starts with its likely method and a blank path: a fault until written, never «/» going live as written', () => {
    const recipe = newRecipe()
    expect(addedRequest(recipe, 'reset')).toEqual(newRequest('POST', ''))
    expect(addedRequest(recipe, 'rotate')).toEqual(newRequest('POST', ''))
    for (const key of ['list', 'configs', 'test', 'balance'] as const) expect(addedRequest(recipe, key)).toEqual(newRequest('GET', ''))
    recipe.requests.reset = addedRequest(recipe, 'reset')
    expect(faultsOf(recipeHints(recipe, 'subscription'))).toContainEqual({ at: 'requests.reset.path', message: expect.stringContaining('مسیر خالی است.') })
  })

  it('starts a term-on-hold request as a copy of its twin, or blank without one', () => {
    const recipe = newRecipe()
    const onHold = addedRequest(recipe, 'create_on_hold')
    expect(onHold).toEqual(recipe.requests.create)
    expect(onHold).not.toBe(recipe.requests.create)
    expect(addedRequest({ ...recipe, requests: { ...recipe.requests, update: undefined } }, 'update_on_hold')).toEqual(newRequest('PUT', ''))
  })
})

describe('reading a recipe kept or read from a file', () => {
  it('keeps what is right as it was', () => {
    const recipe = newRecipe()
    recipe.requests.list = newRequest('GET', '/api/users')
    recipe.list = { items: 'users', total: 'total' }
    recipe.user.ip_limit = { path: 'ip_limit' }
    recipe.errors.taken = { status: [409] }
    expect(readRecipe(JSON.parse(JSON.stringify(recipe)))).toEqual(recipe)
  })

  it('fills a missing required part blank and drops a part of the wrong kind or an unknown key', () => {
    const read = readRecipe({ version: 1, requests: { get: { method: 'FETCH', path: 7, query: [['a', 1], 'x'] } }, user: { used: 'nope' }, extra: true })
    expect(read.requests.get.method).toBe('GET')
    expect(read.requests.get.path).toBe('7')
    expect(read.requests.get.query).toEqual([['a', '1']])
    expect(read.requests.create).toEqual(newRequest('POST', ''))
    expect(read.user.used).toBeUndefined()
    expect('extra' in read).toBe(false)
  })

  it('leaves a request without its path blank, never «/» — which the server would take as written', () => {
    const read = readRecipe({ version: 1, requests: { update: { method: 'PUT' }, delete: { method: 'DELETE', path: null } } })
    expect(read.requests.update?.path).toBe('')
    expect(read.requests.delete.path).toBe('')
  })

  it('reads a built recipe without update and delete as faults to fix, not as a recipe that is whole', () => {
    // As «ساخت خودکار» may build one: the panel's description had no update or delete.
    const built = recipeToSend(newRecipe()) as unknown as Record<string, Record<string, unknown>>
    const { update: _update, delete: _delete, ...requests } = built.requests ?? {}
    const read = readRecipe({ ...built, requests })
    expect(read.requests.update).toEqual(newRequest('PUT', ''))
    expect(read.requests.delete).toEqual(newRequest('DELETE', ''))
    const faults = faultsOf(recipeHints(read, 'subscription'))
    expect(faults).toContainEqual({ at: 'requests.update.path', message: expect.stringContaining(`«${requestLabel('update', false)}»: مسیر خالی است.`) })
    expect(faults).toContainEqual({ at: 'requests.delete.path', message: expect.stringContaining(`«${requestLabel('delete', false)}»: مسیر خالی است.`) })
    // Written back, it is blank still: the server refuses it as the editor does.
    expect(recipeToSend(read).requests.update?.path).toBe('')
  })

  it('leaves the user’s name and the on and off words blank when the source left them out: faults, never a guess', () => {
    const read = readRecipe({ version: 1, values: { unlimited_traffic: 'zero', never_expires: 'zero' }, user: { root: '' } })
    expect(read.user.name).toBe('')
    expect(read.values.on).toBe('')
    expect(read.values.off).toBe('')
    const faults = faultsOf(recipeHints(read, 'subscription')).map((hint) => hint.at)
    expect(faults).toEqual(expect.arrayContaining(['user.name', 'values.on', 'values.off']))
  })

  it('keeps a success test’s value as written, and one missing missing — never a guessed true', () => {
    const okOf = (ok: unknown) => readRecipe({ version: 1, requests: { create: { ...newRequest('POST'), ok } } }).requests.create.ok
    expect(okOf({ path: 'success', equals: false })).toEqual({ path: 'success', equals: false })
    expect(okOf({ path: 'success', equals: null })).toEqual({ path: 'success', equals: null })
    for (const ok of [{ path: 'success' }, { path: 'success', equals: [true] }]) {
      const read = okOf(ok)
      expect(read).toEqual({ path: 'success' })
      expect(read && lacksEquals(read)).toBe(true)
    }
  })

  it('reads anything that is no object as a new recipe', () => {
    expect(readRecipe(null).requests.get.path).toBe(newRecipe().requests.get.path)
  })

  it('leaves the part a sign-in mode needs blank when the source left it out: what the editor shows is what is sent, its faults shown', () => {
    const token = readRecipe({ version: 1, auth: { mode: 'token' } })
    expect(token.auth.token).toEqual({ in: 'header', name: '', value: '' })
    expect(faultsOf(recipeHints(token, 'subscription')).map((hint) => hint.at)).toContain('auth.token')
    const login = readRecipe({ version: 1, auth: { mode: 'login' } })
    expect(login.auth.login).toEqual({ request: newRequest('POST', ''), token_path: '', minutes: 60 })
    expect(faultsOf(recipeHints(login, 'subscription')).map((hint) => hint.at)).toContain('auth.login.request.path')
    // A login request kept without its path is as blank.
    expect(readRecipe({ version: 1, auth: { mode: 'login', login: { request: { method: 'POST' }, token_path: '', minutes: 30 } } }).auth.login?.request.path).toBe('')
    const sent = readRecipe({ version: 1, auth: { mode: 'login', login: { request: newRequest('POST', '/login'), token_path: 'token', minutes: 30 } } }).auth.login
    expect(sent?.send).toEqual({ in: 'header', name: '', value: '' })
    // A cookie session sends no token.
    const cookies = readRecipe({ version: 1, auth: { mode: 'login', login: { request: newRequest('POST', '/login'), token_path: '', minutes: 30 } } }).auth.login
    expect(cookies?.send).toBeUndefined()
  })
})

describe('a match as the editor keeps it', () => {
  it('keeps the words with a blank path — the whole answer — and drops that path once the words are cleared', () => {
    expect(keptMatch({ contains: 'not found' })).toEqual({ path: '', contains: 'not found' })
    expect(keptMatch({ status: [404], path: '', contains: '' })).toEqual({ status: [404] })
    expect(keptMatch({ status: [], path: 'detail', contains: '' })).toEqual({ path: 'detail' })
    expect(keptMatch({ status: [404], path: 'detail', contains: 'gone' })).toEqual({ status: [404], path: 'detail', contains: 'gone' })
  })
})

describe('the recipe as it is sent', () => {
  it('leaves out the sign-in parts of the modes not chosen, and readings whose requests are not there', () => {
    const recipe = newRecipe()
    recipe.auth = { mode: 'login', token: { in: 'header', name: 'Authorization', value: 'Bearer {{token}}' }, login: newLogin() }
    recipe.list = { items: 'users' }
    recipe.configs_answer = { path: '', format: 'text' }
    const sent = recipeToSend(recipe)
    expect(sent.auth.token).toBeUndefined()
    expect(sent.auth.login).toBeDefined()
    expect(sent.list).toBeUndefined()
    expect(sent.configs_answer).toBeUndefined()
    // The draft keeps them.
    expect(recipe.auth.token).toBeDefined()
  })

  it('empties a body’s other kinds, and leaves out an empty link prefix and a match’s path without words beside a status', () => {
    const recipe = newRecipe()
    recipe.requests.get.body = { type: 'none', json: '{"a": 1}', form: [['a', 'b']] }
    recipe.user.link = { path: 'subscription_url', prefix: '' }
    recipe.errors.not_found = { status: [404], path: 'detail' }
    recipe.errors.taken = { status: [409], path: 'detail', contains: 'exists' }
    const sent = recipeToSend(recipe)
    expect(sent.requests.get.body).toEqual({ type: 'none', json: '', form: [] })
    expect(sent.user.link).toEqual({ path: 'subscription_url' })
    expect(sent.errors.not_found).toEqual({ status: [404] })
    expect(sent.errors.taken).toEqual({ status: [409], path: 'detail', contains: 'exists' })
  })

  it('keeps nothing of a sign-in when there is none', () => {
    const recipe = newRecipe()
    recipe.auth.mode = 'none'
    expect(recipeToSend(recipe).auth).toEqual({ mode: 'none' })
  })

  it('reads words without a path in the whole answer, as the server keeps them', () => {
    const recipe = newRecipe()
    recipe.errors.not_found = { contains: 'not found' }
    expect(recipeToSend(recipe).errors.not_found).toEqual({ path: '', contains: 'not found' })
  })

  it('leaves out an optional reading without a path, which the draft keeps with its unit or prefix', () => {
    const recipe = newRecipe()
    recipe.user.upload = { path: '', unit: 'gb' }
    recipe.user.ip_limit = { path: '' }
    recipe.user.link = { path: '', prefix: 'https://sub.example.com' }
    recipe.user.configs = { path: '' }
    const sent = recipeToSend(recipe)
    expect(sent.user.upload).toBeUndefined()
    expect(sent.user.ip_limit).toBeUndefined()
    expect(sent.user.link).toBeUndefined()
    expect(sent.user.configs).toBeUndefined()
    expect(sent.user.used).toEqual({ path: 'used_traffic', unit: 'bytes' })
    expect(recipe.user.upload).toEqual({ path: '', unit: 'gb' })
  })

  it('reads configs by a path in get’s answer or by the configs request, never by a path left blank', () => {
    const recipe = newRecipe()
    expect(readsConfigs(recipe)).toBe(false)
    recipe.user.configs = { path: '' }
    expect(readsConfigs(recipe)).toBe(false)
    recipe.user.configs = { path: 'links' }
    expect(readsConfigs(recipe)).toBe(true)
    delete recipe.user.configs
    recipe.requests.configs = newRequest('GET', '/api/user/{{username}}/links')
    expect(readsConfigs(recipe)).toBe(true)
  })

  it('sends a query parameter’s token as the token itself, whatever the draft kept from a header', () => {
    const recipe = newRecipe()
    recipe.auth.token = { in: 'query', name: 'key', value: 'Bearer {{token}}' }
    expect(recipeToSend(recipe).auth.token).toEqual({ in: 'query', name: 'key', value: '{{token}}' })
    recipe.auth = { mode: 'login', login: { ...newLogin(), send: { in: 'query', name: 'session', value: 'Bearer {{token}}' } } }
    expect(recipeToSend(recipe).auth.login?.send).toEqual({ in: 'query', name: 'session', value: '{{token}}' })
  })

  it('sends the same recipe again once read back from what it sent', () => {
    const recipe = newRecipe()
    recipe.auth = { mode: 'login', login: { ...newLogin(), token_path: '', send: { in: 'query', name: 'session', value: 'x {{token}}' } } }
    recipe.user.on_hold = { path: '', unit: 'days' }
    recipe.user.link = { path: 'subscription_url', prefix: '' }
    recipe.errors.not_found = { status: [404], contains: 'gone' }
    recipe.errors.taken = { status: [409], path: 'detail' }
    const sent = recipeToSend(recipe)
    expect(recipeToSend(readRecipe(JSON.parse(JSON.stringify(sent))))).toEqual(sent)
  })
})

describe('the server’s own recipes', () => {
  it.each(['custom-panel-0.12-rig', 'custom-panel-marzban', 'custom-panel-package'])('sends %s as its file holds it', (name) => {
    const file = kept(name)
    expect(recipeToSend(readRecipe(file))).toEqual(file)
  })

  it.each(['custom-panel-0.12-rig', 'custom-panel-package'])('sends %s, kept in the server’s order, in that order key for key', (name) => {
    const file = kept(name)
    expect(JSON.stringify(recipeToSend(readRecipe(file)))).toBe(JSON.stringify(file))
  })

  it('sends the requests in the server’s order, whatever order a file wrote them in', () => {
    expect(Object.keys(recipeToSend(readRecipe(kept('custom-panel-marzban'))).requests)).toEqual(['create', 'get', 'update', 'delete', 'reset', 'list', 'rotate', 'create_on_hold'])
  })

  it('reads the package fixture’s recipe as a package panel’s that gives a username and password', () => {
    const recipe = readRecipe(kept('custom-panel-package'))
    expect(sellsPackages(recipe)).toBe(true)
    expect(readsCredentials(recipe)).toBe(true)
    expect(recipe.requests.update).toBeDefined()
    expect(readsCredentials(readRecipe(kept('custom-panel-0.12-rig')))).toBe(false)
  })
})

describe('a package panel’s recipe', () => {
  it('fills the requests its kind requires, and no update, when a file leaves them out', () => {
    const recipe = readRecipe({ version: 1, packages: { key: 'id', title: 'title', traffic: { path: 't', unit: 'gb' }, days: 'd' }, requests: {} })
    expect(Object.keys(recipe.requests)).toEqual(['create', 'get', 'delete', 'enable', 'disable', 'packages', 'renew'])
    expect(recipe.requests.packages?.method).toBe('GET')
    // A terms panel's has its update filled.
    expect(Object.keys(readRecipe({ version: 1, requests: {} }).requests)).toEqual(['create', 'get', 'update', 'delete'])
  })

  it('is made from a new recipe with its requests as they start, and back again to the same requests', () => {
    const packaged = withPackages(newRecipe())
    expect(sellsPackages(packaged)).toBe(true)
    const keys = Object.keys(packaged.requests)
    keys.sort()
    expect(keys).toEqual(['create', 'delete', 'disable', 'enable', 'get', 'packages', 'renew'])
    expect(JSON.parse(packaged.requests.create.body.json)).toEqual({ username: '{{username}}', package: '{{package}}' })
    const back = withoutPackages(packaged)
    expect(sellsPackages(back)).toBe(false)
    expect(back.requests.create).toEqual(newRecipe().requests.create)
    expect(back.requests.update).toEqual(newRecipe().requests.update)
    expect(back.requests.renew).toBeUndefined()
    expect(back.requests.packages).toBeUndefined()
  })

  it('drops the terms panel’s own requests as it is made, and keeps a create or update the owner changed', () => {
    const recipe = newRecipe()
    recipe.requests.reset = newRequest('POST', '/reset')
    recipe.requests.create_on_hold = newRequest('POST', '/hold')
    recipe.requests.create = newRequest('POST', '/mine')
    if (recipe.requests.update) recipe.requests.update.path = '/mine/{{username}}'
    const packaged = withPackages(recipe)
    expect(packaged.requests.reset).toBeUndefined()
    expect(packaged.requests.create_on_hold).toBeUndefined()
    expect(packaged.requests.create.path).toBe('/mine')
    expect(packaged.requests.update?.path).toBe('/mine/{{username}}')
  })

  it('is told what switching the kind loses for good: what the owner wrote — nothing of a new recipe’s example', () => {
    const fresh = newRecipe()
    expect(lostWith(fresh, withPackages(fresh))).toEqual([])
    const packaged = withPackages(fresh)
    expect(lostWith(packaged, withoutPackages(packaged))).toEqual([])

    const recipe = newRecipe()
    recipe.requests.reset = newRequest('POST', '/reset')
    recipe.requests.list = newRequest('GET', '/users')
    expect(lostWith(recipe, withPackages(recipe))).toEqual([`«${requestLabel('reset', false)}»`])

    const mapped = withPackages(newRecipe())
    if (mapped.packages) mapped.packages = { ...mapped.packages, items: 'data.mine' }
    mapped.requests.add_days = newRequest('POST', '/days')
    expect(lostWith(mapped, withoutPackages(mapped))).toEqual([`«${requestLabel('add_days', true)}»`, 'جای پکیج‌ها در جواب'])
  })

  it('offers its own optional requests: an update («ویرایش مشخصات»), days added, the credit — never the terms panel’s', () => {
    expect(optionalRequests(true)).toEqual(['update', 'list', 'rotate', 'configs', 'test', 'add_days', 'balance'])
    expect(optionalRequests(false)).toEqual(['enable', 'disable', 'reset', 'list', 'rotate', 'configs', 'test', 'create_on_hold', 'update_on_hold', 'balance'])
    expect(requestLabel('update', true)).toBe('ویرایش مشخصات')
    expect(requestLabel('update', false)).toBe('ویرایش کاربر')
  })
})

describe('the strings of a JSON body', () => {
  it('are read at every depth, in their order', () => {
    expect(stringsOf({ a: 'x', b: ['y', { c: 'z' }, 1, null], d: 'w' })).toEqual(['x', 'y', 'z', 'w'])
    expect([stringsOf('x'), stringsOf(3), stringsOf(null)]).toEqual([['x'], [], []])
  })

  it('are read from a body nested thousands deep, as one may be pasted, before it is refused for its depth', () => {
    const deep = `${'['.repeat(20_000)}"x"${']'.repeat(20_000)}`
    expect(stringsOf(JSON.parse(deep))).toEqual(['x'])
  })
})

describe('what a 0.12.1 recipe sends', () => {
  it('leaves out a page size its request does not page by, a credit map without its request, no words, and blank places', () => {
    const recipe = withPackages(newRecipe())
    recipe.requests.list = newRequest('GET', '/api/users')
    recipe.list = { items: 'users', page_size: 50 }
    recipe.balance = { available: 'credit' }
    recipe.packages = { items: '', key: 'id', title: 'title', traffic: { path: 't', unit: 'gb' }, unlimited: [], days: 'd', devices: '', price: '', page_size: 20 }
    const sent = recipeToSend(recipe)
    expect(sent.list).toEqual({ items: 'users' })
    expect(sent.balance).toBeUndefined()
    expect(sent.packages).toEqual({ items: '', key: 'id', title: 'title', traffic: { path: 't', unit: 'gb' }, days: 'd' })
    recipe.requests.list.query = [['page', '{{page}}']]
    recipe.requests.packages = newRequest('GET', '/api/packages')
    recipe.requests.packages.query = [['offset', '{{offset}}']]
    recipe.requests.balance = newRequest('GET', '/api/balance')
    const paged = recipeToSend(recipe)
    expect(paged.list).toEqual({ items: 'users', page_size: 50 })
    expect(paged.packages?.page_size).toBe(20)
    expect(paged.balance).toEqual({ available: 'credit' })
  })

  it('keeps a username and password map with both keys — blank as "" —, the secret rule, Basic sign-in and a multipart body', () => {
    const recipe = newRecipe()
    recipe.auth = { mode: 'basic', token: newToken() }
    recipe.secret = newSecret()
    recipe.user.credentials = { password: 'pass' }
    recipe.requests.create.body = { type: 'multipart', json: '{"a": 1}', form: [['name', '{{username}}']] }
    const sent = recipeToSend(recipe)
    expect(sent.auth).toEqual({ mode: 'basic' })
    expect(sent.secret).toEqual(newSecret())
    expect(sent.user.credentials).toEqual({ username: '', password: 'pass' })
    expect(sent.requests.create.body).toEqual({ type: 'multipart', json: '', form: [['name', '{{username}}']] })
    expect(readsCredentials(recipe)).toBe(true)
  })

  it('leaves out a flag emptied of its path, and blank ids and totals', () => {
    const recipe = newRecipe()
    recipe.user.ended = { path: '', values: [true] }
    recipe.user.second_id = ''
    recipe.user.id = ''
    recipe.user.total = ''
    const sent = recipeToSend(recipe)
    expect(sent.user.ended).toBeUndefined()
    expect('second_id' in sent.user || 'id' in sent.user || 'total' in sent.user).toBe(false)
    recipe.user.ended = { path: 'is_expired', values: [true] }
    expect(recipeToSend(recipe).user.ended).toEqual({ path: 'is_expired', values: [true] })
  })

  it('reads the words meaning unlimited traffic as texts alone, as the server takes them', () => {
    const recipe = readRecipe({ version: 1, packages: { key: 'id', title: 't', traffic: { path: 'x', unit: 'gb' }, unlimited: ['Unlimited', 7, null], days: 'd' } })
    expect(recipe.packages?.unlimited).toEqual(['Unlimited'])
  })
})
