import { Fragment, useMemo, type ReactNode } from 'react'
import { PremiumEmoji } from '@/components/bot-texts/premium-emoji'

/** A document of its own to read wordings in — never shown: nothing in it loads or runs. */
let reader: Document | undefined

/** Parses a wording as a <body>'s content (so a part's leading line breaks survive), in one shared inert document. */
function parse(html: string): HTMLElement {
  reader ??= document.implementation.createHTMLDocument('')
  const body = reader.createElement('body')
  body.innerHTML = html
  return body
}

/**
 * A «&» Telegram reads as itself: any but a numeric entity or one of the four names it knows (`&lt;`, `&gt;`, `&amp;`,
 * `&quot;`, the «;» optional) — `&nbsp;` or `&copy;` reach the customer as typed, where a browser would read them.
 */
const LITERAL_AMPERSAND = /&(?!#|(?:lt|gt|amp|quot)(?![A-Za-z]))/g

/** Parses a wording as Telegram reads it: its entities as Telegram's, not a browser's. */
const parseAsTelegram = (html: string): HTMLElement => parse(html.replace(LITERAL_AMPERSAND, '&amp;'))

/** The wording as plain text for a list, as the customer reads it: tags out, entities read, blank lines folded. */
export function plainText(html: string): string {
  const text = parseAsTelegram(html).textContent ?? ''
  return text.replace(/\n{2,}/g, '\n').trim()
}

/**
 * Each paragraph of a block (the lines a line break sets apart) in the direction of its own first letter, as Telegram
 * lays a message out. It holds for text that is the block's own: text beside another block (a quote) is laid out in an
 * anonymous block, which keeps the surrounding direction.
 */
const PARAGRAPHS = '[unicode-bidi:plaintext]'

/**
 * Telegram HTML rendered as Telegram shows it, built as React elements from the parsed tree (never injected), so the
 * admin's text is inert. A tag Telegram does not read shows its words alone (the editor warns of it); a link is drawn,
 * never followed — its address only in its tooltip.
 */
function TelegramHtml({ html }: { html: string }) {
  const nodes = useMemo(() => Array.from(parseAsTelegram(html).childNodes), [html])

  return <>{nodes.map(render)}</>
}

/**
 * A message's text as Telegram lays it out: each paragraph in the direction of its first letter — a link, or a line that
 * starts in Latin letters, reads left to right from the left edge; a Persian one from the right.
 */
export function TelegramText({ html }: { html: string }) {
  return (
    <div className={PARAGRAPHS}>
      <TelegramHtml html={html} />
    </div>
  )
}

function render(node: ChildNode, key: number): ReactNode {
  if (node.nodeType === Node.TEXT_NODE) return node.textContent
  if (!(node instanceof Element)) return null

  const children = Array.from(node.childNodes).map(render)
  switch (node.tagName.toLowerCase()) {
    case 'b':
    case 'strong':
      return <strong key={key}>{children}</strong>
    case 'i':
    case 'em':
      return <em key={key}>{children}</em>
    case 'u':
    case 'ins':
      return <u key={key}>{children}</u>
    case 's':
    case 'strike':
    case 'del':
      return <s key={key}>{children}</s>
    case 'code':
      return (
        <code key={key} className="tg-code">
          {children}
        </code>
      )
    case 'pre':
      return (
        <pre key={key} className={`tg-pre ${PARAGRAPHS}`}>
          {children}
        </pre>
      )
    case 'a':
      return (
        <span key={key} className="tg-link" title={node.getAttribute('href') ?? undefined}>
          {children}
        </span>
      )
    case 'tg-spoiler':
      return (
        <span key={key} className="tg-spoiler">
          {children}
        </span>
      )
    case 'span':
      return node.getAttribute('class') === 'tg-spoiler' ? (
        <span key={key} className="tg-spoiler">
          {children}
        </span>
      ) : (
        <Fragment key={key}>{children}</Fragment>
      )
    case 'blockquote':
      return (
        <span key={key} className={`tg-quote ${PARAGRAPHS}`}>
          {children}
        </span>
      )
    case 'tg-emoji': {
      const id = node.getAttribute('emoji-id')
      return id ? <PremiumEmoji key={key} id={id} fallback={node.textContent ?? ''} /> : <Fragment key={key}>{children}</Fragment>
    }
    // A date and time: its words, as the customer reads them where their app cannot write the time its own way.
    case 'tg-time':
    default:
      return <Fragment key={key}>{children}</Fragment>
  }
}
