/*
 * A guide's import address («اتصال سریع»): the template a shop's «آموزش» gives an app — `{link}` the subscription link as
 * it is, `{link_encoded}` the link encoded, `{name}` the service's name encoded — and the address the mini app fills in
 * from it. One set of rules wherever it is read: the panel's editor (components/tutorials/import-field), the mini app
 * (apps/app/parts/tutorial), the server (Tutorials\Support\ImportUrl, whose test reads the lists here) and the bridge page
 * to an app (app/open.html, a static page with a copy of the lists, held to these by import-address.test, and its own
 * reading of what fillImport() makes).
 */

/** The longest a template may be, in characters (ImportUrl::MAX). */
export const IMPORT_MAX = 512

/**
 * Schemes that are no VPN app's, which an import address never has whatever a shop writes: what runs a script, reads the
 * device's files or is no app's address (javascript, data, vbscript, file, blob, about, view-source, a browser's own
 * pages, Java and Windows' archives and help files); what starts or installs any app (an Android intent or app link, iOS's
 * app installs, App Store and shortcuts, Java's jnlp, a shell); the system's searches, help, manual pages and settings;
 * network shares and file servers (smb, afp, nfs, ftp…), remote logins; the system's own handlers — mail, texts, calls,
 * Telegram, the app store, calendars; and a proxy's own config (vless, vmess, ss, trojan…), which is no app's address but
 * the server it would connect to.
 */
export const REFUSED_SCHEMES = [
  'javascript',
  'data',
  'vbscript',
  'file',
  'blob',
  'about',
  'view-source',
  'chrome',
  'chrome-extension',
  'edge',
  'microsoft-edge',
  'moz-extension',
  'resource',
  'res',
  'jar',
  'mhtml',
  'mk',
  'its',
  'content',
  'intent',
  'android-app',
  'itms',
  'itms-apps',
  'itms-services',
  'shortcuts',
  'workflow',
  'jnlp',
  'shell',
  'search',
  'search-ms',
  'help',
  'x-man-page',
  'app-settings',
  'prefs',
  'smb',
  'afp',
  'nfs',
  'ftp',
  'ftps',
  'sftp',
  'ssh',
  'telnet',
  'vnc',
  'rdp',
  'mailto',
  'sms',
  'tel',
  'callto',
  'facetime',
  'facetime-audio',
  'sip',
  'webcal',
  'tg',
  'market',
  'vless',
  'vmess',
  'ss',
  'ssr',
  'trojan',
  'tuic',
  'hysteria',
  'hysteria2',
  'hy2',
  'wireguard',
  'wg',
  'socks',
  'socks4',
  'socks5',
  'juicity',
  'naive',
  'naive+https',
  'naive+quic',
  'anytls',
  'shadowtls',
  'brook',
  'mieru',
] as const

/**
 * Every scheme that starts with one of them is refused too: Windows' own handlers (ms-settings:, ms-appinstaller:,
 * ms-its:, ms-word:…) and Apple's (x-apple.systempreferences:, x-apple-reminder:…).
 */
export const REFUSED_PREFIXES = ['ms-', 'x-apple'] as const

/**
 * The apps whose import address AmoBot knows, as the mini app's «اتصال سریع» has always opened them: the guides every
 * shop starts with (Tutorials\Support\Defaults, whose test reads them here), the panel's presets and the bridge page's
 * addresses when it cannot read the shop's own.
 */
export const BUILT_IN_IMPORTS = [
  { app: 'v2rayNG', template: 'v2rayng://install-sub?url={link_encoded}#{name}' },
  { app: 'Happ', template: 'happ://add/{link}' },
  { app: 'Hiddify', template: 'hiddify://import/{link}#{name}' },
  { app: 'Streisand', template: 'streisand://import/{link}#{name}' },
] as const

/** The placeholders a template may hold; the first two hand over the link, and one of them must be there. */
const PLACEHOLDERS = ['link', 'link_encoded', 'name']

/** Whether a scheme, in lower case, is one an import address never has. */
function refusedScheme(scheme: string): boolean {
  return REFUSED_PREFIXES.some((prefix) => scheme.startsWith(prefix)) || (REFUSED_SCHEMES as readonly string[]).includes(scheme)
}

/** What is wrong with a template, as the server finds it (ImportUrl::problem()), in the order it looks. */
export type ImportProblem =
  | { kind: 'long' }
  /** A space or an invisible character in it (a zero-width one, a direction mark). */
  | { kind: 'blank' }
  /** It starts with no scheme. */
  | { kind: 'scheme' }
  /** Its scheme has capitals: the server takes it in lower case. */
  | { kind: 'case' }
  | { kind: 'refused'; scheme: string }
  | { kind: 'placeholder'; placeholder: string }
  /** It hands over no link: neither {link} nor {link_encoded}. */
  | { kind: 'link' }
  /** Its own words hold another address (holdsAddress()). */
  | { kind: 'address' }

/**
 * Whether a template's own words — its placeholders and the `scheme:` or `scheme://` it starts with apart — hold another
 * address (`://`: a proxy's config, another link), as written or decoded once, twice or three times as an app may decode
 * a parameter (ImportUrl::holdsAddress() and the bridge page's copy). The subscription link is the one address it hands
 * over.
 */
function holdsAddress(template: string): boolean {
  let words = template.replace(/^[a-z][a-z0-9+.-]*:(\/\/)?/i, '').replace(/\{(link_encoded|link|name)\}/g, ' ')
  for (let round = 0; round < 3; round++) {
    if (words.includes('://')) return true
    words = words.replace(/%([0-7][0-9a-f])/gi, (_escape, hex: string) => String.fromCharCode(parseInt(hex, 16)))
  }

  return words.includes('://')
}

/** What is wrong with a template as stored (the server trims it before): null when the server takes it. */
export function importProblem(template: string): ImportProblem | null {
  if ([...template].length > IMPORT_MAX) return { kind: 'long' }
  if (/[\s\p{Cc}\p{Cf}]/u.test(template)) return { kind: 'blank' }
  const scheme = /^([a-z][a-z0-9+.-]{1,31}):/i.exec(template)?.[1]
  if (scheme === undefined) return { kind: 'scheme' }
  if (scheme !== scheme.toLowerCase()) return { kind: 'case' }
  if (refusedScheme(scheme)) return { kind: 'refused', scheme }
  const placeholders = [...template.matchAll(/\{([^{}]*)\}/g)].map(([, placeholder = '']) => placeholder)
  const unknown = placeholders.find((placeholder) => !PLACEHOLDERS.includes(placeholder))
  if (unknown !== undefined) return { kind: 'placeholder', placeholder: unknown }
  if (!placeholders.includes('link') && !placeholders.includes('link_encoded')) return { kind: 'link' }
  if (holdsAddress(template)) return { kind: 'address' }

  return null
}

/** The suffix that names the subscription in the app. */
const NAME_SUFFIX = '#{name}'

/**
 * A template filled in for a service — `{link}` its subscription link as it is, `{link_encoded}` the link encoded,
 * `{name}` the service's name encoded, in one pass (a link that holds «{name}» or «$&» stays as it is) —; a trailing
 * `#{name}` is left off when what comes before it already has a `#` (the link's own fragment, which the name would
 * break; a link encoded has none). It does not check the template: importProblem() does.
 */
export function fillImport(template: string, link: string, name: string): string {
  const named = template.endsWith(NAME_SUFFIX)
  const values: Record<string, string> = { link, link_encoded: encodeURIComponent(link), name: encodeURIComponent(name) }
  const filled = (named ? template.slice(0, -NAME_SUFFIX.length) : template).replace(/\{(link_encoded|link|name)\}/g, (_match, key: string) => values[key] ?? '')
  if (!named || filled.includes('#')) return filled

  return `${filled}#${values.name}`
}
