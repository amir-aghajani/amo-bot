import { toast } from 'sonner'
import { HtmlField } from '@/components/bot-texts/html-field'
import { NameEmoji } from '@/components/bot-texts/name-emoji'
import { Field } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { SwitchRow } from '@/components/switch-row'
import { KIND_ICONS } from '@/components/tutorials/parts'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { api } from '@/lib/api'
import type { TutorialPlatform, TutorialPlatformKind, TutorialsResponse } from '@/lib/api-types'
import { TUTORIALS } from '@/lib/limits'
import { queryKeys } from '@/lib/query-keys'
import { useRowForm } from '@/lib/use-row-form'

interface PlatformFormProps {
  /** The device as the tree holds it now (useRowForm). */
  platform: TutorialPlatform | null
  /** The kinds the server offers, each with its name. */
  kinds: TutorialsResponse['kinds']
  onSaved: (platform: TutorialPlatform) => void
  onCancel: () => void
}

/**
 * A device («دستگاه») to add or edit: its name as customers pick it (a plain emoji may lead it, drawn premium in the bot
 * when one is picked), which kind of device it is — the mini app shows the customer's own first, with its icon —, a note
 * above its guides, and whether it is shown. One changed elsewhere meanwhile — its switch flipped in another tab — is said
 * over a draft. The caller puts it in a dialog.
 */
export function PlatformForm({ platform, kinds, onSaved, onCancel }: PlatformFormProps) {
  const { values, set, patch, revert, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm<{
    name: string
    emoji_id: string | null
    kind: TutorialPlatformKind
    note: string
    is_active: boolean
  }>(
    platform,
    {
      name: platform?.name ?? '',
      emoji_id: platform?.emoji_id ?? null,
      kind: platform?.kind ?? 'other',
      note: platform?.note ?? '',
      is_active: platform?.is_active ?? true,
    },
    { list: queryKeys.tutorials },
  )

  const save = handleSubmit(async () => {
    // A note cleared is sent as none: left out, the server would keep the one it has.
    const body = { ...values, note: values.note.trim() === '' ? null : values.note }
    const data = await submit(() => (platform ? api.put(`/tutorials/platforms/${platform.id}`, { ...body, ...opened }) : api.post('/tutorials/platforms', body)))
    if (data) {
      toast.success(platform ? 'دستگاه ذخیره شد' : 'دستگاه اضافه شد')
      onSaved(data.platform)
    }
  })

  return (
    <form onSubmit={save} noValidate className="grid gap-5">
      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <div className="grid gap-5 sm:grid-cols-2">
        <Field id="platform_name" label="نام دستگاه" error={error('name')} hint="همان‌طور که مشتری روی دکمه می‌بیند؛ مثلا «🤖 اندروید».">
          <Input value={values.name} onChange={(e) => set('name', e.target.value)} placeholder="🤖 اندروید" autoFocus={!platform} />
        </Field>
        <Field id="platform_kind" label="نوع دستگاه" error={error('kind')} hint="مینی‌اپ دستگاه خود مشتری را اول نشان می‌دهد و آیکونش را از همین می‌گیرد.">
          {(control) => (
            <Select value={values.kind} onValueChange={(kind) => set('kind', kind as TutorialPlatformKind)}>
              <SelectTrigger {...control} className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {kinds.map(({ kind, label }) => {
                  const Icon = KIND_ICONS[kind]
                  return (
                    <SelectItem key={kind} value={kind}>
                      <Icon className="size-4 text-muted-foreground" aria-hidden />
                      {label}
                    </SelectItem>
                  )
                })}
              </SelectContent>
            </Select>
          )}
        </Field>
      </div>
      <NameEmoji id="platform_emoji_picker" name={values.name} emojiId={values.emoji_id} error={error('emoji_id')} onChange={patch} />

      <HtmlField
        id="platform_note"
        label="یادداشت بالای آموزش‌ها"
        optional
        rows={3}
        limit={TUTORIALS.NOTE_MAX}
        value={values.note}
        onChange={(note) => set('note', note)}
        error={error('note')}
        hint="بالای لیست برنامه‌های این دستگاه نشان داده می‌شود؛ مثلا اینکه کدام برنامه برای شروع بهتر است."
      />

      <SwitchRow
        label="فعال"
        hint="دستگاه غیرفعال در ربات و مینی‌اپ دیده نمی‌شود؛ دستگاه فعال هم تا وقتی آموزش فعالی ندارد نشان داده نمی‌شود."
        checked={values.is_active}
        onCheckedChange={(checked) => set('is_active', checked)}
        error={error('is_active')}
        bordered={false}
      />

      <FormActions error={formError} failure={failure} onCancel={onCancel} submitLabel={platform ? 'ذخیره تغییرات' : 'افزودن دستگاه'} busy={busy} dirty={dirty} onRevert={revert} />
    </form>
  )
}
