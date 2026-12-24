import { describe, expect, it } from 'vitest'
import { findUser, linesOf, previewBalance, previewPackages, previewUser, toBytes, toMoment } from '@/lib/custom-panel/preview'
import { newRecipe, newSecret, type PackagesMap, type Recipe } from '@/lib/custom-panel/recipe'

const NOW = new Date('2026-12-07T12:00:00Z')

function recipeWith(change: (recipe: Recipe) => void): Recipe {
  const recipe = newRecipe()
  change(recipe)
  return recipe
}

describe('units', () => {
  it('turns traffic in any unit, numbers written as text too, into bytes', () => {
    expect(toBytes(2, 'gb')).toBe(2 * 1024 ** 3)
    expect(toBytes('512', 'kb')).toBe(512 * 1024)
    expect(toBytes('lots', 'mb')).toBeNull()
  })

  it('turns a moment in any unit into a date', () => {
    expect(toMoment(1_800_000_000, 'unix')?.getTime()).toBe(1_800_000_000_000)
    expect(toMoment(1_800_000_000_000, 'unix_ms')?.getTime()).toBe(1_800_000_000_000)
    expect(toMoment('2026-12-08T12:00:00Z', 'iso')?.getTime()).toBe(Date.parse('2026-12-08T12:00:00Z'))
    expect(toMoment(2, 'days_left', NOW)?.getTime()).toBe(NOW.getTime() + 2 * 86_400_000)
    expect(toMoment('not a date', 'iso')).toBeNull()
  })

  it('reads config links from a list, lines, or base64 of lines', () => {
    expect(linesOf(['vless://a', ' ', 'vmess://b'])).toEqual(['vless://a', 'vmess://b'])
    expect(linesOf('vless://a\r\nvmess://b\n')).toEqual(['vless://a', 'vmess://b'])
    expect(linesOf(btoa('vless://a\nvmess://b'))).toEqual(['vless://a', 'vmess://b'])
    expect(linesOf(7)).toBeNull()
  })

  it('keeps of them what the server keeps: no comment, web address or text that is no link, each once', () => {
    expect(linesOf(['# note', 'https://panel.example.com/sub/x', 'just words', 'vless://a', 'vless://a', 'trojan://b'])).toEqual(['vless://a', 'trojan://b'])
    expect(linesOf(Array.from({ length: 40 }, (_, i) => `vless://${i}`))).toHaveLength(30)
  })

  it('keeps a remark with spaces, written %20, and leaves out a link that installs a subscription in an app', () => {
    expect(linesOf(['vless://a@h.example:443#Germany 1', 'trojan://b@h.example:443?sni=x#a b c'])).toEqual(['vless://a@h.example:443#Germany%201', 'trojan://b@h.example:443?sni=x#a%20b%20c'])
    const installers = [
      'clash://install-config?url=https%3A%2F%2Fpanel.example%2Fsub%2Fx',
      'sing-box://import-remote-profile?URL=https://panel.example/sub/x#Shop',
      'hiddify://import/https://panel.example/sub/x#Shop',
      'streisand://import/https%3A%2F%2Fpanel.example%2Fsub%2Fx',
    ]
    expect(linesOf([...installers, 'vless://a@h.example:443?type=ws#x'])).toEqual(['vless://a@h.example:443?type=ws#x'])
  })

  it('passes over what is no text in a list, reads an object’s values, and finds a web address in any of a link’s url options', () => {
    expect(linesOf([null, 'vless://a', 7])).toEqual(['vless://a'])
    expect(linesOf({ de: 'vless://a', fr: 'trojan://b' })).toEqual(['vless://a', 'trojan://b'])
    expect(linesOf([7, null])).toBeNull()
    expect(linesOf([])).toEqual([])
    expect(linesOf(['clash://install-config?url=https%3A%2F%2Fpanel.example%2Fsub&url=x'])).toEqual([])
  })

  it('reads base64 of lines as UTF-8 text, leaving out a line that is no UTF-8, as the server does', () => {
    const base64 = (text: string) => btoa(String.fromCharCode(...new TextEncoder().encode(text)))
    expect(linesOf(base64('vless://a@h.example:443#آلمان ۱\nvmess://b'))).toEqual(['vless://a@h.example:443#آلمان%20۱', 'vmess://b'])
    expect(linesOf(btoa('vless://a@h.example:443#\xff\nvmess://b'))).toEqual(['vmess://b'])
    expect(linesOf(['vless://a#\ud800', 'trojan://b'])).toEqual(['trojan://b'])
    // PHP trims and splits on ASCII blanks alone: a no-break space is part of the link.
    expect(linesOf(['vless://a@h.example:443#x\u00A0y'])).toEqual(['vless://a@h.example:443#x\u00A0y'])
  })

  it('reads a moment written without a zone in UTC', () => {
    expect(toMoment('2026-12-08 12:00:00', 'iso')?.getTime()).toBe(Date.parse('2026-12-08T12:00:00Z'))
    expect(toMoment('1e9', 'unix')?.getTime()).toBe(1e12)
  })
})

describe('finding the user in get’s answer', () => {
  it('reads the user at its place', () => {
    const recipe = recipeWith((r) => {
      r.user.root = 'data'
    })
    expect(findUser(recipe, { data: { username: 'a' } })).toEqual({ found: true, user: { username: 'a' } })
    expect(findUser(recipe, { other: 1 }).found).toBe(false)
    // A word where the user should be is no user, as on the server.
    expect(findUser(recipe, { data: 'ok' }).found).toBe(false)
    expect(findUser(recipe, { data: null }).found).toBe(false)
  })

  it('picks the user by name from a list — none, or two, said', () => {
    const recipe = recipeWith((r) => {
      r.user.root = 'users'
      r.user.many = true
    })
    const answer = { users: [{ username: 'a' }, { username: 'b' }, { username: 'b' }] }
    expect(findUser(recipe, answer, 'a')).toEqual({ found: true, user: { username: 'a' } })
    expect(findUser(recipe, answer, '')).toEqual({ found: true, user: { username: 'a' } })
    expect(findUser(recipe, answer, 'c').found).toBe(false)
    expect(findUser(recipe, answer, 'b').found).toBe(false)
    expect(findUser(recipe, { users: {} }, 'a').found).toBe(false)
  })

  it('finds the user by its name as written first, else in any case, as the server does', () => {
    const recipe = recipeWith((r) => {
      r.user.root = 'users'
      r.user.many = true
    })
    expect(findUser(recipe, { users: [{ username: 'Ali' }] }, 'ali')).toEqual({ found: true, user: { username: 'Ali' } })
    expect(findUser(recipe, { users: [{ username: 'Ali' }, { username: 'ali' }] }, 'ali')).toEqual({ found: true, user: { username: 'ali' } })
    expect(findUser(recipe, { users: [{ username: 'Ali' }, { username: 'ALI' }] }, 'ali').found).toBe(false)
  })
})

describe('what the shop reads of a user', () => {
  const user = { username: 'amo1', used_traffic: 1024 ** 3, data_limit: 0, expire: 1_800_000_000, status: 'active', subscription_url: '/sub/abc' }

  it('reads every mapped field in its unit', () => {
    const recipe = recipeWith((r) => {
      r.user.link = { path: 'subscription_url', prefix: 'https://sub.example.com/' }
    })
    const preview = previewUser(recipe, user, {}, NOW)
    expect(preview.name).toEqual({ state: 'ok', value: 'amo1' })
    expect(preview.used).toEqual({ state: 'ok', value: 1024 ** 3 })
    expect(preview.limit).toEqual({ state: 'ok', value: null })
    expect(preview.expire).toEqual({ state: 'ok', value: new Date(1_800_000_000_000) })
    expect(preview.enabled).toEqual({ state: 'ok', value: true })
    expect(preview.link).toEqual({ state: 'ok', value: 'https://sub.example.com/sub/abc' })
    expect(preview.id).toEqual({ state: 'unmapped' })
  })

  it('adds upload and download when used is not mapped', () => {
    const recipe = recipeWith((r) => {
      delete r.user.used
      r.user.upload = { path: 'up', unit: 'mb' }
      r.user.download = { path: 'down', unit: 'mb' }
    })
    expect(previewUser(recipe, { up: 1, down: '2' }, {}, NOW).used).toEqual({ state: 'ok', value: 3 * 1024 ** 2 })
    expect(previewUser(recipe, { up: 1 }, {}, NOW).used).toEqual({ state: 'missing' })
  })

  it('says a path not in the answer, and a value of the wrong kind', () => {
    const preview = previewUser(newRecipe(), { username: 'a', used_traffic: 'lots', status: 'active' }, {}, NOW)
    expect(preview.used).toEqual({ state: 'bad', raw: 'lots' })
    expect(preview.limit).toEqual({ state: 'missing' })
    expect(preview.expire).toEqual({ state: 'missing' })
  })

  it('reads the name trimmed, as the server keeps it', () => {
    expect(previewUser(newRecipe(), { username: ' amo1 ' }, {}, NOW).name).toEqual({ state: 'ok', value: 'amo1' })
  })

  it('reads a limit below zero as none, and a link without a prefix after the panel’s origin', () => {
    const preview = previewUser(newRecipe(), { username: 'a', data_limit: -1, subscription_url: 'sub/x' }, { origin: 'https://panel.example.com' }, NOW)
    expect(preview.limit).toEqual({ state: 'ok', value: null })
    expect(preview.link).toEqual({ state: 'ok', value: 'https://panel.example.com/sub/x' })
  })

  it('puts the link after the server’s own links’ address when it has one, as the server does', () => {
    const relative = { username: 'a', subscription_url: '//sub/abc/' }
    expect(previewUser(newRecipe(), relative, { origin: 'https://panel.example.com' }, NOW).link).toEqual({ state: 'ok', value: 'https://panel.example.com/sub/abc/' })
    expect(previewUser(newRecipe(), relative, { origin: 'https://panel.example.com', subscriptionUrl: 'https://links.example.com/s/ ' }, NOW).link).toEqual({
      state: 'ok',
      value: 'https://links.example.com/s/abc',
    })
  })

  it('reads used from upload and download while used has no path, its unit kept in the draft', () => {
    const recipe = recipeWith((r) => {
      r.user.used = { path: '', unit: 'gb' }
      r.user.upload = { path: 'up', unit: 'bytes' }
      r.user.download = { path: 'down', unit: 'bytes' }
    })
    expect(previewUser(recipe, { up: 1, down: 2 }, {}, NOW).used).toEqual({ state: 'ok', value: 3 })
  })

  it('reads numbers, switches and moments as the server does', () => {
    const recipe = recipeWith((r) => {
      r.user.limit = { path: 'limit', unit: 'bytes' }
      r.user.expire = { path: 'expire', unit: 'iso' }
      r.user.online = { path: 'online', unit: 'bool' }
    })
    const preview = previewUser(recipe, { limit: '1e3', expire: '2026-12-08T12:00:00', online: 'ON' }, {}, NOW)
    expect(preview.limit).toEqual({ state: 'ok', value: 1000 })
    // A moment without a zone is in UTC, whatever the browser's zone.
    expect(preview.expire).toEqual({ state: 'ok', value: new Date('2026-12-08T12:00:00Z') })
    expect(preview.online).toEqual({ state: 'ok', value: true })
    expect(previewUser(recipe, { online: 1 }, {}, NOW).online).toEqual({ state: 'ok', value: true })
    expect(previewUser(recipe, { online: 'nope' }, {}, NOW).online).toEqual({ state: 'ok', value: false })
    expect(previewUser(recipe, { limit: '+5' }, {}, NOW).limit).toEqual({ state: 'ok', value: 5 })
  })

  it('reads a deadline at or before 1970 as never, and days left gone by as a deadline passed', () => {
    const unix = recipeWith((r) => {
      r.user.expire = { path: 'expire', unit: 'unix' }
    })
    expect(previewUser(unix, { expire: -5 }, {}, NOW).expire).toEqual({ state: 'ok', value: null })
    const days = recipeWith((r) => {
      r.user.expire = { path: 'expire', unit: 'days_left' }
    })
    expect(previewUser(days, { expire: -1 }, {}, NOW).expire).toEqual({ state: 'ok', value: new Date(NOW.getTime() - 86_400_000) })
  })

  it('reads a term waiting for the first connection only while there is no deadline', () => {
    const recipe = recipeWith((r) => {
      r.user.on_hold = { path: 'hold', unit: 'seconds' }
    })
    expect(previewUser(recipe, { expire: 1_800_000_000, hold: 600 }, {}, NOW).onHold).toEqual({ state: 'ok', value: 0 })
    expect(previewUser(recipe, { expire: 0, hold: 600 }, {}, NOW).onHold).toEqual({ state: 'ok', value: 600 })
  })

  it('reads the switch as the server compares values, 1 and "1" alike', () => {
    const recipe = recipeWith((r) => {
      r.user.enabled = { path: 'on', on: [1] }
    })
    expect(previewUser(recipe, { on: '1' }, {}, NOW).enabled).toEqual({ state: 'ok', value: true })
    expect(previewUser(recipe, { on: 0 }, {}, NOW).enabled).toEqual({ state: 'ok', value: false })
  })

  it('reads online from a switch or from the last connection’s moment', () => {
    const bool = recipeWith((r) => {
      r.user.online = { path: 'online', unit: 'bool' }
    })
    expect(previewUser(bool, { online: true }, {}, NOW).online).toEqual({ state: 'ok', value: true })
    const moment = recipeWith((r) => {
      r.user.online = { path: 'seen', unit: 'unix' }
    })
    expect(previewUser(moment, { seen: NOW.getTime() / 1000 - 60 }, {}, NOW).online).toEqual({ state: 'ok', value: true })
    expect(previewUser(moment, { seen: NOW.getTime() / 1000 - 600 }, {}, NOW).online).toEqual({ state: 'ok', value: false })
    expect(previewUser(moment, { seen: null }, {}, NOW).online).toEqual({ state: 'ok', value: false })
  })

  it('reads a term waiting for its first connection in seconds', () => {
    const recipe = recipeWith((r) => {
      r.user.on_hold = { path: 'hold', unit: 'days' }
    })
    expect(previewUser(recipe, { hold: 2 }, {}, NOW).onHold).toEqual({ state: 'ok', value: 172_800 })
  })

  it('reads a number too large for the server’s columns as none or never, as the server does', () => {
    const recipe = recipeWith((r) => {
      r.user.limit = { path: 'limit', unit: 'bytes' }
      r.user.expire = { path: 'expire', unit: 'unix' }
      r.user.on_hold = { path: 'hold', unit: 'seconds' }
      r.user.online = { path: 'seen', unit: 'unix' }
      r.user.ip_limit = { path: 'devices' }
    })
    const preview = previewUser(recipe, { used_traffic: 2 ** 63, limit: 2 ** 63, expire: 3e11, hold: 1e12, seen: 3e11, devices: 2 ** 32 }, {}, NOW)
    expect(preview.used).toEqual({ state: 'ok', value: 0 })
    expect(preview.limit).toEqual({ state: 'ok', value: null })
    expect(preview.expire).toEqual({ state: 'ok', value: null })
    expect(preview.onHold).toEqual({ state: 'ok', value: 0 })
    expect(preview.online).toEqual({ state: 'ok', value: false })
    expect(preview.ipLimit).toEqual({ state: 'ok', value: 0 })

    expect(previewUser(recipe, { used_traffic: -5, limit: 10.6, devices: 2.7 }, {}, NOW)).toMatchObject({ used: { value: 0 }, limit: { value: 11 }, ipLimit: { value: 2 } })
    const days = recipeWith((r) => {
      r.user.expire = { path: 'expire', unit: 'days_left' }
    })
    expect(previewUser(days, { expire: 1e9 }, {}, NOW).expire).toEqual({ state: 'ok', value: null })
    expect(previewUser(days, { expire: -30_000 }, {}, NOW).expire).toEqual({ state: 'ok', value: null })
  })
})

describe('what 0.12.1 reads of a user', () => {
  it('reads a second id, and an ended user as ending now — a deadline gone by kept', () => {
    const recipe = recipeWith((r) => {
      r.user.second_id = 'plan.id'
      r.user.ended = { path: 'is_expired', values: [true] }
    })
    const ended = previewUser(recipe, { username: 'a', expire: 1_900_000_000, is_expired: 'true', plan: { id: 9 } }, {}, NOW)
    expect(ended.secondId).toEqual({ state: 'ok', value: '9' })
    expect(ended.ended).toEqual({ state: 'ok', value: true })
    expect(ended.expire).toEqual({ state: 'ok', value: NOW })
    const past = previewUser(recipe, { expire: 1_700_000_000, is_expired: true }, {}, NOW)
    expect(past.expire).toEqual({ state: 'ok', value: new Date(1_700_000_000_000) })
    expect(previewUser(recipe, { expire: 1_900_000_000, is_expired: false }, {}, NOW).expire).toEqual({ state: 'ok', value: new Date(1_900_000_000_000) })
    expect(previewUser(newRecipe(), {}, {}, NOW).ended).toEqual({ state: 'unmapped' })
  })

  it('reads the username and password at their paths — or the shop’s own name, and the secret it sends', () => {
    const recipe = recipeWith((r) => {
      r.user.credentials = { username: '', password: '' }
    })
    expect(previewUser(recipe, { username: 'shop_1' }, {}, NOW).credentials).toEqual({
      username: { state: 'ok', value: 'shop_1' },
      ownName: true,
      password: { state: 'unmapped' },
      passwordFrom: 'none',
    })
    recipe.secret = newSecret()
    recipe.requests.create.body.json = '{"username": "{{username}}", "password": "{{secret}}"}'
    expect(previewUser(recipe, { username: 'shop_1' }, {}, NOW).credentials?.passwordFrom).toBe('secret')
    recipe.user.credentials = { username: 'login', password: 'pass' }
    expect(previewUser(recipe, { login: ' amo123 ', pass: 1234 }, {}, NOW).credentials).toEqual({
      username: { state: 'ok', value: 'amo123' },
      ownName: false,
      password: { state: 'ok', value: '1234' },
      passwordFrom: 'answer',
    })
    expect(previewUser(newRecipe(), {}, {}, NOW).credentials).toBeNull()
  })
})

describe('what is read of the packages', () => {
  const map: PackagesMap = { items: 'plans', key: 'id', title: 'title', traffic: { path: 'traffic', unit: 'gb' }, unlimited: ['Unlimited'], days: 'days', devices: 'devices', price: 'price' }

  it('reads each package with a key once, its traffic none when unlimited, its days and devices whole', () => {
    const answer = {
      plans: [
        { id: 1, title: ' Gold ', traffic: 10, days: 30, devices: 2, price: 150000.5 },
        { id: 1, title: 'Again', traffic: 5, days: 30 },
        { title: 'No key', traffic: 5 },
        { id: 'u', title: 'Free', traffic: ' unlimited ', days: 0, devices: 2 ** 32, price: '' },
        { id: 'x', title: 'Odd', traffic: 'lots', days: 'a month', devices: -1 },
      ],
    }
    expect(previewPackages(map, answer)).toEqual({
      found: true,
      packages: [
        { key: '1', title: 'Gold', totalBytes: 10 * 1024 ** 3, days: 30, ipLimit: 2, price: '150000.5' },
        { key: 'u', title: 'Free', totalBytes: null, days: 0, ipLimit: 0, price: null },
        { key: 'x', title: 'Odd', totalBytes: null, days: 0, ipLimit: 0, price: null },
      ],
    })
  })

  it('says when there is no list where the packages are', () => {
    expect(previewPackages(map, { plans: {} })).toEqual({ found: false, problem: expect.any(String) })
    expect(previewPackages({ ...map, items: '' }, [{ id: 'a', title: 'A', traffic: 1, days: 1 }])).toMatchObject({ found: true, packages: [{ key: 'a' }] })
  })
})

describe('what is read of the credit', () => {
  it('reads what is left as the panel writes it, and whether the account is blocked', () => {
    const recipe = recipeWith((r) => {
      r.balance = { available: 'available_credit', blocked: { path: 'is_blocked', values: [true] } }
    })
    expect(previewBalance(recipe, { available_credit: 12.5, is_blocked: 'true' })).toEqual({ available: { state: 'ok', value: '12.5' }, blocked: { state: 'ok', value: true } })
    expect(previewBalance(recipe, { available_credit: '' })).toEqual({ available: { state: 'bad', raw: '' }, blocked: { state: 'missing' } })
    expect(previewBalance(newRecipe(), {})).toEqual({ available: { state: 'unmapped' }, blocked: { state: 'unmapped' } })
  })
})
