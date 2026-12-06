import { BookOpen, ChevronLeft, Zap } from 'lucide-react'
import { appFolder, storeKey } from '@/apps/app/config'
import { deviceFirst, deviceKind, importAddress, splitEmoji, useTutorial, type DeviceKind } from '@/apps/app/parts/tutorial'
import { tap } from '@/apps/app/telegram/haptics'
import { openLink } from '@/apps/app/telegram/webapp'
import { Row, Section } from '@/apps/app/ui/section'
import { IconTile } from '@/apps/app/ui/visuals'
import type { StoreTutorialPlatform, TutorialPlatformKind } from '@/lib/api-types'

/*
 * «اتصال سریع»: the service's link handed to a VPN app by the address that app documents for adding a subscription — the
 * shop's own guides in «آموزش» (`GET /tutorial`) that have an import address, each app once, the ones of the customer's
 * device first. Telegram's openLink takes http and https alone (its script throws on any other), so a tile opens the
 * app's bridge page (app/open.html, the address and the shop's store key after its `#`) in Telegram's browser, which
 * opens only the addresses of the shop's own guides, shows whose subscription it is, hands the address to the device at
 * the customer's tap and says itself what to do when the app did not open; an app's address that is a web one opens in
 * Telegram's browser as it is. An app with no import address is no tile (its guide stays in «آموزش»); while the guides
 * are read, when the read failed or none has an address, a short note points to the link the page shows above and to
 * «آموزش».
 */

/** Each kind of device in the words of «where it runs»; a platform of another kind is named by its own name. */
const KIND_WORDS: Record<Exclude<TutorialPlatformKind, 'other'>, string> = {
  android: 'اندروید',
  ios: 'iOS',
  windows: 'ویندوز',
  macos: 'مک',
  linux: 'لینوکس',
  tv: 'تلویزیون',
}

/** An app a service's link can be handed to. */
interface QuickApp {
  /** Its name: the guide's title. */
  name: string
  /** Its import address filled in for the service. */
  address: string
  /** The devices it runs on, in words: «اندروید، iOS و ویندوز». */
  runs: string
}

/** One app among the guides: its title (in any case) and its import address. */
const keyOf = (title: string, template: string) => `${title.trim().toLowerCase()}\n${template}`

/** «a، b و c». */
function listWords(words: string[]): string {
  return words.length > 1 ? `${words.slice(0, -1).join('، ')} و ${words.at(-1)}` : (words[0] ?? '')
}

/**
 * The apps the shop's guides hand `link` (named `title`) to: each guide with an import address that fills in safely, one
 * app for every title and address (an app under several platforms is one tile), in the order of the customer's device's
 * platforms first; where it runs said in the shop's order of its platforms.
 */
function quickApps(platforms: StoreTutorialPlatform[], device: DeviceKind | null, link: string, title: string): QuickApp[] {
  const places = new Map<string, string[]>()
  for (const platform of platforms) {
    const place = platform.kind === 'other' ? splitEmoji(platform.name).words : KIND_WORDS[platform.kind]
    for (const guide of platform.guides) {
      if (guide.import_url === null) continue
      const key = keyOf(guide.title, guide.import_url)
      const words = places.get(key) ?? []
      if (!words.includes(place)) words.push(place)
      places.set(key, words)
    }
  }

  const apps = new Map<string, QuickApp>()
  for (const platform of deviceFirst(platforms, device)) {
    for (const guide of platform.guides) {
      if (guide.import_url === null) continue
      const key = keyOf(guide.title, guide.import_url)
      const address = importAddress(guide.import_url, link, title)
      if (apps.has(key) || address === null) continue
      apps.set(key, { name: guide.title.trim(), address, runs: listWords(places.get(key) ?? []) })
    }
  }

  return [...apps.values()]
}

/**
 * Where a tile leads: an app's web address as it is; any other through the bridge page that opens it in its app from
 * Telegram's browser (app/open.html) — the address after the `#`, with the shop's store key: the page opens only an
 * import address of the shop's own guides, which it reads under that key, filled in as importAddress() fills it.
 */
function targetOf(address: string, name: string): string {
  if (/^https?:\/\//i.test(address)) return address

  return `${window.location.origin}${appFolder}/open.html#${new URLSearchParams({ to: address, name, ...(storeKey === null ? {} : { store: storeKey }) }).toString()}`
}

export function QuickConnect({ link, title }: { link: string; title: string }) {
  const tutorial = useTutorial()
  // A server before 0.11.1 answers the text alone: no platforms, no tiles.
  const apps = quickApps(tutorial.data?.platforms ?? [], deviceKind(), link, title)

  if (apps.length === 0) {
    return (
      <Section title="افزودن به برنامه" footer="لینک اشتراک بالا را کپی کنید و در برنامه اتصال اضافه کنید.">
        <Row icon={BookOpen} tint="#34c759" title="آموزش اتصال" subtitle="برنامه‌ها و روش افزودن لینک در هر کدام" to="/tutorial" />
      </Section>
    )
  }

  return (
    <Section title="اتصال سریع" footer="برنامه را نصب کنید و بعد اینجا آن را بزنید تا لینک سرویس به آن اضافه شود." bare>
      {/* Every row of tiles as high as the highest: an app that runs on more wraps its line, and the grid stays even. */}
      <div className="grid auto-rows-fr grid-cols-2 gap-3">
        {apps.map((app) => {
          const target = targetOf(app.address, app.name)

          return (
            <a
              key={app.name + app.address}
              href={target}
              aria-label={`افزودن به ${app.name}`}
              className="card press flex min-h-16 items-center gap-3 p-3 text-start"
              onClick={(event) => {
                // Telegram's browser beside the app, never the app's own page: whether the app opened, the bridge says.
                event.preventDefault()
                tap()
                openLink(target)
              }}
            >
              <IconTile icon={Zap} look="soft" />
              <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="truncate text-body font-semibold">
                  <span dir="auto">{app.name}</span>
                </span>
                <span className="text-hint text-caption">{app.runs}</span>
              </span>
              <ChevronLeft aria-hidden className="text-hint size-4.5 shrink-0 opacity-50" />
            </a>
          )
        })}
      </div>
    </Section>
  )
}
