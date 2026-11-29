import { useId, useMemo, useState, type ComponentType } from 'react'
import { BookOpen, Laptop, Layers, MessageCircleQuestion, Monitor, Smartphone, SquareTerminal, TabletSmartphone, Tv, Wifi } from 'lucide-react'
import { deviceFirst, deviceKind, importable, useTutorial } from '@/apps/app/parts/tutorial'
import { GuideCard } from '@/apps/app/screens/support/parts/guides'
import { TelegramHtml } from '@/apps/app/screens/support/parts/telegram-html'
import { backTo } from '@/apps/app/screens/support/parts/words'
import { selection } from '@/apps/app/telegram/haptics'
import { Screen } from '@/apps/app/ui/screen'
import { Row, Section } from '@/apps/app/ui/section'
import { Empty, ErrorView, Skeleton } from '@/apps/app/ui/states'
import { IconTile } from '@/apps/app/ui/visuals'
import type { StoreTutorialPlatform, TutorialPlatformKind } from '@/lib/api-types'
import { cn } from '@/lib/utils'

/*
 * «آموزش»: the shop's own tutorial (`GET /tutorial`) — the very text the bot shows under its «آموزش» button (Telegram's
 * HTML, rendered safely by parts/telegram-html) —, then its devices as tabs, the customer's own first and chosen, and the
 * chosen one's note and guides (parts/guides): each app's steps, pictures, videos, files and links, where it is installed
 * from and the way to «اتصال سریع». A shop with no device shows its text alone, as the bot does. Last, the way to the
 * services' links and to support for what none of it answers.
 */

/** Each kind of device's icon, beside its note. */
const KIND_ICONS: Record<TutorialPlatformKind, ComponentType<{ className?: string }>> = {
  android: Smartphone,
  ios: TabletSmartphone,
  windows: Monitor,
  macos: Laptop,
  linux: SquareTerminal,
  tv: Tv,
  other: Layers,
}

interface TabsProps {
  platforms: StoreTutorialPlatform[]
  chosen: number
  onChoose: (id: number) => void
  /** The id the tab panel is drawn under: each tab's own is it and its platform's. */
  ids: string
}

/**
 * The devices side by side, as ui/fields Segmented draws its choices — the cells sharing the width, and the row scrolling
 * sideways once their names need more (a shop may have many) —; tabs to a screen reader, the chosen one selected.
 */
function PlatformTabs({ platforms, chosen, onChoose, ids }: TabsProps) {
  return (
    <div role="tablist" aria-label="دستگاه" className="-mx-4 [scrollbar-width:none] overflow-x-auto px-4 [&::-webkit-scrollbar]:hidden">
      <div className="flex h-11 w-max min-w-full rounded-xl bg-fill p-1">
        {platforms.map((platform) => (
          <button
            key={platform.id}
            id={`${ids}-${platform.id}`}
            type="button"
            role="tab"
            aria-selected={platform.id === chosen}
            aria-controls={ids}
            onClick={() => {
              if (platform.id !== chosen) selection()
              onChoose(platform.id)
            }}
            className={cn(
              'tap-target relative h-9 flex-1 shrink-0 rounded-[9px] px-3 text-footnote leading-none font-semibold whitespace-nowrap transition-[background-color,color,box-shadow]',
              platform.id === chosen ? 'bg-section text-text shadow-[0_1px_3px_rgb(0_0_0/0.12)]' : 'text-hint',
            )}
          >
            {platform.name}
          </button>
        ))}
      </div>
    </div>
  )
}

/** A device's note above its guides, its kind's icon beside it. */
function PlatformNote({ platform }: { platform: StoreTutorialPlatform }) {
  const note = platform.note?.trim() ?? ''
  if (note === '') return null

  return (
    <div className="card flex items-start gap-3 p-4">
      <IconTile icon={KIND_ICONS[platform.kind]} look="soft" />
      <TelegramHtml html={note} className="min-w-0 flex-1 text-footnote leading-6" />
    </div>
  )
}

/** The screen's first load: blocks shaped like the text, the tabs and the guides. */
function Loading() {
  return (
    <div className="flex flex-col gap-5" role="status" aria-label="در حال بارگذاری">
      <Skeleton className="h-36" />
      <Skeleton className="h-11 rounded-xl" />
      <div className="flex flex-col gap-3">
        {[0, 1, 2].map((index) => (
          <Skeleton key={index} className="h-16" />
        ))}
      </div>
    </div>
  )
}

export default function TutorialScreen() {
  const tutorial = useTutorial()
  const [chosen, setChosen] = useState<number | null>(null)
  const ids = useId()
  const text = tutorial.data?.text.trim() ?? ''
  const platforms = useMemo(() => deviceFirst(tutorial.data?.platforms ?? [], deviceKind()), [tutorial.data])
  // The one chosen while it is there; else the first (the customer's own device's).
  const platform = platforms.find((each) => each.id === chosen) ?? platforms[0]

  return (
    <Screen back={backTo('/')} title="آموزش">
      {tutorial.isPending ? (
        <Loading />
      ) : tutorial.isError ? (
        <ErrorView error={tutorial.error} retry={() => void tutorial.refetch()} />
      ) : (
        <>
          {text !== '' && (
            <Section title="راهنمای فروشگاه">
              {/* Long reading: 28px lines. */}
              <TelegramHtml html={text} className="p-4 text-body leading-7" />
            </Section>
          )}

          {platform === undefined ? (
            text === '' && <Empty icon={BookOpen} title="هنوز آموزشی اینجا نیست" text="برای راهنمایی اتصال به پشتیبانی پیام دهید." />
          ) : (
            <Section
              title={platforms.length > 1 ? 'دستگاه خود را انتخاب کنید' : platform.name}
              footer={
                platform.guides.some((guide) => guide.import_url !== null && importable(guide.import_url))
                  ? 'لینک اشتراک هر سرویس در صفحه همان سرویس است؛ «اتصال سریع» آن را مستقیم به برنامه می‌دهد.'
                  : 'لینک اشتراک هر سرویس در صفحه همان سرویس در «سرویس‌های من» است.'
              }
              bare
            >
              <div className="flex flex-col gap-3">
                {platforms.length > 1 && <PlatformTabs platforms={platforms} chosen={platform.id} onChoose={setChosen} ids={ids} />}
                <div id={ids} role={platforms.length > 1 ? 'tabpanel' : undefined} aria-labelledby={platforms.length > 1 ? `${ids}-${platform.id}` : undefined} className="flex flex-col gap-3">
                  <PlatformNote platform={platform} />
                  {platform.guides.map((guide) => (
                    <GuideCard key={guide.id} guide={guide} />
                  ))}
                </div>
              </div>
            </Section>
          )}
        </>
      )}

      <Section>
        <Row icon={Wifi} title="سرویس‌های من" subtitle="لینک اشتراک و اتصال سریع" to="/services" />
        <Row icon={MessageCircleQuestion} tint="#ff9500" title="جواب سوالتان را پیدا نکردید؟" subtitle="به پشتیبانی پیام دهید" to="/support/new" />
      </Section>
    </Screen>
  )
}
