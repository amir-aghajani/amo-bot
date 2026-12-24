import { Download } from 'lucide-react'
import { onPhone } from '@/apps/app/telegram/webapp'
import { cn } from '@/lib/utils'

interface KeepPictureProps {
  /** The picture over it: an object URL of the page's own. */
  url: string
  /** The name a computer saves it under. */
  file: string
  /** It is a QR card: another device may scan it off the screen. */
  scan?: boolean
  small?: boolean
  className?: string
}

/**
 * Under a picture the shop drew for the customer (a QR card, an invoice), how it is kept: a long press on a phone —
 * Telegram's own download takes an https address only —, a download on a computer.
 */
export function KeepPicture({ url, file, scan = false, small = false, className }: KeepPictureProps) {
  const phone = onPhone()
  const words = phone ? `برای ذخیره، انگشت را روی تصویر نگه دارید${scan ? '؛ یا آن را با دستگاه دیگری اسکن کنید' : ''}.` : scan ? 'آن را با دستگاه دیگری اسکن کنید.' : null

  return (
    <>
      {words !== null && <p className={cn('text-hint text-center', small ? 'text-caption' : 'text-footnote')}>{words}</p>}
      {!phone && (
        <a
          href={url}
          download={file}
          className={cn('press rounded-control bg-accent text-on-accent flex h-12 w-full items-center justify-center gap-2 px-5 text-body leading-none font-semibold', className)}
        >
          <Download aria-hidden className="size-5 shrink-0" />
          دانلود تصویر
        </a>
      )}
    </>
  )
}
