import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { ServersPage } from '@/apps/admin/pages/servers'
import type { ServerDriversResponse, ServersResponse } from '@/lib/api-types'
import { providers, until } from '@/test/render'
import { serverDriverRow, serverRow } from '@/test/rows'
import { json, refusal, server } from '@/test/server'

/*
 * The owner's servers (apps/admin/pages/servers): the page counts them once their list was read — never a zero it does not
 * know —, and a server on a panel without inbounds (Hiddify) is sold whole, with no inbounds to count.
 */

/** Hiddify Manager's description, as far as the list reads it: a connector whose panels have no inbounds. */
const HIDDIFY = { ...serverDriverRow(), key: 'hiddify', label: 'Hiddify Manager', traits: { mark: 'HD', vendor: 'hiddify', inbounds: false, link_rotation: true } }

function open(answer = json({ servers: [serverRow()] } satisfies ServersResponse)) {
  server()
    .on('GET', '/api/admin/servers', answer)
    .on('GET', '/api/admin/servers/drivers', json({ drivers: [serverDriverRow(), HIDDIFY] } satisfies ServerDriversResponse))
  render(<ServersPage />, { wrapper: providers().wrapper })
}

const title = () => screen.getByRole('heading', { level: 1 }).textContent

describe('the servers page', () => {
  it('counts the servers it read', async () => {
    open()

    await until(() => expect(title()).toBe('سرورها۱'))
  })

  it('says a server on a panel without inbounds is sold whole, and counts the inbounds of one with them', async () => {
    const whole = serverRow({
      id: 2,
      name: 'هیدیفای',
      driver: 'hiddify',
      driver_label: 'Hiddify Manager',
      counts: { inbounds: 0, selectable_inbounds: 0, active_subscriptions: 0, shop_active_subscriptions: 0 },
    })
    open(json({ servers: [serverRow(), whole] } satisfies ServersResponse))

    expect(await screen.findByText('کل سرور فروخته می‌شود')).toBeTruthy()
    const counted = screen.getAllByText(/برای فروش$/)
    expect(counted.map((cell) => cell.textContent)).toEqual(['۱ از ۲ برای فروش'])
  })

  it('counts nothing when its list could not be read', async () => {
    open(refusal(500, 'خطای سرور.'))

    expect(await screen.findByText('لیست سرورها بارگذاری نشد.')).toBeTruthy()
    expect(title()).toBe('سرورها')
  })
})
