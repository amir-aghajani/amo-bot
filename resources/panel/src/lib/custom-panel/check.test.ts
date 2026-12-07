import { describe, expect, it } from 'vitest'
import { faultsOf, hintsAt, jsonProblem, pathProblem, recipeHints, type Hint } from '@/lib/custom-panel/check'
import { newLogin, newRecipe, newRequest, readRecipe, recipeToSend, type Recipe } from '@/lib/custom-panel/recipe'

function recipeWith(change: (recipe: Recipe) => void): Recipe {
  const recipe = newRecipe()
  change(recipe)
  return recipe
}

const at = (hints: Hint[]) => hints.map((hint) => hint.at)

describe('a new recipe', () => {
  it('has no fault, and notes nothing for a server giving its subscription link', () => {
    expect(recipeHints(newRecipe(), 'subscription')).toEqual([])
  })
})

describe('request paths', () => {
  it('takes a path from the panel’s address on', () => {
    expect(pathProblem('/api/user/{{username}}')).toBeNull()
  })

  it.each(['api/user', 'https://evil.example/x', '//evil.example/x', '/a//b', '/a/../b', '/a/%2e%2E/b', '/a/.%2e', '/a b', '/a?b=1', '/a#b', `/${'a'.repeat(1000)}`, '/a/{{username'])(
    'refuses %s',
    (path) => {
      expect(pathProblem(path)).not.toBeNull()
    },
  )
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
      r.requests.update.headers = [['X-Note', 'a'.repeat(2001)]]
      r.requests.delete.headers = [[`X-${'a'.repeat(100)}`, 'x']]
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.create.body.form', 'requests.get.query', 'requests.update.headers', 'requests.delete.headers'])
  })

  it('refuses a placeholder left unfinished, but not a JSON body’s own braces', () => {
    const recipe = recipeWith((r) => {
      r.requests.get.path = '/api/user/{{username}}/id}}'
      r.requests.update.body.json = '{"user": {"name": "{{username}}", "note": "id}}"}}'
    })
    expect(at(faultsOf(recipeHints(recipe)))).toEqual(['requests.get.path', 'requests.update.body.json'])
    recipe.requests.update.body.json = '{"user": {"name": "{{username}}"}}'
    recipe.requests.get.path = '/api/user/{{username}}'
    expect(faultsOf(recipeHints(recipe))).toEqual([])
  })

  it('refuses a JSON body too long, too deep, with a control character, or with {{ in a key', () => {
    expect(jsonProblem(`{"a": "${'x'.repeat(20000)}"}`)).toContain('۲۰٬۰۰۰')
    expect(jsonProblem(`${'['.repeat(64)}1${']'.repeat(64)}`)).not.toBeNull()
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
      r.requests.update.headers = Array.from({ length: 30 }, (_, i) => [`X-${i}`, 'a'.repeat(1990)])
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
      r.requests.create.body.json = '{"username": "{{username}}", "ips": "{{ip_limit}}"}'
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
      r.requests.create.body.json = '{"username": "{{username}}", "auth": {"secret": "abc123"}}'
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
      r.requests.create.body.json = '{"username": "{{username}}", "ips": "{{ip_limit}}"}'
    })
    expect(at(recipeHints(recipe, 'subscription'))).toEqual(['user.ip_limit'])
    recipe.requests.update.body.json = '{"ips": "{{ip_limit}}"}'
    expect(recipeHints(recipe, 'subscription')).toEqual([])
  })
})
