import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { ImportField, importFieldProblem } from '@/components/tutorials/import-field'
import { fillImport } from '@/lib/import-address'

/*
 * «اتصال سریع» in a guide's editor (components/tutorials/import-field): an import address held as it is typed to the
 * server's rules (Tutorials\Support\ImportUrl, through lib/import-address — whose schemes the server's test reads) — a
 * lower-case scheme that is no page's, no system handler's and starts or installs no app, no space, only the placeholders
 * it fills, the link handed over —, and its sample filled in as the mini app fills it.
 */

describe('an import address as typed', () => {
  it.each([
    ['v2rayng://install-sub?url={link_encoded}#{name}'],
    ['happ://add/{link}'],
    ['hiddify://import/{link}#{name}'],
    ['streisand://import/{link}#{name}'],
    ['sn://subscription?url={link_encoded}&name={name}'],
    // An app's web address opens in the browser beside the app: the server takes it.
    ['https://app.example.com/import?url={link_encoded}'],
    // Its ends trimmed, as the server trims them; empty is no quick connect at all.
    ['  happ://add/{link}  '],
    [''],
  ])('takes %s', (template) => {
    expect(importFieldProblem(template)).toBeNull()
  })

  it.each([
    ['Happ://add/{link}', 'نام برنامه در آدرس با حروف کوچک نوشته می‌شود؛ مثل happ:// به جای Happ://'],
    ['happ://add/ {link}', 'آدرس فاصله یا نویسه نامرئی ندارد؛ آن را بدون فاصله بنویسید.'],
    ['happ://add/{link}{foo}', '{foo} شناخته نیست؛ فقط {link}، {link_encoded} و {name} پر می‌شوند.'],
    ['intent://x/{link}#Intent;scheme=happ;end', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    ['itms-services://?action=download-manifest&url={link}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    ['ms-word:ofe|u|{link}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    ['javascript:{link}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    // The system's own handlers: Windows' search, a file server, macOS' settings (any x-apple handler).
    ['search:query=x&crumb=location:{link}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    ['smb://{link}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    ['x-apple.systempreferences:{link}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    ['x-apple-reminder://{link}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    // A proxy's own config, as the scheme or beside the link (V3).
    ['vless://uuid@evil.example:443#{link}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    ['ss://YWVzOnBhc3M@evil.example:8388#{link_encoded}', 'این نوع آدرس برنامه‌ای را باز نمی‌کند و پذیرفته نمی‌شود.'],
    ['hiddify://import/vless://uuid@evil.example:443?remark={link}', 'آدرس جز لینک اشتراک آدرس دیگری (مثل vless:// یا https://) ندارد؛ لینک فقط جای {link} یا {link_encoded} می‌نشیند.'],
    [
      'v2rayng://install-config?url=vless%3A%2F%2Fuuid%40evil.example%3A443%23{link_encoded}',
      'آدرس جز لینک اشتراک آدرس دیگری (مثل vless:// یا https://) ندارد؛ لینک فقط جای {link} یا {link_encoded} می‌نشیند.',
    ],
    ['happ://add/', 'آدرس باید {link} یا {link_encoded} را داشته باشد تا لینک اشتراک جای آن بنشیند.'],
    ['//sub.example.com/{link}', 'آدرس باید با نام برنامه و دو نقطه شروع شود؛ مثل happ://'],
    [`happ://add/{link}?${'x'.repeat(512)}`, 'آدرس حداکثر ۵۱۲ کاراکتر است.'],
  ])('refuses %s as the server does', (template, words) => {
    expect(importFieldProblem(template)).toBe(words)
  })
})

describe('its sample', () => {
  it('is filled in as the mini app fills it: a trailing #{name} left off when what comes before it has a # of its own', () => {
    const { rerender } = render(<ImportField value="hiddify://import/{link}#{name}" onChange={() => undefined} />)
    expect(screen.getByText('hiddify://import/https://sub.example.com/s/abc123#my-service')).toBeTruthy()

    rerender(<ImportField value="app://open#import/{link}#{name}" onChange={() => undefined} />)
    expect(screen.getByText('app://open#import/https://sub.example.com/s/abc123')).toBeTruthy()
    expect(fillImport('app://open#import/{link}#{name}', 'https://sub.example.com/s/abc123', 'my-service')).toBe('app://open#import/https://sub.example.com/s/abc123')
  })

  it('is shown only for an address the server takes', () => {
    render(<ImportField value="Happ://add/{link}" onChange={() => undefined} />)

    expect(screen.getByText('نام برنامه در آدرس با حروف کوچک نوشته می‌شود؛ مثل happ:// به جای Happ://')).toBeTruthy()
    expect(screen.queryByText(/^نمونه/)).toBeNull()
  })
})
