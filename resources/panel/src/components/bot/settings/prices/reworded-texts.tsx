import { useQuery } from '@tanstack/react-query'
import { MessageSquareText } from 'lucide-react'
import { Callout } from '@/components/callout'
import { useSectionShown } from '@/components/sectioned-page'
import { TextLink } from '@/components/text-link'
import { botTextsQuery } from '@/lib/queries'

interface RewordedTextsProps {
  /** Whether the bot's messages show prices other than in full Toman — as the form drafts it. */
  messages: boolean
  /** Whether its buttons do. */
  buttons: boolean
}

/** A currency's words, «ي» read as «ی». */
const CURRENCY_WORDS = /تومان|تومن|ریال/

/**
 * «متن‌هایی که شاید باید عوض شوند»: the shop's own wordings that still name a currency, where they show (a button's text
 * on the buttons, any other in the messages) prices not in full Toman — the amounts in them now carry their own unit, so
 * the words may say it twice, or say the wrong one. Each opens in «متن‌های ربات»; nothing while there are none, or the
 * texts are not read (only once the section is on screen and asks for them).
 */
export function RewordedTexts({ messages, buttons }: RewordedTextsProps) {
  const asked = messages || buttons
  const shown = useSectionShown()
  const { data } = useQuery({ ...botTextsQuery, enabled: shown && asked })
  if (!asked || !data) return null

  const texts = data.groups.flatMap((group) =>
    group.texts.filter((text) => text.customized && (text.kind === 'button' ? buttons : messages) && CURRENCY_WORDS.test(text.value.replace(/ي/g, 'ی'))).map((text) => ({ text, group: group.title })),
  )
  if (texts.length === 0) return null

  return (
    <Callout tone="info" icon={MessageSquareText}>
      <p className="font-medium">متن‌هایی که شاید باید عوض شوند</p>
      <p className="text-footnote text-muted-foreground">
        این متن‌ها را خودتان نوشته‌اید و هنوز «تومان» یا «ریال» دارند. مبلغ‌ها حالا با واحد خودشان جای متغیرها می‌نشینند؛ اگر واحد دو بار یا اشتباه دیده می‌شود، متن را درست کنید.
      </p>
      <ul className="mt-1.5 grid gap-0.5">
        {texts.map(({ text, group }) => (
          <li key={text.key} className="flex flex-wrap items-center gap-x-2">
            <TextLink to={`/bot-texts?text=${encodeURIComponent(text.key)}`} className="inline-flex items-center max-md:min-h-11">
              {text.title}
            </TextLink>
            <span className="text-footnote text-muted-foreground">{group}</span>
          </li>
        ))}
      </ul>
    </Callout>
  )
}
