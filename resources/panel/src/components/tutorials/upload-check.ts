import type { TutorialMediaKind, TutorialsResponse } from '@/lib/api-types'
import { formatBytes } from '@/lib/format'

/*
 * What a file picked for a guide's media would be refused for, said before a byte goes: its size against its kind's most,
 * against what PHP takes on this host (with room for the form around it), and against what is left of an agent's shop's
 * quota. The kind is guessed from the file's type (or its name's end) as the server tells it from the bytes; the server
 * stays the judge — of the type above all, which nothing here refuses.
 */

type FileKind = Exclude<TutorialMediaKind, 'link'>

/** The kind the server will most likely file a picked file under. */
function kindOf(file: File): FileKind {
  const type = file.type.toLowerCase()
  const extension = file.name.toLowerCase().split('.').pop() ?? ''
  if (['image/jpeg', 'image/png', 'image/webp'].includes(type) || ['jpg', 'jpeg', 'png', 'webp'].includes(extension)) return 'photo'
  if (type === 'image/gif' || extension === 'gif') return 'animation'
  if (type === 'video/mp4' || ['mp4', 'm4v'].includes(extension)) return 'video'
  return 'document'
}

/** What each kind is called in a sentence about its limit. */
const KIND_WORDS: Record<FileKind, string> = { photo: 'عکس', video: 'ویدیو', animation: 'GIF', document: 'فایل' }

/**
 * What an upload's form takes beside the file's own bytes — its boundaries, the field's headers, a caption —, all under
 * PHP's post_max_size: a file is held to the host's limit less this.
 */
const FORM_OVERHEAD = 64 * 1024

/** The most a file of a kind may hold. */
function kindLimit(kind: FileKind, limits: TutorialsResponse['limits']): number {
  return kind === 'photo' ? limits.photo_bytes : kind === 'document' ? limits.document_bytes : limits.video_bytes
}

/**
 * Why a file cannot go, in a sentence that names it; null when it may. `taken` is what the shop's files take with the
 * uploads already queued before it.
 */
export function uploadProblem(file: File, tree: Pick<TutorialsResponse, 'limits' | 'usage'>, taken: number): string | null {
  const name = `«${file.name}»`
  if (file.size === 0) return `${name} خالی است.`
  const kind = kindOf(file)
  const most = kindLimit(kind, tree.limits)
  if (file.size > most) return `حجم ${name} ${formatBytes(file.size)} است؛ ${KIND_WORDS[kind]} حداکثر ${formatBytes(most)} می‌تواند باشد.`
  const host = tree.limits.upload_bytes
  if (host > 0 && file.size > host) return `حجم ${name} ${formatBytes(file.size)} است؛ هاست فایل بزرگ‌تر از ${formatBytes(host)} را نمی‌پذیرد.`
  if (host > 0 && file.size > host - FORM_OVERHEAD) return `حجم ${name} ${formatBytes(file.size)} است و با بقیه فرم از سقف آپلود هاست (${formatBytes(host)}) می‌گذرد؛ فایل کمی کوچک‌تری آپلود کنید.`
  const { quota } = tree.usage
  if (quota !== null && taken + file.size > quota) {
    return `${name} (${formatBytes(file.size)}) در فضای فایل‌های آموزش جا نمی‌شود: از ${formatBytes(quota)} فقط ${formatBytes(Math.max(0, quota - taken))} مانده است.`
  }
  return null
}
