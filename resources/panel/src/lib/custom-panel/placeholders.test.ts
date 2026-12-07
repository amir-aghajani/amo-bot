import { describe, expect, it } from 'vitest'
import { allowedIn, insideString, jsonInsertion, placeholdersIn, placeholdersOf, unquotedPlaceholder } from '@/lib/custom-panel/placeholders'

describe('where each placeholder may stand', () => {
  it('offers every user placeholder to create and update, and only the naming ones to get and delete', () => {
    expect(allowedIn('create', 'traffic_gb')).toBe(true)
    expect(allowedIn('update_on_hold', 'on_hold_days')).toBe(true)
    expect(allowedIn('get', 'traffic_gb')).toBe(false)
    expect(placeholdersOf('delete').map((each) => each.name)).toEqual(['username', 'id', 'uuid', 'random', 'now_unix'])
  })

  it('offers a list or a test only what names no user, and the sign-in its credentials', () => {
    expect(placeholdersOf('list').map((each) => each.name)).toEqual(['random', 'now_unix'])
    expect(allowedIn('test', 'username')).toBe(false)
    expect(allowedIn('login', 'password')).toBe(true)
    expect(allowedIn('create', 'password')).toBe(false)
    expect(allowedIn('create', 'token')).toBe(false)
  })

  it('says what each becomes', () => {
    expect(placeholdersOf('create').every((each) => each.about !== '')).toBe(true)
  })
})

describe('reading a template', () => {
  it('finds each placeholder once, as written', () => {
    expect(placeholdersIn('/api/{{username}}/{{ id }}?x={{username}}')).toEqual(['username', ' id '])
    expect(placeholdersIn('no placeholders')).toEqual([])
  })
})

describe('placeholders in a JSON body', () => {
  it('knows whether the caret is inside a string, escaped quotes included', () => {
    const json = '{"a": "x\\"y", "b": 1}'
    expect(insideString(json, 3)).toBe(true)
    expect(insideString(json, 9)).toBe(true)
    expect(insideString(json, 13)).toBe(false)
  })

  it('inserts a placeholder quoted outside a string and bare inside one', () => {
    expect(jsonInsertion('{"a": ', 6, 'traffic_bytes')).toBe('"{{traffic_bytes}}"')
    expect(jsonInsertion('{"a": "user-', 12, 'username')).toBe('{{username}}')
  })

  it('finds a placeholder written outside quotes, not one inside', () => {
    expect(unquotedPlaceholder('{"limit": {{traffic_bytes}}}')).toBe('{{traffic_bytes}}')
    expect(unquotedPlaceholder('{"limit": "{{traffic_bytes}}", "x": "{{a}}"}')).toBeNull()
    expect(unquotedPlaceholder('{"a": {"b": 1}}')).toBeNull()
  })
})
