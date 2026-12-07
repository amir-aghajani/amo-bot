import { describe, expect, it } from 'vitest'
import { childPath, isPath, readPath, under, underItem } from '@/lib/custom-panel/paths'

const answer = { data: { users: [{ name: 'a', 'x.y': 1, '': 2 }, { name: 'b' }], total: 2, flags: { '0': 'zero' } } }

describe('reading a path in an answer', () => {
  it('reads keys and list indexes, "" being the whole answer', () => {
    expect(readPath(answer, 'data.users.1.name')).toEqual({ found: true, value: 'b' })
    expect(readPath(answer, '')).toEqual({ found: true, value: answer })
    expect(readPath(answer, 'data.flags.0')).toEqual({ found: true, value: 'zero' })
  })

  it('finds nothing past a list’s end, at a key of a list, or under a scalar', () => {
    expect(readPath(answer, 'data.users.5').found).toBe(false)
    expect(readPath(answer, 'data.users.name').found).toBe(false)
    expect(readPath(answer, 'data.total.x').found).toBe(false)
    expect(readPath(answer, 'data.toString').found).toBe(false)
  })

  it('reads a null that is there as found', () => {
    expect(readPath({ a: null }, 'a')).toEqual({ found: true, value: null })
  })

  it('reads a segment of digits as the number it writes, as the server does', () => {
    expect(readPath({ a: { '1': 'one', '01': 'zero one' } }, 'a.01')).toEqual({ found: true, value: 'one' })
    expect(readPath({ a: { '01': 'zero one' } }, 'a.01').found).toBe(false)
    expect(readPath({ a: ['x', 'y'] }, 'a.01')).toEqual({ found: true, value: 'y' })
  })
})

describe('writing a path', () => {
  it('joins keys with dots, from the whole answer', () => {
    expect(childPath('', 'data')).toBe('data')
    expect(childPath('data.users', 0)).toBe('data.users.0')
  })

  it('cannot write a key that is empty or holds a dot, nor anything under it', () => {
    expect(childPath('data', 'x.y')).toBeNull()
    expect(childPath('data', '')).toBeNull()
    expect(childPath(null, 'a')).toBeNull()
  })

  it('cannot write a key of digits a path reads as another number', () => {
    expect(childPath('data', '01')).toBeNull()
    expect(childPath('data', '10')).toBe('data.10')
  })

  it('knows a path written wrong', () => {
    expect(isPath('')).toBe(true)
    expect(isPath('a.b.0')).toBe(true)
    expect(isPath('a..b')).toBe(false)
    expect(isPath('.a')).toBe(false)
  })

  it('takes what is under a base, and under an item of a list', () => {
    expect(under('data.user.name', 'data.user')).toBe('name')
    expect(under('data.user', 'data.user')).toBe('')
    expect(under('data.username', 'data.user')).toBeNull()
    expect(under('anything', '')).toBe('anything')
    expect(underItem('data.users.3.traffic.used', 'data.users')).toBe('traffic.used')
    expect(underItem('data.users.3', 'data.users')).toBe('')
    expect(underItem('data.users', 'data.users')).toBeNull()
    expect(underItem('data.users.x.name', 'data.users')).toBeNull()
    expect(underItem('0.name', '')).toBe('name')
  })
})
