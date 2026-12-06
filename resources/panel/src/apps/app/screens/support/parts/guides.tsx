import { useState } from 'react'
import { ChevronDown, ExternalLink, Star, Zap } from 'lucide-react'
import { useNavigate } from 'react-router'
import { importable, splitEmoji } from '@/apps/app/parts/tutorial'
import { GuideMedia } from '@/apps/app/screens/support/parts/guide-media'
import { TelegramHtml } from '@/apps/app/screens/support/parts/telegram-html'
import { selection } from '@/apps/app/telegram/haptics'
import { openLink } from '@/apps/app/telegram/webapp'
import { Button } from '@/apps/app/ui/button'
import { Badge } from '@/apps/app/ui/visuals'
import type { StoreTutorialGuide } from '@/lib/api-types'
import { cn } from '@/lib/utils'

/*
 * A guide of the shop's «آموزش» (usually one VPN app) as a card: its mark and name, ⭐ «پیشنهادی» for the one the shop
 * suggests; tapped, its steps (the shop's Telegram HTML, rendered safely), its pictures, videos, files and links
 * (parts/guide-media), where it is installed from, and — for an app a service's link can be handed to — the way to
 * «اتصال سریع» on the service's page in «سرویس‌های من». What it holds is drawn only while it is open: its videos read
 * nothing before.
 */

/**
 * An app's mark in a 40px square, drawn as ui/visuals IconTile draws a soft one: the emoji its name starts with, else the
 * first two letters of its name.
 */
function Monogram({ name }: { name: string }) {
  const { emoji, words } = splitEmoji(name)

  return (
    <span
      aria-hidden
      className={cn(
        'text-accent-text inline-flex size-10 shrink-0 items-center justify-center rounded-xl bg-[color-mix(in_srgb,var(--app-accent-text)_14%,transparent)] leading-none',
        emoji === '' ? 'text-footnote font-bold' : 'text-heading',
      )}
    >
      {emoji === '' ? <span dir="auto">{Array.from(words).slice(0, 2).join('')}</span> : emoji}
    </span>
  )
}

/** One guide: its name and whether the shop suggests it; tapped, all it holds. */
export function GuideCard({ guide }: { guide: StoreTutorialGuide }) {
  const [open, setOpen] = useState(false)
  const navigate = useNavigate()
  const { emoji, words } = splitEmoji(guide.title)
  const body = guide.body?.trim() ?? ''
  const quick = guide.import_url !== null && importable(guide.import_url)

  return (
    <div className="card overflow-hidden">
      <button
        type="button"
        aria-expanded={open}
        onClick={() => {
          selection()
          setOpen(!open)
        }}
        className="flex min-h-16 w-full items-center gap-3 px-4 py-3 text-start active:bg-fill"
      >
        <Monogram name={guide.title} />
        {/* Its name beside its mark (the row's start), the badge and the chevron at the row's end. */}
        <span dir="auto" className="min-w-0 truncate text-body font-semibold">
          {emoji === '' ? guide.title : words}
        </span>
        <span className="ms-auto flex shrink-0 items-center gap-2">
          {guide.featured && (
            <Badge tone="warning">
              <Star aria-hidden className="fill-current" />
              پیشنهادی
            </Badge>
          )}
          <ChevronDown aria-hidden className={cn('text-hint size-4.5 transition-transform', open && 'rotate-180')} />
        </span>
      </button>
      {open && (
        <div className="animate-rise flex flex-col gap-4 px-4 pb-4">
          {/* Long reading: 24px lines. */}
          {body !== '' && <TelegramHtml html={body} className="text-footnote leading-6" />}
          {guide.media.length > 0 && <GuideMedia media={guide.media} title={guide.title} />}
          {(guide.links.length > 0 || quick) && (
            <div className="flex flex-wrap gap-2">
              {/* Two install links may share an address (two labels for one page): each keyed by its place too. */}
              {guide.links.map((place, index) => (
                // A long label is cut on its line: the button never runs past the card on a narrow phone.
                <Button key={`${index}:${place.url}`} variant="secondary" size="sm" icon={<ExternalLink />} onClick={() => openLink(place.url)} className="max-w-full">
                  <span dir="auto" className="min-w-0 truncate leading-5">
                    {place.label}
                  </span>
                </Button>
              ))}
              {quick && (
                <Button variant="secondary" size="sm" icon={<Zap />} onClick={() => navigate('/services')}>
                  اتصال سریع
                </Button>
              )}
            </div>
          )}
        </div>
      )}
    </div>
  )
}
