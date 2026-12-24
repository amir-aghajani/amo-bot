import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Ban, EyeOff, Handshake, HardDrive, Pencil, Play, Search, Store, UserX } from 'lucide-react'
import { toast } from 'sonner'
import { useOpenShop, type ShopLink } from '@/apps/admin/owner'
import { StandingBadge, SUSPENDED_SALES } from '@/components/agency/agency-standing'
import { AgentBotName } from '@/components/agency/agent-bot-name'
import { AgentModal, TrafficModal } from '@/components/agency/agent-modal'
import { HiddenModal } from '@/components/agency/hidden-modal'
import { agencyLevelsQuery } from '@/components/agency/queries'
import { CUSTOMER_NOTE } from '@/components/agency/reject-modal'
import { Balance } from '@/components/balance'
import { ConfirmModal } from '@/components/confirm-modal'
import { EmptyState } from '@/components/empty-state'
import { FilterSelect } from '@/components/filter-select'
import { Dash, ListView, PhoneFacts, RowMenu, RowTitleButton, SortableHead } from '@/components/list-view'
import { SearchBox } from '@/components/search-box'
import { ActionsHead } from '@/components/sortable-list'
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { distinctUserLabel, UserIdentity, userLabel, userPage } from '@/components/user-identity'
import { api } from '@/lib/api'
import type { AgentRow, AgentSort, AgentsResponse } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { formatMoney, formatNumber, formatPricePerGb, formatTrafficBalance } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { usePagedList } from '@/lib/use-paged-list'

/** What the headers sort the agents by — the list's own order, the newest first, leads. */
const SORTS: AgentSort[] = ['joined', 'balance', 'traffic', 'sold']

/**
 * The agents, filterable by level: their bot, its traffic, its selling (stopped, or an end near) and sales, and their
 * balance. The row menu changes their terms (an end and a monthly minimum among them), adjusts their traffic, keeps
 * servers and plans from their shop, stops or lets go their selling, opens their shop or ends their agency.
 */
export function AgentsList() {
  const list = usePagedList({
    queryKey: queryKeys.agents,
    read: (query) => api.get<AgentsResponse>('/agency/agents', query),
    list: 'agents',
    params: ['level'],
    ids: ['level'],
    sorts: SORTS,
    address: '/agents/list',
  })
  const levels = useQuery(agencyLevelsQuery)
  const [editing, setEditing] = useState<AgentRow | null>(null)
  const [traffic, setTraffic] = useState<AgentRow | null>(null)
  const [revoking, setRevoking] = useState<AgentRow | null>(null)
  const [hiding, setHiding] = useState<AgentRow | null>(null)
  const [suspending, setSuspending] = useState<AgentRow | null>(null)
  // An agent's shop, at its address: opened here (every unsaved draft dropped — the program's settings on this page's
  // other section too —, asked first), or in a new tab as any link.
  const { link: shopLink } = useOpenShop()
  // An agent is a customer of the main bot: their page is there, while the main bot's shop is the one open.
  const mainShop = useMainShop()

  // Refused (a note too long, ended meanwhile), the dialog says why. The program's numbers and each level's count one
  // agent fewer, and a renewal request of theirs still waiting is closed with it.
  const revoke = useMutation({
    mutationFn: ({ agent, note }: { agent: AgentRow; note: string }) => api.post(`/agency/agents/${agent.id}/revoke`, { note }),
    onSuccess: (_result, { agent }) => {
      toast.success('نمایندگی لغو شد')
      list.remove(agent.id)
      setRevoking(null)
    },
    meta: { quiet: true, invalidates: [queryKeys.agency, queryKeys.agencyLevels, queryKeys.agencyRequests] },
  })

  // The agent's selling stopped by hand (their bot and services run on), and let go again — each told to the agent.
  const suspend = useMutation({
    mutationFn: ({ agent, note }: { agent: AgentRow; note: string }) => api.post(`/agency/agents/${agent.id}/suspend`, { note }),
    onSuccess: (result) => {
      toast.success('فروش نماینده متوقف شد')
      list.replace(result.agent)
      setSuspending(null)
    },
    meta: { quiet: true },
  })
  const resume = useMutation({
    mutationFn: (agent: AgentRow) => api.post(`/agency/agents/${agent.id}/resume`),
    onSuccess: (result) => {
      toast.success('فروش نماینده دوباره باز شد')
      list.replace(result.agent)
    },
  })

  return (
    <>
      <div className="flex flex-wrap items-center gap-2">
        <SearchBox value={list.typed} onChange={list.setTyped} placeholder="نام، نام کاربری یا شناسه تلگرام" aria-label="جستجوی نماینده" />
        <FilterSelect
          label="سطح"
          value={list.params.level ?? ''}
          options={[{ value: '', label: 'همه' }, ...(levels.data?.levels ?? []).map((level) => ({ value: String(level.id), label: level.name }))]}
          onChange={(value) => list.setParam('level', value)}
        />
      </div>
      <ListView
        list={list}
        noun="نماینده‌ها"
        unit="نماینده"
        empty={<EmptyState framed icon={Handshake} title="هنوز نماینده‌ای ندارید" description="با تایید اولین درخواست نمایندگی، نماینده اینجا می‌آید." />}
        noMatch={<EmptyState framed icon={Search} title="نماینده‌ای پیدا نشد" description="با این جستجو یا سطح کسی نیست." />}
      >
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>نماینده</TableHead>
              <SortableHead list={list} by="traffic" label="حجم ربات">
                ربات
              </SortableHead>
              <TableHead className="hidden md:table-cell">سطح</TableHead>
              <SortableHead list={list} by="balance" className="hidden md:table-cell">
                موجودی
              </SortableHead>
              <SortableHead list={list} by="sold" className="hidden lg:table-cell">
                فروش ربات
              </SortableHead>
              <ActionsHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.rows.map((agent) => (
              <TableRow key={agent.id}>
                <TableCell>
                  <UserIdentity user={agent.user} status={agent.status} to={mainShop ? userPage(agent.id) : undefined} />
                  {/* The level's column is the menu's first item on a phone: its words here. */}
                  <PhoneFacts>
                    <span>
                      <bdi>{agent.level.name}</bdi> · {formatPricePerGb(agent.level.price_per_gb)}
                    </span>
                  </PhoneFacts>
                </TableCell>
                <TableCell className="whitespace-normal">
                  {agent.bot ? (
                    <div className="grid">
                      <AgentBotName bot={agent.bot} /> <span className="text-footnote text-muted-foreground">حجم: {formatTrafficBalance(agent.bot.traffic_balance)}</span>
                      {(agent.hidden.servers > 0 || agent.hidden.plans > 0) && (
                        <span className="text-footnote text-muted-foreground">
                          پنهان: {formatNumber(agent.hidden.servers)} سرور، {formatNumber(agent.hidden.plans)} پلن
                        </span>
                      )}
                      {agent.standing && <StandingBadge standing={agent.standing} />}
                    </div>
                  ) : (
                    <Dash />
                  )}
                </TableCell>
                <TableCell className="hidden whitespace-normal md:table-cell">
                  <RowTitleButton onClick={() => setEditing(agent)}>{agent.level.name}</RowTitleButton>
                  <span className="block text-footnote text-muted-foreground">{formatPricePerGb(agent.level.price_per_gb)}</span>
                </TableCell>
                <TableCell className="hidden whitespace-nowrap md:table-cell">
                  <div className="grid">
                    <Balance balance={agent.balance} />
                    {Number(agent.credit_limit) > 0 && <span className="text-footnote text-muted-foreground">اعتبار {formatMoney(agent.credit_limit)}</span>}
                  </div>
                </TableCell>
                <TableCell className="hidden lg:table-cell">
                  <div className="grid">
                    <span className="whitespace-nowrap tabular">{formatNumber(agent.counts.sold)} سرویس</span>
                    <span className="text-footnote text-muted-foreground">
                      {formatNumber(agent.counts.active)} فعال · {formatNumber(agent.counts.customers)} مشتری
                    </span>
                  </div>
                </TableCell>
                <TableCell>
                  <RowMenu label={distinctUserLabel(agent.user)}>
                    <DropdownMenuItem onSelect={() => setEditing(agent)}>
                      <Pencil aria-hidden />
                      سطح، اعتبار و شرایط فروش
                    </DropdownMenuItem>
                    {agent.bot && (
                      <DropdownMenuItem onSelect={() => setTraffic(agent)}>
                        <HardDrive aria-hidden />
                        حجم
                      </DropdownMenuItem>
                    )}
                    {agent.bot && (
                      <DropdownMenuItem onSelect={() => setHiding(agent)}>
                        <EyeOff aria-hidden />
                        سرورها و پلن‌های پنهان
                      </DropdownMenuItem>
                    )}
                    {agent.standing && agent.standing.suspension?.reason !== 'manual' && (
                      <DropdownMenuItem
                        onSelect={() => {
                          suspend.reset()
                          setSuspending(agent)
                        }}
                      >
                        <Ban aria-hidden />
                        توقف فروش
                      </DropdownMenuItem>
                    )}
                    {agent.standing?.suspension && agent.standing.suspension.reason !== 'expired' && (
                      <DropdownMenuItem disabled={resume.isPending} onSelect={() => resume.mutate(agent)}>
                        <Play aria-hidden />
                        ادامه فروش
                      </DropdownMenuItem>
                    )}
                    {agent.bot && <ShopItem link={shopLink(agent.bot.id)} />}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem variant="destructive" onSelect={() => setRevoking(agent)}>
                      <UserX aria-hidden />
                      لغو نمایندگی
                    </DropdownMenuItem>
                  </RowMenu>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ListView>

      <AgentModal
        // The row as the list has it now, for a form that follows it; one no longer listed stays as it was opened.
        agent={list.rows.find((agent) => agent.id === editing?.id) ?? editing}
        onClose={() => setEditing(null)}
        onSaved={(agent) => {
          list.replace(agent)
          setEditing(null)
        }}
      />
      <TrafficModal
        agent={traffic}
        onClose={() => setTraffic(null)}
        onSaved={(agent) => {
          list.replace(agent)
          setTraffic(agent)
        }}
      />
      <HiddenModal
        agent={hiding}
        onClose={() => setHiding(null)}
        onSaved={(agent) => {
          list.replace(agent)
          setHiding(null)
        }}
      />
      <ConfirmModal
        open={suspending !== null}
        onClose={() => {
          suspend.reset()
          setSuspending(null)
        }}
        title="توقف فروش"
        description={
          suspending
            ? `تا خودتان «ادامه فروش» را نزنید، در ربات ${userLabel(suspending.user)} ${SUSPENDED_SALES} تازه انجام نمی‌شود. ربات، پنل و سرویس‌های فعلی مشتری‌هایش کار می‌کنند و خودش هم می‌تواند حجم بخرد. به او خبر داده می‌شود.`
            : undefined
        }
        confirmLabel="توقف فروش"
        destructive
        pending={suspend.isPending}
        note={CUSTOMER_NOTE}
        failure={suspend.error}
        onConfirm={(note) => suspending && suspend.mutate({ agent: suspending, note })}
      />
      <ConfirmModal
        open={revoking !== null}
        onClose={() => {
          revoke.reset()
          setRevoking(null)
        }}
        title="لغو نمایندگی"
        description={
          revoking
            ? `ربات ${userLabel(revoking.user)} خاموش می‌شود و ورودش به پنل تمام می‌شود؛ اگر بدهکار باشد، بدهی‌اش می‌ماند. فروشگاه و حجمش نگه داشته می‌شود و با نماینده شدن دوباره برمی‌گردد. به او خبر داده می‌شود.`
            : undefined
        }
        confirmLabel="لغو نمایندگی"
        destructive
        pending={revoke.isPending}
        note={CUSTOMER_NOTE}
        failure={revoke.error}
        onConfirm={(note) => revoking && revoke.mutate({ agent: revoking, note })}
      />
    </>
  )
}

/** «باز کردن فروشگاه» in a row's menu: the agent's shop as a real link (useOpenShop's `link`). */
function ShopItem({ link: { onSelect, ...anchor } }: { link: ShopLink }) {
  return (
    <DropdownMenuItem asChild onSelect={onSelect}>
      <a {...anchor}>
        <Store aria-hidden />
        باز کردن فروشگاه
      </a>
    </DropdownMenuItem>
  )
}
