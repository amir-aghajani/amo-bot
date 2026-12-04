import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { ProbeResult } from '@/components/servers/probe-result'
import type { DriverDescription, PanelStatusInfo, Probe } from '@/lib/api-types'
import { serverDriverRow } from '@/test/rows'

/*
 * A connection test's vitals (components/servers/probe-result): what the panel reported, and a dash for what it did not —
 * Remnawave reports no CPU load and no disk, which is no zero. A connector without inbounds (Hiddify) is sold whole, and a
 * panel serving no links is told what to do in its own connector's words.
 */

const STATUS: PanelStatusInfo = {
  core_name: 'Xray',
  core_state: 'running',
  core_version: '25.10.15',
  core_error: '',
  cpu_percent: 12.4,
  memory_used: 1024 ** 3,
  memory_total: 4 * 1024 ** 3,
  disk_used: 10 * 1024 ** 3,
  disk_total: 40 * 1024 ** 3,
  uptime_seconds: 3600,
  connections: 0,
}

function probe(status: Partial<PanelStatusInfo>): Probe {
  return { ok: true, error: null, error_detail: null, status: { ...STATUS, ...status }, inbounds: [], serves_subscriptions: true, subscription_probed: true }
}

/** The value a stat shows, found by its label. */
function stat(label: string): string {
  return screen.getByText(label).nextElementSibling?.textContent ?? ''
}

describe('a connection test’s vitals', () => {
  it('shows the CPU load and the disk a panel reports', () => {
    render(<ProbeResult probe={probe({})} />)

    expect(stat('CPU')).not.toBe('—')
    expect(stat('دیسک')).not.toBe('—')
  })

  it('shows a dash for a CPU load and a disk the panel does not report', () => {
    render(<ProbeResult probe={probe({ cpu_percent: null, disk_used: 0, disk_total: 0 })} />)

    expect(stat('CPU')).toBe('—')
    expect(stat('دیسک')).toBe('—')
  })
})

/** Hiddify Manager as GET /servers/drivers describes it: no inbounds, and its own word for a panel serving no links. */
const HIDDIFY: DriverDescription = {
  ...serverDriverRow(),
  key: 'hiddify',
  label: 'Hiddify Manager',
  traits: {
    mark: 'HD',
    vendor: 'hiddify',
    docs_url: 'https://github.com/hiddify/Hiddify-Manager',
    inbounds: false,
    link_rotation: true,
    no_links: 'پنل مسیر لینک کاربران را نمی‌گوید: «آدرس اشتراک» را در تنظیمات پیشرفته سرور پر کنید و سرور را دوباره بررسی کنید.',
  },
}

const NO_LINKS = 'لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست.'

/** The verdict line's words after «اتصال برقرار شد». */
const verdict = () => screen.getByText('اتصال برقرار شد').nextElementSibling?.textContent

describe('a connection test’s verdict', () => {
  it('says a server on a panel without inbounds is sold whole, not «۰ اینباند»', () => {
    render(<ProbeResult probe={probe({})} driver={HIDDIFY} />)

    expect(verdict()).toBe('· کل سرور فروخته می‌شود')
  })

  it('counts the inbounds of a panel that has them — and while its connector is not described yet', () => {
    const { unmount } = render(<ProbeResult probe={probe({})} driver={serverDriverRow()} />)
    expect(verdict()).toBe('· ۰ اینباند (۰ فعال)')
    unmount()

    render(<ProbeResult probe={probe({})} />)
    expect(verdict()).toBe('· ۰ اینباند (۰ فعال)')
  })
})

describe('a panel serving no subscription links', () => {
  const noLinks: Probe = { ...probe({}), serves_subscriptions: false }

  it('is told what to do in its connector’s words: 3x-ui’s subscription service switched on', () => {
    render(<ProbeResult probe={noLinks} driver={serverDriverRow()} />)

    const said = screen.getByText(new RegExp(`^${NO_LINKS}`)).textContent ?? ''
    expect(said).toBe(`${NO_LINKS} ${String(serverDriverRow().traits.no_links)}`)
    expect(said).not.toContain('آدرس اشتراک')
  })

  it('is told what to do in its connector’s words: Hiddify’s «آدرس اشتراک» filled in, nothing to switch on', () => {
    render(<ProbeResult probe={noLinks} driver={HIDDIFY} />)

    const said = screen.getByText(new RegExp(`^${NO_LINKS}`)).textContent ?? ''
    expect(said).toBe(`${NO_LINKS} ${String(HIDDIFY.traits.no_links)}`)
    expect(said).not.toContain('روشن کنید')
  })

  it('gets no advice of another connector’s before its own is read', () => {
    render(<ProbeResult probe={noLinks} />)

    expect(screen.getByText(new RegExp(`^${NO_LINKS}`)).textContent).toBe(NO_LINKS)
  })
})
