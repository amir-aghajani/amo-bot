import { ArrowUpRight, FileText, Image, Images, Info, Video, type LucideIcon } from 'lucide-react'
import { TelegramText } from '@/components/bot-texts/telegram-html'
import { sentAsFile } from '@/components/tutorials/media-hints'
import { LINK_LABEL, PremiumName } from '@/components/tutorials/parts'
import type { TutorialLink, TutorialMedia } from '@/lib/api-types'
import { visibleLength } from '@/lib/bot-texts/wording-problem'
import { formatNumber } from '@/lib/format'

interface GuidePreviewProps {
  title: string
  emojiId: string | null
  body: string
  links: TutorialLink[]
  /** The guide's saved media (none for a guide not saved yet). */
  media: TutorialMedia[]
}

/** The most characters a message shows (Telegram's, as TutorialSender sends the guide's text). */
const MESSAGE_LIMIT = 4096

/**
 * The media the bot sends before the guide's text, as TutorialSender sends them: two or more pictures and videos as one
 * album — a lone one by itself —, then GIFs and files one by one, a picture too large or too long for Telegram's photos
 * among the files.
 */
function sentBefore(media: TutorialMedia[]): { icon: LucideIcon; text: string }[] {
  const shown = media.filter((item) => item.kind !== 'link' && (item.has_file || item.in_telegram))
  const together = shown.filter((item) => (item.kind === 'photo' && !sentAsFile(item)) || item.kind === 'video')
  const one = shown.length - together.length
  const [lone] = together
  return [
    ...(together.length >= 2 ? [{ icon: Images, text: `${formatNumber(together.length)} عکس و ویدیو در یک آلبوم` }] : []),
    ...(together.length === 1 && lone ? [lone.kind === 'video' ? { icon: Video, text: 'یک ویدیو' } : { icon: Image, text: 'یک عکس' }] : []),
    ...(one > 0 ? [{ icon: FileText, text: `${formatNumber(one)} GIF و فایل، هر کدام جدا` }] : []),
  ]
}

/** A title as the server writes it into the message (htmlspecialchars). */
const escaped = (text: string) => text.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')

/**
 * Whether the bot leaves the title out of the guide's message: the bold title with the steps under it would pass a
 * message's length, so the steps go alone (TutorialSender::text(); the title is on the button that opened them).
 */
function titleDropped(title: string, body: string): boolean {
  return body !== '' && visibleLength(`<b>${escaped(title)}</b>\n\n${body}`) > MESSAGE_LIMIT
}

/**
 * A guide as the customer gets it from the bot, in Telegram's dark theme: its pictures and videos first (an album or a
 * lone one, a line here), then one message — the title in bold (left out when it would take the steps past a message's
 * length, said under it), the steps — with a URL button for each install link and each link media item, and the way back.
 */
export function GuidePreview({ title, emojiId, body, links, media }: GuidePreviewProps) {
  const before = sentBefore(media)
  const buttons = [...links.map((link) => link.label.trim()).filter((label) => label !== ''), ...media.filter((item) => item.kind === 'link').map((item) => item.label ?? LINK_LABEL)]
  const steps = body.trim()
  const dropped = titleDropped(title.trim(), steps)

  return (
    <div className="grid gap-2">
      <div role="figure" aria-label="پیش‌نمایش در ربات" className="tg-preview overflow-hidden rounded-xl border border-white/10 text-footnote">
        <div className="tg-chat flex min-h-72 flex-col justify-end gap-1.5 px-3 pt-4 pb-3" dir="ltr">
          {before.map(({ icon: Icon, text }) => (
            <div key={text} className="me-auto flex max-w-[88%] items-center gap-2 rounded-xl rounded-bl-sm px-3 py-2" style={{ background: 'var(--tg-in)', color: 'var(--tg-muted)' }} dir="rtl">
              <Icon className="size-4 shrink-0" aria-hidden />
              {text}
            </div>
          ))}
          <div className="me-auto grid w-full max-w-[88%] min-w-40 grid-cols-[minmax(0,1fr)] gap-1">
            <div className="grid grid-cols-[minmax(0,1fr)] overflow-hidden rounded-xl rounded-bl-sm" style={{ background: 'var(--tg-in)' }}>
              <div className="px-3 pt-1.5 pb-1 leading-relaxed wrap-anywhere whitespace-pre-wrap" dir="rtl">
                {!dropped && (
                  <strong className="block">{title.trim() === '' ? <span style={{ color: 'var(--tg-muted)' }}>نام آموزش</span> : <PremiumName name={title.trim()} emojiId={emojiId} />}</strong>
                )}
                {steps !== '' && (
                  <div className={dropped ? undefined : 'mt-2'}>
                    <TelegramText html={steps} />
                  </div>
                )}
                <span className="mt-0.5 block text-left text-caption" style={{ color: 'var(--tg-muted)' }} dir="ltr">
                  12:00
                </span>
              </div>
            </div>
            {buttons.map((label, index) => (
              <span
                key={index}
                className="relative flex h-8 min-w-0 items-center justify-center overflow-hidden rounded-md px-6 text-caption font-medium"
                style={{ background: 'var(--tg-inline)' }}
                dir="rtl"
              >
                <span className="truncate">{label}</span>
                <ArrowUpRight className="absolute end-1.5 top-1.5 size-3" aria-hidden />
              </span>
            ))}
            <span className="flex h-8 items-center justify-center rounded-md text-caption font-medium" style={{ background: 'var(--tg-inline)' }} dir="rtl">
              ⬅️ بازگشت
            </span>
          </div>
        </div>
      </div>
      {dropped && (
        <p className="flex items-start gap-1.5 text-caption leading-relaxed text-muted-foreground">
          <Info className="mt-0.5 size-3.5 shrink-0" aria-hidden />
          نام آموزش با مراحل از {formatNumber(MESSAGE_LIMIT)} کاراکتر پیام تلگرام بیشتر می‌شود؛ ربات فقط مراحل را می‌فرستد و نام روی دکمه همین آموزش دیده می‌شود.
        </p>
      )}
    </div>
  )
}
