import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import TutorialScreen from '@/apps/app/screens/support/tutorial'
import * as app from '@/apps/app/test/app'
import { API, tutorialGuide, tutorialRow } from '@/apps/app/test/rows'
import type { StoreTutorialMedia, StoreTutorialResponse } from '@/lib/api-types'
import { json, refusal, server } from '@/test/server'

vi.mock('@/apps/app/config', () => import('@/apps/app/test/config'))

/*
 * «آموزش» (screens/support/tutorial): the shop's own tutorial from `GET /tutorial` — its text, rendered safely, then its
 * devices as tabs, the customer's own first and chosen, and the chosen one's note and guides: each opened to its steps,
 * its pictures, videos, files and links, where it is installed from and the way to «اتصال سریع». A shop with no device
 * shows its text alone; one with nothing at all says so.
 */

const MEDIA = `http://localhost${API}/tutorial/media`

/** A media item of a guide: a picture on the host unless told otherwise. */
function media(id: number, overrides: Partial<StoreTutorialMedia> = {}): StoreTutorialMedia {
  return { id, kind: 'photo', url: `${MEDIA}/${id}`, label: null, caption: null, file_name: `${id}.jpg`, mime: 'image/jpeg', size: 120_000, in_bot_only: false, ...overrides }
}

/** The browser of a Windows computer, outside Telegram. */
function onWindows() {
  vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36')
}

/** «آموزش», the shop's tutorial answered with `tutorial`. */
function open(tutorial: StoreTutorialResponse = tutorialRow()) {
  server().on('GET', `${API}/tutorial`, json(tutorial))
  return render(app.screen(<TutorialScreen />, { at: '/tutorial' }))
}

/** The devices' tabs' names, in order. */
const tabs = () => screen.getAllByRole('tab').map((tab) => tab.textContent)

/** The guide card's button of the app `name`, opened. */
function openGuide(name: RegExp): HTMLElement {
  const guide = screen.getByRole('button', { name })
  fireEvent.click(guide)
  expect(guide.getAttribute('aria-expanded')).toBe('true')
  return guide.parentElement!
}

describe('the tutorial', () => {
  it('shows the shop’s text safely, then the devices — the customer’s own first and chosen — with their guides', async () => {
    app.telegram({ platform: 'ios' })
    const { container } = open(tutorialRow({ text: '<b>به فروشگاه خوش آمدید</b>\nبرای اتصال <a href="https://t.me/sample_support">پشتیبانی</a><script>alert(1)</script>' }))

    expect((await screen.findByText('به فروشگاه خوش آمدید')).tagName).toBe('STRONG')
    expect(container.querySelector('script')).toBeNull()
    expect(screen.getByRole('link', { name: 'پشتیبانی' }).getAttribute('href')).toBe('https://t.me/sample_support')

    expect(tabs()).toEqual(['🍏 آیفون و آیپد', '🤖 اندروید', '💻 ویندوز', '🍎 مک'])
    expect(screen.getByRole('tab', { name: '🍏 آیفون و آیپد' }).getAttribute('aria-selected')).toBe('true')
    const panel = screen.getByRole('tabpanel', { name: '🍏 آیفون و آیپد' })
    const guides = within(panel).getAllByRole('button', { expanded: false })
    expect(guides.map((guide) => guide.textContent)).toEqual([expect.stringContaining('Streisand'), expect.stringContaining('Happ'), expect.stringContaining('Hiddify')])
    expect(guides.map((guide) => guide.textContent?.includes('پیشنهادی'))).toEqual([true, false, false])
  })

  it('shows another device’s guides when its tab is chosen', async () => {
    onWindows()
    open()

    await screen.findByRole('tab', { name: '💻 ویندوز', selected: true })
    fireEvent.click(screen.getByRole('tab', { name: '🍎 مک' }))

    expect(screen.getByRole('tab', { name: '🍎 مک' }).getAttribute('aria-selected')).toBe('true')
    expect(screen.getByRole('tab', { name: '💻 ویندوز' }).getAttribute('aria-selected')).toBe('false')
    expect(screen.getByRole('button', { name: /Streisand/ })).toBeTruthy()
    expect(screen.queryByRole('button', { name: /v2rayN/ })).toBeNull()
  })

  it('opens a guide to its steps, where it is installed from and the way to «اتصال سریع»', async () => {
    app.telegram({ platform: 'android' })
    open()

    await screen.findByRole('button', { name: /v2rayNG/ })
    const card = openGuide(/v2rayNG/)
    expect(within(card).getByText(/Update subscription/)).toBeTruthy()
    expect(within(card).getByText('پیشنهادی')).toBeTruthy()

    fireEvent.click(within(card).getByRole('button', { name: 'Google Play' }))
    expect(window.Telegram!.WebApp!.openLink).toHaveBeenCalledWith('https://play.google.com/store/apps/details?id=com.v2ray.ang')

    fireEvent.click(within(card).getByRole('button', { name: 'اتصال سریع' }))
    // Gone to «سرویس‌های من» (drawn by no route here).
    expect(screen.queryByRole('heading', { name: 'آموزش' })).toBeNull()
  })

  it('offers no «اتصال سریع» for an app that takes no address', async () => {
    onWindows()
    open()

    await screen.findByRole('tab', { name: '💻 ویندوز', selected: true })
    const card = openGuide(/v2rayN/)
    expect(within(card).getByRole('button', { name: 'GitHub' })).toBeTruthy()
    expect(within(card).queryByRole('button', { name: 'اتصال سریع' })).toBeNull()
  })

  it('shows a guide’s pictures, videos, GIFs, files and links — and says to see in the bot what only the bot holds', async () => {
    onWindows()
    const guide = tutorialGuide(1, 'Happ', 'happ://add/{link}', {
      media: [
        media(1, { caption: 'صفحه <b>اول</b>' }),
        media(2),
        media(3, { kind: 'video', file_name: 'happ.mp4', mime: 'video/mp4', size: 8_000_000, caption: 'ویدیوی نصب' }),
        media(4, { kind: 'animation', file_name: 'tap.mp4', mime: 'video/mp4' }),
        media(5, { kind: 'animation', file_name: 'tap.gif', mime: 'image/gif' }),
        media(6, { kind: 'document', file_name: 'Happ-setup.exe', mime: 'application/octet-stream', size: 31_457_280 }),
        media(7, { kind: 'link', url: 'https://www.aparat.com/v/abc', label: '🎬 دیدن ویدیو', file_name: null, mime: null, size: null }),
        media(8, { kind: 'video', url: null, file_name: 'long.mp4', mime: 'video/mp4', size: 90_000_000, in_bot_only: true }),
        media(9, { kind: 'document', url: null, in_bot_only: false }),
        media(10, { kind: 'animation', url: null, file_name: 'tap-long.mp4', mime: 'video/mp4', in_bot_only: true }),
      ],
    })
    const { container } = open(tutorialRow({ platforms: [{ id: 3, name: '💻 ویندوز', emoji_id: null, kind: 'windows', note: null, guides: [guide] }] }))
    await screen.findByRole('button', { name: /Happ/ })
    const card = openGuide(/Happ/)

    // Pictures side by side, the GIF among them; each opened whole, with its caption.
    expect([...card.querySelectorAll('button img')].map((picture) => picture.getAttribute('src'))).toEqual([`${MEDIA}/1`, `${MEDIA}/2`, `${MEDIA}/5`])
    expect(within(card).getByRole('button', { name: 'دیدن تصویر' })).toBeTruthy()
    fireEvent.click(within(card).getByRole('button', { name: 'دیدن تصویر ۱' }))
    // The sheet named for the picture, the picture for its place and its guide.
    const viewer = screen.getByRole('dialog', { name: 'تصویر ۱ از ۲' })
    expect(viewer.querySelector('img')?.getAttribute('src')).toBe(`${MEDIA}/1`)
    expect(within(viewer).getByRole('img', { name: 'تصویر ۱ از ۲، Happ' })).toBeTruthy()
    expect(within(viewer).getByText('اول').tagName).toBe('STRONG')
    fireEvent.keyDown(window, { key: 'Escape' })

    // A video with its controls, read as it plays; a GIF kept as an MP4 plays silent on a loop; a GIF as it is.
    const [video, gif] = [...container.querySelectorAll('video')]
    expect(video?.getAttribute('src')).toBe(`${MEDIA}/3`)
    expect(video?.hasAttribute('controls')).toBe(true)
    expect(video?.hasAttribute('playsinline')).toBe(true)
    expect(video?.getAttribute('preload')).toBe('metadata')
    expect(within(card).getByText('ویدیوی نصب')).toBeTruthy()
    expect(gif?.getAttribute('src')).toBe(`${MEDIA}/4`)
    expect(gif?.hasAttribute('controls')).toBe(false)
    expect((gif as HTMLVideoElement).muted && (gif as HTMLVideoElement).loop).toBe(true)

    // A file to save, by its name and size; a link to open.
    const opened = vi.spyOn(window, 'open').mockReturnValue(null)
    fireEvent.click(within(card).getByRole('button', { name: /Happ-setup\.exe/ }))
    expect(within(card).getByRole('button', { name: /Happ-setup\.exe/ }).textContent).toContain('۳۰ مگابایت')
    expect(opened).toHaveBeenLastCalledWith(`${MEDIA}/6`, '_blank', 'noopener')
    fireEvent.click(within(card).getByRole('button', { name: /دیدن ویدیو/ }))
    expect(opened).toHaveBeenLastCalledWith('https://www.aparat.com/v/abc', '_blank', 'noopener')

    // Only the bot holds it: a quiet line, no button; an item with no address at all is left out.
    expect(within(card).getByText('این ویدیو را در ربات ببینید')).toBeTruthy()
    // A GIF the bot alone holds is named a GIF, as everywhere else.
    expect(within(card).getByText('این GIF را در ربات ببینید')).toBeTruthy()
    expect(within(card).queryByRole('button', { name: /در ربات/ })).toBeNull()
    expect(within(card).queryByText(/9\.jpg/)).toBeNull()
  })

  it('shows each install link, two of one address too', async () => {
    onWindows()
    const page = 'https://github.com/2dust/v2rayN/releases'
    const guide = tutorialGuide(1, 'v2rayN', null, {
      links: [
        { label: 'GitHub', url: page },
        { label: 'دانلود', url: page },
      ],
    })
    open(tutorialRow({ platforms: [{ id: 3, name: '💻 ویندوز', emoji_id: null, kind: 'windows', note: null, guides: [guide] }] }))

    await screen.findByRole('button', { name: /v2rayN/ })
    const card = openGuide(/v2rayN/)
    expect(within(card).getByRole('button', { name: 'GitHub' })).toBeTruthy()
    expect(within(card).getByRole('button', { name: 'دانلود' })).toBeTruthy()
  })

  it('saves a file by Telegram’s own prompt where the client has one', async () => {
    const downloadFile = vi.fn()
    app.telegram({ platform: 'android', downloadFile })
    // The shop's address is https, as Telegram's prompt asks.
    const file = `https://shop.example.com${API}/tutorial/media/6`
    const guide = tutorialGuide(1, 'v2rayNG', null, { media: [media(6, { kind: 'document', url: file, file_name: 'v2rayNG.apk', mime: 'application/octet-stream' })] })
    open(tutorialRow({ platforms: [{ id: 1, name: '🤖 اندروید', emoji_id: null, kind: 'android', note: null, guides: [guide] }] }))

    await screen.findByRole('button', { name: /v2rayNG/ })
    const card = openGuide(/v2rayNG/)
    fireEvent.click(within(card).getByRole('button', { name: /v2rayNG\.apk/ }))

    expect(downloadFile).toHaveBeenCalledWith({ url: file, file_name: 'v2rayNG.apk' })
  })

  it('shows a device’s note above its guides, and a lone device by its name with no tabs', async () => {
    onWindows()
    open(tutorialRow({ platforms: [{ id: 1, name: '🤖 اندروید', emoji_id: null, kind: 'android', note: 'برای اندروید <i>۸ به بالا</i>', guides: [tutorialGuide(1, 'v2rayNG', null)] }] }))

    expect((await screen.findByText('۸ به بالا')).tagName).toBe('EM')
    expect(screen.queryByRole('tablist')).toBeNull()
    expect(screen.getByRole('heading', { name: '🤖 اندروید' })).toBeTruthy()
  })

  it('shows the text alone for a shop with no device, and says so for one with nothing at all', async () => {
    const { unmount } = open(tutorialRow({ text: 'متن آموزش', platforms: [] }))

    await screen.findByText('متن آموزش')
    expect(screen.queryByRole('tablist')).toBeNull()
    expect(screen.queryByText('هنوز آموزشی اینجا نیست')).toBeNull()
    unmount()

    open(tutorialRow({ text: ' ', platforms: [] }))
    await screen.findByText('هنوز آموزشی اینجا نیست')
    expect(screen.getByRole('link', { name: /جواب سوالتان را پیدا نکردید/ }).getAttribute('href')).toBe('/support/new')
  })

  it('shows blocks while it reads, and a read that failed says why and asks again', async () => {
    let asked = 0
    const read = server().hold('GET', `${API}/tutorial`)
    render(app.screen(<TutorialScreen />, { at: '/tutorial' }))

    expect(screen.getByRole('status', { name: 'در حال بارگذاری' })).toBeTruthy()
    await vi.waitFor(() => expect(read.waiting).toBe(1))
    read.answer(refusal(500, 'خطای سرور'))
    server().on('GET', `${API}/tutorial`, () => (++asked === 1 ? json(tutorialRow({ text: 'متن آموزش' })) : refusal(500, 'خطای سرور')))

    fireEvent.click(await screen.findByRole('button', { name: 'تلاش دوباره' }))
    await screen.findByText('متن آموزش')
    expect(screen.getAllByRole('tab')).toHaveLength(4)
  })
})
