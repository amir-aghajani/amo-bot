import type { ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Dash } from '@/components/list-view'
import { ReadFailure, useReadFailure } from '@/components/page'
import { StatusDot } from '@/components/status-badge'
import { TextLink } from '@/components/text-link'
import { Card, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { MAIN_SHOP } from '@/lib/config'
import { handleLabel } from '@/lib/direction'
import { formatNumber, timeAgo } from '@/lib/format'
import { systemQuery, updateQuery } from '@/lib/queries'
import { BOT_MODE, BOT_NOT_CONNECTED, type Tone } from '@/lib/statuses'

/** One part of the machinery: its name and state, and under them what it is doing — a sentence, which wraps (a link in it is never cut). */
function Row({ label, value, detail, health }: { label: string; value: string; detail?: ReactNode; health: Tone }) {
  return (
    <li className="flex items-start gap-3 py-2.5">
      <StatusDot tone={health} className="mt-2" />
      <div className="min-w-0 flex-1">
        <div className="flex items-center justify-between gap-3">
          <span className="min-w-0 text-body font-medium wrap-anywhere">{label}</span>
          <span className="text-footnote whitespace-nowrap text-muted-foreground">{value}</span>
        </div>
        {detail && <div className="text-footnote text-faint">{detail}</div>}
      </div>
    </li>
  )
}

/**
 * The owner's view of whether the machinery is alive: the shop's bot (how it gets updates) and the scheduler, read again
 * every minute since heartbeats age with time alone. A bot with no updates points at the webhook settings; a new AmoBot
 * release points at the update screen.
 */
export function SystemCard() {
  const read = useQuery({ ...systemQuery, refetchInterval: 60_000 })
  const failure = useReadFailure(read)
  const system = read.data?.system
  const update = useQuery(updateQuery).data
  const newer = update?.available ? update.latest : null

  return (
    <Card>
      <CardHeader>
        <CardHeading>
          <CardTitle>وضعیت سیستم</CardTitle>
          <CardDescription>
            {system ? (
              <>
                نسخه <span dir="ltr">{system.version}</span> · <bdi dir="ltr">PHP {system.php}</bdi>
              </>
            ) : failure.error ? (
              <Dash />
            ) : (
              'در حال بررسی…'
            )}
          </CardDescription>
        </CardHeading>
      </CardHeader>
      <div className="px-4 pb-2">
        {!system ? (
          failure.error ? (
            <ReadFailure what="وضعیت سیستم" failure={failure} className="mb-2" />
          ) : (
            <div className="grid gap-2 pb-2" aria-busy="true" aria-label="در حال بارگذاری وضعیت سیستم">
              {Array.from({ length: 2 }).map((_, i) => (
                <Skeleton key={i} className="h-10 w-full" />
              ))}
            </div>
          )
        ) : (
          <ul className="divide-y divide-border">
            <Row
              label={[system.bot.id === MAIN_SHOP ? 'ربات اصلی' : 'ربات این فروشگاه', system.bot.username && handleLabel(system.bot.username)].filter(Boolean).join(' ')}
              detail={
                !system.bot.configured ? (
                  system.bot.id === MAIN_SHOP ? (
                    'توکن ربات تنظیم نشده است'
                  ) : (
                    'نماینده هنوز توکن رباتش را در ربات اصلی نفرستاده است'
                  )
                ) : system.bot.mode === 'offline' ? (
                  <>
                    پیامی نمی‌رسد: Webhook ثبت نشده است · {/* One piece: «Webhook» never on a line apart from «ثبت». */}
                    <TextLink inline to="/settings/telegram" className="whitespace-nowrap">
                      ثبت Webhook
                    </TextLink>
                  </>
                ) : (
                  `${system.bot.username ? '' : 'توکن تنظیم شده · '}آخرین پیام: ${timeAgo(system.bot.last_update_at)}`
                )
              }
              // In the words the agents list has for an agent's bot: «وصل نشده» without a token, «مشکل دارد» when it gets nothing.
              value={!system.bot.configured ? BOT_NOT_CONNECTED.label : system.bot.mode !== 'offline' && !system.bot.enabled ? 'غیرفعال از تنظیمات' : BOT_MODE[system.bot.mode].label}
              health={!system.bot.configured ? 'danger' : system.bot.mode === 'offline' || !system.bot.enabled ? 'warning' : 'success'}
            />
            <Row
              label="کارهای زمان‌بندی‌شده"
              detail={
                system.cron.running ? (
                  `آخرین اجرا: ${timeAgo(system.cron.last_run_at)} · ${formatNumber(system.cron.tasks)} کار`
                ) : system.cron.last_run_at ? (
                  <>
                    آخرین اجرا: {timeAgo(system.cron.last_run_at)}. Cron را در هاست بررسی کنید؛ آدرس و خط آن در «
                    <TextLink inline to="/settings/advanced">
                      پیشرفته
                    </TextLink>
                    » است.
                  </>
                ) : (
                  <>
                    هنوز اجرا نشده‌اند ·{' '}
                    <TextLink inline to="/settings/advanced">
                      راه‌اندازی Cron
                    </TextLink>
                  </>
                )
              }
              value={system.cron.running ? 'فعال' : system.cron.last_run_at ? 'متوقف شده' : 'تنظیم نشده'}
              health={system.cron.running ? 'success' : system.cron.last_run_at ? 'danger' : 'warning'}
            />
            {newer && (
              <Row
                label="نسخه تازه"
                detail={
                  <TextLink inline to="/settings/update">
                    به‌روزرسانی به نسخه <bdi dir="ltr">{newer.version}</bdi>
                  </TextLink>
                }
                value="آماده نصب"
                health="info"
              />
            )}
          </ul>
        )}
      </div>
    </Card>
  )
}
