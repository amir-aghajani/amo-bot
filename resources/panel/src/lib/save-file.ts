/**
 * How long the bytes stay with their link after the press: a large file may still be read from them by the browser's
 * download (Safari and Firefox read the link's bytes after the click, not during it).
 */
const KEEP_MS = 60_000

/** A text as a file of its own — bytes to a browser, so it keeps the name's extension and adds none. */
export const textFile = (text: string, name: string): File => new File([text], name, { type: 'application/octet-stream' })

/**
 * Whether the device's share sheet takes the file («ذخیره در فایل‌ها», another app): for a page inside an app that saves
 * no download, as Telegram's on a phone. Not every one has a sheet, nor takes every kind of file.
 */
export function canShareFile(file: File): boolean {
  const device = navigator as Partial<Pick<Navigator, 'share' | 'canShare'>>
  try {
    return device.share !== undefined && navigator.canShare({ files: [file] })
  } catch {
    return false
  }
}

/**
 * The file handed to the device's share sheet; false when the device refused it. A sheet the customer closed
 * (`AbortError`) is no refusal, nor is one still open from the tap before (`InvalidStateError`).
 */
export async function shareFile(file: File): Promise<boolean> {
  try {
    await navigator.share({ files: [file] })
    return true
  } catch (error) {
    return error instanceof DOMException && (error.name === 'AbortError' || error.name === 'InvalidStateError')
  }
}

/**
 * Hands bytes the panel fetched with its session (a backup) to the browser to save as `name`: a link to them, pressed
 * once, then let go a minute later.
 */
export function saveFile(bytes: Blob, name: string): void {
  const address = URL.createObjectURL(bytes)
  const link = document.createElement('a')
  link.href = address
  link.download = name
  link.hidden = true
  document.body.append(link)
  link.click()
  link.remove()
  setTimeout(() => URL.revokeObjectURL(address), KEEP_MS)
}
