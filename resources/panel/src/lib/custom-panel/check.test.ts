import { describe, expect, it } from 'vitest'
import { faultsOf, hintsAt, jsonProblem, pathProblem, recipeHints, type Hint } from '@/lib/custom-panel/check'
import { newLogin, newRecipe, newRequest, newSecret, readRecipe, recipeToSend, withPackages, type Recipe, type RecipeRequest } from '@/lib/custom-panel/recipe'
import { fixture, phpSource } from '@/test/php'

/** A recipe the server's own tests use (tests/Fixtures): one the server takes. */
const taken = (name: string): Recipe => readRecipe(fixture(name))

function recipeWith(change: (recipe: Recipe) => void): Recipe {
  const recipe = newRecipe()
  change(recipe)
  return recipe
}

const at = (hints: Hint[]) => hints.map((hint) => hint.at)

/** A terms recipe's update, which it always has. */
function updateOf(recipe: Recipe): RecipeRequest {
  if (!recipe.requests.update) throw new Error('A terms recipe has its update.')
  return recipe.requests.update
}

describe('a new recipe', () => {
  it('has no fault, and notes nothing for a server giving its subscription link', () => {
    expect(recipeHints(newRecipe(), 'subscription')).toEqual([])
  })
})

describe('request paths', () => {
  it('takes a path from the panel’s address on', () => {
    expect(pathProblem('/api/user/{{username}}')).toBeNull()
    expect(pathProblem('/api/v1.2/a%2Fb..c')).toBeNull()
  })

  it('says an empty path is empty, as the server does', () => {
    expect(pathProblem('')).toBe('مسیر خالی است.')
  })

  it.each([
    'api/user',
    'https://evil.example/x',
    '//evil.example/x',
    '/a//b',
    '/a/../b',
    '/a/%2e%2E/b',
    '/a/.%2e',
    '/a%2F..%2Fb',
    '/a\\..\\b',
    '/a%5c.%5cb',
    '/a b',
    '/a?b=1',
    '/a#b',
    `/${'a'.repeat(1000)}`,
    '/a/{{username',
  ])('refuses %s', (path) => {
    expect(pathProblem(path)).not.toBeNull()
  })
})

describe('JSON bodies', () => {
  it('takes JSON with the placeholders inside strings', () => {
    expect(jsonProblem('{"a": "{{traffic_bytes}}"}')).toBeNull()
    expect(jsonProblem('["{{username}}"]')).toBeNull()
  })

  it('refuses a body that is no object or list, and a placeholder in a key', () => {
    expect(jsonProblem('"{{username}}"')).not.toBeNull()
    expect(jsonProblem('{"{{username}}": 1}')).toContain('کلید')
  })

  it('names a placeholder outside quotes, and says an empty or broken body', () => {
    expect(jsonProblem('{"a": {{traffic_bytes}}}')).toContain('"{{traffic_bytes}}"')
    expect(jsonProblem('  ')).not.toBeNull()
    expect(jsonProblem('{"a": 1,}')).not.toBeNull()
  })
})

describe('placeholders', () => {
  it('refuses an unknown one and one of another request, at the request', () => {
    const recipe = recipeWith((r) => {
      r.requests.delete = newRequest('DELETE', '/api/user/{{username}}?t={{traffic_gb}}')
      r.requests.delete.path = '/api/user/{{username}}/{{traffic_gb}}'
      r.requests.get.headers = [['X-Trace', '{{nonsense}}']]
    })
    const hints = faultsOf(recipeHints(recipe))
    expect(
      hintsAt(hints, 'requests.delete')
        .map((hint) => hint.message)
        .join(),
    ).toContain('{{traffic_gb}}')
    expect(
      hintsAt(hints, 'requests.get')
        .map((hint) => hint.message)
        .join(),
    ).toContain('{{nonsense}}')
  })

  it('refuses a placeholder in a row’s name, and a header the shop sets itself', () => {
    const recipe = recipeWith((r) => {
      r.requests.get.query = [['{{username}}', 'x']]
      r.requests.get.headers = [['Content-Length', '1']]
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.get.query', 'requests.get.headers'])
  })

  it('reads a JSON body’s placeholders as its strings are read, escapes and all', () => {
    const recipe = recipeWith((r) => {
      r.requests.delete = { ...newRequest('DELETE', '/api/user'), body: { type: 'json', json: '{"id": "\\u007b{id}}"}', form: [] } }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toContain('user.id')
  })

  it('wants {{id}} read by get first, and never in get itself', () => {
    const inDelete = recipeWith((r) => {
      r.requests.delete.path = '/api/user/{{id}}'
    })
    expect(at(faultsOf(recipeHints(inDelete)))).toContain('user.id')
    inDelete.user.id = 'id'
    expect(faultsOf(recipeHints(inDelete))).toEqual([])
    const inGet = recipeWith((r) => {
      r.requests.get.path = '/api/user/{{id}}'
      r.user.id = 'id'
    })
    expect(at(faultsOf(recipeHints(inGet)))).toContain('requests.get')
  })

  it('wants where a term waiting for the first connection is read once a request starts it there', () => {
    const recipe = recipeWith((r) => {
      r.requests.create_on_hold = { ...r.requests.create }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toContain('user.on_hold')
    recipe.user.on_hold = { path: 'on_hold_expire_duration', unit: 'seconds' }
    expect(at(faultsOf(recipeHints(recipe)))).not.toContain('user.on_hold')
  })

  it('wants the user’s name sent by create, and by get unless its answer is a list of users', () => {
    const recipe = recipeWith((r) => {
      r.requests.create.body = { type: 'json', json: '{"a": "{{traffic_gb}}"}', form: [] }
      r.requests.get.path = '/api/users'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(expect.arrayContaining(['requests.create', 'requests.get']))
    recipe.user.many = true
    expect(at(faultsOf(recipeHints(recipe)))).not.toContain('requests.get')
  })
})

describe('the sign-in', () => {
  it('wants {{token}} in a token header’s value, and the token alone there', () => {
    const recipe = recipeWith((r) => {
      r.auth.token = { in: 'header', name: 'Authorization', value: 'Bearer {{username}}' }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['auth.token', 'auth.token'])
    recipe.auth.token = { in: 'query', name: 'api key', value: '' }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['auth.token'])
  })

  it('checks a login’s request, its token’s sending and how long it is kept', () => {
    const recipe = recipeWith((r) => {
      r.auth = { mode: 'login', login: { ...newLogin(), minutes: 0 } }
      if (r.auth.login) r.auth.login.request.path = 'login'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['auth.login.request.path', 'auth.login.minutes'])
  })

  it('needs no sending of a cookie session’s token', () => {
    const recipe = recipeWith((r) => {
      r.auth = { mode: 'login', login: { ...newLogin(), token_path: '', send: { in: 'header', name: '', value: '' } } }
    })
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })
})

describe('reading a user', () => {
  it('wants a name, a limit, a deadline, a switch with an "on" value, and what was used', () => {
    const recipe = recipeWith((r) => {
      r.user.name = ''
      r.user.limit = { path: '', unit: 'bytes' }
      r.user.expire = { path: '', unit: 'unix' }
      r.user.enabled = { path: 'status', on: [] }
      delete r.user.used
      r.user.upload = { path: 'up', unit: 'bytes' }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['user.name', 'user.limit', 'user.expire', 'user.enabled', 'user.used'])
  })

  it('wants a unit of the field’s own, and paths written right', () => {
    const recipe = recipeWith((r) => {
      r.user.expire = { path: 'expire', unit: 'gb' } as unknown as Recipe['user']['expire']
      r.user.root = 'data..user'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['user.expire', 'user.root'])
  })

  it('wants the list’s items with a list request, and the configs’ place with a configs request', () => {
    const recipe = recipeWith((r) => {
      r.requests.list = newRequest('GET', '/api/users')
      r.requests.configs = newRequest('GET', '/api/user/{{username}}/links')
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['list.items', 'configs_answer.path'])
  })
})

describe('errors', () => {
  it('wants not-found said by a status or by a path and its words', () => {
    const recipe = recipeWith((r) => {
      r.errors.not_found = {}
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['errors.not_found'])
    recipe.errors.not_found = { path: 'detail' }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['errors.not_found'])
    recipe.errors.not_found = { path: 'detail', contains: 'not found' }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    recipe.errors.not_found = { status: [404], path: 'detail' }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    recipe.errors.taken = { status: [1000] }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['errors.taken'])
  })

  it('reads words without a path in the whole answer, and takes statuses and words together', () => {
    const recipe = recipeWith((r) => {
      r.errors.not_found = { contains: 'not found' }
    })
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    recipe.errors.not_found = { status: [404], path: '', contains: 'not found' }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    recipe.errors.not_found = { status: Array.from({ length: 21 }, (_, i) => 400 + i) }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['errors.not_found'])
    recipe.errors.not_found = { contains: 'x'.repeat(201) }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['errors.not_found'])
  })
})

describe('what else the server refuses', () => {
  it('refuses a write method for a request that only reads', () => {
    const recipe = recipeWith((r) => {
      r.requests.get.method = 'DELETE'
      r.requests.list = newRequest('PUT', '/api/users')
      r.list = { items: '' }
      r.requests.test = newRequest('POST', '/api/ping')
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.get.method', 'requests.list.method'])
  })

  it('refuses a success test a file gave without its value, never reading it as true', () => {
    const { requests } = newRecipe()
    const recipe = readRecipe({ ...newRecipe(), requests: { ...requests, create: { ...requests.create, ok: { path: 'success' } } } })
    const faults = faultsOf(recipeHints(recipe))
    expect(at(faults)).toEqual(['requests.create.ok'])
    expect(faults[0]?.message).toContain('«برابر با» داده نشده است')
    expect(recipeToSend(recipe).requests.create.ok).toEqual({ path: 'success' })
  })

  it('takes the shortest name up to what a buyer can type', () => {
    const recipe = recipeWith((r) => {
      r.names = { ...r.names, min: 33, max: 64 }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['names.min'])
    recipe.names.min = 32
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('takes a blank list place — a bare list — and refuses a path beside a text configs answer', () => {
    const recipe = recipeWith((r) => {
      r.requests.list = newRequest('GET', '/api/users')
      r.list = { items: '' }
      r.requests.configs = newRequest('GET', '/api/user/{{username}}/links')
      r.configs_answer = { path: 'links', format: 'text' }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['configs_answer.path'])
    recipe.configs_answer = { path: '', format: 'text' }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('refuses a form without rows, more rows than the server takes, and long or broken values', () => {
    const recipe = recipeWith((r) => {
      r.requests.create.body = { type: 'form', json: '', form: [] }
      r.requests.create.query = [['username', '{{username}}']]
      r.requests.get.query = Array.from({ length: 31 }, (_, i) => [`p${i}`, 'x'])
      updateOf(r).headers = [['X-Note', 'a'.repeat(2001)]]
      r.requests.delete.headers = [[`X-${'a'.repeat(100)}`, 'x']]
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.create.body.form', 'requests.get.query', 'requests.update.headers', 'requests.delete.headers'])
  })

  it('refuses a placeholder left unfinished, but not a JSON body’s own braces', () => {
    const recipe = recipeWith((r) => {
      r.requests.get.path = '/api/user/{{username}}/id}}'
      updateOf(r).body.json = '{"user": {"name": "{{username}}", "note": "id}}"}}'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.get.path', 'requests.update.body.json'])
    updateOf(recipe).body.json = '{"user": {"name": "{{username}}"}}'
    recipe.requests.get.path = '/api/user/{{username}}'
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('refuses a JSON body too long, too deep, with a control character, or with {{ in a key', () => {
    expect(jsonProblem(`{"a": "${'x'.repeat(20000)}"}`)).toContain('بلندتر از 20000 حرف')
    expect(jsonProblem(`${'['.repeat(64)}1${']'.repeat(64)}`)).not.toBeNull()
    // Far past what a function calling itself can follow.
    expect(jsonProblem(`${'['.repeat(9000)}1${']'.repeat(9000)}`)).not.toBeNull()
    expect(jsonProblem(`${'['.repeat(63)}1${']'.repeat(63)}`)).toBeNull()
    expect(jsonProblem('{"a": "\u0001"}')).not.toBeNull()
    expect(jsonProblem('{\n\t"a": 1\n}')).toBeNull()
    expect(jsonProblem('{"{{a": 1}')).toContain('کلید')
  })

  it('refuses a relative link’s prefix that is no address, and long status words', () => {
    const recipe = recipeWith((r) => {
      r.user.link = { path: 'subscription_url', prefix: 'sub.example.com' }
      r.values.on = 'a'.repeat(101)
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['values.on', 'user.link'])
  })

  it('refuses a recipe past 64 KB', () => {
    const recipe = recipeWith((r) => {
      r.requests.create.headers = Array.from({ length: 30 }, (_, i) => [`X-${i}`, 'a'.repeat(1990)])
      updateOf(r).headers = Array.from({ length: 30 }, (_, i) => [`X-${i}`, 'a'.repeat(1990)])
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['recipe'])
  })
})

describe('notes', () => {
  it('notes a missing link or configs as the delivery needs them — no fault', () => {
    const recipe = recipeWith((r) => {
      delete r.user.link
    })
    const hints = recipeHints(recipe, 'both')
    expect(faultsOf(hints)).toEqual([])
    expect(at(hints)).toEqual(['user.link', 'user.configs'])
  })

  it('notes a device limit sent but never read back', () => {
    const recipe = recipeWith((r) => {
      r.requests.create.body.json = '{"username": "{{username}}", "limit": "{{traffic_gb}}", "ips": "{{ip_limit}}"}'
    })
    expect(at(recipeHints(recipe, 'subscription'))).toEqual(['user.ip_limit'])
  })

  it('notes a credential written into a header', () => {
    const recipe = recipeWith((r) => {
      r.requests.get.headers = [['Authorization', 'Bearer abc123']]
    })
    const hints = recipeHints(recipe, 'subscription')
    expect(faultsOf(hints)).toEqual([])
    expect(at(hints)).toEqual(['requests.get.headers'])
  })

  it('notes a credential written into a query parameter, a form field or a JSON key, and a sign-in without {{password}}', () => {
    const recipe = recipeWith((r) => {
      r.requests.get.query = [
        ['api_key', 'abc123'],
        ['page', '1'],
      ]
      r.requests.delete.body = { type: 'form', json: '', form: [['token', 'abc123']] }
      r.requests.create.body.json = '{"username": "{{username}}", "limit": "{{traffic_gb}}", "auth": {"secret": "abc123"}}'
      r.auth = { mode: 'login', login: { ...newLogin(), request: { ...newLogin().request, body: { type: 'json', json: '{"username": "{{username}}", "password": "{{password}}"}', form: [] } } } }
    })
    const hints = recipeHints(recipe, 'subscription')
    expect(faultsOf(hints)).toEqual([])
    expect(at(hints)).toEqual(['requests.create.body.json', 'requests.get.query', 'requests.delete.body.form'])
    if (recipe.auth.login) recipe.auth.login.request.body.json = '{"username": "{{username}}", "pass": "hunter2"}'
    expect(at(recipeHints(recipe, 'subscription'))).toEqual(expect.arrayContaining(['auth.login.request', 'auth.login.request.body.json']))
  })

  it('notes an update that leaves the key out for "no limit": the panel keeps its old limit', () => {
    const recipe = recipeWith((r) => {
      r.values.unlimited_traffic = 'omit'
    })
    const hints = recipeHints(recipe, 'subscription')
    expect(faultsOf(hints)).toEqual([])
    expect(at(hints)).toEqual(['values.unlimited_traffic'])
    recipe.values.never_expires = 'omit'
    expect(at(recipeHints(recipe, 'subscription'))).toEqual(['values.unlimited_traffic', 'values.never_expires'])
  })

  it('keeps a device limit only when it is read and every request setting terms sends it', () => {
    const recipe = recipeWith((r) => {
      r.user.ip_limit = { path: 'ips' }
      r.requests.create.body.json = '{"username": "{{username}}", "limit": "{{traffic_gb}}", "ips": "{{ip_limit}}"}'
    })
    expect(at(recipeHints(recipe, 'subscription'))).toEqual(['user.ip_limit'])
    updateOf(recipe).body.json = '{"limit": "{{traffic_gb}}", "ips": "{{ip_limit}}"}'
    expect(recipeHints(recipe, 'subscription')).toEqual([])
  })

  it('names each request setting terms that sends no traffic limit: the shop then takes the panel for one that holds none', () => {
    const limitless = (recipe: Recipe) => recipeHints(recipe, 'subscription').filter((hint) => hint.at === 'requests')
    const recipe = taken('custom-panel-marzban')
    expect(limitless(recipe)).toEqual([])

    updateOf(recipe).body.json = '{"expire": "{{expire_unix}}"}'
    expect(faultsOf(recipeHints(recipe, 'subscription'))).toEqual([])
    expect(limitless(recipe)).toEqual([{ at: 'requests', message: expect.stringContaining('این درخواست سقف حجم را به پنل نمی‌فرستد: «ویرایش کاربر».'), note: true }])

    // Of the on-hold forms, one it has is asked too; one it has not, nothing.
    recipe.requests.create_on_hold = newRequest('POST', '/api/user')
    expect(messages(limitless(recipe))).toContain('این درخواست‌ها سقف حجم را به پنل نمی‌فرستند: «ویرایش کاربر» و «ساخت کاربر با شروع از اولین اتصال».')
  })

  it('takes a traffic limit in any unit the server sends, wherever in the request it stands', () => {
    const [, units = ''] = /const TRAFFIC = \[(.*)\];/.exec(phpSource('Modules/Providers/Drivers/Custom/Vars')) ?? []
    const names = [...units.matchAll(/'(\w+)' =>/g)].map(([, name = '']) => name)
    expect(names).toHaveLength(4)
    const recipe = newRecipe()
    updateOf(recipe).body.json = '{}'
    const said = messages(recipeHints(recipe, 'subscription'))
    for (const name of names) {
      expect(said).toContain(`{{${name}}}`)
      updateOf(recipe).query = [['limit', `{{${name}}}`]]
      expect(recipeHints(recipe, 'subscription'), name).toEqual([])
    }
  })
})

/** A package panel's recipe as the switch makes it from a new one: whole. */
function packageRecipe(change: (recipe: Recipe) => void = () => {}): Recipe {
  const recipe = withPackages(newRecipe())
  change(recipe)
  return recipe
}

const messages = (hints: Hint[]) => hints.map((hint) => hint.message).join('\n')

describe('the server’s own recipes', () => {
  it.each(['custom-panel-0.12-rig', 'custom-panel-marzban', 'custom-panel-package'])('find no fault in %s, which the server takes', (name) => {
    expect(faultsOf(recipeHints(taken(name)))).toEqual([])
  })

  it('note nothing of the package panel’s recipe for a server handing over the link and the username and password', () => {
    expect(recipeHints(taken('custom-panel-package'), 'subscription_credentials')).toEqual([])
  })
})

describe('a package panel’s requests', () => {
  it('finds no fault in the recipe the switch makes', () => {
    expect(faultsOf(recipeHints(packageRecipe()))).toEqual([])
  })

  it('wants its own required requests: the switch, the packages and the renewal — and no update', () => {
    const recipe = packageRecipe((r) => {
      delete r.requests.enable
      delete r.requests.renew
    })
    const faults = faultsOf(recipeHints(recipe))
    expect(at(faults)).toEqual(['requests', 'requests'])
    expect(messages(faults)).toContain('روشن کردن کاربر')
    expect(messages(faults)).toContain('تمدید با پکیج')
  })

  it('refuses the terms panel’s own requests in it, and its own in a terms panel’s', () => {
    expect(at(faultsOf(recipeHints(packageRecipe((r) => (r.requests.reset = newRequest('POST', '/reset'))))))).toEqual(['requests.reset'])
    expect(at(faultsOf(recipeHints(recipeWith((r) => (r.requests.renew = newRequest('POST', '/renew/{{username}}'))))))).toEqual(['requests.renew'])
    // «اعتبار پنل» is either kind's.
    const balance = recipeWith((r) => {
      r.requests.balance = newRequest('GET', '/balance')
      r.balance = { available: 'credit' }
    })
    expect(faultsOf(recipeHints(balance))).toEqual([])
  })

  it('wants {{package}} sent by its create and renewal', () => {
    const recipe = packageRecipe((r) => {
      r.requests.create.body.json = '{"username": "{{username}}"}'
      if (r.requests.renew) r.requests.renew.body.json = '{"user": "{{username}}"}'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.create', 'requests.renew'])
  })

  it('refuses a term in its create or update («ویرایش مشخصات»), saying the package sets it', () => {
    const recipe = packageRecipe((r) => {
      r.requests.create.body.json = '{"username": "{{username}}", "package": "{{package}}", "limit": "{{traffic_gb}}"}'
      r.requests.update = { ...newRequest('POST', '/api/user/{{username}}'), body: { type: 'json', json: '{"expire": "{{expire_unix}}", "note": "{{comment}}"}', form: [] } }
    })
    const faults = faultsOf(recipeHints(recipe))
    expect(at(faults)).toEqual(['requests.create', 'requests.update'])
    expect(faults.every((fault) => fault.message.includes('پکیج تعیین می‌کند'))).toBe(true)
  })

  it('names its update «ویرایش مشخصات» and refuses there what is not a detail', () => {
    const recipe = packageRecipe((r) => {
      r.requests.update = newRequest('POST', '/api/user/{{username}}/{{package}}')
    })
    expect(messages(faultsOf(recipeHints(recipe)))).toContain('«ویرایش مشخصات»')
  })

  it('takes {{package}} in a terms panel’s create as one it may not hold', () => {
    const recipe = recipeWith((r) => {
      r.requests.create.body.json = '{"username": "{{username}}", "plan": "{{package}}"}'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.create'])
  })

  it('wants only a GET or a POST for the packages and the credit, which only read', () => {
    const recipe = packageRecipe((r) => {
      if (r.requests.packages) r.requests.packages.method = 'PUT'
      r.requests.balance = newRequest('DELETE', '/balance')
      r.balance = { available: 'credit' }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.packages.method', 'requests.balance.method'])
  })

  it('reads a multipart form’s rows as a form’s: its placeholders sent, and rows required', () => {
    const recipe = packageRecipe((r) => {
      r.requests.create.body = {
        type: 'multipart',
        json: '',
        form: [
          ['name', '{{username}}'],
          ['plan_id', '{{package}}'],
        ],
      }
    })
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    recipe.requests.create.body.form = []
    expect(at(faultsOf(recipeHints(recipe)))).toContain('requests.create.body.form')
  })

  it('wants where get reads {{second_id}} before a request sends it', () => {
    const recipe = packageRecipe((r) => {
      r.requests.add_days = { ...newRequest('POST', '/extend'), body: { type: 'json', json: '{"plan": "{{second_id}}", "days": "{{add_days}}"}', form: [] } }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['user.second_id'])
    recipe.user.second_id = 'active_plan.id'
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })
})

describe('the shop’s secret for a user', () => {
  it('is wanted turned on by a request sending {{secret}}, and only a create or a rotation may', () => {
    const recipe = recipeWith((r) => {
      r.requests.create.body.json = '{"username": "{{username}}", "password": "{{secret}}"}'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['secret'])
    recipe.secret = newSecret()
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    recipe.requests.get.path = '/api/user/{{username}}/{{secret}}'
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.get'])
  })

  it('is 4 to 64 characters of one of the three sets', () => {
    const recipe = recipeWith((r) => {
      r.secret = { length: 3, chars: 'a-z0-9' }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['secret'])
    recipe.secret = { length: 64, chars: 'a-zA-Z0-9' }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    recipe.secret = { length: 65, chars: 'x' as never }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['secret', 'secret'])
  })
})

describe('paging a list or the packages', () => {
  const paged = (query: [string, string][]) =>
    recipeWith((r) => {
      r.requests.list = { ...newRequest('GET', '/api/users'), query }
      r.list = { items: 'users' }
    })

  it('wants the page size of a list that pages, 1 to 500', () => {
    const recipe = paged([['page', '{{page}}']])
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['list.page_size'])
    recipe.list = { items: 'users', page_size: 501 }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['list.page_size'])
    recipe.list = { items: 'users', page_size: 100 }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('refuses {{page_size}} without {{page}} or {{offset}}', () => {
    const recipe = paged([['per_page', '{{page_size}}']])
    recipe.list = { items: 'users', page_size: 100 }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.list'])
    recipe.requests.list?.query.push(['offset', '{{offset}}'])
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('drops, not refuses, a page size its request does not page by — however wrong', () => {
    const recipe = paged([])
    recipe.list = { items: 'users', page_size: 0 }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    expect(recipeToSend(recipe).list).toEqual({ items: 'users' })
  })

  it('wants the page size of a catalogue that pages', () => {
    const recipe = packageRecipe((r) => {
      if (r.requests.packages)
        r.requests.packages.query = [
          ['page', '{{page}}'],
          ['size', '{{page_size}}'],
        ]
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['packages.page_size'])
    if (recipe.packages) recipe.packages.page_size = 50
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })
})

describe('reading a user, 0.12.1', () => {
  it('takes how many a list of users says match only with the list option', () => {
    const recipe = recipeWith((r) => {
      r.user.total = 'total'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['user.total'])
    recipe.user.many = true
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('wants a value meaning ended once its path is given, and none while it has none', () => {
    const recipe = recipeWith((r) => {
      r.user.ended = { path: 'is_expired', values: [] }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['user.ended'])
    recipe.user.ended = { path: '', values: [] }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    recipe.user.ended = { path: 'is_expired', values: [true, 'yes'] }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('wants the username and password paths written right, either left blank', () => {
    const recipe = recipeWith((r) => {
      r.user.credentials = { username: 'a..b', password: '' }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['user.credentials'])
  })
})

describe('a package panel’s packages', () => {
  it('want where each one’s key, name, traffic and days are', () => {
    const recipe = packageRecipe((r) => {
      r.packages = { items: '', key: '', title: '', traffic: { path: '', unit: 'gb' }, days: '' }
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['packages.key', 'packages.title', 'packages.traffic', 'packages.days'])
  })

  it('take at most 20 words meaning unlimited traffic, none blank or past 100 letters', () => {
    const recipe = packageRecipe((r) => {
      if (r.packages) r.packages.unlimited = Array.from({ length: 21 }, (_, i) => `w${i}`)
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['packages.unlimited'])
    if (recipe.packages) recipe.packages.unlimited = ['Unlimited', 'x'.repeat(101)]
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['packages.unlimited'])
  })
})

describe('the credit', () => {
  it('wants where it is with its request: what is left, whether it is blocked, or both', () => {
    const recipe = recipeWith((r) => {
      r.requests.balance = newRequest('GET', '/balance')
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['balance'])
    recipe.balance = {}
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['balance'])
    recipe.balance = { blocked: { path: 'blocked', values: [] } }
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['balance.blocked'])
    recipe.balance = { blocked: { path: 'blocked', values: [true] } }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('is no fault without its request: the map is dropped', () => {
    const recipe = recipeWith((r) => {
      r.balance = {}
    })
    expect(faultsOf(recipeHints(recipe))).toEqual([])
    expect(recipeToSend(recipe).balance).toBeUndefined()
  })
})

describe('errors, 0.12.1', () => {
  it('checks «اعتبار کافی نیست» as the other matches', () => {
    const recipe = recipeWith((r) => {
      r.errors.no_credit = {}
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['errors.no_credit'])
    recipe.errors.no_credit = { status: [403] }
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })
})

describe('the sign-in, 0.12.1', () => {
  it('has nothing to check for HTTP Basic', () => {
    const recipe = recipeWith((r) => {
      r.auth = { mode: 'basic' }
    })
    expect(recipeHints(recipe, 'subscription')).toEqual([])
  })
})

describe('notes, 0.12.1', () => {
  it('notes a delivery of a username and password the recipe gives not, and no configs note for it', () => {
    expect(at(recipeHints(newRecipe(), 'credentials'))).toEqual(['user.credentials'])
    expect(
      recipeHints(
        recipeWith((r) => (r.secret = newSecret())),
        'credentials',
      ),
    ).toEqual([])
  })

  it('notes a password read from nowhere: no path, and no request sending {{secret}}', () => {
    const recipe = recipeWith((r) => {
      r.user.credentials = { username: '', password: '' }
    })
    expect(at(recipeHints(recipe, 'subscription_credentials'))).toEqual(['user.credentials'])
    recipe.user.credentials = { username: '', password: 'password' }
    expect(recipeHints(recipe, 'subscription_credentials')).toEqual([])
  })

  it('notes a new link that sends a new password read back from nowhere: an answer that never comes loses it', () => {
    const recipe = recipeWith((r) => {
      r.secret = newSecret()
      r.requests.create.body.json = '{"username": "{{username}}", "password": "{{secret}}"}'
      r.requests.rotate = { method: 'POST', path: '/api/user/{{username}}/password', query: [['password', '{{secret}}']], headers: [], body: { type: 'none', json: '', form: [] } }
    })
    const lost = (delivery: Parameters<typeof recipeHints>[1]) => recipeHints(recipe, delivery).filter((hint) => hint.at === 'user.credentials')

    expect(lost('credentials').map((hint) => hint.note)).toEqual([true])
    expect(lost('subscription')).toEqual([])
    recipe.user.credentials = { username: 'username', password: '' }
    expect(lost('credentials')).toHaveLength(1)
    recipe.user.credentials = { username: 'username', password: 'password' }
    expect(lost('credentials')).toEqual([])
    delete recipe.user.credentials
    delete recipe.requests.rotate
    expect(lost('credentials')).toEqual([])
  })

  it('notes nothing of terms on a package panel: its package sets them', () => {
    const recipe = packageRecipe((r) => {
      r.values.unlimited_traffic = 'omit'
      r.user.ip_limit = { path: 'devices' }
    })
    expect(recipeHints(recipe, 'subscription')).toEqual([])
  })
})
