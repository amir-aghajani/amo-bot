import { cleanup, render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { StatusCard } from '@/components/servers/status-card'
import type { DriverDescription, ServerRow } from '@/lib/api-types'
import { AGENT_SHOP, signedIn } from '@/test/render'
import { serverDriverRow, serverRow } from '@/test/rows'

/*
 * A server's state (components/servers/status-card): its running services are every shop's — what its capacity counts —,
 * but its link leads to the open shop's subscriptions screen, which lists that shop's alone: so the link says whose they
 * are, and the rest are said to be other shops'. Its connection is said in its connector's own words.
 */

const COUNTS = serverRow().counts

function showCard(counts: Partial<ServerRow['counts']>, session = signedIn()) {
  render(<StatusCard server={serverRow({ counts: { ...COUNTS, ...counts } })} probe={null} />, { wrapper: session.wrapper })
}

describe('a server’s active services', () => {
  it('all the open shop’s: the count is the way to them', async () => {
    showCard({ active_subscriptions: 4, shop_active_subscriptions: 4 })

    expect((await screen.findByRole('link', { name: '۴' })).getAttribute('href')).toBe('/subscriptions?server=1&status=active')
  })

  it('with other shops’ too: the link is the open shop’s, the rest are the agents’', async () => {
    showCard({ active_subscriptions: 3, shop_active_subscriptions: 1 })

    expect((await screen.findByRole('link', { name: /^۱ در «\s*فروشگاه اصلی\s*»$/ })).getAttribute('href')).toBe('/subscriptions?server=1&status=active')
    expect(screen.getByText('۲ در فروشگاه نماینده‌ها')).toBeTruthy()
  })

  it('from an agent’s shop, the rest are other shops’', async () => {
    showCard({ active_subscriptions: 3, shop_active_subscriptions: 1 }, signedIn({ session: AGENT_SHOP }))

    expect(await screen.findByRole('link', { name: /^۱ در «\s*فروشگاه رضا\s*»$/ })).toBeTruthy()
    expect(screen.getByText('۲ در فروشگاه‌های دیگر')).toBeTruthy()
  })

  it('none of them the open shop’s: no link to a list that has none', async () => {
    showCard({ active_subscriptions: 2, shop_active_subscriptions: 0 })

    expect(await screen.findByText('۲ در فروشگاه نماینده‌ها')).toBeTruthy()
    expect(screen.queryByRole('link')).toBeNull()
  })
})

/** The card of `row` — its connector as `driver` describes it —: what each fact of it says, by its label. */
function facts(row: ServerRow, driver?: DriverDescription) {
  render(<StatusCard server={row} probe={null} driver={driver} />, { wrapper: signedIn().wrapper })
  return async (label: string) => (await screen.findByText(label)).nextElementSibling?.textContent
}

/** A connector that calls its token a key — PasarGuard's word on its form. */
function keyedConnector(): DriverDescription {
  const described = serverDriverRow()
  return {
    ...described,
    fields: described.fields.map((field) =>
      field.name === 'auth_mode' ? { ...field, options: field.options.map((option) => (option.value === 'token' ? { ...option, label: 'کلید API' } : option)) } : field,
    ),
  }
}

describe('a server’s connection', () => {
  const form = serverRow().form ?? {}

  it('is read off its form: how the shop signs in, the subscription links’ prefix, the TLS check, the timeout', async () => {
    const fact = facts(
      serverRow({
        form: { ...form, auth_mode: 'password', username: 'admin', totp_secret: { set: true, hint: '••••••••' }, subscription_url: 'https://sub.example.com/s', verify_tls: false, timeout: 45 },
      }),
    )

    expect(await fact('احراز هویت')).toBe('نام کاربری (admin) + TOTP')
    expect(await fact('لینک اشتراک')).toBe('https://sub.example.com/s')
    expect(await fact('گواهی TLS')).toBe('بررسی نمی‌شود')
    expect(await fact('تایم‌اوت')).toBe('۴۵ ثانیه')
  })

  it('says the SOCKS5 proxy the panel is reached through: its address and username, nothing of its password', async () => {
    const fact = facts(
      serverRow({
        form: { ...form, proxy_enabled: true, proxy_host: 'proxy.example.com', proxy_port: 1080, proxy_username: 'shop', proxy_password: { set: true, hint: '••••••••' } },
      }),
    )

    expect(await fact('پراکسی SOCKS5')).toBe('proxy.example.com:1080 · نام کاربری shop')
    expect(screen.queryByText(/••••/)).toBeNull()
  })

  it('puts an IPv6 proxy in brackets, and says no username it has not', async () => {
    const fact = facts(serverRow({ form: { ...form, proxy_enabled: true, proxy_host: '2001:db8::1', proxy_port: 9050, proxy_username: '' } }))

    expect(await fact('پراکسی SOCKS5')).toBe('[2001:db8::1]:9050')
  })

  it('says nothing of a proxy while the panel is reached directly', async () => {
    facts(serverRow())

    expect(await screen.findByText('گواهی TLS')).toBeTruthy()
    expect(screen.queryByText('پراکسی SOCKS5')).toBeNull()
  })

  it('names the token sign-in with its connector’s label, once that is read', async () => {
    const fact = facts(serverRow(), keyedConnector())
    expect(await fact('احراز هویت')).toBe('کلید API')
  })

  it('says nothing about the token sign-in before its connector’s label is read', async () => {
    facts(serverRow())

    expect(await screen.findByText('گواهی TLS')).toBeTruthy()
    expect(screen.queryByText('احراز هویت')).toBeNull()
  })

  it('says why the last contact failed: the diagnosis, and under it the panel’s or cURL’s words apart, left to right', async () => {
    const curl = 'cURL error 7: Failed to connect to de-1.example port 2053: Connection refused'
    facts(serverRow({ last_error: 'پنل روی این آدرس و پورت پاسخ نمی‌دهد؛ پورت، فایروال و روشن بودن سرور را بررسی کنید.', last_error_detail: curl }))

    const detail = await screen.findByText(curl)
    expect(detail.tagName).toBe('BDI')
    expect(detail.getAttribute('dir')).toBe('ltr')
    expect(screen.getByText(/^پنل روی این آدرس و پورت پاسخ نمی‌دهد/).textContent).not.toContain('cURL')
  })

  it('says links are not made, with what to do in its connector’s words — once, not again under the reason that says it', async () => {
    const advice = String(serverDriverRow().traits.no_links)
    const off = facts(serverRow({ is_active: false, serves_subscriptions: false, unsellable_reason: 'سرور غیرفعال است.' }), serverDriverRow())
    expect(await off('لینک اشتراک')).toBe(`ساخته نمی‌شود — ${advice}`)
    cleanup()

    const on = facts(serverRow({ serves_subscriptions: false, unsellable_reason: `سرور لینک اشتراک نمی‌دهد؛ ${advice}` }), serverDriverRow())
    expect(await on('لینک اشتراک')).toBe('ساخته نمی‌شود')
    expect(screen.getByText(/فعلا چیزی روی این سرور فروخته/).textContent).toContain(advice)
  })

  it('is not shown while this installation lacks its connector', async () => {
    facts(serverRow({ driver: 'nopanel', form: null }))

    expect(await screen.findByText('اشتراک‌های فعال')).toBeTruthy()
    expect(screen.queryByText('احراز هویت')).toBeNull()
    expect(screen.queryByText('تایم‌اوت')).toBeNull()
  })
})
