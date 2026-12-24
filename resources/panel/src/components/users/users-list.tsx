import { useState } from 'react'
import { queryOptions, useQuery } from '@tanstack/react-query'
import { MessageSquareText, Plus, Search, Tags, Users, Wallet } from 'lucide-react'
import { Balance } from '@/components/balance'
import { MessageDialog } from '@/components/customer/message-dialog'
import { EmptyState } from '@/components/empty-state'
import { FilterSelect } from '@/components/filter-select'
import { InfoTip } from '@/components/info-tip'
import { Dash, ListView, PhoneFacts, RowMenu, SortableHead } from '@/components/list-view'
import { EditorModal, useEditor } from '@/components/row-editor'
import { SearchBox } from '@/components/search-box'
import { useSectionShown } from '@/components/sectioned-page'
import { ActionsHead } from '@/components/sortable-list'
import { StatusBadge } from '@/components/status-badge'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { distinctUserLabel, TelegramChatLink, UserIdentity, userPage } from '@/components/user-identity'
import { AccountChangeConfirm, AccountMenuItems, AdminMark, useAccountChange } from '@/components/users/account-actions'
import { GroupForm } from '@/components/users/group-form'
import { GroupsModal } from '@/components/users/groups-modal'
import { GROUP_WRITES, useGroupAdded } from '@/components/users/new-group'
import { WalletModal } from '@/components/users/wallet-modal'
import { api } from '@/lib/api'
import type { CustomerGroupRow, LoyaltyTiersResponse, UserRole, UserRow, UserSort, UsersResponse, UserStatus } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { idLabel } from '@/lib/direction'
import { formatNumber, timeAgo } from '@/lib/format'
import { customerGroupsQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { USER_STATUS } from '@/lib/statuses'
import { usePagedList } from '@/lib/use-paged-list'
import { cn } from '@/lib/utils'

const STATUSES: (UserStatus | '')[] = ['', 'active', 'banned']

/** The role pill's words: the bot's admins — on the shop's website too, while it lets them in —, or everyone else. */
const ROLES: Record<UserRole, string> = { admin: 'مدیران ربات', customer: 'مشتری‌ها' }

/** What the headers sort the customers by — the list's own order, the newest first, leads. */
const SORTS: UserSort[] = ['joined', 'last_seen', 'balance', 'orders', 'services']

/** The loyalty filter's value for the customers on no tier (the API's `loyalty=none`). */
const NO_TIER = 'none'

/**
 * The loyalty tiers, lowest threshold first, for the «سطح وفاداری» pill: the tiers' page's read under a key of its own,
 * which the orders do not reload (each tier's count of customers is the server summing everyone's spending) — the
 * tiers themselves change with the rewards alone.
 */
const tierChoicesQuery = queryOptions({ queryKey: queryKeys.loyaltyTierChoices, queryFn: () => api.get<LoyaltyTiersResponse>('/loyalty/tiers') })

/**
 * Every customer of the bot or the website, searchable and filterable by status, role, group and loyalty tier — whose
 * column a shop with no tier has not, unless its list is narrowed by one. Beside the group's pill «گروه تازه» makes a
 * group there and then — in the pill's choices at once, the list not narrowed by it. Each name opens the customer's page;
 * the row menu writes to them («ارسال پیام»), bans, gives the admin role, adjusts the wallet and sets the groups.
 */
export function UsersList() {
  const list = usePagedList({
    queryKey: queryKeys.users,
    read: (query) => api.get<UsersResponse>('/users', query),
    list: 'users',
    statuses: STATUSES,
    params: ['role', 'group', 'loyalty'],
    // A tier is named by its id, or none at all.
    ids: ['group', 'loyalty'],
    choices: { role: Object.keys(ROLES), loyalty: [NO_TIER] },
    sorts: SORTS,
    address: '/users',
  })
  const groups = useQuery(customerGroupsQuery)
  const tiers = useQuery(tierChoicesQuery)
  const account = useAccountChange(list.replace)
  const [wallet, setWallet] = useState<UserRow | null>(null)
  const [grouping, setGrouping] = useState<UserRow | null>(null)
  const [messaging, setMessaging] = useState<UserRow | null>(null)
  const adding = useEditor<CustomerGroupRow>()
  const added = useGroupAdded()
  // A row's dialog is the list's: the list's section going out of sight — a link inside one to «گروه‌ها» — closes it
  // (state adjusted during render), rather than leaving it open over the other section.
  const shown = useSectionShown()
  const [wasShown, setWasShown] = useState(shown)
  if (wasShown !== shown) {
    setWasShown(shown)
    if (!shown) {
      setWallet(null)
      setGrouping(null)
      setMessaging(null)
      adding.close()
    }
  }
  // What found nothing, to say what to change: the search, the filters, or both.
  const searched = list.search !== ''
  const inGroup = list.params.group ?? ''
  const onTier = list.params.loyalty ?? ''
  const narrowed = list.filter !== '' || (list.params.role ?? '') !== '' || inGroup !== '' || onTier !== ''
  // A group deleted while the list was narrowed to it (in the groups' section, or since the address was kept) still
  // narrows it: its pill stays, under a name that says so, rather than reading «همه» — or going — over a narrowed list.
  const groupOptions = (groups.data?.groups ?? []).map((row) => ({ value: String(row.id), label: row.name }))
  // The same while the groups are unread, or could not be: the filter is there to clear, under its number.
  if (inGroup !== '' && !groupOptions.some((option) => option.value === inGroup)) groupOptions.push({ value: inGroup, label: groups.data ? 'گروه حذف‌شده' : idLabel(Number(inGroup)) })
  // The tiers lowest threshold first, then those on none; a tier deleted while picked stays as its group's pill does. A
  // shop with no tier has no pill, unless its list is narrowed by one.
  const tierOptions = (tiers.data?.tiers ?? []).map((tier) => ({ value: String(tier.id), label: tier.name }))
  if (onTier !== '' && onTier !== NO_TIER && !tierOptions.some((option) => option.value === onTier)) tierOptions.push({ value: onTier, label: tiers.data ? 'سطح حذف‌شده' : idLabel(Number(onTier)) })
  // The tiers' column: in a shop with tiers, or a list narrowed by one — the tiers not read, while a row is on one.
  const tierColumn = onTier !== '' || (tiers.data ? tiers.data.tiers.length > 0 : list.rows.some((user) => user.loyalty !== null))
  // Who goes without the perks, a tier among them, while «همکارها فقط با قیمت همکاری بخرند» is on: an agent's shop has no agents.
  const withheld = useMainShop() ? 'نماینده‌ها و کاربرهای گروه‌های «همکار»' : 'کاربرهای گروه‌های «همکار»'

  return (
    <>
      <div className="flex flex-wrap items-center gap-2">
        <SearchBox value={list.typed} onChange={list.setTyped} placeholder="نام، نام کاربری، ایمیل، موبایل یا شناسه" aria-label="جستجوی کاربر" />
        <FilterSelect label="وضعیت" value={list.filter} options={STATUSES.map((value) => ({ value, label: value === '' ? 'همه' : USER_STATUS[value].label }))} onChange={list.setFilter} />
        <FilterSelect
          label="نقش"
          value={list.params.role ?? ''}
          options={[{ value: '', label: 'همه' }, ...Object.entries(ROLES).map(([value, label]) => ({ value, label }))]}
          onChange={(value) => list.setParam('role', value)}
        />
        {/* The pill and «گروه تازه» wrap as one; the button shows with no group yet too, the pill coming with the first. */}
        <span className="flex items-center gap-1">
          {groupOptions.length > 0 && <FilterSelect label="گروه" value={inGroup} options={[{ value: '', label: 'همه' }, ...groupOptions]} onChange={(value) => list.setParam('group', value)} />}
          <Button variant="ghost" size="sm" icon={Plus} onClick={adding.create}>
            گروه تازه
          </Button>
        </span>
        {(tierOptions.length > 0 || onTier !== '') && (
          <FilterSelect
            label="سطح وفاداری"
            value={onTier}
            options={[{ value: '', label: 'همه' }, ...tierOptions, { value: NO_TIER, label: 'بدون سطح' }]}
            onChange={(value) => list.setParam('loyalty', value)}
          />
        )}
      </div>

      <ListView
        list={list}
        noun="کاربران"
        unit="کاربر"
        skeletonRows={6}
        empty={
          <EmptyState
            framed
            icon={Users}
            title="هنوز کاربری ثبت نشده است"
            description={
              <>
                اولین کسی که به ربات <bdi dir="ltr">/start</bdi> بزند یا در وب‌سایت ثبت‌نام کند اینجا ظاهر می‌شود.
              </>
            }
          />
        }
        noMatch={
          <EmptyState
            framed
            icon={Search}
            title="کاربری پیدا نشد"
            description={searched ? `با این جستجو${narrowed ? ' و فیلتر' : ''} کسی نیست. عبارت را کوتاه‌تر کنید${narrowed ? ' یا فیلترها را بردارید' : ''}.` : 'با این فیلتر کسی نیست.'}
          />
        }
      >
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>کاربر</TableHead>
              {/* The customer's number — «#12» in the search box is them alone, as every list takes it. Only on the widest
                  screens: below them its room goes to the names. */}
              <TableHead className="hidden 2xl:table-cell">شماره</TableHead>
              {/* A phone held sideways has room for the Telegram id; a tablet, with the rail or the sidebar beside the
                  page, has less: it comes back with the widest columns. */}
              <TableHead className="hidden sm:table-cell md:hidden xl:table-cell">شناسه تلگرام</TableHead>
              <TableHead className="hidden xl:table-cell">موبایل</TableHead>
              <SortableHead list={list} by="balance">
                کیف پول
              </SortableHead>
              <SortableHead list={list} by="services" label="سرویس‌های فعال" className="hidden sm:table-cell">
                سرویس‌ها
              </SortableHead>
              <SortableHead list={list} by="orders" className="hidden xl:table-cell">
                سفارش‌ها
              </SortableHead>
              <TableHead className="hidden xl:table-cell">گروه‌ها</TableHead>
              {tierColumn && (
                <TableHead className="hidden xl:table-cell">
                  <span className="inline-flex items-center gap-1">
                    سطح وفاداری
                    <InfoTip small label="درباره سطح وفاداری">
                      تا وقتی «همکارها فقط با قیمت همکاری بخرند» روشن است، {withheld} سطحی ندارند.
                    </InfoTip>
                  </span>
                </TableHead>
              )}
              <TableHead className="hidden md:table-cell">وضعیت</TableHead>
              <SortableHead list={list} by="last_seen" className="hidden xl:table-cell">
                آخرین بازدید
              </SortableHead>
              <SortableHead list={list} by="joined" className="hidden xl:table-cell">
                عضویت
              </SortableHead>
              <ActionsHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.rows.map((user) => (
              <TableRow key={user.id} className={cn(user.status === 'banned' && 'text-muted-foreground')}>
                <TableCell>
                  <UserIdentity user={user} avatar badge={user.role === 'admin' && <AdminMark />} to={userPage(user.id)} />
                  <PhoneFacts className="ps-10.5">
                    <StatusBadge status={USER_STATUS[user.status]} />
                  </PhoneFacts>
                </TableCell>
                <TableCell className="hidden text-muted-foreground tabular 2xl:table-cell">
                  <span dir="ltr">#{user.id}</span>
                </TableCell>
                <TableCell className="hidden sm:table-cell md:hidden xl:table-cell">
                  {user.telegram_id === null ? (
                    <Dash />
                  ) : (
                    <bdi dir="ltr" className="text-footnote">
                      {user.telegram_id}
                    </bdi>
                  )}
                </TableCell>
                <TableCell className="hidden xl:table-cell">
                  {user.phone ? (
                    <bdi dir="ltr" className="text-footnote">
                      {user.phone}
                    </bdi>
                  ) : user.phone_exempt && user.role !== 'admin' ? (
                    // Excused from the phone rule: never asked for it (the customer's page switches it).
                    <Badge variant="outline" className="font-normal" title="معاف از ارسال شماره موبایل">
                      معاف
                    </Badge>
                  ) : (
                    <Dash />
                  )}
                </TableCell>
                <TableCell>
                  <Balance balance={user.balance} />
                </TableCell>
                <TableCell className="hidden tabular sm:table-cell">
                  {user.counts.subscriptions === 0 ? (
                    <Dash />
                  ) : (
                    <>
                      {formatNumber(user.counts.active_subscriptions)} فعال <span className="text-footnote text-faint">از {formatNumber(user.counts.subscriptions)}</span>
                    </>
                  )}
                </TableCell>
                <TableCell className="hidden tabular xl:table-cell">{user.counts.orders === 0 ? <Dash /> : formatNumber(user.counts.orders)}</TableCell>
                <TableCell className="hidden xl:table-cell">
                  {user.groups.length === 0 ? (
                    <Dash />
                  ) : (
                    <span className="flex max-w-52 flex-wrap gap-1">
                      {user.groups.map((group) => (
                        <Badge key={group.id} variant="outline" className="font-normal">
                          {group.name}
                        </Badge>
                      ))}
                    </span>
                  )}
                </TableCell>
                {tierColumn && (
                  <TableCell className="hidden xl:table-cell">
                    {user.loyalty === null ? (
                      <Dash />
                    ) : (
                      <Badge variant="outline" className="font-normal">
                        {user.loyalty.name}
                      </Badge>
                    )}
                  </TableCell>
                )}
                <TableCell className="hidden md:table-cell">
                  <StatusBadge status={USER_STATUS[user.status]} />
                </TableCell>
                <TableCell className="hidden text-muted-foreground xl:table-cell">{user.last_seen_at ? timeAgo(user.last_seen_at) : <Dash />}</TableCell>
                <TableCell className="hidden text-muted-foreground xl:table-cell">{timeAgo(user.created_at)}</TableCell>
                <TableCell>
                  <RowMenu label={distinctUserLabel(user)}>
                    {user.telegram_id !== null && (
                      <DropdownMenuItem asChild>
                        <TelegramChatLink user={user} />
                      </DropdownMenuItem>
                    )}
                    <DropdownMenuItem onSelect={() => setMessaging(user)}>
                      <MessageSquareText aria-hidden />
                      ارسال پیام
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setWallet(user)}>
                      <Wallet aria-hidden />
                      کیف پول
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => setGrouping(user)}>
                      <Tags aria-hidden />
                      گروه‌ها
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <AccountMenuItems user={user} account={account} />
                  </RowMenu>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ListView>

      <WalletModal user={wallet} onClose={() => setWallet(null)} onChanged={list.replace} />
      <MessageDialog customer={messaging} onClose={() => setMessaging(null)} />
      <GroupsModal
        user={grouping}
        // The groups' counts move, and with a «همکار» group the tiers' (agents without perks); a group that takes referrals
        // in changes other rows than theirs.
        invalidates={[queryKeys.customerGroups, queryKeys.loyaltyTiers, queryKeys.users]}
        onClose={() => setGrouping(null)}
        onSaved={(user) => {
          list.replace(user)
          setGrouping(null)
        }}
      />

      {/* The groups section's form; the group made is offered by the pill, nobody in it yet: the list stays as it is. */}
      <EditorModal editor={adding} title={() => 'افزودن گروه'}>
        {() => (
          <GroupForm
            group={null}
            invalidates={GROUP_WRITES}
            onCancel={adding.close}
            onSaved={(group) => {
              added(group)
              adding.close()
            }}
          />
        )}
      </EditorModal>

      <AccountChangeConfirm account={account} />
    </>
  )
}
