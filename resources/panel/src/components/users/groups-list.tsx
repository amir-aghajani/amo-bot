import { useState } from 'react'
import { Plus, Tags } from 'lucide-react'
import { EmptyState } from '@/components/empty-state'
import { InfoBadge } from '@/components/info-tip'
import { ListView, RowTitleButton } from '@/components/list-view'
import { EditorModal, useEditor } from '@/components/row-editor'
import { SectionActions } from '@/components/sectioned-page'
import { ActionsHead, EditMenu, OrderCell, OrderHead, RemoveConfirm } from '@/components/sortable-list'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { AGENT_PRICING_HINT, GroupForm, WithReferralsMark } from '@/components/users/group-form'
import { api } from '@/lib/api'
import type { CustomerGroupRow } from '@/lib/api-types'
import { formatNumber } from '@/lib/format'
import { customerGroupsQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { useRows } from '@/lib/use-rows'

/** What a group's delete does to the card-to-card cards shown to it (CustomerGroups::delete()), said in its dialog whatever the cards. */
const CARDS_ON_DELETE = 'کارتی از روش‌های کارت به کارت که برای این گروه و گروه‌های دیگر است، بعد از حذف فقط به مشتری‌های آن گروه‌های دیگر نشان داده می‌شود؛ گروهی که تنها گروه یک کارت است حذف نمی‌شود.'

/**
 * The customer groups in the admin's order, with their member counts; a «همکار» group (agent prices) is marked, and so
 * is one its members' referrals join. A delete says what it does to the cards shown to the group among others; one the
 * server refuses — a card-to-card card shown to that group alone — says why in its dialog.
 */
export function GroupsList() {
  const editor = useEditor<CustomerGroupRow>()
  const [removing, setRemoving] = useState<CustomerGroupRow | null>(null)
  // The customers' rows name their groups, in this list's order, and so do the card-to-card cards shown to some: a group
  // renamed, moved or gone shows there too. A «همکار» group's members may go without the perks, so off every loyalty
  // tier: a group switched, or gone, moves the tiers' counts.
  const list = useRows({
    query: customerGroupsQuery,
    list: 'groups',
    reorder: (ids) => api.post('/customer-groups/reorder', { ids }),
    remove: (group) => api.delete(`/customer-groups/${group.id}`),
    invalidates: [queryKeys.users, queryKeys.paymentMethods, queryKeys.loyaltyTiers],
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
            description="گروه‌ها مشتری‌ها را برای شما دسته می‌کنند — VIP، همکاران، یک کمپین — و پیام همگانی را می‌شود فقط برای یک گروه فرستاد. مشتری‌ها را از منوی هر ردیف در لیست «کاربران» به گروه اضافه کنید."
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
                      <InfoBadge variant="info" info={AGENT_PRICING_HINT}>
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

      <EditorModal editor={editor} title={(group) => (group ? `ویرایش «${group.name}»` : 'افزودن گروه')}>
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
        description={(group) => `«${group.name}» حذف می‌شود.`}
        details={(group) => (
          <div className="grid gap-2 text-body text-muted-foreground">
            <p>
              {group.counts.users === 0
                ? 'هیچ مشتری‌ای در این گروه نیست.'
                : group.counts.users === 1
                  ? 'یک مشتری در این گروه است؛ فقط از گروه بیرون می‌آید و حسابش دست نمی‌خورد.'
                  : `${formatNumber(group.counts.users)} مشتری در این گروه هستند؛ فقط از گروه بیرون می‌آیند و حسابشان دست نمی‌خورد.`}
            </p>
            <p>{CARDS_ON_DELETE}</p>
          </div>
        )}
        removed="گروه حذف شد"
        onClose={() => setRemoving(null)}
      />
    </>
  )
}
