import { useEffect, useState } from 'react'
import { Copy, Download, QrCode } from 'lucide-react'
import { pictureUrl, problemOf } from '@/apps/app/lib/store'
import { credentialsUnavailable, CredentialValues } from '@/apps/app/screens/services/parts/credentials'
import { tap } from '@/apps/app/telegram/haptics'
import { onPhone } from '@/apps/app/telegram/webapp'
import { Button } from '@/apps/app/ui/button'
import { CopyValue } from '@/apps/app/ui/fields'
import { Section } from '@/apps/app/ui/section'
import { Skeleton } from '@/apps/app/ui/states'
import { copyText } from '@/apps/app/ui/toaster'
import type { StoreSubscription } from '@/lib/api-types'
import { configProtocol, configsText, configTitle, handsConfigs } from '@/lib/config-links'
import { cn } from '@/lib/utils'

/*
 * A service's configs, for a server that hands its customers configs («تحویل سرویس»: کانفیگ, or the link and configs):
 * on its page each config to copy under its name, with the shop's QR card of it a tap away (`GET …/qr?config=N`, drawn
 * only when asked and kept while its row is on screen: the cards share the customer's 30 a minute with the link's); right
 * after a delivery, the link and the configs to copy. Configs not read yet — or not now — are said to be unavailable,
 * never shown as none.
 */

/** Said when configs are due but the shop holds none read: the bot's ConfigsUnavailable, in the app's place. */
const UNAVAILABLE = 'کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد «به‌روزرسانی از سرور» را بزنید.'

/** The configs section of a service's page; nothing for a service whose server hands no configs, or one gone from its panel. */
export function ConfigsSection({ service }: { service: StoreSubscription }) {
  const configs = service.configs
  if (!handsConfigs(service.delivery) || service.status === 'deleted') return null

  return (
    <Section
      title="کانفیگ‌ها"
      action={
        configs !== null && configs.length > 1 ? (
          <Button variant="plain" size="sm" icon={<Copy />} className="-me-2" onClick={() => void copyText(configsText(configs), 'همه کانفیگ‌ها کپی شد')}>
            کپی همه
          </Button>
        ) : undefined
      }
      footer={configs !== null && configs.length > 0 ? 'هر کانفیگ را جدا در برنامه اتصال اضافه کنید و به کسی ندهید.' : undefined}
    >
      {configs === null ? (
        <p className="text-hint p-4 text-footnote">{UNAVAILABLE}</p>
      ) : configs.length === 0 ? (
        <p className="text-hint p-4 text-footnote">سرور برای این سرویس کانفیگی نداد؛ اگر وصل نمی‌شوید با پشتیبانی در تماس باشید.</p>
      ) : (
        <div className="flex flex-col gap-3 p-4">
          {configs.map((config, index) => (
            // Keyed by its place and itself: a list read again redraws a config that changed, and its card.
            <ConfigItem key={`${index}:${config}`} id={service.id} config={config} index={index} />
          ))}
        </div>
      )}
    </Section>
  )
}

/** A config's QR card as the shop drew it (a picture of this page's own), or why the shop could not. */
type Card = { url: string } | { problem: string }

/**
 * One config: its name and protocol over it, a tap copies it; beside it, its QR card shown and hidden. The card is asked
 * for as it is first shown and kept while the row is on screen, so hiding and showing it again asks nothing more of the
 * customer's 30 a minute; one the shop could not draw is asked for again the next time it is shown.
 */
function ConfigItem({ id, config, index }: { id: number; config: string; index: number }) {
  const [qr, setQr] = useState(false)
  // Each ask of the card, counted: 0 before the first showing, one more each showing after a card that failed.
  const [asks, setAsks] = useState(0)
  const [card, setCard] = useState<Card | null>(null)
  const title = configTitle(config, index)
  const protocol = configProtocol(config)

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
        if (!gone) setCard({ problem: problemOf(error) })
      },
    )

    // The row gone (or the card asked again): its picture goes with it.
    return () => {
      gone = true
      if (url !== null) URL.revokeObjectURL(url)
    }
  }, [id, index, asks])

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
          <CopyValue label={<ConfigLabel title={title} protocol={protocol} />} value={config} done="کانفیگ کپی شد" />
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
      {qr && <ConfigQr card={card} index={index} title={title} />}
    </div>
  )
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

/**
 * The shop's QR card of the config at `index` (its row's `card`: none while it is drawn); why not, when the shop could
 * not draw it. Kept as the link's card is: a long press on a phone, a download on a computer.
 */
function ConfigQr({ card, index, title }: { card: Card | null; index: number; title: string }) {
  if (card === null) return <Skeleton className="rounded-card mx-auto aspect-square w-full max-w-64" />
  if ('problem' in card) return <p className="text-hint text-center text-footnote">{card.problem}</p>

  return (
    <div className="flex flex-col items-center gap-2">
      <img src={card.url} alt={`QR ${title}`} className="rounded-card w-full max-w-64 bg-white" />
      <p className="text-hint text-center text-caption">{onPhone() ? 'برای ذخیره، انگشت را روی تصویر نگه دارید؛ یا آن را با دستگاه دیگری اسکن کنید.' : 'آن را با دستگاه دیگری اسکن کنید.'}</p>
      {!onPhone() && (
        <a
          href={card.url}
          download={`qr-${index + 1}.jpg`}
          className="press rounded-control bg-accent text-on-accent flex h-12 w-full max-w-64 items-center justify-center gap-2 px-5 text-body leading-none font-semibold"
        >
          <Download aria-hidden className="size-5 shrink-0" />
          دانلود تصویر
        </a>
      )}
    </div>
  )
}

/**
 * What a service just delivered hands the customer, each to copy: its link, its username and password, and its configs
 * under their names — or that its configs, or its username and password, are not available now, for its page to read
 * again. Nothing when it hands none of them.
 */
export function HandedOver({ service }: { service: StoreSubscription }) {
  const configs = service.configs
  const credentials = service.credentials
  const unavailable = handsConfigs(service.delivery) && configs === null && service.status !== 'deleted'
  const noCredentials = credentialsUnavailable(service)
  if (service.link === null && (configs === null || configs.length === 0) && credentials === null && !unavailable && !noCredentials) return null

  return (
    <div className="card flex flex-col gap-3 p-4">
      {service.link !== null && <CopyValue label="لینک اشتراک" value={service.link} done="لینک اشتراک کپی شد" />}
      {credentials !== null && <CredentialValues credentials={credentials} />}
      {configs?.map((config, index) => (
        <CopyValue key={`${index}:${config}`} label={<ConfigLabel title={configTitle(config, index)} protocol={configProtocol(config)} />} value={config} done="کانفیگ کپی شد" />
      ))}
      {unavailable && <p className="text-hint text-footnote">کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد از صفحه سرویس دوباره بگیرید.</p>}
      {noCredentials && <p className="text-hint text-footnote">نام کاربری و رمز این سرویس الان در دسترس نیست؛ کمی بعد از صفحه سرویس دوباره بگیرید.</p>}
    </div>
  )
}
