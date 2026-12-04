import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { RuleForm } from '@/components/cashback/rule-form'
import type { CashbackRuleResponse, CustomerGroupResponse, CustomerGroupsResponse, PaymentMethodsResponse } from '@/lib/api-types'
import { providers, until } from '@/test/render'
import { groupRow } from '@/test/rows'
import { json, server } from '@/test/server'

/*
 * A cashback rule's form (components/cashback/rule-form): its customer group is made there and then too («گروه تازه»,
 * under the select) — Enter adds the group, not the rule —, picked in the select at once, and the rule's save sends it;
 * a name typed and not added holds the rule's save until it is added or given up.
 */

const VIP = groupRow()
const FAMILY = groupRow({ id: 5, name: 'خانواده', sort: 2, counts: { users: 0 } })

describe('a cashback rule’s group', () => {
  it('is made there and then — not the rule’s save —, picked at once, and sent with the rule', async () => {
    server()
      .on('GET', '/api/admin/customer-groups', json({ groups: [VIP] } satisfies CustomerGroupsResponse))
      .on('GET', '/api/admin/payment-methods', json({ methods: [] } satisfies PaymentMethodsResponse))
    const onSaved = vi.fn()
    render(<RuleForm rule={null} invalidates={[]} onSaved={onSaved} onCancel={vi.fn()} />, { wrapper: providers().wrapper })
    const group = screen.getByRole('combobox', { name: 'گروه مشتری' })
    expect(group.textContent).toBe('همه مشتری‌ها')
    server()
      .on('POST', '/api/admin/customer-groups', json({ group: FAMILY } satisfies CustomerGroupResponse, 201))
      .on('GET', '/api/admin/customer-groups', json({ groups: [VIP, FAMILY] } satisfies CustomerGroupsResponse))
      .on(
        'POST',
        '/api/admin/cashback/rules',
        json(
          { rule: { id: 4, percent: 5, order_types: ['purchase', 'renewal'], customer_group: { id: 5, name: 'خانواده' }, payment_method: null, enabled: true } } satisfies CashbackRuleResponse,
          201,
        ),
      )

    fireEvent.click(await screen.findByRole('button', { name: 'گروه تازه' }))
    const name = screen.getByRole('textbox', { name: 'نام گروه تازه' })
    fireEvent.change(name, { target: { value: 'خانواده' } })
    expect(fireEvent.keyDown(name, { key: 'Enter' })).toBe(false)

    await until(() => expect(group.textContent).toBe('خانواده'))
    expect(server().sent('POST', '/api/admin/cashback/rules')).toEqual([])
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'گروه تازه' }))

    fireEvent.change(screen.getByLabelText('درصد کش‌بک'), { target: { value: '5' } })
    fireEvent.click(screen.getByRole('button', { name: 'افزودن قانون' }))

    await until(() => expect(onSaved).toHaveBeenCalledTimes(1))
    expect(server().sent('POST', '/api/admin/cashback/rules')[0]?.body).toEqual({ percent: '5', order_types: ['purchase', 'renewal'], customer_group_id: 5, payment_method_id: null })
  })

  it('typed and not added, holds the rule’s save — the focus back in its name —; given up, the rule goes for everyone', async () => {
    server()
      .on('GET', '/api/admin/customer-groups', json({ groups: [VIP] } satisfies CustomerGroupsResponse))
      .on('GET', '/api/admin/payment-methods', json({ methods: [] } satisfies PaymentMethodsResponse))
      .on(
        'POST',
        '/api/admin/cashback/rules',
        json({ rule: { id: 4, percent: 5, order_types: ['purchase', 'renewal'], customer_group: null, payment_method: null, enabled: true } } satisfies CashbackRuleResponse, 201),
      )
    const onSaved = vi.fn()
    render(<RuleForm rule={null} invalidates={[]} onSaved={onSaved} onCancel={vi.fn()} />, { wrapper: providers().wrapper })
    // Something to save: the submit is not held for want of a change.
    fireEvent.change(screen.getByLabelText('درصد کش‌بک'), { target: { value: '5' } })

    fireEvent.click(await screen.findByRole('button', { name: 'گروه تازه' }))
    const name = screen.getByRole('textbox', { name: 'نام گروه تازه' })
    fireEvent.change(name, { target: { value: 'VIP ۲' } })
    fireEvent.click(screen.getByRole('button', { name: 'افزودن قانون' }))

    expect(document.activeElement).toBe(name)
    expect(screen.getByText('گروه «VIP ۲» هنوز اضافه نشده؛ «افزودن» یا «انصراف» را بزنید.')).toBeTruthy()
    expect(server().sent('POST', '/api/admin/cashback/rules')).toEqual([])
    expect(onSaved).not.toHaveBeenCalled()

    fireEvent.click(within(screen.getByRole('group', { name: 'نام گروه تازه' })).getByRole('button', { name: 'انصراف' }))
    fireEvent.click(screen.getByRole('button', { name: 'افزودن قانون' }))
    await until(() => expect(onSaved).toHaveBeenCalledTimes(1))
    expect(server().sent('POST', '/api/admin/cashback/rules')[0]?.body).toEqual({ percent: '5', order_types: ['purchase', 'renewal'], customer_group_id: null, payment_method_id: null })
    expect(server().sent('POST', '/api/admin/customer-groups')).toEqual([])
  })
})
