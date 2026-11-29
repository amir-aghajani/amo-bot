import { render, screen } from '@testing-library/react'
import { Route, Routes } from 'react-router'
import { describe, expect, it, vi } from 'vitest'
import { AGENT_ROUTES } from '@/apps/agent/app'
import { AGENT_NAV } from '@/apps/agent/nav'
import { isGroup } from '@/components/shell/nav'
import type { TutorialsResponse } from '@/lib/api-types'
import { TutorialsPage } from '@/pages/tutorials'
import { providers } from '@/test/render'
import { pageAt } from '@/test/routes'
import { json, server } from '@/test/server'

// An agent's panel: lib/config reads the panel off the page's base, which the agent's index.html sets to /agent/.
vi.hoisted(() => window.history.replaceState(null, '', '/agent/'))

/*
 * An agent's «آموزش‌ها» (pages/tutorials, the owner's page): in their panel's bot menu, read through their panel's API —
 * their bot's shop, naming none —, its files' space against their shop's quota.
 */

const MB = 1024 * 1024

const TREE: TutorialsResponse = {
  platforms: [],
  limits: { platforms: 20, guides: 30, media: 10, links: 6, photo_bytes: 10 * MB, video_bytes: 50 * MB, document_bytes: 50 * MB, upload_bytes: 0 },
  usage: { bytes: 12 * MB, quota: 300 * MB },
  kinds: [{ kind: 'android', label: 'اندروید' }],
}

describe('an agent’s tutorials', () => {
  it('are a page of their panel, in its bot menu', () => {
    expect(pageAt(AGENT_ROUTES, '/tutorials')).toBe('tutorials/:platform?')
    expect(pageAt(AGENT_ROUTES, '/tutorials/4')).toBe('tutorials/:platform?')
    const bot = AGENT_NAV.menu.find((entry) => isGroup(entry) && entry.id === 'bot')
    expect(bot && isGroup(bot) ? bot.items.map((item) => item.to) : []).toContain('/tutorials')
  })

  it('are read through their panel’s API, their files’ space against their quota', async () => {
    server().on('GET', '/api/agent/tutorials', json(TREE))
    render(
      <Routes>
        <Route path="/tutorials/:platform?" element={<TutorialsPage />} />
      </Routes>,
      { wrapper: providers({ at: '/tutorials' }).wrapper },
    )

    expect(await screen.findByText('۱۲ مگابایت از ۳۰۰ مگابایت (۴٪)')).toBeTruthy()
    expect(screen.getByRole('progressbar', { name: 'فضای فایل‌های آموزش' }).getAttribute('aria-valuemax')).toBe(String(300 * MB))
    expect(server().sent('GET', '/api/agent/tutorials')[0]?.headers['x-shop']).toBeUndefined()
  })
})
