import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { keys, queryClient } from '@/apps/app/lib/query'
import { quickApps, QuickConnect } from '@/apps/app/screens/services/parts/connect'
import * as app from '@/apps/app/test/app'
import { API, tutorialGuide, tutorialRow } from '@/apps/app/test/rows'
import type { StoreTutorialResponse } from '@/lib/api-types'
import { json, refusal, server } from '@/test/server'

vi.mock('@/apps/app/config', () => import('@/apps/app/test/config'))

/*
 * «اتصال سریع» (screens/services/parts/connect): the apps of the shop's guides that take an import address
 * (`GET /tutorial`), each once, the customer's device's first, where each runs said by the platforms it is under; each a
 * link to its address filled in with the service's link and name — inside Telegram, the bridge page for any app's
 * scheme, Telegram's browser for an app's web address. An address of a scheme that runs a script, reads files or starts
 * any app is no tile. While the guides are read, when the read failed or none takes an address, a short note points to
 * the link the page shows above and to «آموزش» — no second copy of the link.
 */

const LINK = 'https://sub.example.net/sub/3d9e6b1f0a72'

/** The browser of a Windows computer, outside Telegram. */
function onWindows() {
  vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36')
}

/** «اتصال سریع» for service «ali_1», the shop's guides answered with `tutorial`. */
function open(tutorial: StoreTutorialResponse = tutorialRow()) {
  server().on('GET', `${API}/tutorial`, json(tutorial))
  return render(app.screen(<QuickConnect link={LINK} title="ali_1" />))
}

/** The tiles' names, in order. */
const tiles = () => screen.getAllByRole('link', { name: /^افزودن به / }).map((tile) => tile.getAttribute('aria-label'))

describe('quick connect', () => {
  it('offers each app of the shop’s guides once, the device’s first, filled in with the service’s link and name', async () => {
    onWindows()
    open()

    await screen.findByRole('link', { name: 'افزودن به Happ' })
    // Windows' Happ and Hiddify first; v2rayN takes no import address, so it is no tile.
    expect(tiles()).toEqual(['افزودن به Happ', 'افزودن به Hiddify', 'افزودن به v2rayNG', 'افزودن به Streisand'])
    expect(screen.queryByRole('button', { name: /v2rayN\b/ })).toBeNull()
    expect(screen.getByRole('link', { name: 'افزودن به Happ' }).getAttribute('href')).toBe(`happ://add/${LINK}`)
    expect(screen.getByRole('link', { name: 'افزودن به v2rayNG' }).getAttribute('href')).toBe(`v2rayng://install-sub?url=${encodeURIComponent(LINK)}#ali_1`)
    expect(screen.getByRole('link', { name: 'افزودن به Hiddify' }).getAttribute('href')).toBe(`hiddify://import/${LINK}#ali_1`)
    expect(screen.getByRole('link', { name: 'افزودن به Streisand' }).getAttribute('href')).toBe(`streisand://import/${LINK}#ali_1`)
  })

  it('says where each app runs by the platforms it is under, in the shop’s order', async () => {
    app.telegram({ platform: 'ios' })
    open()

    await screen.findByRole('link', { name: 'افزودن به Streisand' })
    expect(tiles()).toEqual(['افزودن به Streisand', 'افزودن به Happ', 'افزودن به Hiddify', 'افزودن به v2rayNG'])
    expect(screen.getByRole('link', { name: 'افزودن به Happ' }).textContent).toContain('اندروید، iOS، ویندوز و مک')
    expect(screen.getByRole('link', { name: 'افزودن به Streisand' }).textContent).toContain('iOS و مک')
    expect(screen.getByRole('link', { name: 'افزودن به v2rayNG' }).textContent).toContain('اندروید')
  })

  it('takes an app under another name, or with another address, for another app', () => {
    const platforms = tutorialRow({
      platforms: [
        { id: 1, name: '🤖 اندروید', emoji_id: null, kind: 'android', note: null, guides: [tutorialGuide(1, 'Happ', 'happ://add/{link}'), tutorialGuide(2, 'happ ', 'happ://add/{link}')] },
        { id: 2, name: '📺 تلویزیون شیائومی', emoji_id: null, kind: 'other', note: null, guides: [tutorialGuide(3, 'Happ', 'happ://import/{link}'), tutorialGuide(4, 'Happ TV', 'happ://add/{link}')] },
      ],
    }).platforms

    expect(quickApps(platforms, null, LINK, 'ali_1').map((each) => [each.name, each.runs])).toEqual([
      ['Happ', 'اندروید'],
      ['Happ', 'تلویزیون شیائومی'],
      ['Happ TV', 'تلویزیون شیائومی'],
    ])
  })

  it('makes no tile of an address that runs a script or starts any app, whatever the server let through', async () => {
    onWindows()
    open(
      tutorialRow({
        platforms: [
          {
            id: 1,
            name: '💻 ویندوز',
            emoji_id: null,
            kind: 'windows',
            note: null,
            guides: [
              tutorialGuide(1, 'Evil', 'javascript:alert(document.cookie)//{link}'),
              tutorialGuide(2, 'Data', 'DATA:text/html,{link}'),
              tutorialGuide(3, 'Intent', 'intent://add/{link}#Intent;package=com.example;end'),
              tutorialGuide(4, 'Happ', 'happ://add/{link}'),
            ],
          },
        ],
      }),
    )

    await screen.findByRole('link', { name: 'افزودن به Happ' })
    expect(tiles()).toEqual(['افزودن به Happ'])
    expect(document.querySelector('a[href^="javascript:" i], a[href^="data:" i], a[href^="intent:" i]')).toBeNull()
  })

  it('outside Telegram, gives the link to copy and the guide’s steps when the app did not open', async () => {
    onWindows()
    open()
    const tile = await screen.findByRole('link', { name: 'افزودن به Happ' })
    // happy-dom would follow the app's address itself, and leave the window at it for the tests after: not here.
    window.addEventListener('click', (event) => event.preventDefault(), { capture: true, once: true })

    vi.useFakeTimers()
    fireEvent.click(tile)
    act(() => vi.advanceTimersByTime(2000))

    const sheet = screen.getByRole('dialog', { name: 'افزودن به Happ' })
    expect(within(sheet).getByText(/Happ باز نشد/)).toBeTruthy()
    expect(within(sheet).getByText(LINK)).toBeTruthy()
    // Windows' own Happ guide: its steps, in Telegram's HTML.
    expect(within(sheet).getByText('Happ', { selector: 'strong' })).toBeTruthy()
  })

  it('inside Telegram, opens the bridge page for any app’s scheme, and an app’s web address as it is', async () => {
    const { app: client } = app.telegram({ platform: 'android' })
    open(
      tutorialRow({
        platforms: [
          {
            id: 1,
            name: '🤖 اندروید',
            emoji_id: null,
            kind: 'android',
            note: null,
            guides: [
              tutorialGuide(1, 'v2rayNG', 'v2rayng://install-sub?url={link_encoded}#{name}'),
              tutorialGuide(2, 'NekoBox', 'sn://subscription?url={link_encoded}&name={name}', { body: '۱. در NekoBox از منوی «گروه‌ها» لینک را اضافه کنید.' }),
              tutorialGuide(3, 'Web', 'https://app.example.com/import?url={link_encoded}'),
            ],
          },
        ],
      }),
    )

    fireEvent.click(await screen.findByRole('link', { name: 'افزودن به v2rayNG' }))
    /** What the bridge page was opened with, the n-th time. */
    const bridged = (call: number) => {
      const bridge = new URL(vi.mocked(client.openLink).mock.calls[call]![0])
      expect(bridge.pathname).toBe('/app/open.html')
      return Object.fromEntries(new URLSearchParams(bridge.hash.slice(1)))
    }
    // The shop's store key goes with it: the page opens only the schemes of the shop's own guides.
    expect(bridged(0)).toEqual({ to: `v2rayng://install-sub?url=${encodeURIComponent(LINK)}#ali_1`, name: 'v2rayNG', store: '0123456789abcdef01234567' })

    // A shop's own app, of a scheme of its own, by the bridge too.
    fireEvent.click(screen.getByRole('link', { name: 'افزودن به NekoBox' }))
    expect(bridged(1)).toEqual({ to: `sn://subscription?url=${encodeURIComponent(LINK)}&name=ali_1`, name: 'NekoBox', store: '0123456789abcdef01234567' })

    // An app's web address opens in Telegram's browser, as it is.
    fireEvent.click(screen.getByRole('link', { name: 'افزودن به Web' }))
    expect(client.openLink).toHaveBeenLastCalledWith(`https://app.example.com/import?url=${encodeURIComponent(LINK)}`)

    expect(client.openLink).toHaveBeenCalledTimes(3)
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('while the guides are read, points to the link above and to «آموزش» — and offers the apps once they come', async () => {
    onWindows()
    const read = server().hold('GET', `${API}/tutorial`)
    render(app.screen(<QuickConnect link={LINK} title="ali_1" />))

    expect(screen.getByText('لینک اشتراک بالا را کپی کنید و در برنامه اتصال اضافه کنید.')).toBeTruthy()
    expect(screen.getByRole('link', { name: /آموزش اتصال/ }).getAttribute('href')).toBe('/tutorial')
    expect(screen.queryByRole('link', { name: /^افزودن به / })).toBeNull()

    await vi.waitFor(() => expect(read.waiting).toBe(1))
    read.answer(json(tutorialRow()))
    await screen.findByRole('link', { name: 'افزودن به Happ' })
    expect(screen.queryByRole('link', { name: /آموزش اتصال/ })).toBeNull()
  })

  it('when the read failed, or no guide takes an address — or the server answers the text alone —, points to the link above and to «آموزش»', async () => {
    onWindows()
    /** The fallback is what the section shows: its note and the way to «آموزش» — no copy of the link, no tile, no word of a failure. */
    const fallback = () => {
      expect(screen.getByText('لینک اشتراک بالا را کپی کنید و در برنامه اتصال اضافه کنید.')).toBeTruthy()
      expect(screen.queryByRole('button', { name: /لینک اشتراک/ })).toBeNull()
      expect(screen.getByRole('link', { name: /آموزش اتصال/ }).getAttribute('href')).toBe('/tutorial')
      expect(screen.queryByRole('link', { name: /^افزودن به / })).toBeNull()
      expect(screen.queryByRole('alert')).toBeNull()
    }

    server().on('GET', `${API}/tutorial`, refusal(500, 'خطای سرور'))
    const failed = render(app.screen(<QuickConnect link={LINK} title="ali_1" />))
    await vi.waitFor(() => expect(queryClient.getQueryState(keys.tutorial)?.status).toBe('error'))
    fallback()
    failed.unmount()

    const none = open(tutorialRow({ platforms: [{ id: 3, name: '💻 ویندوز', emoji_id: null, kind: 'windows', note: null, guides: [tutorialGuide(7, 'v2rayN', null)] }] }))
    await vi.waitFor(() => expect(queryClient.getQueryState(keys.tutorial)?.status).toBe('success'))
    fallback()
    none.unmount()

    // A server before 0.11.1: its text, and no platforms at all.
    server().on('GET', `${API}/tutorial`, json({ text: 'متن آموزش' }))
    render(app.screen(<QuickConnect link={LINK} title="ali_1" />))
    await vi.waitFor(() => expect(queryClient.getQueryState(keys.tutorial)?.status).toBe('success'))
    fallback()
  })
})
