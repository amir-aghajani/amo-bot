import { useCallback, useId, useRef, useState } from 'react'
import type { UseQueryResult } from '@tanstack/react-query'
import { Plus, Server as ServerIcon, X } from 'lucide-react'
import { FieldGroup } from '@/components/field'
import { IconButton } from '@/components/icon-button'
import { ReadFailure, useReadFailure } from '@/components/page'
import { PageTabs } from '@/components/page-tabs'
import { TextLink } from '@/components/text-link'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { useRadioGroup } from '@/components/use-radio-group'
import type { InboundPackage, PlanInboundRef, PlanOptions, PlanOptionServer, PlanServerEntryInput } from '@/lib/api-types'
import { idLabel, isolate } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { packageTerms } from '@/lib/packages'
import { usageRefusal } from '@/lib/plans'
import { NO_QUOTA_PLAN, noQuota } from '@/lib/quota'
import { cn } from '@/lib/utils'

/** What the form sends: one row per server, either the whole server or a set of its inbounds — every field said. */
export type ServerEntryDraft = Required<PlanServerEntryInput>

type Mode = 'all' | 'pick'

const MODES: { value: Mode; label: string }[] = [
  { value: 'all', label: 'کل سرور' },
  { value: 'pick', label: 'انتخاب اینباندها' },
]

interface ServerEntriesProps {
  entries: ServerEntryDraft[]
  onChange: (entries: ServerEntryDraft[]) => void
  /** The form's read of the servers and their inbounds (lib/queries' planOptionsQuery). */
  options: UseQueryResult<PlanOptions>
  /** The save's refusals about the entries — every one, each about its own server. */
  errors?: string[]
  /**
   * Where servers are added (the owner's servers page), linked while there is none; absent in a panel that adds none —
   * and has no server's page either (an agent's): what is done on a server's page is then support's.
   */
  addServers?: string
  /** A package server's entry added while no other entry is on one: the package picked, for the plan's quota to follow. */
  onFirstPackage?: (terms: InboundPackage) => void
  /**
   * The plan is «پرداخت به ازای مصرف»: only a server whose panel switches a client off and on and sells no packages may
   * be added (lib/plans' usageRefusal); any other is offered held with why, and one added already says the save refuses it.
   */
  usage?: boolean
  /** The plan as typed has a traffic limit: a server whose panel holds none (lib/quota) is offered held with why, as above. */
  limited?: boolean
}

/** An inbound sold whole-server: enabled on the panel and marked for sale on the server's page. */
const sellable = (inbound: PlanInboundRef) => inbound.enabled && inbound.is_selectable

/** An inbound as the admin knows it: its remark, else its protocol. */
const inboundName = (inbound: PlanInboundRef) => inbound.remark || inbound.protocol || `#${inbound.id}`

/** A server whose panel has no inbounds (Hiddify's): always whole, each service getting every protocol the panel has on. */
const SOLD_WHOLE = 'این پنل اینباند ندارد و هر سرویس همه پروتکل‌های روشن پنل را می‌گیرد.'

/** A package server's entry sells one of its packages, its terms the plan's (ServerSelector::PACKAGE_ONE, worded for the form). */
const SELLS_PACKAGES = 'این سرور پکیجی است: پلن یکی از پکیج‌های آن را می‌فروشد و حجم، مدت و تعداد کاربر پلن باید با همان پکیج یکی باشد.'

/** Its protocol and port, when it has them — a PasarGuard group has neither. */
function inboundAddress(inbound: PlanInboundRef): string {
  return [inbound.protocol, inbound.port].filter((part) => part !== null).join(':')
}

/**
 * The servers a plan is sold on — one field of the plan form: pick a server, then the whole server (every inbound marked
 * sellable, judged at purchase time) or chosen inbounds — a server whose panel has none (`sold_whole`) only whole, one
 * that sells fixed packages (`sells_packages`) exactly one of its packages on sale, the first such told to the form
 * (`onFirstPackage`). A server that cannot sell now stays listed with its `unsellable_reason`; customers simply do not
 * see it until it can. A usage plan's (`usage`) takes only servers that switch a client off and on and sell no packages;
 * one with a traffic limit (`limited`), none whose panel holds no limit.
 */
export function ServerEntries({ entries, onChange, options, errors = [], addServers, onFirstPackage, usage = false, limited = false }: ServerEntriesProps) {
  const servers = options.data?.servers ?? []
  const failure = useReadFailure(options)
  const [serverId, setServerId] = useState('')
  const [mode, setMode] = useState<Mode>('all')
  const [picked, setPicked] = useState<number[]>([])
  // A panel with a server's page (the owner's) sends its admin there; an agent's inbounds are support's to set.
  const serverPages = addServers !== undefined

  const remaining = servers.filter((s) => !entries.some((e) => e.server_id === s.id))
  // Why the plan cannot be sold on a server whatever the server's state; null where it can.
  const refusal = (server: PlanOptionServer) => (usage ? usageRefusal(server) : limited && noQuota(server) ? NO_QUOTA_PLAN : null)
  const chosen = servers.find((s) => String(s.id) === serverId && refusal(s) === null)
  const sellableCount = chosen ? chosen.inbounds.filter(sellable).length : 0
  // A server sold whole has no inbounds to pick: whole, whatever was chosen before it. One selling packages is never
  // whole: one package of it, picked.
  const soldWhole = chosen?.sold_whole === true
  const packages = chosen?.sells_packages === true
  const how: Mode = soldWhole ? 'all' : packages ? 'pick' : mode
  // The package picked, while it can still be sold: a fresh read of the servers may have taken it off.
  const pickedPackage = packages ? chosen.inbounds.find((inbound) => inbound.id === picked[0] && packageHeld(inbound, serverPages) === null) : undefined
  const canAdd = !!chosen && (packages ? pickedPackage !== undefined : how === 'all' || picked.length > 0)

  // The add that took the last server leaves no adder: its word «همه سرورها…» takes the focus the button had.
  const tookLast = useRef(false)
  const allAdded = useCallback((node: HTMLElement | null) => {
    if (node && tookLast.current) node.focus()
    tookLast.current = false
  }, [])

  const add = () => {
    if (!chosen || !canAdd) return
    tookLast.current = remaining.length === 1
    const another = entries.some((entry) => servers.find((s) => s.id === entry.server_id)?.sells_packages === true)
    onChange([...entries, { server_id: chosen.id, all_inbounds: how === 'all', inbound_ids: how === 'all' ? [] : picked }])
    if (pickedPackage?.package && !another) onFirstPackage?.(pickedPackage.package)
    setServerId('')
    setMode('all')
    setPicked([])
  }

  const remove = (id: number) => onChange(entries.filter((e) => e.server_id !== id))

  return (
    <FieldGroup
      label="سرورها"
      description="مشتری هنگام خرید یکی از این سرورها را انتخاب می‌کند و یک اشتراک روی همه اینباندهای آن ردیف می‌گیرد."
      error={errors}
      className="gap-3 rounded-xl border border-border p-4"
    >
      {entries.length > 0 && (
        <ul className="grid gap-2">
          {entries.map((entry) => {
            const server = servers.find((s) => s.id === entry.server_id)
            const inbounds = server ? server.inbounds.filter((i) => (entry.all_inbounds ? sellable(i) : entry.inbound_ids.includes(i.id))) : []
            const name = server?.name ?? `سرور ${idLabel(entry.server_id)}`
            const whole = server?.sold_whole === true
            const sellsPackages = server?.sells_packages === true
            return (
              <li key={entry.server_id} className="flex items-start gap-3 rounded-lg border border-border bg-fill px-3 py-2.5">
                <ServerIcon className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden />
                <div className="grid min-w-0 flex-1 gap-1.5">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-body font-medium">
                      <bdi>{name}</bdi>
                    </span>
                    <span className="text-footnote text-muted-foreground">
                      {whole
                        ? 'کل سرور'
                        : sellsPackages
                          ? 'پکیج'
                          : entry.all_inbounds
                            ? `کل سرور · ${formatNumber(inbounds.length)} اینباند قابل فروش`
                            : `${formatNumber(inbounds.length)} اینباند انتخاب‌شده`}
                    </span>
                  </div>
                  {/* Added before the plan was made a usage one, or given a traffic limit: the save refuses it until that is put right. */}
                  {server && refusal(server) !== null && (
                    <p className="text-footnote text-danger">
                      {refusal(server)}
                      {usage && ' آن را از پلن بردارید.'}
                    </p>
                  )}
                  {server?.unsellable_reason && <p className="text-footnote text-warning">{server.unsellable_reason} تا درست نشود، مشتری این سرور را نمی‌بیند.</p>}
                  {/* Not among the choices: a server the main shop's owner keeps from this (an agent's) shop. */}
                  {!server && options.data ? (
                    <p className="text-footnote text-warning">پشتیبانی فروشگاه اصلی این سرور را برای این فروشگاه پنهان کرده است؛ پلن روی آن فروخته نمی‌شود.</p>
                  ) : whole ? (
                    <p className="text-footnote text-muted-foreground">{SOLD_WHOLE}</p>
                  ) : sellsPackages && inbounds.length > 0 ? (
                    inbounds.map((inbound) => (
                      <p key={inbound.id} className="grid text-footnote">
                        <bdi className="font-medium">{inboundName(inbound)}</bdi>
                        {inbound.package && <span className="text-muted-foreground">{packageTerms(inbound.package)}</span>}
                      </p>
                    ))
                  ) : inbounds.length > 0 ? (
                    <div className="flex flex-wrap gap-1">
                      {inbounds.map((inbound) => (
                        <Badge key={inbound.id} variant="outline" dir="ltr">
                          {inboundName(inbound)}
                          {inbound.port !== null && `:${inbound.port}`}
                        </Badge>
                      ))}
                    </div>
                  ) : (
                    <p className="text-footnote text-warning">
                      فعلا اینباند قابل فروشی روی این سرور نیست؛ {serverPages ? 'در صفحه سرور اینباندها را برای فروش علامت بزنید.' : 'از پشتیبانی بخواهید اینباندهایش را برای فروش علامت بزند.'}
                    </p>
                  )}
                </div>
                {/* A finger's 44px on a phone. */}
                <IconButton aria-label={`حذف ${isolate(name)}`} className="-me-1 size-7 max-md:size-11" onClick={() => remove(entry.server_id)}>
                  <X className="size-4" aria-hidden />
                </IconButton>
              </li>
            )
          })}
        </ul>
      )}

      {options.data === undefined ? (
        failure.error ? (
          <ReadFailure what="سرورها" failure={failure} />
        ) : (
          <Skeleton className="h-24 w-full" aria-busy="true" aria-label="در حال بارگذاری سرورها" />
        )
      ) : servers.length === 0 ? (
        <p className={cn('rounded-lg border border-dashed border-border-strong p-3 text-footnote leading-relaxed text-muted-foreground', errors.length > 0 && 'border-danger-line')}>
          {addServers ? (
            <>
              هنوز سروری ندارید؛{' '}
              <TextLink to={addServers} inline>
                اول یک سرور اضافه کنید
              </TextLink>
              ، بعد اینجا انتخابش کنید.
            </>
          ) : (
            'فروشگاه هنوز سروری ندارد که پلن روی آن فروخته شود؛ از پشتیبانی بخواهید سروری اضافه کند.'
          )}
        </p>
      ) : remaining.length > 0 ? (
        <div className={cn('grid gap-3 rounded-lg border border-dashed border-border-strong p-3', entries.length === 0 && errors.length > 0 && 'border-danger-line')}>
          <div className="grid gap-3 sm:grid-cols-[1fr_auto]">
            <Select
              value={serverId}
              onValueChange={(value) => {
                setServerId(value)
                setPicked([])
              }}
            >
              <SelectTrigger className="w-full" aria-label="سرور">
                <SelectValue placeholder="انتخاب سرور" />
              </SelectTrigger>
              <SelectContent>
                {remaining.map((s) => (
                  <SelectItem
                    key={s.id}
                    value={String(s.id)}
                    disabled={refusal(s) !== null}
                    hint={
                      refusal(s) ??
                      (s.unsellable_reason
                        ? `${s.unsellable_reason} تا درست نشود، مشتری این پلن را روی آن نمی‌بیند.`
                        : s.sold_whole
                          ? `کل سرور؛ ${SOLD_WHOLE}`
                          : `${formatNumber(s.inbounds.filter(sellable).length)} ${s.sells_packages ? 'پکیج' : 'اینباند'} قابل فروش`)
                    }
                  >
                    <bdi>{s.name}</bdi>
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {!soldWhole && !packages && <PageTabs as="choice" value={mode} onChange={setMode} tabs={MODES} aria-label="نحوه افزودن" size="sm" className="w-fit" />}
          </div>

          {soldWhole && <p className="text-footnote leading-relaxed text-muted-foreground">{`کل سرور؛ ${SOLD_WHOLE}`}</p>}

          {chosen && packages && (
            <>
              <p className="text-footnote leading-relaxed text-muted-foreground">{SELLS_PACKAGES}</p>
              <PackagePicker inbounds={chosen.inbounds} value={picked[0] ?? null} onChange={(id) => setPicked([id])} serverPages={serverPages} />
            </>
          )}

          {chosen && !soldWhole && !packages && mode === 'all' && (
            <p className="text-footnote leading-relaxed text-muted-foreground">
              {`هر اینباندی که ${serverPages ? 'در صفحه سرور «قابل فروش» باشد' : 'پشتیبانی روی این سرور برای فروش گذاشته باشد'}، حالا و در آینده، جزو این پلن است (الان ${formatNumber(sellableCount)} مورد).`}
            </p>
          )}

          {chosen && !packages && how === 'pick' && (
            <ul className="grid gap-1 sm:grid-cols-2">
              {chosen.inbounds.map((inbound) => {
                const checked = picked.includes(inbound.id)
                return (
                  <li key={inbound.id}>
                    <label
                      className={cn(
                        'flex cursor-pointer items-center gap-2.5 rounded-lg border border-border px-2.5 py-1.5 text-body transition-colors',
                        checked && 'border-selected/60 bg-info-soft/40',
                        !inbound.enabled && 'cursor-not-allowed opacity-50',
                      )}
                    >
                      <Checkbox
                        checked={checked}
                        disabled={!inbound.enabled}
                        onCheckedChange={(value) => setPicked((current) => (value === true ? [...current, inbound.id] : current.filter((id) => id !== inbound.id)))}
                      />
                      <span className="min-w-0 flex-1 truncate" dir="auto">
                        {inboundName(inbound)}
                      </span>
                      <span dir="ltr" className="text-caption text-muted-foreground">
                        {inboundAddress(inbound)}
                      </span>
                    </label>
                  </li>
                )
              })}
              {chosen.inbounds.length === 0 && (
                <li className="text-footnote text-muted-foreground sm:col-span-2">
                  این سرور هنوز اینباندی ندارد؛ {serverPages ? 'از صفحه سرور به‌روزرسانی کنید.' : 'از پشتیبانی بخواهید آن را به‌روزرسانی کند.'}
                </li>
              )}
            </ul>
          )}

          <div className="flex justify-end">
            {/* Held, not disabled, while there is nothing to add: just pressed, it keeps the focus. */}
            <Button variant="secondary" size="sm" icon={Plus} onClick={add} aria-disabled={!canAdd}>
              افزودن به پلن
            </Button>
          </div>
        </div>
      ) : (
        <p ref={allAdded} tabIndex={-1} className="rounded-sm text-footnote text-muted-foreground outline-none focus-visible:focus-ring">
          همه سرورها به این پلن اضافه شده‌اند.
        </p>
      )}
    </FieldGroup>
  )
}

/** Why a package cannot be picked now; null when it can: gone from its panel, or not on sale (the server page's switch). */
function packageHeld(inbound: PlanInboundRef, serverPages: boolean): string | null {
  if (!inbound.enabled) return 'دیگر روی پنل نیست.'
  if (!inbound.is_selectable) return serverPages ? 'در صفحه سرور برای فروش علامت نخورده است.' : 'پشتیبانی آن را برای فروش نگذاشته است.'
  return null
}

interface PackagePickerProps {
  inbounds: PlanInboundRef[]
  value: number | null
  onChange: (id: number) => void
  serverPages: boolean
}

/**
 * A package server's packages as one choice (a radio group: arrows move the pick, Tab leaves), each with its terms —
 * what the plan's must be — and its price on the panel. One that cannot be sold now stays in its place, said so and held
 * (`aria-disabled`): the arrows pass it by.
 */
function PackagePicker({ inbounds, value, onChange, serverPages }: PackagePickerProps) {
  const label = useId()
  const unsold = new Set(inbounds.filter((inbound) => packageHeld(inbound, serverPages) !== null).map((inbound) => inbound.id))
  const choice = useRadioGroup({ values: inbounds.map((inbound) => inbound.id), value, onChange, held: (id) => unsold.has(id) })

  if (inbounds.length === 0) {
    return <p className="text-footnote text-muted-foreground">این سرور هنوز پکیجی ندارد؛ {serverPages ? 'از صفحه سرور به‌روزرسانی کنید.' : 'از پشتیبانی بخواهید آن را به‌روزرسانی کند.'}</p>
  }

  return (
    <div className="grid gap-1.5">
      <span id={label} className="text-footnote font-medium">
        پکیج
      </span>
      <div {...choice.group} aria-labelledby={label} className="grid gap-2">
        {inbounds.map((inbound) => {
          const held = packageHeld(inbound, serverPages)
          const selected = held === null && inbound.id === value
          return (
            <button
              key={inbound.id}
              {...choice.radio(inbound.id)}
              className={cn(
                'grid gap-0.5 rounded-lg border px-3 py-2 text-start transition-colors duration-150 outline-none focus-visible:focus-ring',
                selected ? 'border-selected bg-info-soft/40' : held === null ? 'border-border bg-card hover:bg-fill' : 'cursor-not-allowed border-border bg-card text-muted-foreground',
              )}
            >
              <bdi className="text-body font-medium">{inboundName(inbound)}</bdi>
              {inbound.package && <span className="text-footnote text-muted-foreground">{packageTerms(inbound.package)}</span>}
              {inbound.package?.price != null && (
                <span className="text-caption text-muted-foreground">
                  قیمت در پنل:{' '}
                  <bdi dir="ltr" className="break-all tabular">
                    {inbound.package.price}
                  </bdi>
                </span>
              )}
              {held && <span className="text-caption text-warning">{held}</span>}
            </button>
          )
        })}
      </div>
    </div>
  )
}
