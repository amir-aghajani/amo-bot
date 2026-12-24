import { describe, expect, it } from 'vitest'
import { allowedIn, insideString, isPlaceholder, jsonInsertion, placeholdersIn, placeholdersOf, unquotedPlaceholder } from '@/lib/custom-panel/placeholders'
import type { RequestSlot } from '@/lib/custom-panel/recipe'

/** Templates::allowed() on the server, transcribed: what each request may hold, in a terms recipe and a package one. */
const USER = [
  'username',
  'id',
  'traffic_bytes',
  'traffic_kb',
  'traffic_mb',
  'traffic_gb',
  'expire_unix',
  'expire_unix_ms',
  'expire_iso',
  'expire_date',
  'expire_days',
  'on_hold_seconds',
  'on_hold_days',
  'ip_limit',
  'telegram_id',
  'comment',
  'enabled',
  'status',
  'uuid',
  'random',
  'now_unix',
]
const CLIENT = ['username', 'id', 'uuid', 'random', 'now_unix']
const PANEL = ['random', 'now_unix']
const TERMS = ['traffic_bytes', 'traffic_kb', 'traffic_mb', 'traffic_gb', 'expire_unix', 'expire_unix_ms', 'expire_iso', 'expire_date', 'expire_days', 'on_hold_seconds', 'on_hold_days', 'ip_limit']
const PAGING = ['page', 'offset', 'page_size']
const without = (names: string[], left: string[]) => names.filter((name) => !left.includes(name))
function sorted(names: string[]): string[] {
  const copy = [...names]
  copy.sort()
  return copy
}

function serverAllowed(slot: RequestSlot, packages: boolean): string[] {
  const terms = packages ? TERMS : []
  switch (slot) {
    case 'create':
    case 'create_on_hold':
      return without([...USER, 'secret', ...(packages ? ['package'] : [])], ['id', ...terms])
    case 'update':
    case 'update_on_hold':
      return without([...USER, 'second_id'], terms)
    case 'get':
      return without(CLIENT, ['id'])
    case 'delete':
    case 'enable':
    case 'disable':
    case 'reset':
    case 'configs':
      return [...CLIENT, 'second_id']
    case 'rotate':
      return [...CLIENT, 'second_id', 'secret']
    case 'renew':
      return [...CLIENT, 'second_id', 'package']
    case 'add_days':
      return [...CLIENT, 'second_id', 'add_days']
    case 'list':
    case 'packages':
      return [...PANEL, ...PAGING]
    case 'login':
      return ['username', 'password', 'uuid', 'random', 'now_unix']
    default:
      return PANEL
  }
}

const SLOTS: RequestSlot[] = [
  'login',
  'create',
  'get',
  'update',
  'delete',
  'enable',
  'disable',
  'reset',
  'list',
  'rotate',
  'configs',
  'test',
  'create_on_hold',
  'update_on_hold',
  'packages',
  'renew',
  'add_days',
  'balance',
]

describe('where each placeholder may stand', () => {
  it.each(SLOTS.flatMap((slot) => [false, true].map((packages) => [slot, packages] as const)))('offers %s (package recipe: %s) what the server allows there', (slot, packages) => {
    expect(sorted(placeholdersOf(slot, packages).map((each) => each.name))).toEqual(sorted(serverAllowed(slot, packages)))
  })

  it('knows every placeholder the server has, and refuses one of another request', () => {
    for (const name of [...USER, 'password', 'token', 'package', 'second_id', 'add_days', 'secret', ...PAGING]) expect(isPlaceholder(name)).toBe(true)
    expect(isPlaceholder('plan')).toBe(false)
    expect(isPlaceholder('constructor')).toBe(false)
    expect(allowedIn('create', 'package')).toBe(false)
    expect(allowedIn('create', 'package', true)).toBe(true)
    expect(allowedIn('update', 'traffic_gb', true)).toBe(false)
    expect(allowedIn('get', 'secret')).toBe(false)
    expect(allowedIn('create', 'password')).toBe(false)
    expect(allowedIn('create', 'token')).toBe(false)
  })

  it('says what each becomes', () => {
    expect(SLOTS.every((slot) => placeholdersOf(slot, true).every((each) => each.about !== ''))).toBe(true)
    expect(SLOTS.every((slot) => placeholdersOf(slot).every((each) => each.about !== ''))).toBe(true)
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
