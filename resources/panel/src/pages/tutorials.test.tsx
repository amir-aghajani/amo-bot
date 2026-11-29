import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { Route, Routes } from 'react-router'
import { toast } from 'sonner'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { TutorialGuide, TutorialMedia, TutorialPlatform, TutorialsResponse } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'
import { TutorialsPage } from '@/pages/tutorials'
import { providers, until } from '@/test/render'
import { html, json, noContent, refusal, server, type Answer } from '@/test/server'

/*
 * «آموزش‌ها» (pages/tutorials): the shop's devices as cards in order — switched, moved, edited, added, deleted after a
 * question —, the defaults brought back; a device's guides, each with its ⭐, its switch and what of its media the bot
 * alone can show; a guide's editor, which refuses what the server would before sending it, and its media: files
 * uploaded with their progress (checked against their limits first, the server's refusal said on the file), links added,
 * items deleted after a question on their tile.
 */

const MB = 1024 * 1024

const KINDS: TutorialsResponse['kinds'] = [
  { kind: 'android', label: 'اندروید' },
  { kind: 'ios', label: 'آیفون و آیپد' },
  { kind: 'windows', label: 'ویندوز' },
  { kind: 'macos', label: 'مک' },
  { kind: 'linux', label: 'لینوکس' },
  { kind: 'tv', label: 'تلویزیون' },
  { kind: 'other', label: 'سایر' },
]

function media(overrides: Partial<TutorialMedia> = {}): TutorialMedia {
  return {
    id: 30,
    kind: 'photo',
    file_name: 'step-1.jpg',
    mime: 'image/jpeg',
    size: 200_000,
    has_file: true,
    in_telegram: false,
    as_file: false,
    url: null,
    label: null,
    caption: null,
    sort: 1,
    ...overrides,
  }
}

function guide(overrides: Partial<TutorialGuide> = {}): TutorialGuide {
  return {
    id: 5,
    platform_id: 1,
    title: 'v2rayNG',
    emoji_id: null,
    body: '۱. برنامه را نصب کنید.\n۲. لینک اشتراک را کپی کنید.',
    links: [{ label: 'Google Play', url: 'https://play.google.com/store/apps/details?id=com.v2ray.ang' }],
    import_url: 'v2rayng://install-sub?url={link_encoded}#{name}',
    featured: true,
    is_active: true,
    sort: 1,
    media: [],
    ...overrides,
  }
}

function platform(overrides: Partial<TutorialPlatform> = {}): TutorialPlatform {
  return {
    id: 1,
    name: '🤖 اندروید',
    emoji_id: null,
    kind: 'android',
    note: null,
    is_active: true,
    sort: 1,
    guides: [guide(), guide({ id: 6, title: 'Happ', featured: false, sort: 2, links: [], import_url: 'happ://add/{link}' })],
    ...overrides,
  }
}

const WINDOWS = platform({ id: 2, name: '💻 ویندوز', kind: 'windows', sort: 2, guides: [] })

function tree(overrides: Partial<TutorialsResponse> = {}): TutorialsResponse {
  return {
    platforms: [platform(), WINDOWS],
    limits: { platforms: 20, guides: 30, media: 10, links: 6, photo_bytes: 10 * MB, video_bytes: 50 * MB, document_bytes: 50 * MB, upload_bytes: 64 * MB },
    usage: { bytes: 2 * MB, quota: null },
    kinds: KINDS,
    ...overrides,
  }
}

const TREE = '/api/admin/tutorials'

/** The page at `at`, the tree answered with `answer`; its query client, to read the tree again as a live update does. */
function open(at = '/tutorials', answer: Answer = json(tree())) {
  server().on('GET', TREE, answer)
  const { client, wrapper } = providers({ at })
  render(
    <Routes>
      <Route path="/tutorials/:platform?" element={<TutorialsPage />} />
    </Routes>,
    { wrapper },
  )
  return client
}

/** The tree changed elsewhere (another tab, a live update): the server answers `changed`, and the page reads it again. */
async function changedElsewhere(client: ReturnType<typeof open>, changed: TutorialsResponse) {
  const reads = server().sent('GET', TREE).length
  server().on('GET', TREE, json(changed))
  void client.invalidateQueries({ queryKey: queryKeys.tutorials })
  await until(() => expect(server().sent('GET', TREE).length).toBe(reads + 1))
}

/** A row's ⋮ menu opened, and one of its items chosen. */
async function choose(menu: string, item: string) {
  fireEvent.pointerDown(await screen.findByRole('button', { name: `عملیات ${menu}` }), { button: 0, ctrlKey: false, pointerType: 'mouse' })
  fireEvent.click(await screen.findByRole('menuitem', { name: item }))
}

const type = (scope: HTMLElement, label: string | RegExp, value: string) => fireEvent.change(within(scope).getByLabelText(label), { target: { value } })

beforeEach(() => {
  vi.spyOn(toast, 'success')
})

describe('the devices', () => {
  it('are cards in the shop’s order, each with its kind, its guides and its switch, under the files’ space', async () => {
    open()

    const list = await screen.findByRole('list', { name: 'دستگاه‌ها' })
    const [android, windows] = within(list)
      .getAllByRole('listitem')
      .filter((item) => item.parentElement === list)
    if (!android || !windows) throw new Error('Two devices are listed.')
    expect(within(android).getByRole('link', { name: '🤖 اندروید' }).getAttribute('href')).toBe('/tutorials/1')
    expect(within(android).getByText('اندروید · ۲ آموزش')).toBeTruthy()
    expect(within(android).getByText('v2rayNG')).toBeTruthy()
    expect(within(android).getByRole('switch', { name: 'فعال بودن 🤖 اندروید' }).getAttribute('aria-checked')).toBe('true')
    expect(within(windows).getByText('هنوز آموزشی ندارد.')).toBeTruthy()
    expect(within(windows).getByText('تا آموزش فعالی نداشته باشد، به مشتری نشان داده نمی‌شود.')).toBeTruthy()
    expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('آموزش‌ها۲')
    // The main shop has no quota: what its files take, no bar.
    expect(screen.getByText(/فایل‌های آموزش ۲ مگابایت از فضای هاست گرفته‌اند/)).toBeTruthy()
    expect(screen.queryByRole('progressbar')).toBeNull()
  })

  it('word a shop with no files yet — the main one without a quota, an agent’s against its own', async () => {
    open('/tutorials', json(tree({ usage: { bytes: 0, quota: null } })))

    expect(await screen.findByText('هنوز فایلی برای آموزش‌ها آپلود نشده است؛ فروشگاه اصلی سقفی برای آن‌ها ندارد.')).toBeTruthy()
    cleanup()

    open('/tutorials', json(tree({ usage: { bytes: 0, quota: 300 * MB } })))
    expect(await screen.findByText('۳۰۰ مگابایت، هنوز خالی')).toBeTruthy()
    expect(screen.getByRole('progressbar', { name: 'فضای فایل‌های آموزش' }).getAttribute('aria-valuenow')).toBe('0')
  })

  it('say there is none yet, and bring the defaults back after a question, saying what was added', async () => {
    let answer = tree({ platforms: [] })
    server().on('POST', '/api/admin/tutorials/defaults', () => {
      answer = tree()
      return json({ added: { platforms: 4, guides: 12 } })
    })
    open('/tutorials', json(tree({ platforms: [] })))
    server().on('GET', TREE, () => json(answer))

    expect(await screen.findByText('هنوز دستگاهی نیست')).toBeTruthy()
    fireEvent.click(screen.getAllByRole('button', { name: 'بازگرداندن پیش‌فرض‌ها' })[0] as HTMLElement)
    const dialog = await screen.findByRole('dialog', { name: 'بازگرداندن پیش‌فرض‌ها' })
    expect(within(dialog).getByText(/چیزی حذف یا عوض نمی‌شود/)).toBeTruthy()
    fireEvent.click(within(dialog).getByRole('button', { name: 'بازگرداندن' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('۴ دستگاه و ۱۲ آموزش پیش‌فرض اضافه شد'))
    expect(await screen.findByRole('link', { name: '🤖 اندروید' })).toBeTruthy()
    expect(server().sent('POST', '/api/admin/tutorials/defaults')).toHaveLength(1)
  })

  it('say when the defaults were all there already', async () => {
    server().on('POST', '/api/admin/tutorials/defaults', json({ added: { platforms: 0, guides: 0 } }))
    open()

    fireEvent.click(await screen.findByRole('button', { name: 'بازگرداندن پیش‌فرض‌ها' }))
    fireEvent.click(within(await screen.findByRole('dialog', { name: 'بازگرداندن پیش‌فرض‌ها' })).getByRole('button', { name: 'بازگرداندن' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('همه آموزش‌های پیش‌فرض از قبل بودند؛ چیزی اضافه نشد'))
  })

  it('say their read failed', async () => {
    open('/tutorials', refusal(500, 'خطای سرور.'))

    expect(await screen.findByText('آموزش‌ها بارگذاری نشد.')).toBeTruthy()
    expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('آموزش‌ها')
  })

  it('add a device with its kind, the note left out as none', async () => {
    const added = platform({ id: 3, name: '🍏 آیفون', kind: 'ios', sort: 3, guides: [] })
    server().on('POST', '/api/admin/tutorials/platforms', json({ platform: added }))
    open()

    fireEvent.click(await screen.findByRole('button', { name: 'افزودن دستگاه' }))
    const dialog = await screen.findByRole('dialog', { name: 'افزودن دستگاه' })
    type(dialog, 'نام دستگاه', '🍏 آیفون')
    fireEvent.keyDown(within(dialog).getByRole('combobox', { name: 'نوع دستگاه' }), { key: 'Enter' })
    fireEvent.click(await screen.findByRole('option', { name: 'آیفون و آیپد' }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'افزودن دستگاه' }))

    expect(await screen.findByRole('link', { name: '🍏 آیفون' })).toBeTruthy()
    expect(server().sent('POST', '/api/admin/tutorials/platforms')[0]?.body).toEqual({ name: '🍏 آیفون', emoji_id: null, kind: 'ios', note: null, is_active: true })
    expect(toast.success).toHaveBeenCalledWith('دستگاه اضافه شد')
  })

  it('edit a device, a refusal said on its field', async () => {
    server().on('PUT', '/api/admin/tutorials/platforms/1', refusal(422, 'این نام را دستگاه دیگری دارد.', { name: ['این نام را دستگاه دیگری دارد.'] }))
    open()

    await choose('🤖 اندروید', 'ویرایش دستگاه')
    const dialog = await screen.findByRole('dialog', { name: 'ویرایش «🤖 اندروید»' })
    type(dialog, 'نام دستگاه', '💻 ویندوز')
    type(dialog, /یادداشت بالای آموزش‌ها/, 'برای شروع <b>v2rayNG</b> را نصب کنید.')
    fireEvent.click(within(dialog).getByRole('button', { name: 'ذخیره تغییرات' }))

    expect(await within(dialog).findByText('این نام را دستگاه دیگری دارد.')).toBeTruthy()
    expect(server().sent('PUT', '/api/admin/tutorials/platforms/1')[0]?.body).toEqual({
      name: '💻 ویندوز',
      emoji_id: null,
      kind: 'android',
      note: 'برای شروع <b>v2rayNG</b> را نصب کنید.',
      is_active: true,
    })
  })

  it('switch off at once', async () => {
    server().on('PATCH', '/api/admin/tutorials/platforms/1', json({ platform: platform({ is_active: false }) }))
    open()

    fireEvent.click(await screen.findByRole('switch', { name: 'فعال بودن 🤖 اندروید' }))

    await until(() => expect(screen.getByRole('switch', { name: 'فعال بودن 🤖 اندروید' }).getAttribute('aria-checked')).toBe('false'))
    expect(server().sent('PATCH', '/api/admin/tutorials/platforms/1')[0]?.body).toEqual({ is_active: false })
    expect(await screen.findByText('خاموش است؛ مشتری‌ها آن را نمی‌بینند.')).toBeTruthy()
  })

  it('move a step in the order', async () => {
    server().on('POST', '/api/admin/tutorials/platforms/reorder', json(tree({ platforms: [WINDOWS, platform()] })))
    open()

    fireEvent.click(await screen.findByRole('button', { name: 'انتقال 🤖 اندروید به پایین' }))

    await until(() => expect(server().sent('POST', '/api/admin/tutorials/platforms/reorder')[0]?.body).toEqual({ ids: [2, 1] }))
    const list = screen.getByRole('list', { name: 'دستگاه‌ها' })
    await until(() =>
      expect(
        within(list)
          .getAllByRole('link')
          .map((link) => link.textContent),
      ).toEqual(['💻 ویندوز', 'آموزش‌ها', '🤖 اندروید', 'آموزش‌ها']),
    )
  })

  it('put a switch back the server refused, and read the tree again', async () => {
    server().on('PATCH', '/api/admin/tutorials/platforms/1', refusal(422, 'این دستگاه را نمی‌شود خاموش کرد.', { status: ['این دستگاه را نمی‌شود خاموش کرد.'] }))
    open()

    const toggle = await screen.findByRole('switch', { name: 'فعال بودن 🤖 اندروید' })
    fireEvent.click(toggle)

    await until(() => expect(server().sent('PATCH', '/api/admin/tutorials/platforms/1')).toHaveLength(1))
    await until(() => expect(server().sent('GET', TREE)).toHaveLength(2))
    expect(screen.getByRole('switch', { name: 'فعال بودن 🤖 اندروید' }).getAttribute('aria-checked')).toBe('true')
    expect(screen.queryByText('خاموش است؛ مشتری‌ها آن را نمی‌بینند.')).toBeNull()
  })

  it('keep a switch flipped while a move is on its way: the move’s answer brings its order alone', async () => {
    const moving = server().hold('POST', '/api/admin/tutorials/platforms/reorder')
    const switching = server().hold('PATCH', '/api/admin/tutorials/platforms/2')
    open()

    fireEvent.click(await screen.findByRole('button', { name: 'انتقال 🤖 اندروید به پایین' }))
    await until(() => expect(moving.waiting).toBe(1))
    fireEvent.click(screen.getByRole('switch', { name: 'فعال بودن 💻 ویندوز' }))
    await until(() => expect(screen.getByRole('switch', { name: 'فعال بودن 💻 ویندوز' }).getAttribute('aria-checked')).toBe('false'))

    // The move's answer, read before the switch went: Windows still on in it.
    moving.answer(json(tree({ platforms: [WINDOWS, platform()] })))
    await until(() => expect(switching.waiting).toBe(1))
    expect(screen.getByRole('switch', { name: 'فعال بودن 💻 ویندوز' }).getAttribute('aria-checked')).toBe('false')
    const list = screen.getByRole('list', { name: 'دستگاه‌ها' })
    expect(
      within(list)
        .getAllByRole('link')
        .map((link) => link.textContent),
    ).toEqual(['💻 ویندوز', 'آموزش‌ها', '🤖 اندروید', 'آموزش‌ها'])

    switching.answer(json({ platform: { ...WINDOWS, is_active: false } }))
    await until(() => expect(server().sent('PATCH', '/api/admin/tutorials/platforms/2')[0]?.body).toEqual({ is_active: false }))
    expect(screen.getByRole('switch', { name: 'فعال بودن 💻 ویندوز' }).getAttribute('aria-checked')).toBe('false')
  })

  it('read the tree again when the server refuses a move, back in its order', async () => {
    server().on('POST', '/api/admin/tutorials/platforms/reorder', refusal(500, 'خطای سرور.'))
    open()

    fireEvent.click(await screen.findByRole('button', { name: 'انتقال 🤖 اندروید به پایین' }))

    await until(() => expect(server().sent('GET', TREE)).toHaveLength(2))
    const list = screen.getByRole('list', { name: 'دستگاه‌ها' })
    await until(() =>
      expect(
        within(list)
          .getAllByRole('link')
          .map((link) => link.textContent),
      ).toEqual(['🤖 اندروید', 'آموزش‌ها', '💻 ویندوز', 'آموزش‌ها']),
    )
  })

  it('cannot be added past the shop’s most: the form is not opened, and the limit is said beside the button', async () => {
    open('/tutorials', json(tree({ limits: { ...tree().limits, platforms: 2 } })))

    const add = await screen.findByRole('button', { name: 'افزودن دستگاه' })
    await until(() => expect(add.getAttribute('aria-disabled')).toBe('true'))
    // Said in words on the page, not in a tooltip a held button never shows.
    const limit = screen.getByText('هر فروشگاه حداکثر ۲ دستگاه دارد؛ برای دستگاه تازه، یکی را حذف کنید.')
    expect(add.getAttribute('aria-describedby')).toBe(limit.id)
    fireEvent.click(add)
    expect(screen.queryByRole('dialog', { name: 'افزودن دستگاه' })).toBeNull()
  })

  it('say no limit while there is room', async () => {
    open()

    const add = await screen.findByRole('button', { name: 'افزودن دستگاه' })
    expect(add.getAttribute('aria-disabled')).toBeNull()
    expect(add.getAttribute('aria-describedby')).toBeNull()
    expect(screen.queryByText(/دستگاه دارد؛/)).toBeNull()
  })

  it('are edited over the server’s copy: a switch flipped elsewhere is taken by a clean form, and said over a draft', async () => {
    server().on('PUT', '/api/admin/tutorials/platforms/1', json({ platform: platform({ is_active: false }) }))
    const client = open()

    await choose('🤖 اندروید', 'ویرایش دستگاه')
    const dialog = await screen.findByRole('dialog', { name: 'ویرایش «🤖 اندروید»' })
    // Switched off in another tab: the clean form takes it.
    await changedElsewhere(client, tree({ platforms: [platform({ is_active: false }), WINDOWS] }))
    await until(() => expect(within(dialog).getByRole('switch', { name: /فعال/ }).getAttribute('aria-checked')).toBe('false'))
    expect(within(dialog).queryByText(/این بخش جای دیگری هم ذخیره شد/)).toBeNull()

    // A draft typed: a newer copy is said over it, and a save of the switch untouched sends the copy's.
    type(dialog, 'نام دستگاه', '🤖 اندروید و تبلت')
    await changedElsewhere(client, tree({ platforms: [platform({ is_active: false, note: 'یادداشت تازه' }), WINDOWS] }))
    expect(await within(dialog).findByText(/این بخش جای دیگری هم ذخیره شد/)).toBeTruthy()
    fireEvent.click(within(dialog).getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(server().sent('PUT', '/api/admin/tutorials/platforms/1')).toHaveLength(1))
    expect(server().sent('PUT', '/api/admin/tutorials/platforms/1')[0]?.body).toMatchObject({ name: '🤖 اندروید و تبلت', is_active: false })
  })

  it('are deleted after a question that says their guides go too', async () => {
    server().on('DELETE', '/api/admin/tutorials/platforms/1', noContent)
    open()

    await choose('🤖 اندروید', 'حذف')
    const dialog = await screen.findByRole('dialog', { name: 'حذف دستگاه' })
    expect(within(dialog).getByText(/۲ آموزش این دستگاه هم با همه عکس‌ها، ویدیوها و فایل‌هایشان حذف می‌شوند/)).toBeTruthy()
    server().on('GET', TREE, json(tree({ platforms: [WINDOWS] })))
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف' }))

    await until(() => expect(screen.queryByRole('link', { name: '🤖 اندروید' })).toBeNull())
    expect(toast.success).toHaveBeenCalledWith('دستگاه حذف شد')
  })
})

describe('a device’s guides', () => {
  it('are cards with their ⭐, their switch and what of their media only the bot can show', async () => {
    const shown = guide({
      media: [
        media(),
        media({ id: 31, kind: 'video', file_name: 'big.mp4', mime: 'video/mp4', has_file: false, in_telegram: true }),
        media({ id: 32, kind: 'document', file_name: 'app.apk', has_file: false, in_telegram: false }),
      ],
    })
    open('/tutorials/1', json(tree({ platforms: [platform({ note: 'اول <b>v2rayNG</b>', guides: [shown, guide({ id: 6, title: 'Happ', featured: false, is_active: false, links: [] })] }), WINDOWS] })))

    const list = await screen.findByRole('list', { name: 'آموزش‌های 🤖 اندروید' })
    const [v2rayng, happ] = within(list)
      .getAllByRole('listitem')
      .filter((item) => item.parentElement === list)
    if (!v2rayng || !happ) throw new Error('Two guides are listed.')
    expect(within(v2rayng).getByText('پیشنهادی')).toBeTruthy()
    expect(within(v2rayng).getByText('۳ رسانه · ۱ لینک نصب · اتصال سریع')).toBeTruthy()
    expect(within(v2rayng).getByText('۱ رسانه فقط در ربات')).toBeTruthy()
    expect(within(v2rayng).getByText('۱ فایل در دسترس نیست')).toBeTruthy()
    expect(within(happ).getByText('خاموش')).toBeTruthy()
    expect(within(happ).queryByText('پیشنهادی')).toBeNull()
    expect(screen.getByRole('link', { name: 'آموزش‌ها' }).getAttribute('href')).toBe('/tutorials')
    expect(screen.getByText('اول')).toBeTruthy()
  })

  it('are switched and made ⭐ at once', async () => {
    server()
      .on('PATCH', '/api/admin/tutorials/guides/6', json({ guide: guide({ id: 6, title: 'Happ', featured: false, is_active: false }) }))
      .on('PATCH', '/api/admin/tutorials/guides/5', json({ guide: guide({ featured: false }) }))
    open('/tutorials/1')

    fireEvent.click(await screen.findByRole('switch', { name: 'فعال بودن Happ' }))
    await choose('v2rayNG', 'برداشتن از پیشنهادی')

    await until(() => expect(server().sent('PATCH', '/api/admin/tutorials/guides/5')[0]?.body).toEqual({ featured: false }))
    expect(server().sent('PATCH', '/api/admin/tutorials/guides/6')[0]?.body).toEqual({ is_active: false })
  })

  it('move a step within their device', async () => {
    server().on('POST', '/api/admin/tutorials/platforms/1/guides/reorder', json({ platform: platform() }))
    open('/tutorials/1')

    fireEvent.click(await screen.findByRole('button', { name: 'انتقال Happ به بالا' }))

    await until(() => expect(server().sent('POST', '/api/admin/tutorials/platforms/1/guides/reorder')[0]?.body).toEqual({ ids: [6, 5] }))
  })

  it('keep a switch flipped while a move is on its way: the move’s answer brings its order alone', async () => {
    const moving = server().hold('POST', '/api/admin/tutorials/platforms/1/guides/reorder')
    const switching = server().hold('PATCH', '/api/admin/tutorials/guides/5')
    open('/tutorials/1')

    fireEvent.click(await screen.findByRole('button', { name: 'انتقال Happ به بالا' }))
    await until(() => expect(moving.waiting).toBe(1))
    fireEvent.click(screen.getByRole('switch', { name: 'فعال بودن v2rayNG' }))
    await until(() => expect(screen.getByRole('switch', { name: 'فعال بودن v2rayNG' }).getAttribute('aria-checked')).toBe('false'))

    // The move's answer, read before the switch went: v2rayNG still on in it.
    const [v2rayng, happ] = platform().guides
    moving.answer(json({ platform: platform({ guides: [happ!, v2rayng!] }) }))
    await until(() => expect(switching.waiting).toBe(1))
    expect(screen.getByRole('switch', { name: 'فعال بودن v2rayNG' }).getAttribute('aria-checked')).toBe('false')
    const list = screen.getByRole('list', { name: 'آموزش‌های 🤖 اندروید' })
    expect(
      within(list)
        .getAllByRole('button', { name: /^(v2rayNG|Happ)$/ })
        .map((title) => title.textContent),
    ).toEqual(['Happ', 'v2rayNG'])

    switching.answer(json({ guide: guide({ is_active: false }) }))
    await until(() => expect(server().sent('PATCH', '/api/admin/tutorials/guides/5')[0]?.body).toEqual({ is_active: false }))
  })

  it('cannot be added past the device’s most: the form is not opened, and the limit is said beside the button', async () => {
    open('/tutorials/1', json(tree({ limits: { ...tree().limits, guides: 2 } })))

    const add = await screen.findByRole('button', { name: 'افزودن آموزش' })
    await until(() => expect(add.getAttribute('aria-disabled')).toBe('true'))
    const limit = screen.getByText('هر دستگاه حداکثر ۲ آموزش دارد؛ برای آموزش تازه، یکی را حذف کنید.')
    expect(add.getAttribute('aria-describedby')).toBe(limit.id)
    fireEvent.click(add)
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('put a switch or a ⭐ back the server refused, and read the tree again', async () => {
    server().on('PATCH', '/api/admin/tutorials/guides/6', refusal(500, 'خطای سرور.'))
    open('/tutorials/1')

    fireEvent.click(await screen.findByRole('switch', { name: 'فعال بودن Happ' }))

    await until(() => expect(server().sent('GET', TREE)).toHaveLength(2))
    expect(screen.getByRole('switch', { name: 'فعال بودن Happ' }).getAttribute('aria-checked')).toBe('true')
    expect(screen.queryByText('خاموش')).toBeNull()
  })

  it('read the tree again when the server refuses a move', async () => {
    server().on('POST', '/api/admin/tutorials/platforms/1/guides/reorder', refusal(422, 'ترتیب آموزش‌ها عوض شده است.', { ids: ['ترتیب آموزش‌ها عوض شده است.'] }))
    open('/tutorials/1')

    fireEvent.click(await screen.findByRole('button', { name: 'انتقال Happ به بالا' }))

    await until(() => expect(server().sent('GET', TREE)).toHaveLength(2))
    const list = screen.getByRole('list', { name: 'آموزش‌های 🤖 اندروید' })
    await until(() =>
      expect(
        within(list)
          .getAllByRole('button', { name: /^(v2rayNG|Happ)$/ })
          .map((title) => title.textContent),
      ).toEqual(['v2rayNG', 'Happ']),
    )
  })

  it('say a device that is not the shop’s is not found', async () => {
    open('/tutorials/9')

    expect(await screen.findByText('این دستگاه پیدا نشد')).toBeTruthy()
  })
})

describe('a guide’s editor', () => {
  it('refuses what the server would — no title, a link that is no web address, an import address that opens no app — sending nothing', async () => {
    open('/tutorials/2')

    fireEvent.click((await screen.findAllByRole('button', { name: 'افزودن آموزش' }))[0] as HTMLElement)
    const dialog = await screen.findByRole('dialog', { name: 'افزودن آموزش' })
    fireEvent.click(within(dialog).getByRole('button', { name: 'افزودن آموزش' }))
    expect(await within(dialog).findByText('نام آموزش را بنویسید؛ معمولا نام برنامه، مثل v2rayNG.')).toBeTruthy()

    type(dialog, 'نام آموزش', 'v2rayN')
    fireEvent.click(within(dialog).getByRole('tab', { name: 'نصب و اتصال سریع' }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'افزودن لینک' }))
    type(dialog, 'متن دکمه لینک ۱', 'GitHub')
    type(dialog, 'آدرس لینک ۱', 'ftp://github.com/2dust/v2rayN')
    expect(within(dialog).getByText('آدرس باید یک آدرس کامل باشد که با https:// یا http:// شروع می‌شود.')).toBeTruthy()
    type(dialog, 'آدرس اتصال سریع', 'javascript:{link}')
    expect(within(dialog).getByText('این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.')).toBeTruthy()
    type(dialog, 'آدرس اتصال سریع', 'happ://add/')
    expect(within(dialog).getByText('آدرس باید {link} یا {link_encoded} را داشته باشد تا لینک اشتراک جای آن بنشیند.')).toBeTruthy()
    fireEvent.click(within(dialog).getByRole('button', { name: 'افزودن آموزش' }))

    expect(server().sent('POST', '/api/admin/tutorials/guides')).toHaveLength(0)
  })

  it('adds a guide with an app’s import address picked, then stays open on its media', async () => {
    const added = guide({ id: 9, platform_id: 2, title: 'Happ', featured: false, body: null, links: [{ label: 'GitHub', url: 'https://github.com/Happ' }], import_url: 'happ://add/{link}' })
    server().on('POST', '/api/admin/tutorials/guides', json({ guide: added }))
    open('/tutorials/2')

    fireEvent.click((await screen.findAllByRole('button', { name: 'افزودن آموزش' }))[0] as HTMLElement)
    const dialog = await screen.findByRole('dialog', { name: 'افزودن آموزش' })
    type(dialog, 'نام آموزش', 'Happ')
    fireEvent.click(within(dialog).getByRole('tab', { name: 'نصب و اتصال سریع' }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'افزودن لینک' }))
    type(dialog, 'متن دکمه لینک ۱', 'GitHub')
    type(dialog, 'آدرس لینک ۱', 'https://github.com/Happ')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Happ' }))
    expect((within(dialog).getByLabelText('آدرس اتصال سریع') as HTMLInputElement).value).toBe('happ://add/{link}')
    expect(within(dialog).getByText('happ://add/https://sub.example.com/s/abc123')).toBeTruthy()
    fireEvent.click(within(dialog).getByRole('button', { name: 'افزودن آموزش' }))

    expect(await screen.findByRole('dialog', { name: 'ویرایش «Happ»' })).toBeTruthy()
    expect(server().sent('POST', '/api/admin/tutorials/guides')[0]?.body).toEqual({
      platform_id: 2,
      title: 'Happ',
      emoji_id: null,
      body: null,
      links: [{ label: 'GitHub', url: 'https://github.com/Happ' }],
      import_url: 'happ://add/{link}',
      featured: false,
      is_active: true,
    })
    expect(screen.getByRole('tab', { name: /رسانه‌ها/ }).getAttribute('aria-selected')).toBe('true')
    expect(await screen.findByText('هنوز رسانه‌ای نیست')).toBeTruthy()
    // The button that added it is gone: the focus is on the part it opened on.
    await until(() => expect(document.activeElement).toBe(screen.getByRole('tab', { name: /رسانه‌ها/ })))
  })

  it('says the server’s refusal on its field, on the part that holds it', async () => {
    server().on('PUT', '/api/admin/tutorials/guides/5', refusal(422, 'آدرس اتصال سریع درست نیست.', { import_url: ['آدرس اتصال سریع درست نیست.'] }))
    open('/tutorials/1')

    fireEvent.click(await screen.findByRole('button', { name: 'v2rayNG' }))
    const dialog = await screen.findByRole('dialog', { name: 'ویرایش «v2rayNG»' })
    type(dialog, /مراحل/, '۱. نصب کنید.')
    fireEvent.click(within(dialog).getByRole('button', { name: 'ذخیره تغییرات' }))

    expect(await within(dialog).findByText('آدرس اتصال سریع درست نیست.')).toBeTruthy()
    expect(within(dialog).getByRole('tab', { name: 'نصب و اتصال سریع' }).getAttribute('aria-selected')).toBe('true')
    expect(server().sent('PUT', '/api/admin/tutorials/guides/5')[0]?.body).toEqual({
      platform_id: 1,
      title: 'v2rayNG',
      emoji_id: null,
      body: '۱. نصب کنید.',
      links: [{ label: 'Google Play', url: 'https://play.google.com/store/apps/details?id=com.v2ray.ang' }],
      import_url: 'v2rayng://install-sub?url={link_encoded}#{name}',
      featured: true,
      is_active: true,
    })
  })

  it('moves an install link with the keyboard, the arrow keeping the focus as its row goes', async () => {
    const links = [
      { label: 'Google Play', url: 'https://play.google.com/store/apps/details?id=com.v2ray.ang' },
      { label: 'GitHub', url: 'https://github.com/2dust/v2rayNG/releases' },
      { label: 'F-Droid', url: 'https://f-droid.org/packages/com.v2ray.ang' },
    ]
    open('/tutorials/1', json(tree({ platforms: [platform({ guides: [guide({ links })] }), WINDOWS] })))

    fireEvent.click(await screen.findByRole('button', { name: 'v2rayNG' }))
    const dialog = await screen.findByRole('dialog', { name: 'ویرایش «v2rayNG»' })
    fireEvent.click(within(dialog).getByRole('tab', { name: 'نصب و اتصال سریع' }))
    const down = within(dialog).getByRole('button', { name: 'انتقال Google Play به پایین' })
    fireEvent.click(down)
    await until(() => expect(document.activeElement).toBe(within(dialog).getByRole('button', { name: 'انتقال Google Play به پایین' })))
    fireEvent.click(document.activeElement as HTMLElement)

    const labels = () => [1, 2, 3].map((row) => (within(dialog).getByLabelText(`متن دکمه لینک ${['۱', '۲', '۳'][row - 1]}`) as HTMLInputElement).value)
    await until(() => expect(labels()).toEqual(['GitHub', 'F-Droid', 'Google Play']))
  })

  it('follows the server’s copy: a ⭐ taken off elsewhere is taken by a clean form, and said over a draft', async () => {
    server().on('PUT', '/api/admin/tutorials/guides/5', json({ guide: guide({ featured: false, title: 'v2rayNG Pro' }) }))
    const client = open('/tutorials/1')

    fireEvent.click(await screen.findByRole('button', { name: 'v2rayNG' }))
    const dialog = await screen.findByRole('dialog', { name: 'ویرایش «v2rayNG»' })
    const star = () =>
      within(dialog)
        .getByRole('switch', { name: /پیشنهادی/ })
        .getAttribute('aria-checked')
    expect(star()).toBe('true')

    await changedElsewhere(client, tree({ platforms: [platform({ guides: [guide({ featured: false })] }), WINDOWS] }))
    await until(() => expect(star()).toBe('false'))

    type(dialog, 'نام آموزش', 'v2rayNG Pro')
    await changedElsewhere(client, tree({ platforms: [platform({ guides: [guide({ featured: false, is_active: false })] }), WINDOWS] }))
    expect(await within(dialog).findByText(/این بخش جای دیگری هم ذخیره شد/)).toBeTruthy()
    fireEvent.click(within(dialog).getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(server().sent('PUT', '/api/admin/tutorials/guides/5')).toHaveLength(1))
    expect(server().sent('PUT', '/api/admin/tutorials/guides/5')[0]?.body).toMatchObject({ title: 'v2rayNG Pro', featured: false })
  })

  it('reads each link row’s refusal with its field', async () => {
    open('/tutorials/1')

    fireEvent.click(await screen.findByRole('button', { name: 'v2rayNG' }))
    const dialog = await screen.findByRole('dialog', { name: 'ویرایش «v2rayNG»' })
    fireEvent.click(within(dialog).getByRole('tab', { name: 'نصب و اتصال سریع' }))
    type(dialog, 'آدرس لینک ۱', 'play.google.com')

    const field = within(dialog).getByLabelText('آدرس لینک ۱')
    expect(field.getAttribute('aria-invalid')).toBe('true')
    expect(document.getElementById(field.getAttribute('aria-describedby') ?? '')?.textContent).toBe('آدرس باید یک آدرس کامل باشد که با https:// یا http:// شروع می‌شود.')
    expect(within(dialog).getByLabelText('متن دکمه لینک ۱').hasAttribute('aria-describedby')).toBe(false)
  })

  it('previews a lone picture as the bot sends it — by itself, no album —, and a title the bot leaves out', async () => {
    const steps = `۱. ${'ا'.repeat(4090)}`
    open('/tutorials/1', json(tree({ platforms: [platform({ guides: [guide({ media: [media()], body: steps })] }), WINDOWS] })))

    fireEvent.click(await screen.findByRole('button', { name: 'v2rayNG' }))
    const preview = within(await screen.findByRole('dialog', { name: 'ویرایش «v2rayNG»' })).getByRole('figure', { name: 'پیش‌نمایش در ربات' })
    expect(within(preview).getByText('یک عکس')).toBeTruthy()
    expect(within(preview).queryByText(/آلبوم/)).toBeNull()
    // The title and the steps pass a message's 4096: the steps go alone.
    expect(within(preview).queryByText('v2rayNG', { selector: 'strong' })).toBeNull()
    expect(screen.getByText(/ربات فقط مراحل را می‌فرستد/)).toBeTruthy()
  })

  it('previews two pictures as one album, under the title', async () => {
    open('/tutorials/1', json(tree({ platforms: [platform({ guides: [guide({ media: [media(), media({ id: 31, kind: 'video', file_name: 'a.mp4', mime: 'video/mp4' })] })] }), WINDOWS] })))

    fireEvent.click(await screen.findByRole('button', { name: 'v2rayNG' }))
    const preview = within(await screen.findByRole('dialog', { name: 'ویرایش «v2rayNG»' })).getByRole('figure', { name: 'پیش‌نمایش در ربات' })
    expect(within(preview).getByText('۲ عکس و ویدیو در یک آلبوم')).toBeTruthy()
    expect(within(preview).getByText('v2rayNG', { selector: 'strong' })).toBeTruthy()
    expect(screen.queryByText(/ربات فقط مراحل را می‌فرستد/)).toBeNull()
  })

  it('previews a picture too long for Telegram’s photos among the files, out of the album', async () => {
    const tall = media({ id: 32, file_name: 'scroll.png', mime: 'image/png', as_file: true })
    open('/tutorials/1', json(tree({ platforms: [platform({ guides: [guide({ media: [media(), tall, media({ id: 31, kind: 'video', file_name: 'a.mp4', mime: 'video/mp4' })] })] }), WINDOWS] })))

    fireEvent.click(await screen.findByRole('button', { name: 'v2rayNG' }))
    const preview = within(await screen.findByRole('dialog', { name: 'ویرایش «v2rayNG»' })).getByRole('figure', { name: 'پیش‌نمایش در ربات' })
    expect(within(preview).getByText('۲ عکس و ویدیو در یک آلبوم')).toBeTruthy()
    expect(within(preview).getByText('۱ GIF و فایل، هر کدام جدا')).toBeTruthy()
  })

  it('moves a guide to another device', async () => {
    server().on('PUT', '/api/admin/tutorials/guides/6', json({ guide: guide({ id: 6, platform_id: 2, title: 'Happ', featured: false }) }))
    open('/tutorials/1')

    fireEvent.click(await screen.findByRole('button', { name: 'Happ' }))
    const dialog = await screen.findByRole('dialog', { name: 'ویرایش «Happ»' })
    fireEvent.keyDown(within(dialog).getByRole('combobox', { name: 'دستگاه' }), { key: 'Enter' })
    fireEvent.click(await screen.findByRole('option', { name: '💻 ویندوز' }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'ذخیره تغییرات' }))

    await until(() => expect(toast.success).toHaveBeenCalledWith('آموزش به «💻 ویندوز» منتقل شد'))
    expect(server().sent('PUT', '/api/admin/tutorials/guides/6')[0]?.body).toMatchObject({ platform_id: 2 })
    await until(() => expect(screen.queryByRole('button', { name: 'Happ' })).toBeNull())
  })
})

/**
 * XMLHttpRequest as the browser has it, sending through the test's server (`fetch`): the upload's progress is told half
 * way before the server is asked, then the answer — so an upload is held to the API description like any request.
 */
class FetchXhr extends EventTarget {
  readonly upload = new EventTarget()
  status = 0
  statusText = ''
  responseType = ''
  response: Blob | null = null
  private method = 'GET'
  private url = ''
  private readonly headers: Record<string, string> = {}
  private readonly controller = new AbortController()
  private answerHeaders = ''

  open(method: string, url: string) {
    this.method = method
    this.url = url
  }

  setRequestHeader(name: string, value: string) {
    this.headers[name] = value
  }

  getAllResponseHeaders() {
    return this.answerHeaders
  }

  abort() {
    this.controller.abort()
  }

  send(body: BodyInit | null) {
    this.upload.dispatchEvent(new ProgressEvent('progress', { lengthComputable: true, loaded: 1, total: 2 }))
    fetch(this.url, { method: this.method, headers: this.headers, body, signal: this.controller.signal }).then(
      async (answer) => {
        this.status = answer.status
        this.statusText = answer.statusText
        this.answerHeaders = [...answer.headers.entries()].map(([name, value]) => `${name}: ${value}`).join('\r\n')
        this.response = await answer.blob()
        this.dispatchEvent(new Event('load'))
      },
      () => this.dispatchEvent(new Event(this.controller.signal.aborted ? 'abort' : 'error')),
    )
  }
}

describe('a guide’s media', () => {
  beforeEach(() => {
    vi.stubGlobal('XMLHttpRequest', FetchXhr)
  })

  /** The device page open on v2rayNG's media. */
  async function openMedia(answer: TutorialsResponse = tree()) {
    open('/tutorials/1', json(answer))
    await choose('v2rayNG', 'رسانه‌ها')
    return screen.findByRole('dialog', { name: 'ویرایش «v2rayNG»' })
  }

  const pick = (dialog: HTMLElement, ...files: File[]) => fireEvent.change(within(dialog).getByLabelText('انتخاب فایل برای آپلود'), { target: { files } })

  /** A file of `size` bytes (its bytes are not there: only its size is read before it goes). */
  function file(name: string, mime: string, size = 1000): File {
    const made = new File(['x'], name, { type: mime })
    Object.defineProperty(made, 'size', { value: size })
    return made
  }

  it('uploads a file with its progress, then shows it and reads the files’ space again', async () => {
    const held = server().hold('POST', '/api/admin/tutorials/guides/5/media')
    const dialog = await openMedia()
    expect(within(dialog).getByText('هنوز رسانه‌ای نیست')).toBeTruthy()

    pick(dialog, file('step-1.jpg', 'image/jpeg'))
    expect(await within(dialog).findByText(/۵۰٪ از/)).toBeTruthy()
    expect(within(dialog).getByRole('progressbar', { name: 'آپلود step-1.jpg' })).toBeTruthy()
    const sent = server().sent('POST', '/api/admin/tutorials/guides/5/media')[0]?.body
    expect(sent instanceof FormData && sent.get('file') instanceof File).toBe(true)

    server().on('GET', TREE, json(tree({ platforms: [platform({ guides: [guide({ media: [media()] })] }), WINDOWS], usage: { bytes: 3 * MB, quota: null } })))
    held.answer(json({ media: media() }))

    const list = await within(dialog).findByRole('list', { name: 'رسانه‌های آموزش' })
    expect(within(list).getByRole('img', { name: 'step-1.jpg' }).getAttribute('src')).toBe('/api/admin/tutorials/media/30/file?shop=1')
    await until(() => expect(server().sent('GET', TREE).length).toBe(2))
    expect(toast.success).toHaveBeenCalledWith('«step-1.jpg» آپلود شد')
  })

  it('refuses a file past its kind’s limit, the host’s or the quota before sending it', async () => {
    const dialog = await openMedia(tree({ usage: { bytes: 295 * MB, quota: 300 * MB }, limits: { ...tree().limits, upload_bytes: 40 * MB } }))

    pick(dialog, file('photo.png', 'image/png', 11 * MB), file('video.mp4', 'video/mp4', 45 * MB), file('app.apk', 'application/vnd.android.package-archive', 6 * MB))

    expect(await within(dialog).findByText('حجم «photo.png» ۱۱ مگابایت است؛ عکس حداکثر ۱۰ مگابایت می‌تواند باشد.')).toBeTruthy()
    expect(within(dialog).getByText('حجم «video.mp4» ۴۵ مگابایت است؛ هاست فایل بزرگ‌تر از ۴۰ مگابایت را نمی‌پذیرد.')).toBeTruthy()
    expect(within(dialog).getByText('«app.apk» (۶ مگابایت) در فضای فایل‌های آموزش جا نمی‌شود: از ۳۰۰ مگابایت فقط ۵ مگابایت مانده است.')).toBeTruthy()
    expect(server().sent('POST', '/api/admin/tutorials/guides/5/media')).toHaveLength(0)
  })

  it('says the server’s refusal of a file on its row', async () => {
    server().on('POST', '/api/admin/tutorials/guides/5/media', refusal(422, 'این نوع فایل پذیرفته نمی‌شود.', { file: ['این نوع فایل پذیرفته نمی‌شود.'] }))
    const dialog = await openMedia()

    pick(dialog, file('setup.exe', 'application/x-msdownload'))

    expect(await within(dialog).findByText('این نوع فایل پذیرفته نمی‌شود.')).toBeTruthy()
    fireEvent.click(within(dialog).getByRole('button', { name: 'بستن خطای setup.exe' }))
    expect(within(dialog).queryByText('این نوع فایل پذیرفته نمی‌شود.')).toBeNull()
  })

  it('adds a link with its button’s text', async () => {
    const link = media({ id: 40, kind: 'link', file_name: null, mime: null, size: null, has_file: false, url: 'https://www.aparat.com/v/abc', label: '🎬 ویدیوی آموزش' })
    server().on('POST', '/api/admin/tutorials/guides/5/media', json({ media: link }))
    const dialog = await openMedia()

    fireEvent.click(within(dialog).getByRole('button', { name: 'افزودن لینک' }))
    const form = within(dialog).getByRole('form', { name: 'افزودن لینک' })
    type(form, 'آدرس', 'aparat.com/v/abc')
    fireEvent.click(within(form).getByRole('button', { name: 'افزودن لینک' }))
    expect(await within(form).findByText('آدرس باید یک آدرس کامل باشد که با https:// یا http:// شروع می‌شود.')).toBeTruthy()
    type(form, 'آدرس', 'https://www.aparat.com/v/abc')
    type(form, /متن دکمه/, '🎬 ویدیوی آموزش')
    fireEvent.click(within(form).getByRole('button', { name: 'افزودن لینک' }))

    const list = await within(dialog).findByRole('list', { name: 'رسانه‌های آموزش' })
    expect(within(list).getByText('https://www.aparat.com/v/abc')).toBeTruthy()
    expect(
      server()
        .sent('POST', '/api/admin/tutorials/guides/5/media')
        .map((request) => request.body),
    ).toEqual([{ kind: 'link', url: 'https://www.aparat.com/v/abc', label: '🎬 ویدیوی آموزش', caption: null }])
  })

  it('gives up an upload the admin cancels, adding nothing', async () => {
    server().hold('POST', '/api/admin/tutorials/guides/5/media')
    const dialog = await openMedia()

    pick(dialog, file('long.mp4', 'video/mp4', 30 * MB))
    expect(await within(dialog).findByText(/۵۰٪ از/)).toBeTruthy()
    fireEvent.click(within(dialog).getByRole('button', { name: 'لغو آپلود long.mp4' }))

    await until(() => expect(within(dialog).queryByRole('list', { name: 'آپلودها' })).toBeNull())
    expect(within(dialog).getByText('هنوز رسانه‌ای نیست')).toBeTruthy()
    expect(toast.success).not.toHaveBeenCalled()
  })

  it('keeps the dialog open over an upload, whichever way out — a save, «انصراف», «بستن» — and closes once it is in', async () => {
    vi.spyOn(toast, 'warning')
    const held = server().hold('POST', '/api/admin/tutorials/guides/5/media')
    server().on('PUT', '/api/admin/tutorials/guides/5', json({ guide: guide({ body: '۱. نصب کنید.' }) }))
    const dialog = await openMedia()

    pick(dialog, file('long.mp4', 'video/mp4', 30 * MB))
    expect(await within(dialog).findByText(/۵۰٪ از/)).toBeTruthy()
    // «بستن» waits for it, as the dialog's ✕ does.
    const closes = within(dialog).getAllByRole('button', { name: 'بستن' })
    expect(closes).toHaveLength(2)
    expect(closes.every((close) => close.hasAttribute('disabled'))).toBe(true)

    // Saved meanwhile: the guide is saved, the dialog stays on the upload and says so.
    fireEvent.click(within(dialog).getByRole('tab', { name: 'آموزش' }))
    type(dialog, /مراحل/, '۱. نصب کنید.')
    fireEvent.click(within(dialog).getByRole('button', { name: 'ذخیره تغییرات' }))
    await until(() => expect(toast.warning).toHaveBeenCalledWith('آموزش ذخیره شد؛ پنجره تا پایان آپلود باز می‌ماند', expect.anything()))
    expect(server().sent('PUT', '/api/admin/tutorials/guides/5')).toHaveLength(1)
    expect(screen.getByRole('dialog', { name: 'ویرایش «v2rayNG»' })).toBe(dialog)
    expect(
      within(dialog)
        .getByRole('tab', { name: /رسانه‌ها/ })
        .getAttribute('aria-selected'),
    ).toBe('true')
    expect(within(dialog).getByRole('progressbar', { name: 'آپلود long.mp4' })).toBeTruthy()

    // «انصراف» too.
    fireEvent.click(within(dialog).getByRole('tab', { name: 'آموزش' }))
    fireEvent.click(within(dialog).getByRole('button', { name: 'انصراف' }))
    await until(() => expect(toast.warning).toHaveBeenCalledWith('یک فایل هنوز آپلود می‌شود', expect.anything()))
    expect(screen.getByRole('dialog', { name: 'ویرایش «v2rayNG»' })).toBe(dialog)
    expect(within(dialog).getByRole('progressbar', { name: 'آپلود long.mp4' })).toBeTruthy()

    // In: the dialog closes as asked.
    server().on('GET', TREE, json(tree({ platforms: [platform({ guides: [guide({ media: [media({ kind: 'video', file_name: 'long.mp4' })] })] }), WINDOWS] })))
    held.answer(json({ media: media({ kind: 'video', file_name: 'long.mp4' }) }))
    await until(() => expect(toast.success).toHaveBeenCalledWith('«long.mp4» آپلود شد'))
    const close = within(dialog)
      .getAllByRole('button', { name: 'بستن' })
      .find((button) => button.textContent === 'بستن')
    await until(() => expect(close?.hasAttribute('disabled')).toBe(false))
    fireEvent.click(close as HTMLElement)
    await until(() => expect(screen.queryByRole('dialog', { name: 'ویرایش «v2rayNG»' })).toBeNull())
  })

  it('takes a file dropped on a full guide, and refuses it in words — never left to open in the browser', async () => {
    const full = Array.from({ length: 10 }, (_, index) => media({ id: 100 + index, file_name: `step-${index + 1}.jpg`, sort: index + 1 }))
    const dialog = await openMedia(tree({ platforms: [platform({ guides: [guide({ media: full })] }), WINDOWS] }))
    const box = within(dialog).getByRole('group', { name: 'افزودن رسانه' })

    const over = new Event('dragover', { bubbles: true, cancelable: true })
    Object.defineProperty(over, 'dataTransfer', { value: { types: ['Files'] } })
    box.dispatchEvent(over)
    expect(over.defaultPrevented).toBe(true)
    fireEvent.drop(box, { dataTransfer: { files: [file('step-11.jpg', 'image/jpeg')], types: ['Files'] } })

    expect(await within(dialog).findByText('«step-11.jpg» آپلود نشد: هر آموزش حداکثر ۱۰ رسانه دارد.')).toBeTruthy()
    expect(server().sent('POST', '/api/admin/tutorials/guides/5/media')).toHaveLength(0)
  })

  it('says plainly that the host refused a file this big, when a server in front of PHP turns it down', async () => {
    server().on('POST', '/api/admin/tutorials/guides/5/media', html('<html><body><h1>413 Request Entity Too Large</h1></body></html>', 413))
    const dialog = await openMedia()

    pick(dialog, file('big.mp4', 'video/mp4', 20 * MB))

    expect(await within(dialog).findByText(/^هاست فایلی به حجم «big\.mp4» \(۲۰ مگابایت\) را نپذیرفت\./)).toBeTruthy()
  })

  it('leaves room under the host’s limit for the form around the file', async () => {
    const dialog = await openMedia(tree({ limits: { ...tree().limits, upload_bytes: 40 * MB } }))

    pick(dialog, file('video.mp4', 'video/mp4', 40 * MB - 1024))

    expect(await within(dialog).findByText('حجم «video.mp4» ۴۰ مگابایت است و با بقیه فرم از سقف آپلود هاست (۴۰ مگابایت) می‌گذرد؛ فایل کمی کوچک‌تری آپلود کنید.')).toBeTruthy()
    expect(server().sent('POST', '/api/admin/tutorials/guides/5/media')).toHaveLength(0)
  })

  it('takes files dropped on its box as picked ones', async () => {
    server().on('POST', '/api/admin/tutorials/guides/5/media', json({ media: media() }))
    const dialog = await openMedia()

    fireEvent.drop(within(dialog).getByRole('group', { name: 'افزودن رسانه' }), { dataTransfer: { files: [file('step-1.jpg', 'image/jpeg')], types: ['Files'] } })

    expect(await within(dialog).findByRole('img', { name: 'step-1.jpg' })).toBeTruthy()
    expect(server().sent('POST', '/api/admin/tutorials/guides/5/media')).toHaveLength(1)
  })

  it('edits a file’s caption and a link’s address and text, and moves an item a step', async () => {
    const photo = media()
    const link = media({ id: 40, kind: 'link', file_name: null, mime: null, size: null, has_file: false, url: 'https://youtu.be/abc', label: null, sort: 2 })
    server()
      .on('PUT', '/api/admin/tutorials/media/30', json({ media: { ...photo, caption: 'مرحله <b>اول</b>' } }))
      .on('PUT', '/api/admin/tutorials/media/40', json({ media: { ...link, url: 'https://youtu.be/xyz', label: '▶️ ویدیو' } }))
      .on('POST', '/api/admin/tutorials/guides/5/media/reorder', json({ guide: guide({ media: [link, photo] }) }))
    const dialog = await openMedia(tree({ platforms: [platform({ guides: [guide({ media: [photo, link] })] }), WINDOWS] }))

    fireEvent.click(within(dialog).getByRole('button', { name: 'ویرایش step-1.jpg' }))
    const caption = within(dialog).getByRole('form', { name: 'ویرایش step-1.jpg' })
    expect(within(caption).queryByLabelText('آدرس')).toBeNull()
    // It takes the tile's place: the focus is on its first field, and back on the tile's edit once it is saved.
    await until(() => expect(document.activeElement).toBe(within(caption).getByLabelText(/توضیح/)))
    type(caption, /توضیح/, 'مرحله <b>اول</b>')
    fireEvent.click(within(caption).getByRole('button', { name: 'ذخیره' }))
    expect(await within(dialog).findByText('مرحله اول')).toBeTruthy()
    await until(() => expect(document.activeElement).toBe(within(dialog).getByRole('button', { name: 'ویرایش step-1.jpg' })))

    fireEvent.click(within(dialog).getByRole('button', { name: 'ویرایش 🎬 دیدن ویدیو' }))
    const words = within(dialog).getByRole('form', { name: 'ویرایش 🎬 دیدن ویدیو' })
    await until(() => expect(document.activeElement).toBe(within(words).getByLabelText('آدرس')))
    type(words, 'آدرس', 'https://youtu.be/xyz')
    type(words, /متن دکمه/, '▶️ ویدیو')
    fireEvent.click(within(words).getByRole('button', { name: 'ذخیره' }))
    expect(await within(dialog).findByText('https://youtu.be/xyz')).toBeTruthy()

    fireEvent.click(within(dialog).getByRole('button', { name: 'انتقال ▶️ ویدیو به بالا' }))
    await until(() => expect(server().sent('POST', '/api/admin/tutorials/guides/5/media/reorder')[0]?.body).toEqual({ ids: [40, 30] }))

    expect(server().sent('PUT', '/api/admin/tutorials/media/30')[0]?.body).toEqual({ caption: 'مرحله <b>اول</b>' })
    expect(server().sent('PUT', '/api/admin/tutorials/media/40')[0]?.body).toEqual({ caption: null, url: 'https://youtu.be/xyz', label: '▶️ ویدیو' })
  })

  it('says on its tile that the bot sends a picture too long for Telegram’s photos as a file', async () => {
    const tall = media({ id: 32, file_name: 'scroll.png', mime: 'image/png', as_file: true })
    const dialog = await openMedia(tree({ platforms: [platform({ guides: [guide({ media: [media(), tall] })] }), WINDOWS] }))

    const [photo, scroll] = within(within(dialog).getByRole('list', { name: 'رسانه‌های آموزش' })).getAllByRole('listitem')
    if (!photo || !scroll) throw new Error('Two items are listed.')
    expect(within(scroll).getByText('در ربات به صورت فایل')).toBeTruthy()
    expect(within(photo).queryByText('در ربات به صورت فایل')).toBeNull()
  })

  it('keeps a caption saved while a move is on its way: the move’s answer brings its order alone', async () => {
    const photo = media()
    const link = media({ id: 40, kind: 'link', file_name: null, mime: null, size: null, has_file: false, url: 'https://youtu.be/abc', label: null, sort: 2 })
    const moving = server().hold('POST', '/api/admin/tutorials/guides/5/media/reorder')
    server().on('PUT', '/api/admin/tutorials/media/30', json({ media: { ...photo, caption: 'مرحله <b>اول</b>' } }))
    const dialog = await openMedia(tree({ platforms: [platform({ guides: [guide({ media: [photo, link] })] }), WINDOWS] }))

    fireEvent.click(within(dialog).getByRole('button', { name: 'انتقال 🎬 دیدن ویدیو به بالا' }))
    await until(() => expect(moving.waiting).toBe(1))
    fireEvent.click(within(dialog).getByRole('button', { name: 'ویرایش step-1.jpg' }))
    const caption = within(dialog).getByRole('form', { name: 'ویرایش step-1.jpg' })
    type(caption, /توضیح/, 'مرحله <b>اول</b>')
    fireEvent.click(within(caption).getByRole('button', { name: 'ذخیره' }))
    expect(await within(dialog).findByText('مرحله اول')).toBeTruthy()

    // The move's answer, read before the caption was saved — and in the order the server ended with (another tab moved
    // the photo back meanwhile): the order is taken, the caption kept.
    moving.answer(json({ guide: guide({ media: [photo, link] }) }))
    await until(() =>
      expect(
        within(within(dialog).getByRole('list', { name: 'رسانه‌های آموزش' }))
          .getAllByRole('button', { name: /^ویرایش / })
          .map((edit) => edit.getAttribute('aria-label')),
      ).toEqual(['ویرایش step-1.jpg', 'ویرایش 🎬 دیدن ویدیو']),
    )
    expect(within(dialog).getByText('مرحله اول')).toBeTruthy()
  })

  it('marks what only the bot can send and what is gone, and deletes an item after a question on its tile', async () => {
    const items = [
      media({ id: 31, kind: 'video', file_name: 'big.mp4', mime: 'video/mp4', size: 80 * MB, has_file: false, in_telegram: true }),
      media({ id: 32, kind: 'document', file_name: 'app.apk', mime: 'application/octet-stream', has_file: false, in_telegram: false }),
    ]
    server().on('DELETE', '/api/admin/tutorials/media/32', noContent)
    const dialog = await openMedia(tree({ platforms: [platform({ guides: [guide({ media: items })] }), WINDOWS] }))

    const list = within(dialog).getByRole('list', { name: 'رسانه‌های آموزش' })
    const [video, apk] = within(list).getAllByRole('listitem')
    if (!video || !apk) throw new Error('Two items are listed.')
    expect(within(video).getByText('فقط در ربات')).toBeTruthy()
    expect(within(apk).getByText('فایل در دسترس نیست')).toBeTruthy()

    server().on('GET', TREE, json(tree({ platforms: [platform({ guides: [guide({ media: [items[0] as TutorialMedia] })] }), WINDOWS] })))
    // Asked on the tile: the focus goes to the question, and back to the delete when it is put away.
    fireEvent.click(within(apk).getByRole('button', { name: 'حذف app.apk' }))
    const question = within(apk).getByRole('group', { name: 'حذف app.apk' })
    await until(() => expect(document.activeElement).toBe(within(question).getByRole('button', { name: 'انصراف' })))
    fireEvent.click(within(question).getByRole('button', { name: 'انصراف' }))
    await until(() => expect(document.activeElement).toBe(within(apk).getByRole('button', { name: 'حذف app.apk' })))
    fireEvent.click(within(apk).getByRole('button', { name: 'حذف app.apk' }))
    fireEvent.click(within(within(apk).getByRole('group', { name: 'حذف app.apk' })).getByRole('button', { name: 'حذف' }))

    await until(() => expect(within(list).getAllByRole('listitem')).toHaveLength(1))
    expect(server().sent('DELETE', '/api/admin/tutorials/media/32')).toHaveLength(1)
    expect(toast.success).toHaveBeenCalledWith('رسانه حذف شد')
    // The last one went: the focus is on the one before it.
    await until(() => expect(document.activeElement).toBe(within(list).getByRole('button', { name: 'حذف big.mp4' })))
  })

  it('puts the focus on the upload once the last item is deleted', async () => {
    server().on('DELETE', '/api/admin/tutorials/media/30', noContent)
    const dialog = await openMedia(tree({ platforms: [platform({ guides: [guide({ media: [media()] })] }), WINDOWS] }))

    server().on('GET', TREE, json(tree()))
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف step-1.jpg' }))
    fireEvent.click(within(within(dialog).getByRole('group', { name: 'حذف step-1.jpg' })).getByRole('button', { name: 'حذف' }))

    expect(await within(dialog).findByText('هنوز رسانه‌ای نیست')).toBeTruthy()
    await until(() => expect(document.activeElement).toBe(within(dialog).getByRole('button', { name: 'آپلود عکس، ویدیو یا فایل' })))
  })
})
