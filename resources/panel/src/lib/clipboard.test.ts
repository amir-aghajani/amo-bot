import { toast } from 'sonner'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { copied, copyText } from '@/lib/clipboard'

/*
 * Copying (lib/clipboard): by the clipboard API where there is one; without it (a shop on plain http) or refused, as a
 * selection in a hidden field — inside the dialog the focus is in, else on the page —, the field taken away after and
 * the focus put back.
 */

/** Where the hidden field was, and what it held, when the copy ran. */
let copies: { host: HTMLElement | null; value: string }[]
let copyWorks: boolean

/** The clipboard API as the browser has it: `undefined` for none (no secure context). */
function clipboardIs(clipboard: Partial<Clipboard> | undefined) {
  Object.defineProperty(navigator, 'clipboard', { value: clipboard, configurable: true })
}

beforeEach(() => {
  copies = []
  copyWorks = true
  vi.spyOn(toast, 'success')
  vi.spyOn(toast, 'error')
  Object.defineProperty(document, 'execCommand', {
    configurable: true,
    value: (command: string) => {
      const field = document.activeElement
      if (command === 'copy' && field instanceof HTMLTextAreaElement) copies.push({ host: field.parentElement, value: field.value })
      return copyWorks
    },
  })
})

afterEach(() => {
  Reflect.deleteProperty(navigator, 'clipboard')
  Reflect.deleteProperty(document, 'execCommand')
  document.body.replaceChildren()
})

describe('copyText', () => {
  it('copies by the clipboard API where there is one', async () => {
    const writeText = vi.fn(() => Promise.resolve())
    clipboardIs({ writeText })

    await copyText('vless://abc', 'کپی شد')

    expect(writeText).toHaveBeenCalledWith('vless://abc')
    expect(copies).toEqual([])
    expect(toast.success).toHaveBeenCalledWith('کپی شد')
  })

  it('copies as a selection on the page without the API, then takes the field away and puts the focus back', async () => {
    clipboardIs(undefined)
    const button = document.createElement('button')
    document.body.append(button)
    button.focus()

    await copyText('secret-token', 'کپی شد')

    expect(copies).toEqual([{ host: document.body, value: 'secret-token' }])
    expect(document.querySelector('textarea')).toBeNull()
    expect(document.activeElement).toBe(button)
    expect(toast.success).toHaveBeenCalledWith('کپی شد')
  })

  it('puts the field inside the dialog the focus is in: the rest of the page is inert under it', async () => {
    clipboardIs(undefined)
    const dialog = document.createElement('dialog')
    const button = document.createElement('button')
    dialog.append(button)
    document.body.append(dialog)
    dialog.showModal()
    button.focus()

    await copyText('secret-token', 'کپی شد')

    expect(copies.map((copy) => copy.host)).toEqual([dialog])
    expect(dialog.querySelector('textarea')).toBeNull()
    expect(document.activeElement).toBe(button)
  })

  it('copies as a selection when the API refuses', async () => {
    clipboardIs({ writeText: () => Promise.reject(new DOMException('Write permission denied.', 'NotAllowedError')) })

    await copyText('abc', 'کپی شد')

    expect(copies.map((copy) => copy.value)).toEqual(['abc'])
    expect(toast.success).toHaveBeenCalledWith('کپی شد')
  })

  it('asks to select it by hand when neither way copies', async () => {
    clipboardIs(undefined)
    copyWorks = false

    await copyText('abc', 'کپی شد')

    expect(toast.error).toHaveBeenCalledWith('کپی انجام نشد؛ آن را دستی انتخاب کنید.')
    expect(toast.success).not.toHaveBeenCalled()
    expect(document.querySelector('textarea')).toBeNull()
  })
})

describe('copied', () => {
  it('says whether it copied, either way, and says nothing itself (the mini app words it with the phone’s touch)', async () => {
    clipboardIs({ writeText: () => Promise.reject(new DOMException('Write permission denied.', 'NotAllowedError')) })
    expect(await copied('abc')).toBe(true)
    expect(copies.map((copy) => copy.value)).toEqual(['abc'])

    copyWorks = false
    expect(await copied('abc')).toBe(false)

    expect(toast.success).not.toHaveBeenCalled()
    expect(toast.error).not.toHaveBeenCalled()
    expect(document.querySelector('textarea')).toBeNull()
  })
})
