import { useEffect, useRef, useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { ArrowLeftRight, BatteryCharging, Gift, KeyRound, LifeBuoy, Pencil, RefreshCw, Repeat, Snowflake, Trash2, WifiOff } from 'lucide-react'
import { useNavigate, useParams } from 'react-router'
import { backTo } from '@/apps/app/lib/back'
import { earlyGifts } from '@/apps/app/lib/gifts'
import { useHold } from '@/apps/app/lib/hold'
import { formatPrice, priceBalance } from '@/apps/app/lib/prices'
import { keys, queryClient } from '@/apps/app/lib/query'
import { withRecentSignIn } from '@/apps/app/lib/recent'
import { useAccount, useShop, useShownPriceStyle } from '@/apps/app/lib/session'
import { fieldProblem, pictureUrl, problemOf, store } from '@/apps/app/lib/store'
import { coveredWords, DELETE_WORDS, frozenWords, gbPriceWords, meterNotice, topUpHelps, USAGE, USAGE_SHORT } from '@/apps/app/lib/usage'
import { serviceTitle, statusOf, toneOf, useService } from '@/apps/app/parts/service'
import { ConfigsSection, readConfigsAgain } from '@/apps/app/screens/services/parts/configs'
import { QuickConnect } from '@/apps/app/screens/services/parts/connect'
import { CredentialsSection } from '@/apps/app/screens/services/parts/credentials'
import { QrPicture } from '@/apps/app/screens/services/parts/qr-picture'
import { ServiceRings } from '@/apps/app/screens/services/parts/rings'
import { devicesWords, leftoverWords, removalWords, serviceId, windowWords } from '@/apps/app/screens/services/parts/service'
import { result } from '@/apps/app/telegram/haptics'
import { confirmBox, inPreview } from '@/apps/app/telegram/webapp'
import { Button, MainAction } from '@/apps/app/ui/button'
import { CopyValue, Field, TextInput } from '@/apps/app/ui/fields'
import { Screen } from '@/apps/app/ui/screen'
import { Fact, Row, Section, SwitchRow } from '@/apps/app/ui/section'
import { Sheet } from '@/apps/app/ui/sheet'
import { Empty, FirstRead, LoadingBlocks, Notice, Refusal, Skeleton } from '@/apps/app/ui/states'
import { told } from '@/apps/app/ui/toaster'
import { Badge, Bar } from '@/apps/app/ui/visuals'
import { ApiError } from '@/lib/api'
import type { StoreServiceMeter, StoreSubscription, StoreSubscriptionResponse, StoreWalletResponse, SubscriptionStatus } from '@/lib/api-types'
import type { Delivery } from '@/lib/config-links'
import { isolate } from '@/lib/direction'
import { formatBytes, formatDate, formatDeadline, formatDuration, formatNumber, timeAgo, UNLIMITED } from '@/lib/format'
import type { PriceStyleData } from '@/lib/prices'
import { cn } from '@/lib/utils'

/*
 * A service's own page: its card — name, state, whether it is connected, a ring for its traffic and one for its term —,
 * the shop's word on what comes (its removal, a renewal bought ahead, its renewal window, a period queued), its numbers,
 * its link with the shop's QR card and the apps to add it to — and its configs (handed over, or the ones inside its
 * link, read when the customer opens them) or its username and password, on a server that gives them (parts/configs, parts/credentials) —,
 * and what may be done with it now — read it from its server again, name it, renew it by itself, change its link, renew
 * it (the main button), buy it extras, hand it on, ask support about it. Each action is offered only while the service
 * and the shop allow it — but a renewal by itself left on may always be switched off. Opening the page reads the service
 * from its server once (`POST …/refresh`), which also says whether it is connected — not in a panel's preview, which
 * shows the last copy.
 *
 * One the wallet pays as it is used («پرداخت به ازای مصرف», `meter`) has no quota nor term: its card shows what it used
 * and cost, its page its meter — its price per GB, its last charge, the wallet's balance and about how much more it pays
 * for — and why it is off; it is never renewed, given extras or handed on: the main button tops the wallet up instead,
 * and the customer may delete it (`POST …/delete`, once they proved it is them again: lib/recent) — what it used last is
 * charged first, nothing comes back. Its copy is read again every minute while the page is open (the meter moves).
 */

type Presence = NonNullable<StoreSubscription['presence']>

/** How often a metered service's page reads its copy and the wallet again: the meter's own minute. */
const METER_EVERY = 60_000

/**
 * What «تغییر لینک» changes, by what the service hands over (its server's «تحویل سرویس»): the link, the configs, both,
 * or the password beside the link or alone — its name, what goes, what the devices on it now hold, what comes and what
 * is done with it in the apps; and what a service gone from its panel has none of.
 */
const ROTATED: Record<Delivery, { title: string; what: string; current: string; fresh: string; put: string; none: string }> = {
  subscription: { title: 'تغییر لینک', what: 'لینک سرویس', current: 'لینک فعلی', fresh: 'لینک تازه', put: 'به برنامه‌ها اضافه کنید', none: 'لینکی' },
  configs: { title: 'تغییر لینک', what: 'کانفیگ‌های سرویس', current: 'کانفیگ‌های فعلی', fresh: 'کانفیگ‌های تازه', put: 'به برنامه‌ها اضافه کنید', none: 'کانفیگی' },
  both: { title: 'تغییر لینک', what: 'لینک و کانفیگ‌های سرویس', current: 'لینک و کانفیگ‌های فعلی', fresh: 'لینک و کانفیگ‌های تازه', put: 'به برنامه‌ها اضافه کنید', none: 'لینک و کانفیگی' },
  credentials: { title: 'تغییر رمز', what: 'رمز سرویس', current: 'رمز فعلی', fresh: 'رمز تازه', put: 'در برنامه‌ها وارد کنید', none: 'نام کاربری و رمزی' },
  subscription_credentials: { title: 'تغییر لینک', what: 'لینک و رمز سرویس', current: 'لینک و رمز فعلی', fresh: 'لینک و رمز تازه', put: 'در برنامه‌ها وارد کنید', none: 'لینک و نام کاربری و رمزی' },
}

/** The extras a service may be bought now, named in the row that opens them: «خرید زمان اضافه», «خرید حجم، زمان یا کاربر اضافه». */
function extrasTitle(extras: StoreSubscription['extras']): string {
  const kinds = [extras.traffic && 'حجم', extras.time && 'زمان', extras.devices && 'کاربر'].filter((kind) => typeof kind === 'string')
  const last = kinds.pop()
  return `خرید ${kinds.length > 0 ? `${kinds.join('، ')} یا ${last}` : last} اضافه`
}

/** The service as an answer gave it: its page holds it now, and every list that shows it (home's, the list, a ticket's picker) is read again. */
function keep(id: number, answer: StoreSubscriptionResponse): void {
  queryClient.setQueryData(keys.subscription(id), answer)
  void queryClient.invalidateQueries({ queryKey: keys.subscriptions, predicate: (query) => query.queryKey[1] !== id })
}

export default function ServiceScreen() {
  const id = serviceId(useParams().id)
  const query = useService(id)
  const gone = Number.isNaN(id) || (query.error instanceof ApiError && query.error.status === 404)

  return (
    <Screen back={backTo('/services')}>
      {gone ? (
        <Gone />
      ) : query.data !== undefined ? (
        // Shown while there is a copy: a read again that failed must not open the page anew (and read its server again).
        <ServicePage service={query.data.subscription} />
      ) : (
        <FirstRead of={query}>
          <Skeleton className="h-72" />
          <LoadingBlocks count={3} />
        </FirstRead>
      )}
    </Screen>
  )
}

/** A service that is not the customer's (any more): handed on, removed, or never theirs. */
function Gone() {
  const navigate = useNavigate()

  return <Empty icon={WifiOff} title="این سرویس در حساب شما نیست" text="شاید منتقل یا حذف شده باشد." action={<Button onClick={() => navigate('/services', { replace: true })}>سرویس‌های من</Button>} />
}

function ServicePage({ service }: { service: StoreSubscription }) {
  const navigate = useNavigate()
  const { data: shop } = useShop()
  const style = useShownPriceStyle()
  const id = service.id
  const [presence, setPresence] = useState<Presence | null>(service.presence)
  /** Why the service could not be read from its server now: the numbers below are its last copy. */
  const [unread, setUnread] = useState<string | null>(null)
  /** The server may not be asked again yet: a 429 (a refresh's or the configs' — one window), for its Retry-After. */
  const { held: resting, hold: rest } = useHold()
  /** Each «تغییر لینک» settled, done or failed: the configs inside its link read before it are closed. */
  const [rotations, setRotations] = useState(0)
  const [naming, setNaming] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const meter = service.meter
  const deleted = service.status === 'deleted'
  // A metered service's meter moves every minute: its copy is read again while its page is open.
  useService(id, meter !== null && !deleted, METER_EVERY)

  const read = (manual: boolean) => ({
    mutationFn: () => store.post(`/subscriptions/${id}/refresh`),
    meta: { quiet: !manual },
    onSuccess: (answer: StoreSubscriptionResponse) => {
      keep(id, answer)
      setPresence(answer.subscription.presence)
      setUnread(null)
      // What it used since is metered: its wallet may be charged for it meanwhile.
      if (answer.subscription.metered) void queryClient.invalidateQueries({ queryKey: keys.wallet })
      if (manual) {
        // The configs inside its link, when open, are read from the server again with it — under the same link only.
        readConfigsAgain(answer.subscription)
        told('اطلاعات سرویس به‌روز شد.')
      }
    },
    onError: (error: unknown) => {
      rest(error)
      if (error instanceof ApiError && error.status === 502) {
        setUnread(problemOf(error))
      } else if (error instanceof ApiError && error.status === 404) {
        // Not theirs any more (handed on from the bot meanwhile): read again, the page says so.
        void queryClient.invalidateQueries({ queryKey: keys.subscription(id), exact: true })
      }
    },
  })
  const opening = useMutation(read(false))
  const refresh = useMutation(read(true))
  const { mutate: readOnOpen } = opening
  const asked = useRef(false)
  useEffect(() => {
    // A panel's preview shows the last copy the shop read: asking the server is the customer's to do.
    if (asked.current || deleted || inPreview()) return
    asked.current = true
    readOnOpen()
  }, [readOnOpen, deleted])

  const autoRenew = useMutation({
    mutationFn: (on: boolean) => store.patch(`/subscriptions/${id}`, { auto_renew: on }),
    onSuccess: (answer) => {
      keep(id, answer)
      told(answer.subscription.auto_renew.on ? 'تمدید خودکار روشن شد.' : 'تمدید خودکار خاموش شد.')
    },
  })
  const rotate = useMutation({
    mutationFn: () => store.post(`/subscriptions/${id}/rotate-link`),
    onSuccess: (answer) => {
      keep(id, answer)
      setRotations((count) => count + 1)
      const words = ROTATED[answer.subscription.delivery]
      told(`${words.what} عوض شد؛ ${words.fresh} را ${words.put}.`)
    },
    // A server that failed the change may have made it: its link is read again before it is shown, and the configs read
    // inside the old one are closed all the same.
    onError: () => {
      setRotations((count) => count + 1)
      void queryClient.invalidateQueries({ queryKey: keys.subscription(id) })
    },
  })

  const status = statusOf(service)
  const title = serviceTitle(service)
  const renewable = service.renewable || service.picks_plan || service.plan_change
  const opens = renewable ? windowWords(service.renewal_window) : null
  const early = earlyGifts(service.early_renewal)
  const removal = removalWords(service)
  const leftover = leftoverWords(service.traffic.remaining_bytes, service.next_period)
  const extras = service.extras.traffic || service.extras.time || service.extras.devices
  // A metered service is never handed on (its customer's wallet pays it).
  const transferable = (shop?.shop.service_transfers ?? false) && !service.is_test && !deleted && !service.metered
  const notice = meter === null || deleted ? null : meterNotice(meter, style)
  // A metered service's main button tops the wallet up, while that is of use to it.
  const topUp = meter !== null && !deleted && topUpHelps(meter)
  const rotated = ROTATED[service.delivery]
  // Why the configs inside its link wait to be opened, said on their button.
  const configsHeld = rotate.isPending ? 'در حال تغییر لینک…' : opening.isPending || refresh.isPending ? 'در حال خواندن سرویس…' : resting ? 'کمی بعد دوباره امتحان کنید' : null

  return (
    <>
      <section className="glass animate-rise rounded-card relative isolate flex flex-col gap-5 overflow-hidden p-5 shadow-[0_14px_36px_-22px_var(--app-accent)]">
        <span aria-hidden className="absolute -end-16 -top-20 -z-10 size-56 rounded-full bg-[color-mix(in_srgb,var(--app-accent)_28%,transparent)] blur-3xl" />
        <span aria-hidden className="absolute -start-12 -bottom-24 -z-10 size-48 rounded-full bg-[color-mix(in_srgb,var(--app-accent)_14%,transparent)] blur-3xl" />
        {/* The badges' first line is the title's centre line: a 24px pill 4px down a 32px line. */}
        <div className="flex items-start gap-3">
          <div className="flex min-w-0 flex-1 flex-col gap-1">
            {/* A Latin name reads from its own start: cut at its end, never at its beginning. */}
            <h1 dir="auto" className="line-clamp-2 text-right text-title font-extrabold [overflow-wrap:anywhere]">
              {title}
            </h1>
            {title !== service.name && (
              <p dir="ltr" className="text-hint truncate text-right text-footnote">
                {service.name}
              </p>
            )}
          </div>
          <div className="flex shrink-0 flex-col items-end gap-2 pt-1">
            <Badge tone={status.tone}>{status.label}</Badge>
            {service.is_test && <Badge tone="warning">اکانت تست</Badge>}
            {service.metered && <Badge tone="accent">{USAGE_SHORT}</Badge>}
          </div>
        </div>
        <ServiceRings service={service} />
        <PresenceLine presence={presence} synced={service.synced_at} />
      </section>

      {removal !== null && <Notice tone="danger">{removal}</Notice>}
      {notice !== null && <Notice tone={notice.tone}>{notice.text}</Notice>}
      {service.frozen !== null ? (
        <FrozenNotice frozen={service.frozen} meter={meter} style={style} />
      ) : (
        service.renewals_closed && RENEWED.includes(service.status) && !service.metered && !service.is_test && <Notice>{RENEWALS_CLOSED}</Notice>
      )}
      {service.status === 'disabled' && <Notice tone="danger">این سرویس را پشتیبانی غیرفعال کرده است؛ برای اطلاعات بیشتر به پشتیبانی پیام بدهید.</Notice>}
      {deleted && <Notice tone="warning">{`این سرویس دیگر روی سرور نیست و ${rotated.none} ندارد.`}</Notice>}
      {unread !== null && <Notice tone="warning">{`${unread} اطلاعات زیر مربوط به ${timeAgo(service.synced_at)} است.`}</Notice>}
      {service.renewal_ahead !== null && <AheadNotice ahead={service.renewal_ahead} />}
      {opens !== null && <Notice>{opens}</Notice>}
      {early !== null && (
        <Notice tone="success" icon={Gift}>
          <p className="font-semibold">{early.title}</p>
          <p className="mt-1">{early.text}</p>
        </Notice>
      )}
      {leftover !== null && <Notice>{leftover}</Notice>}

      {meter !== null ? (
        <>
          <MeterSection meter={meter} covers={topUp} />
          <Specs service={service} />
        </>
      ) : (
        <Usage service={service} />
      )}

      {service.link !== null && (
        <>
          <Section title="لینک اشتراک" footer="این لینک را به برنامه اتصال اضافه کنید و به کسی ندهید.">
            {/* The QR card and the link's field are one height (64px), side by side. */}
            <div className="flex items-center gap-3 p-4">
              <QrCard id={id} link={service.link} />
              <div className="min-w-0 flex-1">
                <CopyValue label="لینک اشتراک" value={service.link} done="لینک اشتراک کپی شد" />
              </div>
            </div>
          </Section>
          <QuickConnect link={service.link} title={title} />
        </>
      )}
      <CredentialsSection service={service} />
      <ConfigsSection service={service} held={configsHeld} rotations={rotations} onRest={rest} />

      <Section title="مدیریت سرویس">
        {!deleted && (
          <Row
            icon={RefreshCw}
            tint="#34aadc"
            title="به‌روزرسانی از سرور"
            subtitle={refresh.isPending ? 'در حال خواندن…' : resting ? 'کمی بعد دوباره امتحان کنید' : `آخرین بار ${timeAgo(service.synced_at)}`}
            disabled={refresh.isPending || resting}
            onClick={() => refresh.mutate()}
          />
        )}
        <Row icon={Pencil} tint="#5856d6" title="نام دلخواه" value={service.label || 'ندارد'} onClick={() => setNaming(true)} />
        {/* While offered — or while it is on, to switch it off (the shop always lets it go off, as the bot does). */}
        {(service.auto_renew.offered || service.auto_renew.on) && (
          <SwitchRow
            icon={Repeat}
            tint="#34c759"
            title="تمدید خودکار"
            subtitle={
              service.auto_renew.offered
                ? `${formatNumber(service.auto_renew.days_before)} روز پیش از پایان، از کیف پول تمدید می‌شود`
                : service.renewals_closed
                  ? 'تا باز شدن دوباره تمدید، انجام نمی‌شود'
                  : 'الان برای این سرویس روشن نمی‌شود؛ می‌توانید آن را خاموش کنید'
            }
            on={service.auto_renew.on}
            busy={autoRenew.isPending}
            onChange={(on) => autoRenew.mutate(on)}
          />
        )}
        {service.link_rotation && (
          <Row
            icon={KeyRound}
            tint="#ff9500"
            title={rotated.title}
            subtitle={rotate.isPending ? 'در حال تغییر…' : `${rotated.fresh}؛ دستگاه‌های قبلی قطع می‌شوند`}
            disabled={rotate.isPending}
            onClick={() => {
              void confirmBox(`${rotated.what} عوض می‌شود و همه دستگاه‌هایی که با ${rotated.current} وصل‌اند قطع می‌شوند؛ بعد باید ${rotated.fresh} را ${rotated.put}. ادامه می‌دهید؟`).then((sure) => {
                if (sure) rotate.mutate()
              })
            }}
          />
        )}
        {extras && <Row icon={BatteryCharging} tint="#ff2d55" title={extrasTitle(service.extras)} to={`/services/${id}/extras`} />}
        {transferable && <Row icon={ArrowLeftRight} tint="#af52de" title="انتقال سرویس" subtitle="به یک مشتری دیگر فروشگاه" to={`/services/${id}/transfer`} />}
        <Row icon={LifeBuoy} tint="#8e8e93" title="پشتیبانی این سرویس" to={`/support/new?subscription=${id}`} />
        {service.deletable && <Row icon={Trash2} tint="#ff3b30" title="حذف سرویس" subtitle="مصرف آخرش حساب می‌شود؛ چیزی برنمی‌گردد" danger onClick={() => setDeleting(true)} />}
      </Section>

      <RenameSheet open={naming} onClose={() => setNaming(false)} service={service} />
      {service.metered && <DeleteSheet open={deleting} onClose={() => setDeleting(false)} service={service} />}

      <MainAction text={renewable ? 'تمدید سرویس' : topUp ? 'شارژ کیف پول' : null} onClick={() => navigate(renewable ? `/services/${id}/renew` : '/wallet/top-up')} />
    </>
  )
}

/** In place of its renewal, on a server whose renewals its shop closed for now. */
const RENEWALS_CLOSED = 'تمدید سرویس‌های این سرور فعلا بسته است.'

/** The states a service is renewed in. */
const RENEWED: readonly SubscriptionStatus[] = ['active', 'expired']

/** A service frozen with its server: that it does not work for now, what is to do about it (frozenWords()), and why, when the shop said. */
function FrozenNotice({ frozen, meter, style }: { frozen: NonNullable<StoreSubscription['frozen']>; meter: StoreServiceMeter | null; style: PriceStyleData }) {
  return (
    <Notice icon={Snowflake}>
      <p className="font-semibold">این سرویس فعلا متوقف است</p>
      <p className="mt-1">{frozenWords(meter, style)}</p>
      {frozen.reason !== null && (
        <p dir="auto" className="mt-1">
          دلیل: {frozen.reason}
        </p>
      )}
    </Notice>
  )
}

/**
 * A renewal bought whose period has not begun: that the service is renewed, from when the renewed period runs and on
 * what plan — so nobody renews it again by mistake: a renewal before then replaces it, its money not given back.
 */
function AheadNotice({ ahead }: { ahead: NonNullable<StoreSubscription['renewal_ahead']> }) {
  const when = ahead.starts_at === null ? 'دوره تمدیدشده بعد از پایان دوره اول شروع می‌شود' : `دوره تمدیدشده از ${formatDeadline(ahead.starts_at)} شروع می‌شود`

  return (
    <Notice tone="success">
      {ahead.count > 1 ? `این سرویس ${formatNumber(ahead.count)} بار تمدید شده است` : 'این سرویس تمدید شده است'}
      {ahead.plan_name !== null && (
        <>
          {' '}
          (پلن <bdi>{ahead.plan_name}</bdi>)
        </>
      )}
      {`؛ ${when}. تمدید دوباره پیش از آن جایگزین این تمدید می‌شود و مبلغش برنمی‌گردد.`}
    </Notice>
  )
}

/** Whether it is connected — known once its server was read now —, else when the shop last read it. */
function PresenceLine({ presence, synced }: { presence: Presence | null; synced: string | null }) {
  const online = presence?.online === true
  const words =
    presence === null
      ? `به‌روزرسانی: ${timeAgo(synced)}`
      : online
        ? 'آنلاین'
        : presence.last_online_at !== null
          ? `آخرین اتصال: ${timeAgo(presence.last_online_at)}`
          : presence.online === false
            ? 'هنوز وصل نشده'
            : `به‌روزرسانی: ${timeAgo(synced)}`

  return (
    <p className="text-hint flex items-center justify-center gap-2 text-footnote">
      {presence !== null && (
        <span className="relative flex size-2 shrink-0" aria-hidden>
          {online && <span className="absolute inset-0 animate-ping rounded-full bg-success opacity-60" />}
          <span className={cn('relative size-2 rounded-full', online ? 'bg-success' : 'bg-fill-strong')} />
        </span>
      )}
      <span className={cn(online && 'font-medium text-success')}>{words}</span>
    </p>
  )
}

/** Its numbers: the traffic's quota, used and left (with a bar), its devices, its term's start and end, its plan and server. */
function Usage({ service }: { service: StoreSubscription }) {
  const { limit_bytes: limit, used_bytes: used, remaining_bytes: remaining } = service.traffic
  const { duration_hours: hours, starts_at: starts, expires_at: expires, awaits_first_use: waiting } = service.term

  return (
    <Section title="مصرف و مشخصات">
      {limit > 0 && (
        <div className="px-4 pt-4 pb-2">
          <Bar label="حجم مصرف‌شده" value={used / limit} tone={toneOf(service, used / limit)} />
        </div>
      )}
      <Fact label="حجم کل">{limit > 0 ? formatBytes(limit) : UNLIMITED}</Fact>
      <Fact label="مصرف‌شده">{formatBytes(used)}</Fact>
      <Fact label="باقی‌مانده">{limit > 0 ? formatBytes(remaining ?? Math.max(0, limit - used)) : UNLIMITED}</Fact>
      <Fact label="تعداد کاربر">{devicesWords(service.devices, service.next_devices)}</Fact>
      <Fact label="شروع">{starts !== null ? formatDate(starts) : waiting ? 'با اولین اتصال' : '—'}</Fact>
      <Fact label="پایان">{expires !== null ? formatDeadline(expires) : hours === 0 ? UNLIMITED : `${formatDuration(hours)} بعد از اولین اتصال`}</Fact>
      {service.plan !== null && <Fact label="پلن">{service.plan.name}</Fact>}
      <Fact label="لوکیشن">{service.server.name}</Fact>
    </Section>
  )
}

/**
 * «پرداخت به ازای مصرف»: a metered service's meter — its price per GB, what it used and cost, its last charge, since
 * when it is off — beside the wallet that pays it (`GET /wallet`, read again each minute with the meter): its balance,
 * and — while the wallet decides whether it runs (`covers`: topUpHelps()) — about how much more it pays for. The page's
 * main button tops it up.
 */
function MeterSection({ meter, covers }: { meter: StoreServiceMeter; covers: boolean }) {
  const style = useShownPriceStyle()
  const { data: account } = useAccount()
  const wallet = useQuery({ queryKey: keys.wallet, queryFn: () => store.get<StoreWalletResponse>('/wallet'), refetchInterval: METER_EVERY })
  const balance = wallet.data?.balance ?? account?.customer.balance
  const covered = covers ? coveredWords(meter) : null

  return (
    <Section title={USAGE} footer="هزینه مصرف هر چند وقت یک بار از کیف پول برداشته می‌شود و در تاریخچه کیف پول می‌آید.">
      <Fact label="قیمت هر گیگابایت">{gbPriceWords(meter.gb_price, style)}</Fact>
      <Fact label="مصرف تا الان">{formatBytes(meter.used_bytes)}</Fact>
      <Fact label="هزینه تا الان">{formatPrice(meter.spent, style)}</Fact>
      {meter.last_charge !== null && (
        <Fact label="آخرین برداشت">{`${formatPrice(meter.last_charge.amount, style)} برای ${formatBytes(meter.last_charge.bytes)} · ${timeAgo(meter.last_charge.at)}`}</Fact>
      )}
      {meter.off_at !== null && <Fact label="خاموش از">{formatDate(meter.off_at)}</Fact>}
      <Fact label="موجودی کیف پول">{balance === undefined ? '—' : priceBalance(balance, style)}</Fact>
      {covered !== null && <Fact label="کافی برای">{covered}</Fact>}
    </Section>
  )
}

/** A metered service's other facts: its devices, when it was made, its plan and server. */
function Specs({ service }: { service: StoreSubscription }) {
  return (
    <Section title="مشخصات">
      <Fact label="تعداد کاربر">{devicesWords(service.devices, service.next_devices)}</Fact>
      {service.created_at !== null && <Fact label="ساخته شده">{formatDate(service.created_at)}</Fact>}
      {service.plan !== null && <Fact label="پلن">{service.plan.name}</Fact>}
      <Fact label="لوکیشن">{service.server.name}</Fact>
    </Section>
  )
}

/** The service is in the customer's account no more: the API's 404. */
const isGone = (error: unknown): boolean => error instanceof ApiError && error.status === 404

/**
 * «حذف سرویس» of a metered service, confirmed in a sheet that says what it does: once the customer proved it is them
 * again (lib/recent), what it used last is read and charged and the service goes — the customer back to their services,
 * the wallet and the orders read again (its charges may make its usage order at once). A refusal is said in the sheet
 * in the shop's words (its panel not answering among them); one already gone counts as deleted; a failure with no answer
 * may have deleted it: the service is read again.
 */
function DeleteSheet({ open, onClose, service }: { open: boolean; onClose: () => void; service: StoreSubscription }) {
  const navigate = useNavigate()
  const title = serviceTitle(service)
  const gone = (words: string) => {
    told(words)
    queryClient.removeQueries({ queryKey: keys.subscription(service.id) })
    void queryClient.invalidateQueries({ queryKey: keys.subscriptions })
    void queryClient.invalidateQueries({ queryKey: keys.wallet })
    void queryClient.invalidateQueries({ queryKey: keys.me })
    void queryClient.invalidateQueries({ queryKey: keys.orders })
  }
  // Back to the services from this page alone: a customer who left it meanwhile stays where they are.
  const leave = () => navigate('/services', { replace: true })
  const remove = useMutation({
    mutationFn: () => withRecentSignIn('تایید حذف سرویس', () => store.post(`/subscriptions/${service.id}/delete`)),
    meta: { quiet: true },
    onSuccess: () => {
      result('success')
      gone(`سرویس ${isolate(title)} حذف شد.`)
    },
    onError: (error) => {
      result('error')
      if (isGone(error)) gone('این سرویس دیگر در حساب شما نیست.')
      else if (!(error instanceof ApiError) || error.status === 0 || error.status >= 500) void queryClient.invalidateQueries({ queryKey: keys.subscription(service.id), exact: true })
    },
  })
  const problem = remove.isError ? (fieldProblem(remove.error, 'status') ?? problemOf(remove.error)) : null
  const close = () => {
    // A refusal is forgotten; a delete under way is not (it goes on, and leaves the page when it is done).
    if (remove.isError) remove.reset()
    onClose()
  }

  return (
    <Sheet open={open} onClose={close} title="حذف سرویس">
      <div className="flex flex-col gap-4">
        <p className="text-body">
          سرویس <bdi className="font-semibold">{title}</bdi> حذف شود؟
        </p>
        <ul className="text-hint flex list-disc flex-col gap-1.5 ps-5 text-footnote">
          {DELETE_WORDS.map((line) => (
            <li key={line}>{line}</li>
          ))}
        </ul>
        {problem !== null && <Refusal>{problem}</Refusal>}
        <div className="flex flex-col gap-3">
          <Button variant="danger" block busy={remove.isPending} onClick={() => remove.mutate(undefined, { onSuccess: leave, onError: (error) => isGone(error) && leave() })}>
            حذف سرویس
          </Button>
          <Button variant="secondary" block disabled={remove.isPending} onClick={close}>
            انصراف
          </Button>
        </div>
      </div>
    </Sheet>
  )
}

/** The shop's QR card of the link, small; tapped, large in a sheet to save. Nothing when the shop cannot draw it. */
function QrCard({ id, link }: { id: number; link: string }) {
  const [picture, setPicture] = useState<{ link: string; url: string | null } | null>(null)
  const [open, setOpen] = useState(false)

  useEffect(() => {
    let url: string | null = null
    let gone = false
    pictureUrl(`/subscriptions/${id}/qr`).then(
      (made) => {
        if (gone) URL.revokeObjectURL(made)
        else {
          url = made
          setPicture({ link, url: made })
        }
      },
      () => {
        if (!gone) setPicture({ link, url: null })
      },
    )

    return () => {
      gone = true
      if (url !== null) URL.revokeObjectURL(url)
    }
  }, [id, link])

  if (picture === null || picture.link !== link) return <Skeleton className="rounded-control size-16 shrink-0" />
  if (picture.url === null) return null

  return (
    <>
      <button type="button" onClick={() => setOpen(true)} className="press rounded-control size-16 shrink-0 overflow-hidden bg-white shadow-card" aria-label="نمایش بزرگ QR">
        <img src={picture.url} alt="QR لینک اشتراک" className="size-16 object-cover" />
      </button>
      <Sheet open={open} onClose={() => setOpen(false)} title="QR لینک اشتراک">
        <QrPicture url={picture.url} alt="QR لینک اشتراک" file="qr.jpg" />
      </Sheet>
    </>
  )
}

/** «نام دلخواه»: the customer's own name for the service, set, changed or dropped. */
function RenameSheet({ open, onClose, service }: { open: boolean; onClose: () => void; service: StoreSubscription }) {
  const rename = useMutation({
    mutationFn: (label: string | null) => store.patch(`/subscriptions/${service.id}`, { label }),
    meta: { quiet: true },
    onSuccess: (answer) => {
      keep(service.id, answer)
      told(answer.subscription.label === null ? 'نام دلخواه سرویس حذف شد.' : 'نام سرویس ذخیره شد.')
      onClose()
    },
  })

  return (
    <Sheet
      open={open}
      onClose={() => {
        // A refusal is forgotten; a change still under way is not (opened again, its sheet waits for it).
        if (rename.isError) rename.reset()
        onClose()
      }}
      title="نام دلخواه سرویس"
    >
      {/* Drawn only while the sheet is open: each opening starts from the name the service has now. */}
      <RenameForm service={service} rename={rename} />
    </Sheet>
  )
}

interface Rename {
  mutate: (label: string | null) => void
  isPending: boolean
  variables: string | null | undefined
  error: unknown
}

function RenameForm({ service, rename }: { service: StoreSubscription; rename: Rename }) {
  const [typed, setTyped] = useState(service.label ?? '')
  const problem = rename.error !== null ? (fieldProblem(rename.error, 'label') ?? problemOf(rename.error)) : undefined
  // One change at a time: a name saved and dropped at once would land in either order.
  const send = (label: string | null) => {
    if (!rename.isPending) rename.mutate(label)
  }

  return (
    <form
      className="flex flex-col gap-4"
      onSubmit={(event) => {
        event.preventDefault()
        send(typed.trim() === '' ? null : typed.trim())
      }}
    >
      <Field label="نام" hint="حداکثر ۳۲ حرف؛ در ربات هم کنار سرویس دیده می‌شود." error={problem}>
        {(fieldId) => <TextInput id={fieldId} value={typed} maxLength={32} placeholder={service.name} invalid={problem !== undefined} onChange={(event) => setTyped(event.target.value)} />}
      </Field>
      <div className="flex flex-col gap-3">
        <Button type="submit" block busy={rename.isPending && rename.variables !== null} disabled={rename.isPending}>
          ذخیره
        </Button>
        {service.label !== null && (
          <Button variant="danger" block busy={rename.isPending && rename.variables === null} disabled={rename.isPending} onClick={() => send(null)}>
            حذف نام دلخواه
          </Button>
        )}
      </div>
    </form>
  )
}
