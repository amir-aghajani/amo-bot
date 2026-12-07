import { describe, expect, it } from 'vitest'
import { keptMatch, lacksEquals, newLogin, newRecipe, newRequest, newSend, newToken, readRecipe, readsConfigs, recipeToSend } from '@/lib/custom-panel/recipe'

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

describe('reading a recipe kept or read from a file', () => {
  it('keeps what is right as it was', () => {
    const recipe = newRecipe()
    recipe.requests.list = newRequest('GET', '/api/users')
    recipe.list = { items: 'users', total: 'total' }
    recipe.user.ip_limit = { path: 'ip_limit' }
    recipe.errors.taken = { status: [409] }
    expect(readRecipe(JSON.parse(JSON.stringify(recipe)))).toEqual(recipe)
  })

  it('fills a missing required part and drops a part of the wrong kind or an unknown key', () => {
    const read = readRecipe({ version: 1, requests: { get: { method: 'FETCH', path: 7, query: [['a', 1], 'x'] } }, user: { used: 'nope' }, extra: true })
    expect(read.requests.get.method).toBe('GET')
    expect(read.requests.get.path).toBe('7')
    expect(read.requests.get.query).toEqual([['a', '1']])
    expect(read.requests.create.method).toBe('POST')
    expect(read.user.used).toBeUndefined()
    expect('extra' in read).toBe(false)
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

  it('fills the part a sign-in mode needs when the source left it out: what the editor shows is what is sent', () => {
    expect(readRecipe({ version: 1, auth: { mode: 'token' } }).auth.token).toEqual(newToken())
    expect(readRecipe({ version: 1, auth: { mode: 'login' } }).auth.login).toEqual(newLogin())
    const login = readRecipe({ version: 1, auth: { mode: 'login', login: { request: newRequest('POST', '/login'), token_path: 'token', minutes: 30 } } }).auth.login
    expect(login?.send).toEqual(newSend())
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
