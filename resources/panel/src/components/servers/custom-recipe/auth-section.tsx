import { Field, FieldGroup } from '@/components/field'
import { PageTabs } from '@/components/page-tabs'
import { CodeInput, Hints, SectionIntro, WholeInput } from '@/components/servers/custom-recipe/parts'
import { RequestEditor } from '@/components/servers/custom-recipe/request-editor'
import { hintsAt, MINUTES, type Hint } from '@/lib/custom-panel/check'
import { newLogin, newToken, type AuthMode, type Recipe, type TokenSend } from '@/lib/custom-panel/recipe'

const MODES: { value: AuthMode; label: string }[] = [
  { value: 'none', label: 'بدون ورود' },
  { value: 'token', label: 'توکن API' },
  { value: 'login', label: 'نام کاربری و رمز' },
  { value: 'basic', label: 'نام کاربری و رمز (Basic)' },
]

const TOKEN_IN: { value: 'header' | 'query'; label: string }[] = [
  { value: 'header', label: 'هدر' },
  { value: 'query', label: 'پارامتر query' },
]

const SEND_IN: { value: 'header' | 'query' | 'cookie'; label: string }[] = [
  { value: 'header', label: 'هدر' },
  { value: 'query', label: 'پارامتر query' },
  { value: 'cookie', label: 'کوکی' },
]

/** Under a field that sends the token. */
const TOKEN_HINT = (
  <>
    <bdi dir="ltr">{'{{token}}'}</bdi> جای توکن است.
  </>
)

interface AuthSectionProps {
  recipe: Recipe
  onChange: (recipe: Recipe) => void
  hints: readonly Hint[]
  id: string
}

/**
 * «ورود به پنل»: no sign-in, the form's API token sent in a header or the query, the form's username and password
 * sent by a login request whose answer holds the token (or sets a cookie session), or sent with every request as HTTP
 * Basic. The secrets themselves are the form's own fields, never the recipe's: it holds `{{token}}`, `{{username}}` and
 * `{{password}}` in their places.
 */
export function AuthSection({ recipe, onChange, hints, id }: AuthSectionProps) {
  const auth = recipe.auth
  const token = auth.token ?? newToken()
  const login = auth.login ?? newLogin()
  const setAuth = (changes: Partial<Recipe['auth']>) => onChange({ ...recipe, auth: { ...auth, ...changes } })
  const setToken = (changes: Partial<typeof token>) => setAuth({ token: { ...token, ...changes } })
  const setLogin = (changes: Partial<typeof login>) => setAuth({ login: { ...login, ...changes } })
  const send: TokenSend = login.send ?? newToken()
  const setSend = (changes: Partial<TokenSend>) => setLogin({ send: { ...send, ...changes } })
  const hintsOf = (at: string) => hints.filter((hint) => hint.at === at)

  return (
    <div className="grid grid-cols-1 gap-4">
      <SectionIntro>فروشگاه با این راه وارد API پنل می‌شود. توکن، نام کاربری و رمز در فیلدهای همین فرم نوشته می‌شوند و در دستورها و فایل خروجی نمی‌آیند.</SectionIntro>

      <FieldGroup label="راه ورود">
        <PageTabs
          as="choice"
          size="sm"
          className="w-fit max-w-full"
          aria-label="راه ورود"
          value={auth.mode}
          tabs={MODES}
          // A mode chosen the first time starts from the usual shape; one chosen before finds what was typed.
          onChange={(mode) => setAuth({ mode, ...(mode === 'token' && !auth.token ? { token } : {}), ...(mode === 'login' && !auth.login ? { login } : {}) })}
        />
      </FieldGroup>

      {auth.mode === 'none' && <SectionIntro>درخواست‌ها بدون توکن و ورود فرستاده می‌شوند.</SectionIntro>}

      {auth.mode === 'basic' && (
        <SectionIntro>
          نام کاربری و رمز را در فیلدهای همین فرم بنویسید؛ با هر درخواست به شکل HTTP Basic فرستاده می‌شوند (هدر <bdi dir="ltr">Authorization: Basic …</bdi>) و درخواست ورودی در کار نیست. جواب ۴۰۱ یعنی
          نام کاربری یا رمز درست نیست.
        </SectionIntro>
      )}

      {auth.mode === 'token' && (
        <div className="grid gap-4">
          <SectionIntro>توکن را در فیلد «توکن API» همین فرم بنویسید؛ اینجا فقط گفته می‌شود چطور فرستاده شود.</SectionIntro>
          <FieldGroup label="توکن کجا فرستاده شود">
            <PageTabs as="choice" size="sm" className="w-fit" aria-label="توکن کجا فرستاده شود" value={token.in} tabs={TOKEN_IN} onChange={(where) => setToken({ in: where })} />
          </FieldGroup>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field id={`${id}-token-name`} label={token.in === 'header' ? 'نام هدر' : 'نام پارامتر'}>
              <CodeInput value={token.name} onChange={(event) => setToken({ name: event.target.value })} placeholder={token.in === 'header' ? 'Authorization' : 'token'} />
            </Field>
            {token.in === 'header' && (
              <Field id={`${id}-token-value`} label="مقدار هدر" hint={TOKEN_HINT}>
                <CodeInput value={token.value} onChange={(event) => setToken({ value: event.target.value })} placeholder="Bearer {{token}}" />
              </Field>
            )}
          </div>
          <Hints hints={hintsOf('auth.token')} />
        </div>
      )}

      {auth.mode === 'login' && (
        <div className="grid gap-4">
          <SectionIntro>
            نام کاربری و رمز را در فیلدهای همین فرم بنویسید. درخواست ورود با آن‌ها (<bdi dir="ltr">{'{{username}}'}</bdi> و <bdi dir="ltr">{'{{password}}'}</bdi>) فرستاده می‌شود و توکن جوابش برای
            درخواست‌های بعدی نگه داشته می‌شود؛ جواب ۴۰۱ یا ۴۰۳ یک بار دیگر وارد می‌شود.
          </SectionIntro>
          <div className="grid gap-4 rounded-xl border border-border p-3 sm:p-4">
            <RequestEditor slot="login" request={login.request} onChange={(request) => setLogin({ request })} at="auth.login.request" hints={hintsAt(hints, 'auth.login.request')} id={`${id}-login`} />
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field id={`${id}-token-path`} label="جای توکن در جواب" hint="خالی یعنی پنل نشست کوکی می‌سازد و کوکی‌اش نگه داشته می‌شود.">
              <CodeInput value={login.token_path} onChange={(event) => setLogin({ token_path: event.target.value })} placeholder="access_token" />
            </Field>
            <Field id={`${id}-minutes`} label="مدت نگه داشتن ورود (دقیقه)" hint={`از ${MINUTES.min} تا ${MINUTES.max} دقیقه.`}>
              <WholeInput value={login.minutes} onChange={(minutes) => setLogin({ minutes })} />
            </Field>
          </div>
          <Hints hints={[...hintsOf('auth.login'), ...hintsOf('auth.login.token_path'), ...hintsOf('auth.login.minutes')]} />
          {login.token_path !== '' && (
            <div className="grid gap-4">
              <FieldGroup label="توکن کجا فرستاده شود">
                <PageTabs as="choice" size="sm" className="w-fit" aria-label="توکن کجا فرستاده شود" value={send.in} tabs={SEND_IN} onChange={(where) => setSend({ in: where })} />
              </FieldGroup>
              <div className="grid gap-4 sm:grid-cols-2">
                <Field id={`${id}-send-name`} label={send.in === 'header' ? 'نام هدر' : send.in === 'cookie' ? 'نام کوکی' : 'نام پارامتر'}>
                  <CodeInput value={send.name} onChange={(event) => setSend({ name: event.target.value })} placeholder={send.in === 'header' ? 'Authorization' : 'token'} />
                </Field>
                {send.in !== 'query' && (
                  <Field id={`${id}-send-value`} label="مقدار" hint={TOKEN_HINT}>
                    <CodeInput value={send.value} onChange={(event) => setSend({ value: event.target.value })} placeholder="Bearer {{token}}" />
                  </Field>
                )}
              </div>
              <Hints hints={hintsOf('auth.login.send')} />
            </div>
          )}
        </div>
      )}
    </div>
  )
}
