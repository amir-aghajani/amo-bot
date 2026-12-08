import { describe, expect, it } from 'vitest'
import { applyChoice, choicesFor, mappedAt, type Choice } from '@/lib/custom-panel/fields'
import { newRecipe, withPackages, type Recipe } from '@/lib/custom-panel/recipe'

const kinds = (choices: Choice[]) =>
  choices.map((choice) => (choice.target.kind === 'value' ? choice.target.field : choice.target.kind === 'package' ? `package.${choice.target.field}` : choice.target.kind))

function recipeWith(change: (recipe: Recipe) => void): Recipe {
  const recipe = newRecipe()
  change(recipe)
  return recipe
}

describe('what a node of get’s answer can fill', () => {
  it('offers an object as the user’s place, and a list of objects as a list of users', () => {
    expect(choicesFor(newRecipe(), 'get', 'data.user', { a: 1 })).toEqual([{ target: { kind: 'root', many: false }, label: expect.any(String), path: 'data.user' }])
    expect(choicesFor(newRecipe(), 'get', 'users', [{ a: 1 }])[0]?.target).toEqual({ kind: 'root', many: true })
  })

  it('writes a user’s field relative to the user’s place, and offers none outside it', () => {
    const recipe = recipeWith((r) => {
      r.user.root = 'data.user'
    })
    const choices = choicesFor(recipe, 'get', 'data.user.traffic.used', 1024)
    expect(kinds(choices)).toContain('used')
    expect(choices.every((choice) => choice.path === 'traffic.used')).toBe(true)
    expect(choicesFor(recipe, 'get', 'meta.version', '1')).toEqual([])
  })

  it('writes a field of a list of users relative to its item', () => {
    const recipe = recipeWith((r) => {
      r.user.root = 'users'
      r.user.many = true
    })
    expect(choicesFor(recipe, 'get', 'users.2.status', 'active').find((choice) => choice.target.kind === 'enabled')?.path).toBe('status')
    expect(choicesFor(recipe, 'get', 'users.2', { a: 1 }).some((choice) => choice.target.kind === 'name')).toBe(false)
  })

  it('offers a list of strings as the configs, and nothing for a node it cannot write', () => {
    expect(kinds(choicesFor(newRecipe(), 'get', 'links', ['vless://a']))).toEqual(['configs'])
    expect(choicesFor(newRecipe(), 'get', null, 'x')).toEqual([])
  })
})

describe('what a node of the other answers can fill', () => {
  it('offers a list’s items and its total, and a user’s field inside an item', () => {
    expect(kinds(choicesFor(newRecipe(), 'list', 'data.users', []))).toEqual(['list_items'])
    expect(kinds(choicesFor(newRecipe(), 'list', 'data.total', 12))).toEqual(['list_total'])
    const recipe = recipeWith((r) => {
      r.list = { items: 'data.users' }
    })
    expect(choicesFor(recipe, 'list', 'data.users.0.username', 'a').find((choice) => choice.target.kind === 'name')?.path).toBe('username')
  })

  it('offers the configs answer and the sign-in’s token', () => {
    expect(kinds(choicesFor(newRecipe(), 'configs', '', 'vless://a\nvmess://b'))).toEqual(['configs_answer'])
    expect(kinds(choicesFor(newRecipe(), 'login', 'access_token', 'eyJ'))).toEqual(['token'])
    expect(choicesFor(newRecipe(), 'login', 'expires', 3600)).toEqual([])
  })
})

describe('what the recipe reads where', () => {
  it('marks the user’s place and its fields, in every item of a list of users', () => {
    const recipe = recipeWith((r) => {
      r.user.root = 'users'
      r.user.many = true
    })
    expect(mappedAt(recipe, 'get', 'users')).toEqual(['لیست کاربرها'])
    expect(mappedAt(recipe, 'get', 'users.0.username')).toEqual(['نام کاربر'])
    expect(mappedAt(recipe, 'get', 'users.4.data_limit')).toEqual(['حجم'])
    expect(mappedAt(recipe, 'get', 'meta')).toEqual([])
  })

  it('marks the list’s, the configs’ and the token’s places', () => {
    const recipe = recipeWith((r) => {
      r.list = { items: 'items', total: 'count' }
      r.configs_answer = { path: 'links', format: 'json' }
    })
    expect(mappedAt(recipe, 'list', 'count')).toEqual(['تعداد کل کاربرها'])
    expect(mappedAt(recipe, 'list', 'items.1.status')).toEqual(['روشن بودن'])
    expect(mappedAt(recipe, 'configs', 'links')).toEqual(['کانفیگ‌ها'])
    expect(mappedAt(recipe, 'login', 'access_token')).toEqual([])
    expect(mappedAt(recipe, 'get', null)).toEqual([])
  })
})

describe('making a choice', () => {
  it('keeps a value field’s unit, and gives a new one its first', () => {
    const recipe = recipeWith((r) => {
      r.user.limit = { path: 'old', unit: 'gb' }
    })
    expect(applyChoice(recipe, { target: { kind: 'value', field: 'limit' }, label: '', path: 'quota' }, 1).user.limit).toEqual({ path: 'quota', unit: 'gb' })
    expect(applyChoice(recipe, { target: { kind: 'value', field: 'on_hold' }, label: '', path: 'hold' }, 1).user.on_hold).toEqual({ path: 'hold', unit: 'seconds' })
    expect(applyChoice(recipe, { target: { kind: 'value', field: 'ip_limit' }, label: '', path: 'ips' }, 1).user.ip_limit).toEqual({ path: 'ips' })
  })

  it('takes the node’s value as the "on" value while none is said', () => {
    const recipe = recipeWith((r) => {
      r.user.enabled = { path: '', on: [] }
    })
    expect(applyChoice(recipe, { target: { kind: 'enabled' }, label: '', path: 'enable' }, true).user.enabled).toEqual({ path: 'enable', on: [true] })
    expect(applyChoice(newRecipe(), { target: { kind: 'enabled' }, label: '', path: 'state' }, 'on').user.enabled.on).toEqual(['active'])
  })

  it('switches the user’s place between one user and a list of them', () => {
    expect(applyChoice(newRecipe(), { target: { kind: 'root', many: true }, label: '', path: 'users' }, []).user).toMatchObject({ root: 'users', many: true })
  })

  it('writes the token’s place only where there is a login', () => {
    const recipe = newRecipe()
    expect(applyChoice(recipe, { target: { kind: 'token' }, label: '', path: 'token' }, 'x')).toBe(recipe)
  })
})

describe('the places 0.12.1 adds', () => {
  it('offers a scalar of a user its second id, ended, and the username and password', () => {
    const offered = kinds(choicesFor(newRecipe(), 'get', 'active_plan.id', 5))
    expect(offered).toEqual(expect.arrayContaining(['second_id', 'ended', 'credentials']))
    const recipe = applyChoice(newRecipe(), { target: { kind: 'credentials', part: 'password' }, label: '', path: 'password' }, 'x')
    expect(recipe.user.credentials).toEqual({ username: '', password: 'password' })
    expect(applyChoice(newRecipe(), { target: { kind: 'ended' }, label: '', path: 'is_expired' }, true).user.ended).toEqual({ path: 'is_expired', values: [true] })
    expect(applyChoice(newRecipe(), { target: { kind: 'second_id' }, label: '', path: 'active_plan.id' }, 5).user.second_id).toBe('active_plan.id')
  })

  it('offers the count beside a list of users, never one inside an item', () => {
    const recipe = recipeWith((r) => {
      r.user.root = 'clients.data'
      r.user.many = true
    })
    expect(kinds(choicesFor(recipe, 'get', 'clients.total', 42))).toEqual(['user_total'])
    expect(kinds(choicesFor(recipe, 'get', 'clients.data.0.count', 3))).not.toContain('user_total')
    expect(kinds(choicesFor(newRecipe(), 'get', 'total', 42))).not.toContain('user_total')
    const counted = applyChoice(recipe, { target: { kind: 'user_total' }, label: '', path: 'clients.total' }, 42)
    expect(counted.user.total).toBe('clients.total')
    expect(mappedAt(counted, 'get', 'clients.total')).toEqual(['تعداد کل در جواب'])
  })

  it('offers the packages’ list and each package’s values under its item', () => {
    const recipe = withPackages(newRecipe())
    expect(kinds(choicesFor(recipe, 'packages', 'plans', [{ id: 1 }]))).toEqual(['packages_items'])
    const listed = applyChoice(recipe, { target: { kind: 'packages_items' }, label: '', path: 'plans' }, [])
    const choices = choicesFor(listed, 'packages', 'plans.0.traffic_amount', 10)
    expect(kinds(choices)).toEqual(['package.key', 'package.title', 'package.traffic', 'package.days', 'package.devices', 'package.price'])
    expect(choices.every((choice) => choice.path === 'traffic_amount')).toBe(true)
    const traffic = applyChoice(listed, { target: { kind: 'package', field: 'traffic' }, label: '', path: 'traffic_amount' }, 10)
    expect(traffic.packages?.traffic).toEqual({ path: 'traffic_amount', unit: 'gb' })
    expect(mappedAt(traffic, 'packages', 'plans.3.traffic_amount')).toEqual(['حجم پکیج'])
    expect(mappedAt(traffic, 'packages', 'plans')).toEqual(['جای پکیج‌ها'])
    expect(choicesFor(newRecipe(), 'packages', 'plans.0.id', 1)).toEqual([])
  })

  it('offers a scalar of the credit what is left and whether it is blocked', () => {
    expect(kinds(choicesFor(newRecipe(), 'balance', 'available_credit', '12.5'))).toEqual(['balance_available', 'balance_blocked'])
    const blocked = applyChoice(newRecipe(), { target: { kind: 'balance_blocked' }, label: '', path: 'is_blocked' }, false)
    expect(blocked.balance).toEqual({ blocked: { path: 'is_blocked', values: [false] } })
    const both = applyChoice(blocked, { target: { kind: 'balance_available' }, label: '', path: 'available_credit' }, '1')
    expect(mappedAt(both, 'balance', 'available_credit')).toEqual(['اعتبار مانده'])
    expect(mappedAt(both, 'balance', 'is_blocked')).toEqual(['مسدود بودن'])
  })
})
