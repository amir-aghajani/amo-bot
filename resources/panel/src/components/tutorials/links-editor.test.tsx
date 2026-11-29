import { describe, expect, it } from 'vitest'
import { linkProblems, webAddressProblem } from '@/components/tutorials/links-editor'

describe('webAddressProblem', () => {
  it('takes a whole http or https address to a domain, a Persian path with its zero-width non-joiner too', () => {
    expect(webAddressProblem('https://play.google.com/store/apps/details?id=com.v2ray.ang')).toBeNull()
    expect(webAddressProblem('http://example.com/app.apk')).toBeNull()
    expect(webAddressProblem('https://example.com/آموزش‌ها')).toBeNull()
  })

  it('refuses what the server refuses, in its words', () => {
    expect(webAddressProblem('ftp://example.com/a')).toMatch(/با https:\/\/ یا http:\/\/ شروع/)
    expect(webAddressProblem('https:example.com')).toMatch(/با https:\/\/ یا http:\/\/ شروع/)
    expect(webAddressProblem('https://user:pass@example.com')).toMatch(/نام کاربری یا رمز/)
    expect(webAddressProblem('http://localhost/app.apk')).toMatch(/localhost و آدرس IP/)
    expect(webAddressProblem('http://10.0.0.1/a.apk')).toMatch(/localhost و آدرس IP/)
    expect(webAddressProblem('https://example/a')).toMatch(/localhost و آدرس IP/)
    expect(webAddressProblem('https://exa​mple.com')).toMatch(/نویسه نامرئی/)
    expect(webAddressProblem('https://example.com/a b')).toMatch(/نویسه نامرئی/)
    expect(webAddressProblem(`https://example.com/${'a'.repeat(600)}`)).toMatch(/حداکثر/)
  })

  it('puts each problem under its own row and field', () => {
    expect(
      linkProblems([
        { label: 'Google Play', url: 'https://play.google.com/x' },
        { label: '', url: 'http://localhost/a' },
      ]),
    ).toEqual({ 'links.1.label': ['متن دکمه را بنویسید.'], 'links.1.url': [expect.stringMatching(/localhost/)] })
  })
})
