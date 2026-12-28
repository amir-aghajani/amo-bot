import { useCallback, useEffect, useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Copy, Layers, LoaderCircle, QrCode } from 'lucide-react'
import { keys, queryClient } from '@/apps/app/lib/query'
import { pictureUrl, problemOf, store } from '@/apps/app/lib/store'
import { credentialsUnavailable, CredentialValues } from '@/apps/app/screens/services/parts/credentials'
import { KeepFile } from '@/apps/app/screens/services/parts/keep-file'
import { QrPicture } from '@/apps/app/screens/services/parts/qr-picture'
import { tap } from '@/apps/app/telegram/haptics'
import { inPreview } from '@/apps/app/telegram/webapp'
import { Button } from '@/apps/app/ui/button'
import { CopyValue } from '@/apps/app/ui/fields'
import { Section } from '@/apps/app/ui/section'
import { Skeleton } from '@/apps/app/ui/states'
import { copyText } from '@/apps/app/ui/toaster'
import { ApiError } from '@/lib/api'
import type { StoreServiceConfigsResponse, StoreSubscription } from '@/lib/api-types'
import { configFile, configProtocol, configsText, configTitle, isConfigFile, linksAmong, type ConfigFile } from '@/lib/config-links'
import { cn } from '@/lib/utils'

/*
 * A service's configs on its page, each to copy under its name with the shop's QR card of it a tap away (`GET
 * …/qr?config=N`, drawn only when asked and kept while its row is on screen: the cards share the customer's 30 a minute
 * with the link's): those its server hands its customers («تحویل سرویس»: کانفیگ, or the link and configs), with the
 * service — or the ones inside the link it hands («کانفیگ‌های داخل لینک»), read from its panel only when the customer
 * asks (`GET …/configs`), closed again when they may have changed. Right after a delivery, the link and the configs
 * handed over to copy. A config that is a file is offered as the file (parts/keep-file), its text to copy and the QR card
 * of that text. Configs not read yet — or not now — are said to be unavailable, never shown as none.
 */

/** Said when configs are due but the shop holds none read: the bot's ConfigsUnavailable, in the app's place. */
const UNAVAILABLE = 'کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد «به‌روزرسانی از سرور» را بزنید.'

const FOOTER = 'هر کانفیگ را جدا به برنامه اتصال اضافه کنید و به کسی ندهید.'

/** Said once a card found its config gone from the list it was opened in: the list closed, to be opened anew. */
const CHANGED = 'کانفیگ‌های داخل لینک عوض شده است؛ برای فهرست تازه دوباره «نمایش کانفیگ‌ها» را بزنید.'

/** A panel's preview shows only the configs the customer opened (as last kept): none yet is no failure to try again. */
const PREVIEW_UNREAD = 'در پیش‌نمایش فقط کانفیگ‌هایی دیده می‌شود که مشتری قبلا گرفته است؛ این مشتری هنوز کانفیگ‌های داخل لینک را نگرفته.'

/** What the service's page tells the configs inside its link of what it does itself. */
interface PageState {
  /**
   * Why they may not be opened now, said on the button: the page reads the service from its server or changes its link
   * (a write that would leave a list read meanwhile unkept, or dead), or the server may not be asked again yet.
   */
  held: string | null
  /** Each «تغییر لینک» the page settled, counted: one more closes the list read before it, whatever its link says. */
  rotations: number
  /** Hears a failed read: at a 429 the page waits (lib/hold) — its refresh and these configs share one window. */
  onRest: (error: unknown) => void
}

/**
 * The configs section of a service's page; nothing for a service that offers none (`configs_offered`: its server hands
 * none and opens none inside its link, or it is gone from its panel).
 */
export function ConfigsSection({ service, held, rotations, onRest }: { service: StoreSubscription } & PageState) {
  if (!service.configs_offered) return null
  if (service.configs_inside_link) {
    const link = service.link ?? ''
    // Keyed by the link and the page's link changes: a new link — or a change that failed, and may have been made —
    // closes the list read before it, its configs gone with it.
    return <LinkConfigs key={`${rotations}:${link}`} id={service.id} link={link} rotations={rotations} held={held} onRest={onRest} />
  }

  return <HandedConfigs id={service.id} configs={service.configs} />
}

/** The read of the configs inside a service's link, under the link they are read in. */
function linkConfigsKey(id: number, link: string) {
  return [...keys.serviceConfigs(id), link] as const
}

/**
 * The service read again on the customer's word («به‌روزرسانی از سرور»): the configs inside its link, when open, are read
 * with it — only while it still opens them, and under the same link (a new one has closed them).
 */
export function readConfigsAgain(service: StoreSubscription): void {
  if (service.configs_inside_link) void queryClient.invalidateQueries({ queryKey: linkConfigsKey(service.id, service.link ?? '') })
}

/** The configs its server hands over, as the service came with them: each to copy, or that none were read yet. */
function HandedConfigs({ id, configs }: { id: number; configs: string[] | null }) {
  return (
    <Section title="کانفیگ‌ها" action={copyAll(configs ?? undefined)} footer={configs !== null && configs.length > 0 ? FOOTER : undefined}>
      {configs === null ? (
        <p className="text-hint p-4 text-footnote">{UNAVAILABLE}</p>
      ) : configs.length === 0 ? (
        <p className="text-hint p-4 text-footnote">سرور برای این سرویس کانفیگی نداد؛ اگر وصل نمی‌شوید به پشتیبانی پیام بدهید.</p>
      ) : (
        <ConfigList id={id} configs={configs} />
      )}
    </Section>
  )
}

/**
 * The configs inside the link the service's server hands, read from its panel only on the customer's word: a button
 * opens them (`GET …/configs`, one of their 10 reads a minute — a 429 rests the page's button and this one alike), read
 * again with the page's «به‌روزرسانی از سرور» under the same link (readConfigsAgain) — never by the app coming back to the
 * screen or online, nor asked again by itself on a failure —, dropped with the page. Not opened while the page reads the
 * service or changes its link (`held`): that write would leave a first opening's list unkept, or dead. Closed — its read
 * forgotten — by a «تغییر لینک» (`rotations`) and by a card that finds its config gone from the shop's list. A service
 * that offers them no more (or is theirs no more) is read again, for its page to say so.
 */
function LinkConfigs({ id, link, rotations, held, onRest }: { id: number; link: string } & PageState) {
  const [open, setOpen] = useState(false)
  // Each closing by a card whose config is gone: a key of its own, the list read before it forgotten.
  const [closings, setClosings] = useState(0)
  const [changed, setChanged] = useState(false)
  const read = useQuery({
    queryKey: [...linkConfigsKey(id, link), rotations, closings],
    queryFn: () =>
      store.get<StoreServiceConfigsResponse>(`/subscriptions/${id}/configs`).catch((error: unknown) => {
        if (error instanceof ApiError && (error.status === 404 || error.status === 422)) void queryClient.invalidateQueries({ queryKey: keys.subscription(id), exact: true })
        onRest(error)
        throw error
      }),
    enabled: open,
    // Each read asks the panel: never by itself, a failure's retry among them.
    retry: false,
    staleTime: Infinity,
    gcTime: 0,
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
  })
  const closeChanged = useCallback(() => {
    setOpen(false)
    setChanged(true)
    setClosings((count) => count + 1)
  }, [])
  const configs = read.data?.configs
  // A panel's preview with none kept: it opens only what the customer opened, so asking again would never help.
  const unreadInPreview = inPreview() && read.error instanceof ApiError && read.error.status === 503
  const problem =
    read.isError && !unreadInPreview ? (
      <p role="alert" className="text-hint text-footnote">
        {problemOf(read.error)}
      </p>
    ) : null

  return (
    <Section title="کانفیگ‌های داخل لینک" action={copyAll(configs)} footer={configs !== undefined ? FOOTER : undefined}>
      {configs !== undefined ? (
        <div aria-busy={read.isFetching}>
          {read.isFetching && (
            <p role="status" className="text-hint flex items-center gap-2 px-4 pt-4 text-footnote">
              <LoaderCircle aria-hidden className="size-4 shrink-0 animate-spin" />
              در حال خواندن دوباره کانفیگ‌ها…
            </p>
          )}
          {/* Read again and failed (too many reads, no answer): the list shown is still the one its cards are drawn from. */}
          {problem !== null && <div className="px-4 pt-4">{problem}</div>}
          <ConfigList id={id} configs={configs} onMissing={closeChanged} />
        </div>
      ) : unreadInPreview ? (
        <p className="text-hint p-4 text-footnote">{PREVIEW_UNREAD}</p>
      ) : (
        <div className="flex flex-col gap-3 p-4">
          <p className="text-hint text-footnote">{changed ? CHANGED : 'هر کانفیگ داخل لینک اشتراک را جدا، با لینک و کد QR خودش بگیرید.'}</p>
          {problem}
          <Button
            variant="secondary"
            block
            icon={<Layers />}
            busy={read.isFetching}
            disabled={held !== null}
            onClick={() => {
              setChanged(false)
              if (open) void read.refetch()
              else setOpen(true)
            }}
          >
            {held ?? (read.isError ? 'دوباره امتحان کنید' : 'نمایش کانفیگ‌ها')}
          </Button>
        </div>
      )}
    </Section>
  )
}

/**
 * «کپی همه» beside the section's title, for more than one link: every one at once, for an app that imports several — a
 * file has no place among them.
 */
function copyAll(configs: readonly string[] | undefined): ReactNode {
  if (configs === undefined || linksAmong(configs).length < 2) return undefined

  return (
    <Button variant="plain" size="sm" icon={<Copy />} className="-me-2" onClick={() => void copyText(configsText(configs), 'همه کانفیگ‌ها کپی شد')}>
      کپی همه
    </Button>
  )
}

/**
 * Each config in its row, its QR card drawn from its place in the list (the one the shop last read). `onMissing`: what
 * a card that finds no config at its place in the shop's list now does instead of saying so (the list closed).
 */
function ConfigList({ id, configs, onMissing }: { id: number; configs: readonly string[]; onMissing?: () => void }) {
  return (
    <div className="flex flex-col gap-3 p-4">
      {configs.map((config, index) => (
        // Keyed by its place and itself: a list read again redraws a config that changed, and its card.
        <ConfigItem key={`${index}:${config}`} id={id} config={config} index={index} onMissing={onMissing} />
      ))}
    </div>
  )
}

/** A config's QR card as the shop drew it (a picture of this page's own), or why the shop could not. */
type Card = { url: string } | { problem: string }

/**
 * One config: its name and protocol over it, a tap copies it — of one that is a file its text, the file itself under it —;
 * beside it, its QR card shown and hidden. The card is asked for as it is first shown and kept while the row is on
 * screen, so hiding and showing it again asks nothing more of the customer's 30 a minute; one the shop could not draw is
 * asked for again the next time it is shown. One the shop has no config for at its place now (a 503 under `config`: the
 * list read again elsewhere, a new link) goes to `onMissing` when given — never a config that may no longer work offered
 * to copy.
 */
function ConfigItem({ id, config, index, onMissing }: { id: number; config: string; index: number; onMissing?: () => void }) {
  const [qr, setQr] = useState(false)
  // Each ask of the card, counted: 0 before the first showing, one more each showing after a card that failed.
  const [asks, setAsks] = useState(0)
  const [card, setCard] = useState<Card | null>(null)
  const title = configTitle(config, index)
  const protocol = configProtocol(config)
  const file = configFile(config)

  useEffect(() => {
    if (asks === 0) return
    let url: string | null = null
    let gone = false
    pictureUrl(`/subscriptions/${id}/qr?config=${index}`).then(
      (made) => {
        if (gone) URL.revokeObjectURL(made)
        else {
          url = made
          setCard({ url: made })
        }
      },
      (error: unknown) => {
        if (gone) return
        if (onMissing !== undefined && error instanceof ApiError && error.status === 503 && error.field('config') !== undefined) onMissing()
        else setCard({ problem: problemOf(error) })
      },
    )

    // The row gone (or the card asked again): its picture goes with it.
    return () => {
      gone = true
      if (url !== null) URL.revokeObjectURL(url)
    }
  }, [id, index, asks, onMissing])

  const toggle = () => {
    tap()
    if (!qr && (asks === 0 || (card !== null && 'problem' in card))) {
      setCard(null)
      setAsks(asks + 1)
    }
    setQr(!qr)
  }

  return (
    <div className="flex flex-col gap-2">
      <div className="flex items-center gap-2">
        <div className="min-w-0 flex-1">
          {isConfigFile(config) ? <FileText file={file} title={title} /> : <CopyValue label={<ConfigLabel title={title} protocol={protocol} />} value={config} done="کانفیگ کپی شد" />}
        </div>
        <button
          type="button"
          onClick={toggle}
          aria-expanded={qr}
          aria-label={qr ? `بستن QR ${title}` : `نمایش QR ${title}`}
          className={cn('press rounded-control grid size-14 shrink-0 place-items-center', qr ? 'bg-accent text-on-accent' : 'text-accent-text bg-fill')}
        >
          <QrCode className="size-5" />
        </button>
      </div>
      {file !== null && <KeepFile file={file} />}
      {qr && <ConfigQr card={card} index={index} title={title} />}
    </div>
  )
}

/** A file's text to copy, under the file's name; a line that holds no whole file (`file` null) is said so, never shown. */
function FileText({ file, title }: { file: ConfigFile | null; title: string }) {
  if (file === null) return <p className="text-hint text-footnote">فایل این کانفیگ خوانده نشد؛ در صفحه سرویس «به‌روزرسانی از سرور» را بزنید.</p>

  return <CopyValue label="فایل کانفیگ؛ برای کپی متن آن بزنید" value={file.text} shown={title} done="متن فایل کپی شد" />
}

/** A config's name — its own, in its own direction — and its protocol beside it. */
function ConfigLabel({ title, protocol }: { title: string; protocol: string }) {
  return (
    <span className="flex min-w-0 items-center gap-1.5">
      <bdi className="truncate">{title}</bdi>
      {protocol !== '' && <span className="ltr shrink-0">· {protocol}</span>}
    </span>
  )
}

/** The shop's QR card of the config at `index` (its row's `card`: none while it is drawn); why not, when the shop could not draw it. */
function ConfigQr({ card, index, title }: { card: Card | null; index: number; title: string }) {
  if (card === null) return <Skeleton className="rounded-card mx-auto aspect-square w-full max-w-64" />
  if ('problem' in card) return <p className="text-hint text-center text-footnote">{card.problem}</p>

  return <QrPicture url={card.url} alt={`QR ${title}`} file={`qr-${index + 1}.jpg`} small />
}

/**
 * What a service just delivered hands the customer, each to copy: its link, its username and password, and its configs
 * under their names, one that is a file as its page offers it — or that its configs, or its username and password, are
 * not available now, for its page to read again. Nothing when it hands none of them.
 */
export function HandedOver({ service }: { service: StoreSubscription }) {
  const configs = service.configs
  const credentials = service.credentials
  // Configs handed over and none read: never the ones inside its link, which its page opens.
  const unavailable = service.configs_offered && !service.configs_inside_link && configs === null
  const noCredentials = credentialsUnavailable(service)
  if (service.link === null && (configs === null || configs.length === 0) && credentials === null && !unavailable && !noCredentials) return null

  return (
    <div className="card flex flex-col gap-3 p-4">
      {service.link !== null && <CopyValue label="لینک اشتراک" value={service.link} done="لینک اشتراک کپی شد" />}
      {credentials !== null && <CredentialValues credentials={credentials} />}
      {configs?.map((config, index) =>
        isConfigFile(config) ? (
          <ConfigItem key={`${index}:${config}`} id={service.id} config={config} index={index} />
        ) : (
          <CopyValue key={`${index}:${config}`} label={<ConfigLabel title={configTitle(config, index)} protocol={configProtocol(config)} />} value={config} done="کانفیگ کپی شد" />
        ),
      )}
      {unavailable && <p className="text-hint text-footnote">کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد دوباره از صفحه سرویس بگیرید.</p>}
      {noCredentials && <p className="text-hint text-footnote">نام کاربری و رمز این سرویس الان در دسترس نیست؛ کمی بعد دوباره از صفحه سرویس بگیرید.</p>}
    </div>
  )
}
