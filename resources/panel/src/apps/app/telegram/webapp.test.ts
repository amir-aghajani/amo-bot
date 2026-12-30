import { afterEach, describe, expect, it, vi } from 'vitest'
import { openPayment, type TelegramWebApp } from '@/apps/app/telegram/webapp'

/** Telegram's object of a client that has Bot API `version`, launched by a customer. */
function client(version: number, openInvoice?: TelegramWebApp['openInvoice']) {
  const app = { initData: 'signed', isVersionAtLeast: (asked: string) => Number(asked) <= version, openInvoice, openLink: vi.fn(), openTelegramLink: vi.fn() }
  window.Telegram = { WebApp: app as unknown as TelegramWebApp }
  return app
}

afterEach(() => {
  vi.restoreAllMocks()
  delete window.Telegram
})

describe('openPayment', () => {
  it('opens a Telegram invoice in its sheet and asks once it closes, whatever it says', () => {
    const closed = vi.fn()
    const openInvoice = vi.fn((_url: string, callback?: (status: string) => void) => callback?.('cancelled'))
    const app = client(6.1, openInvoice)

    for (const url of ['https://t.me/$AbC_1-x', 'https://t.me/invoice/AbC']) openPayment(url, closed)

    expect(openInvoice.mock.calls.map(([url]) => url)).toEqual(['https://t.me/$AbC_1-x', 'https://t.me/invoice/AbC'])
    expect(closed).toHaveBeenCalledTimes(2)
    expect(app.openTelegramLink).not.toHaveBeenCalled()
  })

  it('opens it as a Telegram link on an older client', () => {
    const app = client(6, vi.fn())
    openPayment('https://t.me/$AbC', vi.fn())
    expect(app.openTelegramLink).toHaveBeenCalledWith('https://t.me/$AbC')
  })

  it("opens it as a Telegram link in a panel's preview, whose frame has no sheet to pay in", () => {
    const openInvoice = vi.fn()
    const app = client(8, openInvoice)
    app.initData = ''
    window.Telegram = { ...window.Telegram, WebView: { initParams: { tgWebAppPreview: 'preview-token' } } }
    openPayment('https://t.me/$AbC', vi.fn())
    expect(app.openTelegramLink).toHaveBeenCalledWith('https://t.me/$AbC')
    expect(openInvoice).not.toHaveBeenCalled()
  })

  it('opens it in a new tab in a browser, where Telegram handed nothing', () => {
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const openInvoice = vi.fn()
    const app = client(8, openInvoice)
    app.initData = ''
    openPayment('https://t.me/$AbC', vi.fn())
    expect(open).toHaveBeenCalledWith('https://t.me/$AbC', '_blank', 'noopener,noreferrer')
    expect(openInvoice).not.toHaveBeenCalled()
  })

  it('opens every other page as a link', () => {
    const openInvoice = vi.fn()
    const app = client(8, openInvoice)
    openPayment('https://pay.example/1', vi.fn())
    openPayment('https://t.me/CryptoBot?start=IV1', vi.fn())
    expect(app.openLink).toHaveBeenCalledWith('https://pay.example/1')
    expect(app.openTelegramLink).toHaveBeenCalledWith('https://t.me/CryptoBot?start=IV1')
    expect(openInvoice).not.toHaveBeenCalled()
  })

  it('leaves a sheet open already as it is', () => {
    client(8, () => {
      throw new Error('WebAppInvoiceOpened')
    })
    expect(() => openPayment('https://t.me/$AbC', vi.fn())).not.toThrow()
  })
})
