import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { refundExample, WalletSection } from '@/components/bot/settings/wallet-section'
import type { BotSettingsSaved } from '@/lib/api-types'
import { formatMoney } from '@/lib/format'
import { providers, until } from '@/test/render'
import { botSettingsRow } from '@/test/rows'
import { json, refusal, server } from '@/test/server'

/*
 * The wallet's section of the bot settings (components/bot/settings/wallet-section): the top-up amounts — the amounts
 * offered are kept as the server keeps them, each once, smallest first, so the same list typed in another order or
 * spacing is no change, and another list is —, then «بازگشت وجه», what a deleted service gives back: the rule, each
 * saying what it means, the fee, and an example worked out by them, saved as a group of its own.
 */

const presets = (typed: string) => fireEvent.change(screen.getByLabelText('مبلغ‌های پیشنهادی (تومان)'), { target: { value: typed } })

/** The top-ups card's «ذخیره» (the refunds card has its own after it). */
const saveButton = () => screen.getAllByRole('button', { name: 'ذخیره' })[0]!

describe('the top-up amounts', () => {
  it('typed in another order, spacing or digits, are no change; another list is', () => {
    render(<WalletSection settings={botSettingsRow({ topup_presets: [50000, 100000] })} />, { wrapper: providers().wrapper })

    presets('۱۰۰۰۰۰،50000  50,000')
    expect(screen.queryByText('تغییرات ذخیره نشده')).toBeNull()
    expect(saveButton().getAttribute('aria-disabled')).toBe('true')

    presets('50000, 200000')
    expect(screen.getByText('تغییرات ذخیره نشده')).toBeTruthy()
  })
})

describe('the random amounts and the card top-up’s random sum', () => {
  it('are fields of their own, saved with the rest of the group, each saying what it does', async () => {
    const PATH = '/api/admin/bot/settings/wallet'
    server().on('PUT', PATH, json({ settings: botSettingsRow({ topup_random_count: 3, topup_unique_max: 500 }) } satisfies BotSettingsSaved))
    render(<WalletSection settings={botSettingsRow()} />, { wrapper: providers().wrapper })

    expect(screen.getByRole('group', { name: 'دکمه‌های مبلغ تصادفی' })).toBeTruthy()
    expect(screen.getByText(/هیچ‌کدام تکراری یا برابر یک مبلغ پیشنهادی نیست/)).toBeTruthy()
    expect(screen.getByText(/0 یعنی خاموش. روشن که باشد، به هر شارژ کیف پول با کارت به کارت مبلغی تصادفی/)).toBeTruthy()

    fireEvent.change(screen.getByLabelText('تعداد دکمه‌ها'), { target: { value: '3' } })
    fireEvent.change(screen.getByLabelText('گرد کردن (تومان)'), { target: { value: '5000' } })
    fireEvent.change(screen.getByLabelText('مبلغ تصادفی افزوده به شارژ کارت به کارت (تومان)'), { target: { value: '500' } })
    expect(screen.getByText('= ۵٬۰۰۰ تومان')).toBeTruthy()
    expect(screen.getByText(/مبلغی تصادفی بین ۱ تا ۵۰۰ تومان اضافه می‌شود/)).toBeTruthy()
    fireEvent.click(saveButton())

    await until(() => expect(server().sent('PUT', PATH)).toHaveLength(1))
    expect(server().sent('PUT', PATH)[0]?.body).toEqual({
      topup_min: '10000',
      topup_presets: '50000, 100000',
      topup_random_count: '3',
      topup_random_min: '50000',
      topup_random_max: '500000',
      topup_random_round: '5000',
      topup_unique_max: '500',
    })
  })

  it('write their bounds and the numbers to type in Latin digits, as the owner types them', () => {
    render(<WalletSection settings={botSettingsRow({ topup_random_round: 0 })} />, { wrapper: providers().wrapper })

    expect(screen.getByText('0 یعنی بدون دکمه تصادفی؛ حداکثر 8.')).toBeTruthy()
    expect(screen.getByText('مثلا 1000 یعنی مبلغ‌ها هزار تومانی گرد می‌شوند.')).toBeTruthy()
    expect(screen.getByText(/^0 یعنی خاموش\. .* مبلغی تصادفی \(تا 9999 تومان\) اضافه می‌شود/)).toBeTruthy()
  })
})

describe('what a deleted service gives back', () => {
  const PATH = '/api/admin/bot/settings/refunds'
  const basis = () => screen.getByRole('combobox', { name: 'مبنای محاسبه' })

  it('says what the rule means, works out an example by the rule and fee typed, and saves them as a group of their own', async () => {
    server().on('PUT', PATH, json({ settings: botSettingsRow({ refund_basis: 'traffic', refund_fee_percent: 10 }) } satisfies BotSettingsSaved))
    render(<WalletSection settings={botSettingsRow()} />, { wrapper: providers().wrapper })

    expect(basis().textContent).toBe('کمتر حجم و زمان باقی‌مانده')
    expect(screen.getByText(/هر کدام کمتر است حساب می‌شود/)).toBeTruthy()
    expect(screen.getByText(/۴۰٪ از مبلغ: ۸۰٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد/)).toBeTruthy()

    fireEvent.keyDown(basis(), { key: 'Enter' })
    fireEvent.click(await screen.findByRole('option', { name: 'فقط حجم باقی‌مانده' }))
    fireEvent.change(screen.getByLabelText('کسر کارمزد (٪)'), { target: { value: '۱۰' } })
    expect(screen.getByText(/فقط حجم مصرف‌نشده حساب می‌شود/)).toBeTruthy()
    expect(screen.getByText(/۶۰٪ از مبلغ، منهای ۱۰٪ کارمزد: ۱۰۸٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد/)).toBeTruthy()
    fireEvent.click(screen.getAllByRole('button', { name: 'ذخیره' })[1]!)

    await until(() => expect(server().sent('PUT', PATH)).toHaveLength(1))
    expect(server().sent('PUT', PATH)[0]?.body).toEqual({ refund_basis: 'traffic', refund_fee_percent: '۱۰' })
    expect(server().sent('PUT', '/api/admin/bot/settings/wallet')).toHaveLength(0)
  })

  it('works the example out in whole numbers, as the server does — 40٪ less an 80٪ fee is 16٬000, never 15٬999', () => {
    render(<WalletSection settings={botSettingsRow()} />, { wrapper: providers().wrapper })

    fireEvent.change(screen.getByLabelText('کسر کارمزد (٪)'), { target: { value: '80' } })
    expect(screen.getByText(/۴۰٪ از مبلغ، منهای ۸۰٪ کارمزد: ۱۶٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد/)).toBeTruthy()

    // Every rule and fee: 200٬000 × share × (100 − fee) ÷ 10٬000, rounded down once.
    for (const rule of ['both', 'time', 'traffic'] as const) {
      for (let fee = 0; fee <= 100; fee++) {
        const share = rule === 'traffic' ? 60 : 40
        const back = Math.floor((200_000 * share * (100 - fee)) / 10_000)
        expect(refundExample(rule, fee), `${rule} ${fee}`).toContain(`: ${formatMoney(back)} به کیف پول`)
      }
    }
  })

  it('says a fee refused under it', async () => {
    const refused = 'کارمزد باید بین ۰ تا ۱۰۰ باشد.'
    server().on('PUT', PATH, refusal(422, refused, { refund_fee_percent: [refused] }))
    render(<WalletSection settings={botSettingsRow()} />, { wrapper: providers().wrapper })

    fireEvent.change(screen.getByLabelText('کسر کارمزد (٪)'), { target: { value: '150' } })
    fireEvent.click(screen.getAllByRole('button', { name: 'ذخیره' })[1]!)

    expect(await screen.findByText(refused)).toBeTruthy()
  })
})
