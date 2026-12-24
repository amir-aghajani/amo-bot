import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Plus, Tags } from 'lucide-react'
import { EmptyState } from '@/components/empty-state'
import { InfoBadge } from '@/components/info-tip'
import { ListView, RowTitleButton } from '@/components/list-view'
import { EditorModal, useEditor } from '@/components/row-editor'
import { SectionActions, useSectionShown } from '@/components/sectioned-page'
import { ActionsHead, EditMenu, OrderCell, OrderHead, RemoveConfirm } from '@/components/sortable-list'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { agentPricingHint, GroupForm, WithReferralsMark } from '@/components/users/group-form'
import { GROUP_WRITES } from '@/components/users/new-group'
import { api } from '@/lib/api'
import type { CashbackRulesResponse, CustomerGroupRow } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { isolate } from '@/lib/direction'
import { formatNumber } from '@/lib/format'
import { customerGroupsQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { useRows } from '@/lib/use-rows'

/** What a group's delete does to the card-to-card cards shown to it (CustomerGroups::delete()), said in its dialog whatever the cards. */
const CARDS_ON_DELETE = 'کارتی از روش‌های کارت به کارت که برای این گروه و گروه‌های دیگر است، بعد از حذف فقط به مشتری‌های آن گروه‌های دیگر نشان داده می‌شود؛ گروهی که تنها گروه یک کارت است حذف نمی‌شود.'

/** What the cashback earned so far keeps, whatever the delete takes of the rules. */
const CASHBACK_KEPT = 'کش‌بکی که سفارش‌ها تا امروز گرفته‌اند سر جایش می‌ماند.'

/**
 * What a group's delete does to the cashback rules for its members alone — the database deletes them with it
 * (`cashback_rules.customer_group_id`) —: how many, once the rules are read; while they are not (or could not be), that
 * its rules go, whatever they are. Nothing for a group no rule names.
 */
function cashbackOnDelete(rules: number | undefined): string | null {
  if (rules === 0) return null
  if (rules === undefined) return `قانون‌های کش‌بک این گروه هم حذف می‌شوند؛ ${CASHBACK_KEPT}`
  return rules === 1 ? `قانون کش‌بک این گروه هم حذف می‌شود؛ ${CASHBACK_KEPT}` : `${formatNumber(rules)} قانون کش‌بک این گروه هم حذف می‌شوند؛ ${CASHBACK_KEPT}`
}

/**
 * The customer groups in the admin's order, with their member counts; a «همکار» group (agent prices) is marked, and so
 * is one its members' referrals join. A delete says what it does to the cards shown to the group among others and to
 * the cashback rules for its members, which go with it; one the server refuses — a card-to-card card shown to that
 * group alone — says why in its dialog.
 */
export function GroupsList() {
  const editor = useEditor<CustomerGroupRow>()
  const mainShop = useMainShop()
  const [removing, setRemoving] = useState<CustomerGroupRow | null>(null)
  // The cashback rules — the cashback page's read, under its key and in its shape, kept live by the rewards' changes —,
  // so a delete's dialog counts those of the group at once; unread, or failed, it says they go whatever they are. Read
  // only while the groups' section is on screen: the users page keeps it mounted, hidden, beside the customers' list.
  const shown = useSectionShown()
  const cashback = useQuery({ queryKey: queryKeys.cashbackRules, queryFn: () => api.get<CashbackRulesResponse>('/cashback/rules'), enabled: shown })
  const rulesOf = (group: CustomerGroupRow) => (cashback.data === undefined || cashback.isError ? undefined : cashback.data.rules.filter((rule) => rule.customer_group?.id === group.id).length)
  // The customers' rows name their groups, in this list's order, and so do the card-to-card cards shown to some: a group
  // renamed, moved or gone shows there too. A «همکار» group's members may go without the perks, so off every loyalty
  // tier: a group switched, or gone, moves the tiers' counts. The cashback rules name a group, and go with it.
  const list = useRows({
    query: customerGroupsQuery,
    list: 'groups',
    reorder: (ids) => api.post('/customer-groups/reorder', { ids }),
    remove: (group) => api.delete(`/customer-groups/${group.id}`),
    invalidates: GROUP_WRITES,
  })

  const add = (variant: 'default' | 'secondary') => (
    <Button variant={variant} icon={Plus} onClick={editor.create}>
      افزودن گروه
    </Button>
  )

  return (
    <>
      <SectionActions>{add('default')}</SectionActions>

      <ListView
        list={list}
        noun="گروه‌ها"
        empty={
          <EmptyState
            framed
            icon={Tags}
            title="هنوز گروهی ندارید"
            description="مشتری‌ها را برای خودتان دسته‌بندی کنید: VIP، همکاران یا یک کمپین. پیام همگانی را می‌شود فقط برای یک گروه فرستاد. مشتری‌ها را از منوی هر ردیف در لیست «کاربران» به گروه اضافه کنید."
            action={add('secondary')}
          />
        }
      >
        <Table>
          <TableHeader>
            <TableRow>
              <OrderHead />
              <TableHead>گروه</TableHead>
              <TableHead>مشتری‌ها</TableHead>
              <ActionsHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.rows.map((group, index) => (
              <TableRow key={group.id}>
                <OrderCell list={list} index={index} label={group.name} />
                <TableCell>
                  <span className="flex flex-wrap items-center gap-2">
                    <RowTitleButton onClick={() => editor.edit(group)}>{group.name}</RowTitleButton>
                    {group.agent_pricing && (
                      <InfoBadge variant="info" info={agentPricingHint(mainShop)}>
                        همکار
                      </InfoBadge>
                    )}
                    {group.with_referrals && <WithReferralsMark />}
                  </span>
                </TableCell>
                <TableCell className="tabular">{formatNumber(group.counts.users)}</TableCell>
                <TableCell>
                  <EditMenu label={group.name} onEdit={() => editor.edit(group)} onRemove={() => setRemoving(group)} />
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ListView>

      <EditorModal editor={editor} rows={list.rows} title={(group) => (group ? `ویرایش «${isolate(group.name)}»` : 'افزودن گروه')}>
        {(group) => (
          <GroupForm
            group={group}
            invalidates={list.invalidates}
            onCancel={editor.close}
            onSaved={(saved) => {
              list.upsert(saved)
              editor.close()
            }}
          />
        )}
      </EditorModal>

      <RemoveConfirm
        row={removing}
        remove={list.remove}
        title="حذف گروه"
        description={(group) => `«${isolate(group.name)}» حذف می‌شود.`}
        details={(group) => {
          const cashbackWords = cashbackOnDelete(rulesOf(group))
          return (
            <div className="grid gap-2 text-body text-muted-foreground">
              <p>
                {group.counts.users === 0
                  ? 'هیچ مشتری‌ای در این گروه نیست.'
                  : group.counts.users === 1
                    ? 'یک مشتری در این گروه است؛ فقط از گروه بیرون می‌آید و حسابش دست نمی‌خورد.'
                    : `${formatNumber(group.counts.users)} مشتری در این گروه هستند؛ فقط از گروه بیرون می‌آیند و حسابشان دست نمی‌خورد.`}
              </p>
              {cashbackWords !== null && <p>{cashbackWords}</p>}
              <p>{CARDS_ON_DELETE}</p>
            </div>
          )
        }}
        removed="گروه حذف شد"
        onClose={() => setRemoving(null)}
      />
    </>
  )
}
