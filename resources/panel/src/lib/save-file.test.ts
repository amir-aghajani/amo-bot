import { afterEach, describe, expect, it, vi } from 'vitest'
import { canShareFile, saveFile, shareFile, textFile } from '@/lib/save-file'

/*
 * A file the panel fetched, handed to the browser to save (lib/save-file): a link to its bytes pressed once, by the name
 * given — the bytes kept a minute after, while the browser's download may still be reading them. And one handed to the
 * device's share sheet, where a page can save no download.
 */

describe('saving a file', () => {
  it('presses a link to its bytes by its name, and lets the bytes go a minute later — not at once', () => {
    vi.useFakeTimers()
    const bytes = new Blob(['gzip bytes'], { type: 'application/gzip' })
    const create = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:backup')
    const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
    const pressed: { href: string; download: string }[] = []
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      pressed.push({ href: this.getAttribute('href') ?? '', download: this.download })
    })

    saveFile(bytes, 'amobot-installation-20261112.json.gz')

    expect(create).toHaveBeenCalledWith(bytes)
    expect(pressed).toEqual([{ href: 'blob:backup', download: 'amobot-installation-20261112.json.gz' }])
    expect(document.querySelector('a[download]')).toBeNull()

    vi.advanceTimersByTime(59_999)
    expect(revoke).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(revoke).toHaveBeenCalledWith('blob:backup')
  })
})

describe('sharing a file', () => {
  afterEach(() => vi.unstubAllGlobals())

  const file = textFile('[Interface]\n', 'amir_1.conf')

  it('is offered only where the device has a sheet that takes it', async () => {
    expect([file.name, await file.text()]).toEqual(['amir_1.conf', '[Interface]\n'])
    vi.stubGlobal('navigator', {})
    expect(canShareFile(file)).toBe(false)
    vi.stubGlobal('navigator', { share: vi.fn(), canShare: () => false })
    expect(canShareFile(file)).toBe(false)
    vi.stubGlobal('navigator', { share: vi.fn(), canShare: ({ files }: ShareData) => files?.[0] === file })
    expect(canShareFile(file)).toBe(true)
  })

  it('says a refusal, and takes a sheet closed, or one still open from the tap before, for none', async () => {
    const share = vi.fn<(data: ShareData) => Promise<void>>()
    vi.stubGlobal('navigator', { share })
    share.mockResolvedValueOnce()
    expect(await shareFile(file)).toBe(true)
    expect(share).toHaveBeenCalledWith({ files: [file] })
    for (const [name, taken] of [
      ['AbortError', true],
      ['InvalidStateError', true],
      ['NotAllowedError', false],
      ['DataError', false],
    ] as const) {
      share.mockRejectedValueOnce(new DOMException('', name))
      expect(await shareFile(file), name).toBe(taken)
    }
    share.mockRejectedValueOnce(new TypeError('no such file'))
    expect(await shareFile(file), 'TypeError').toBe(false)
  })
})
