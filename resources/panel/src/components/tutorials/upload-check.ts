import { MEDIA_KINDS } from '@/components/tutorials/parts'
import type { TutorialMedia, TutorialMediaKind, TutorialsResponse } from '@/lib/api-types'
import { isolate } from '@/lib/direction'
import { formatBytes } from '@/lib/format'

/*
 * What a file picked for a guide's media would be refused for, said before a byte goes: a script's or a page's name, its
 * size against its kind's most, against what PHP takes on this host (with room for the form around it), and against what
 * is left of an agent's shop's quota — a file replacing another counting the old one's room as freed. The kind is guessed
 * from the file's type (or its name's end) as the server tells it from the bytes; the server stays the judge — of a page
 * behind another name above all, which only its bytes tell, and of the quota while the files' space could not be read.
 */

type FileKind = Exclude<TutorialMediaKind, 'link'>

/** A document's names that are a script or a page, refused whatever the bytes (Tutorials\Support\FileKinds::REFUSED_EXTENSIONS). */
const REFUSED_EXTENSIONS = new Set(
  'php phtml phar php3 php4 php5 php7 php8 phps pht phpt html htm xhtml xht shtml shtm xml xsl xslt hta svg svgz js mjs cgi pl py sh bat cmd asp aspx jsp jspx htaccess'.split(' '),
)

/** A name's end after its last dot, lower-case, as PHP's pathinfo() reads it: empty for none (`.htaccess` is all end). */
function extensionOf(name: string): string {
  const dot = name.lastIndexOf('.')
  return dot === -1 ? '' : name.slice(dot + 1).toLowerCase()
}

/** The kind the server will most likely file a picked file under. */
function kindOf(file: File): FileKind {
  const type = file.type.toLowerCase()
  const extension = extensionOf(file.name)
  if (['image/jpeg', 'image/png', 'image/webp'].includes(type) || ['jpg', 'jpeg', 'png', 'webp'].includes(extension)) return 'photo'
  if (type === 'image/gif' || extension === 'gif') return 'animation'
  if (type === 'video/mp4' || ['mp4', 'm4v'].includes(extension)) return 'video'
  return 'document'
}

/** Whether a document's name is a script's or a page's, as the server refuses it (FileKinds::refusedName()). */
function refusedName(name: string): boolean {
  const extension = extensionOf(name)
  return REFUSED_EXTENSIONS.has(extension) || /^ph(p\d*|t\w*|ar)$/.test(extension)
}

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
 * What a file item's own file takes on the host, freed once it is replaced: its size while the host has it — or while
 * that could not be checked, the file maybe there still —, else nothing (a file only Telegram holds, one gone).
 */
export function hostBytes(media: TutorialMedia): number {
  return media.has_file || media.check_failed ? (media.size ?? 0) : 0
}

/**
 * Why a file cannot go, in a sentence that names it; null when it may. `taken` is what the shop's files take with the
 * uploads already queued before it — null when their space could not be read, the quota then left to the server —, and
 * `freed` what the file it replaces takes on the host.
 */
export function uploadProblem(file: File, tree: Pick<TutorialsResponse, 'limits' | 'usage'>, taken: number | null, freed = 0): string | null {
  const name = `«${isolate(file.name)}»`
  if (file.size === 0) return `${name} خالی است.`
  const kind = kindOf(file)
  if (kind === 'document' && refusedName(file.name)) {
    return `${name} پذیرفته نمی‌شود: اسکریپت و صفحه وب (مثل php، html، svg یا js) را نمی‌شود گذاشت؛ عکس، ویدیو، GIF، برنامه، فایل فشرده یا PDF بفرستید.`
  }
  const most = kindLimit(kind, tree.limits)
  if (file.size > most) return `حجم ${name} ${formatBytes(file.size)} است؛ ${MEDIA_KINDS[kind].label} حداکثر ${formatBytes(most)} می‌تواند باشد.`
  const host = tree.limits.upload_bytes
  if (host > 0 && file.size > host) return `حجم ${name} ${formatBytes(file.size)} است؛ هاست فایل بزرگ‌تر از ${formatBytes(host)} را نمی‌پذیرد.`
  if (host > 0 && file.size > host - FORM_OVERHEAD) return `حجم ${name} ${formatBytes(file.size)} است و با بقیه فرم از سقف آپلود هاست (${formatBytes(host)}) می‌گذرد؛ فایل کمی کوچک‌تری آپلود کنید.`
  const { quota } = tree.usage
  if (quota === null || taken === null) return null
  const left = quota - taken + freed
  if (file.size > left) return `${name} (${formatBytes(file.size)}) در فضای فایل‌های آموزش جا نمی‌شود: از ${formatBytes(quota)} فقط ${formatBytes(Math.max(0, left))} مانده است.`
  return null
}
