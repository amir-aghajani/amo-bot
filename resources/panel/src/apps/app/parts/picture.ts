import { useCallback, useEffect, useRef, useState, type ChangeEvent } from 'react'
import { isolate } from '@/lib/direction'
import { formatBytes } from '@/lib/format'
import { CUSTOMER_PICTURES } from '@/lib/limits'

/*
 * A picture the customer sends the shop from the phone — a card transfer's receipt, a ticket's message: a JPEG, PNG or
 * WebP of 10 MB at most, as the shop takes both. A large photo is drawn again smaller first — a host's PHP may take a
 * couple of megabytes at most —, which also leaves behind what the camera wrote into it (its place). One past the limits
 * is refused as it is picked, in the shop's words.
 */

/** What the picker offers — these three, not image/*: an iPhone then hands over its HEIC photo as a JPEG. */
export const PICTURE_TYPES = 'image/jpeg,image/png,image/webp'

/** A photo past this size is sent smaller. */
const LARGE_BYTES = 1_500_000
/** The longest side a large photo is sent at (the shop keeps 2560 at most). */
const LONGEST_SIDE = 2048

const TOO_LARGE = `حجم تصویر حداکثر ${formatBytes(CUSTOMER_PICTURES.MAX_BYTES)} می‌تواند باشد.`
const WRONG_KIND = `تصویر باید ${isolate('JPG')}، ${isolate('PNG')} یا ${isolate('WebP')} باشد.`

/** The picture as it is sent: a large photo drawn again as a smaller JPEG; any other, or one the browser cannot draw, as it is. */
async function shrunk(file: File): Promise<Blob> {
  if (file.size <= LARGE_BYTES) return file
  try {
    // createImageBitmap turns the picture the way the camera held it.
    const bitmap = await createImageBitmap(file)
    const scale = Math.min(1, LONGEST_SIDE / Math.max(bitmap.width, bitmap.height))
    const canvas = document.createElement('canvas')
    canvas.width = Math.round(bitmap.width * scale)
    canvas.height = Math.round(bitmap.height * scale)
    const context = canvas.getContext('2d')
    // No canvas to draw on (a phone short of memory): never an empty picture in its place.
    if (context === null) return file
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height)
    bitmap.close()
    const drawn = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85))

    return drawn !== null && drawn.size < file.size ? new File([drawn], 'picture.jpg', { type: 'image/jpeg' }) : file
  } catch {
    return file
  }
}

/** The picture picked, and the address an <img> shows it at (let go once another is picked, or it is dropped). */
export interface Picked {
  file: Blob
  preview: string
}

/** The file an <input type="file"> was given — the input emptied, so the same picture can be picked again after a refusal. */
export function fileOf(event: ChangeEvent<HTMLInputElement>): File | undefined {
  const file = event.target.files?.[0]
  event.target.value = ''

  return file
}

/** Said in a picked picture's place while it is made ready (`reading`). */
export const PICTURE_READING = 'در حال آماده کردن تصویر…'

/**
 * The picture being attached: `pick` checks and readies one (or says why not), `clear` drops it. `reading` while one is
 * made ready: the form says so, and sends nothing until it is — or what the customer picked would be left out, and sit
 * on what they send next.
 */
export function usePicture() {
  const [picked, setPicked] = useState<Picked | null>(null)
  const [reading, setReading] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)
  /**
   * The latest pick's turn: a large picture takes a moment to draw again, and one overtaken meanwhile — another picked,
   * it dropped, the screen left — is not shown.
   */
  const turn = useRef(0)
  useEffect(
    () => () => {
      turn.current += 1
    },
    [],
  )
  useEffect(() => {
    if (picked === null) return
    const { preview } = picked

    return () => URL.revokeObjectURL(preview)
  }, [picked])

  const pick = useCallback(async (file: File) => {
    turn.current += 1
    const mine = turn.current
    // The one before goes at once: what is shown is never another than what is being readied.
    setPicked(null)
    if (file.type !== '' && !PICTURE_TYPES.split(',').includes(file.type)) {
      setReading(false)
      setProblem(WRONG_KIND)
      return
    }
    setProblem(null)
    setReading(true)
    const ready = await shrunk(file)
    // Overtaken: no address for a picture nothing shows (it would never be let go).
    if (mine !== turn.current) return
    setReading(false)
    if (ready.size > CUSTOMER_PICTURES.MAX_BYTES) setProblem(TOO_LARGE)
    else setPicked({ file: ready, preview: URL.createObjectURL(ready) })
  }, [])

  const clear = useCallback(() => {
    turn.current += 1
    setPicked(null)
    setReading(false)
    setProblem(null)
  }, [])

  return { picked, reading, problem, pick, clear }
}
