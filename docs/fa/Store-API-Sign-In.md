[English](../Store-API-Sign-In.md)

<div dir="rtl" lang="fa">

# رابط Store API: ورود

کاربر چطور وارد وب‌سایت فروشگاه و مینی‌اپ تلگرام آن ([مینی‌اپ](#مینی‌اپ)) می‌شود، و Session چیست. مسیرها زیر
[آدرس پایه](Store-API.md#آدرس-پایه) هستند و نمونه‌ها از [کلاینت ساده](Store-API.md#یک-کلاینت-ساده) استفاده می‌کنند.

## توکن‌ها و Sessionها

هر ورود موفق همین شکل را برمی‌گرداند:

پاسخ `200` به `POST /auth/telegram`:
```json
{
  "token": "93a3e53f9ef695f274f228abff720dce204880d36090fd749cc79dd9f489dfea",
  "customer": {
    "id": 42,
    "first_name": "علی",
    "last_name": null,
    "telegram": { "id": 123456789, "username": "ali" },
    "email": null,
    "google": false,
    "has_password": false,
    "two_factor": false,
    "phone": "+989123456789",
    "phone_exempt": false,
    "balance": "380000.00",
    "created_at": "2026-03-01T08:30:00+00:00"
  }
}
```

- فیلد `token` — ۶۴ کاراکتر هگز، که فقط همین یک بار نشان داده می‌شود. آن را به شکل
  <code dir="ltr">Authorization: Bearer &lt;token&gt;</code> به همه endpointهای کاربر بفرستید. `customer` حساب کاربر است
  ([حساب کاربری](Store-API-Account.md#حساب-کاربری)).
- هر توکن مال یک دستگاه است و به آن Session می‌گوییم. هر کاربر حداکثر ۲۰ Session دارد. در این حالت‌ها Session تمام می‌شود و
  توکنش دیگر کار نمی‌کند:
  - کاربر از آن دستگاه خارج شود (`POST /auth/logout`)، یا از دستگاه دیگری آن را ببندد
    ([دستگاه‌ها](Store-API-Account.md#دستگاه‌ها))؛
  - رمز عبورش عوض شود، چه با `PUT /me/password` ([رمز عبور](Store-API-Account.md#رمز-عبور)) و چه با یک ادغام
    ([پیشنهاد ادغام](Store-API-Account.md#پیشنهاد-ادغام)): همه Sessionها تمام می‌شوند جز همانی که این کار را کرده. اگر رمز
    بازنشانی شود (`POST /auth/password/reset`، یا مرحله دوم آن: [فراموشی رمز عبور](#فراموشی-رمز-عبور))، همه تمام می‌شوند؛
  - پشتیبانی او را از همه دستگاه‌ها خارج کند، از یکی از پنل‌ها یا به دست یکی از مدیران سایت در خود وب‌سایت؛
  - با ورود تازه، تعداد Sessionهایش به ۲۱ برسد: قدیمی‌ترین تمام می‌شود؛
  - ۳۰ روز از آن استفاده نشود، یا ۱۸۰ روز از ورود بگذرد، هر قدر هم استفاده شده باشد.
- با توکن تمام‌شده، همه endpointهای کاربر `401` می‌دهند، با `برای دسترسی باید وارد شوید.` و `WWW-Authenticate: Bearer`.
  این پاسخ در آن‌ها معنای دیگری ندارد: توکن را کنار بگذارید و صفحه ورود را نشان دهید. refresh token نداریم. توکن کاربر
  مسدود به جای آن `403` می‌گیرد (`حساب کاربری شما مسدود شده است.`).
  پاسخ `401` به `GET /me`:
  ```json
  { "message": "برای دسترسی باید وارد شوید.", "request_id": "c8e2f4a6b0d1e3f5" }
  ```
- هر ورود تا ۱۵ دقیقه *تازه* است: کارهایی که روش‌های ورود به حساب را عوض می‌کنند ورود تازه لازم دارند
  ([ورود تازه](Store-API-Account.md#ورود-تازه)). ورود *قوی* هم ورودی است که با تلگرام، گوگل یا داده راه‌اندازی مینی‌اپ انجام
  شود، یا با رمز عبور یا کد پیامکی به شرطی که مرحله دوم را هم داشته باشد؛ API مدیران فروشگاه از مدیرانش چنین ورودی
  می‌خواهد ([مدیران سایت](Store-API-Admins.md#ورود))، و تغییر راه‌های ورود حسابی که نقشی دارد هم
  ([حسابی که نقشی دارد](Store-API-Account.md#حسابی-که-نقشی-دارد)). کد پیامکی به تنهایی قوی نیست: اگر سیم‌کارت را به نام کس دیگری تعویض
  کنند، یا اپراتور شماره را به کس دیگری بدهد، پیامک به دست او می‌رسد.
- هر Session مال فروشگاه است، از هر دری که باز شده باشد ([دو در](Store-API.md#دو-در)): توکن مینی‌اپ در endpointهای کاربر
  وب‌سایت هم کار می‌کند، و برعکس. فقط پیش‌نمایش پنل استثناست، که تنها با کلید مینی‌اپ و فقط برای خواندن کار می‌کند
  ([پیش‌نمایش پنل](#پیش‌نمایش-پنل)).
- توکن کاربر را در مرورگر نگه دارید (در `localStorage`، تا از حسابش خارج نشود) و جز به API به هیچ جا نفرستید. هر اسکریپتی در
  صفحه‌های شما می‌تواند آن را بخواند، پس جلوی XSS را بگیرید: Content-Security-Policy بگذارید و HTML نامطمئن نمایش ندهید
  (`html` اعلان‌ها از قبل امن است). توکن مدیر را در حافظه یا `sessionStorage` نگه دارید، هیچ‌وقت در `localStorage`
  ([مدیران سایت](Store-API-Admins.md#ورود)): با <code dir="ltr">keepToken(token, adminTokens)</code> در
  [کلاینت ساده](Store-API.md#یک-کلاینت-ساده).
- هر ورود دوباره یک Session تازه می‌سازد: وقتی توکن را عوض می‌کنید، اول با توکن قبلی خارج شوید.

## روش‌های ورود

فیلد `sign_in` در <code dir="ltr">GET /</code> ([آنچه سایت اول می‌پرسد](Store-API-Shop.md#آنچه-سایت-اول-می‌پرسد)) می‌گوید
وب‌سایت چه روش‌هایی دارد:

- فیلد `telegram` — اگر ورود با تلگرام روشن باشد `{ client_id, redirect }`، وگرنه `null`؛ `redirect` وقتی true است که روند
  ریدایرکت هم راه‌اندازی شده باشد ([تلگرام: ریدایرکت](#تلگرام-ریدایرکت)).
- فیلد `google` — اگر ورود با گوگل روشن باشد `{ client_id }`، وگرنه `null`.
- فیلد `email` — می‌شود با ایمیل ثبت‌نام کرد یا نه (روشن است و ایمیل فروشگاه کار می‌کند). کاربری که از قبل ایمیل و رمز عبور
  دارد، این فیلد هر چه باشد، با آن‌ها وارد می‌شود: ورود با رمز عبور و لینک فراموشی رمز را همیشه نشان دهید.
- فیلد `phone` — می‌شود با کدی که به موبایل پیامک می‌شود وارد شد یا نه ([کد پیامکی](#کد-پیامکی)): در وب‌سایت روشن است و
  پیامکش هم می‌رود (پیامک را خود نصب می‌فرستد، و برای سایت نماینده فقط وقتی مالک فروشگاه اجازه داده باشد). فرم شماره موبایل
  را فقط وقتی نشان دهید که `true` است.
- فیلد `mini_app` — با کلید وب‌سایت `false` است. با کلید مینی‌اپ `true` است و چهار فیلد بالا خاموش‌اند: آنجا تنها راه ورود
  داده راه‌اندازی است ([مینی‌اپ](#مینی‌اپ)).

کنار آن، `captcha` در <code dir="ltr">GET /</code> می‌گوید ثبت‌نام، ورود با رمز عبور، بازنشانی رمز و درخواست کد پیامکی باید
کپچای وب‌سایت را همراه داشته باشند یا نه، و کپچا چطور نشان داده می‌شود ([کپچا](#کپچا)).

## تلگرام: پنجره پاپ‌آپ

کتابخانه خود تلگرام روند OpenID Connect را در یک پاپ‌آپ اجرا می‌کند و یک `id_token` به صفحه می‌دهد؛ فروشگاه آن را بررسی
می‌کند.

1. فایل `https://oauth.telegram.org/js/telegram-login.js` را بارگذاری کنید.
2. پیش از کلیک کاربر — وقتی پنجره ورود باز می‌شود — با `POST /auth/nonce` یک nonce بگیرید. پاپ‌آپ باید مستقیم با خود
   کلیک باز شود؛ اگر بعد از کلیک منتظر جواب یک درخواست بمانید، ممکن است مرورگر جلویش را بگیرد.
   پاسخ `200` به `POST /auth/nonce`:
   ```json
   { "nonce": "af8f5b24ef09ddb015185edffaf60717db93bfe4dcb0d37a6b73dcbae51920d7", "expires_in": 1800 }
   ```
3. هنگام کلیک، <code dir="ltr">Telegram.Login.auth({ client_id, scope: \['profile', 'write'\], nonce }, callback)</code>
   — با `client_id` از <code dir="ltr">GET /</code> به شکل عدد. `profile` لازم است: توکن باید شناسه عددی حساب را داشته
   باشد، همان که ربات کاربرانش را با آن می‌شناسد (بدون آن،
   `401` با `تلگرام شناسه حساب را نفرستاد؛ ورود باید دسترسی profile را بخواهد.`). `write` به ربات فروشگاه اجازه می‌دهد
   به کاربر پیام بدهد — کاربری که تلگرام دارد اعلان‌هایش را آنجا می‌گیرد ([اعلان‌ها](Store-API-Notifications.md)).
4. مقدار `id_token` را با همان nonce بفرستید، همراه کد دعوت بازدیدکننده اگر دارد
   ([کدهای دعوت در ثبت‌نام](#کدهای-دعوت-در-ثبت‌نام)).
   درخواست `POST /auth/telegram`:
   ```json
   {
     "id_token": "eyJhbGciOiJSUzI1NiIsImtpZCI6IjEifQ.eyJpc3MiOiJodHRwczovL29hdXRoLnRlbGVncmFtLm9yZyJ9.c2lnbmF0dXJl",
     "nonce": "af8f5b24ef09ddb015185edffaf60717db93bfe4dcb0d37a6b73dcbae51920d7",
     "referral_code": "k7m2xq9p"
   }
   ```
5. پاسخ `200` توکن را برمی‌گرداند ([توکن‌ها و Sessionها](#توکن‌ها-و-sessionها)). کاربر همان کاربر فروشگاه با این حساب
   تلگرام است — همان کاربر ربات، با سرویس‌ها و کیف پولش — یا یک تازه‌وارد، که دقیقا همان‌طور ثبت می‌شود که ربات
   تازه‌واردها را ثبت می‌کند.

```tsx
'use client'
import Script from 'next/script'
import { useCallback, useEffect, useState } from 'react'
import { keepToken, store, type S } from '@/lib/store'

declare global {
  interface Window {
    Telegram?: {
      Login: {
        auth(
          options: { client_id: number; scope?: ('profile' | 'phone' | 'write')[]; nonce?: string; lang?: string },
          callback: (result: { id_token?: string; user?: unknown; error?: string }) => void,
        ): void
      }
    }
  }
}

export function TelegramButton({ clientId, referralCode }: { clientId: string; referralCode?: string }) {
  const [nonce, setNonce] = useState<string>()
  const renew = useCallback(() => {
    store<S['StoreNonceResponse']>('/auth/nonce', { method: 'POST' }).then((r) => setNonce(r.nonce))
  }, [])
  useEffect(renew, [renew])

  function open() {
    if (!nonce || !window.Telegram) return
    window.Telegram.Login.auth({ client_id: Number(clientId), scope: ['profile', 'write'], nonce }, async (result) => {
      if (result.error || !result.id_token) return // closed, or refused in Telegram's window: the nonce is unused
      try {
        const { token } = await store<S['StoreSignInResponse']>('/auth/telegram', {
          method: 'POST',
          json: { id_token: result.id_token, nonce, referral_code: referralCode },
        })
        keepToken(token)
      } catch (e) {
        // show (e as StoreError).message
      } finally {
        renew() // a nonce goes with the sign-in it was posted with
      }
    })
  }

  return (
    <>
      <Script src="https://oauth.telegram.org/js/telegram-login.js" strategy="afterInteractive" />
      <button type="button" onClick={open} disabled={!nonce}>Sign in with Telegram</button>
    </>
  )
}
```

خطاهای `POST /auth/telegram`:

- کد `401` — توکن معتبر نیست، برای سایت دیگری ساخته شده
  (`این ورود برای این وب‌سایت صادر نشده است؛ Client ID وب‌سایت را بررسی کنید.` — از Client ID در
  <code dir="ltr">GET /</code> استفاده کنید)، منقضی شده، یا nonce آن مصرف یا منقضی شده: nonce تازه‌ای بگیرید و دوباره
  امتحان کنید؛
- کد `403` — کاربر مسدود است؛
- کد `422` — ورود با تلگرام خاموش است، یا فیلدی نیامده (`nonce`، یا `id_token` وقتی نه آن فرستاده شده و نه `code`
  ریدایرکت)؛
- کد `429` — تلاش‌های ناموفق زیاد؛
- کد `502` — تلگرام در دسترس نیست: nonce برای تلاش بعدی معتبر می‌ماند.

خود `POST /auth/nonce` سه خطا دارد:

- کد `422` (`ورود با تلگرام و Google برای این وب‌سایت فعال نیست.`) وقتی نه ورود با تلگرام روشن است و نه ورود با گوگل:
  هیچ ورودی آن nonce را نمی‌پذیرد؛
- کد `429` وقتی شبکه این آدرس در ۱۰ دقیقه ۱۲۰ nonce، state و کد خواسته باشد؛
- کد `503` (`ورود به وب‌سایت این فروشگاه الان شلوغ است؛ چند دقیقه دیگر دوباره امتحان کنید.`) وقتی تعداد ورودهای نیمه‌کاره
  فروشگاه به سقفش رسیده باشد ([محدودیت‌ها و مدت اعتبار](#محدودیت‌ها-و-مدت-اعتبار)).

## تلگرام: ریدایرکت

وقتی `sign_in.telegram.redirect` برابر true است (مالک فروشگاه Client Secret را ذخیره کرده)، سایت می‌تواند به جای پاپ‌آپ
کل پنجره را به تلگرام بفرستد، که برای مرورگرهای داخل برنامه‌ها مناسب‌تر است. این همان روند authorization code با PKCE است.
verifier فقط در خود مرورگر می‌ماند: سایت آن را می‌سازد و نگه می‌دارد و فقط challenge آن را به فروشگاه می‌فرستد. پس code و
stateی که از مرورگر دیگری برسد (مثلا لینکی که کسی از ورود خودش ساخته) به کار کسی نمی‌آید.

1. یک verifier بسازید — ۴۳ تا ۱۲۸ کاراکتر تصادفی از <code dir="ltr">A-Z a-z 0-9 - . \_ \~</code> — و challenge آن را،
   یعنی SHA-256 همان verifier به base64url بدون padding (S256: ۴۳ کاراکتر). verifier را جایی نگه دارید که صفحه‌ای که
   تلگرام مرورگر را به آن برمی‌گرداند بتواند بخواندش (`sessionStorage`). `crypto.subtle` به secure context نیاز دارد:
   صفحه‌ای با `https`، یا `localhost`.
2. با challenge و آدرس صفحه بازگشت، آدرس تلگرام را بگیرید. صفحه بازگشت جایی است که تلگرام مرورگر را به آن برمی‌گرداند: یک
   آدرس <code dir="ltr">http(s)</code> روی Origin وب‌سایت یا یکی از Originهای مجازش، بدون `#`، که در @BotFather هم زیر
   Allowed URLs آمده باشد. برای ورود، `POST /auth/telegram/authorize` را بفرستید. کاربری که وارد شده و می‌خواهد حساب تلگرامش
   را اضافه کند ([روش‌های ورود](Store-API-Account.md#روش‌های-ورود-افزودن-و-حذف)) یا دوباره با آن خودش را ثابت کند
   ([ورود تازه](Store-API-Account.md#ورود-تازه))، `POST /me/telegram/authorize` را با توکنش می‌فرستد: بدنه و پاسخ همان است،
   ولی state مخصوص همان Session است و فقط با همان توکن پذیرفته می‌شود.
   درخواست `POST /auth/telegram/authorize`:
   ```json
   {
     "redirect_uri": "https://shop.example.com/auth/telegram/callback",
     "code_challenge": "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM"
   }
   ```
   پاسخ `200` به `POST /auth/telegram/authorize`:
   ```json
   {
     "url": "https://oauth.telegram.org/auth?client_id=7012345678&redirect_uri=https%3A%2F%2Fshop.example.com%2Fauth%2Ftelegram%2Fcallback&response_type=code&scope=openid%20profile%20telegram%3Abot_access&state=206b15971eac2d02cb232593836cd114d37e86e2ba3f36ca53dff03645c8add6&code_challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM&code_challenge_method=S256&nonce=a47fde7a40fa8ca1afacdaee073feb3f"
   }
   ```
3. مقدار `state` را که در `url` هست کنار verifier نگه دارید، بعد مرورگر را به `url` بفرستید. فروشگاه state را همراه
   challenge، آدرس بازگشت و یک nonce به مدت ۱۰ دقیقه نگه می‌دارد، و خودش profile و اجازه پیام دادن ربات به کاربر را
   درخواست می‌کند.
4. تلگرام مرورگر را به <code dir="ltr">redirect_uri?code=…&amp;state=…</code> برمی‌گرداند. **پیش از فرستادن هر چیزی،
   آن `state` را با همانی که نگه داشته‌اید مقایسه کنید**؛ اگر فرق داشت یا چیزی نگه نداشته بودید، هیچ چیز نفرستید. بعد
   `code`، `state` و `code_verifier`ی را که نگه داشته‌اید به همان جایی بفرستید که روند از آن شروع شده: برای ورود به
   `POST /auth/telegram`، و برای کاربری که وارد شده به `POST /me/identities/telegram` یا `POST /me/reauthenticate`، با همان
   توکنی که state را گرفته بود. هر state فقط در روند خودش و با verifier خودش پذیرفته می‌شود: state یک ورود در
   <code dir="ltr">/me/\*</code> به کار نمی‌آید؛ state کاربری که وارد شده هم کسی را وارد نمی‌کند، و از دستگاه دیگر همان کاربر
   یا با توکنی که بعد از گرفتن state ساخته شده پذیرفته نمی‌شود.

```ts
type TelegramPurpose = 'sign-in' | 'link' | 'reauth' // link: adding Telegram to the account; reauth: proving it again

const base64Url = (bytes: Uint8Array) =>
  btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')

// The sign-in page, or the account page
export async function startTelegramRedirect(purpose: TelegramPurpose, referralCode?: string) {
  const verifier = base64Url(crypto.getRandomValues(new Uint8Array(32))) // 43 characters, this browser's alone
  const challenge = base64Url(new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(verifier))))
  const { url } = await store<S['StoreAuthorizeResponse']>(purpose === 'sign-in' ? '/auth/telegram/authorize' : '/me/telegram/authorize', {
    method: 'POST',
    json: { redirect_uri: `${location.origin}/auth/telegram/callback`, code_challenge: challenge },
  })
  const state = new URL(url).searchParams.get('state')
  sessionStorage.setItem('telegram-redirect', JSON.stringify({ purpose, state, verifier, referralCode }))
  location.assign(url)
}

// app/auth/telegram/callback/page.tsx — a client page
export async function finishTelegramRedirect() {
  const query = new URLSearchParams(location.search)
  const code = query.get('code')
  const state = query.get('state')
  history.replaceState(null, '', location.pathname) // a code opens once: keep it out of the history
  const kept = JSON.parse(sessionStorage.getItem('telegram-redirect') ?? 'null') as
    | { purpose: TelegramPurpose; state: string | null; verifier: string; referralCode?: string }
    | null
  sessionStorage.removeItem('telegram-redirect')
  if (!code || !state || !kept || state !== kept.state) return // cancelled, or not the redirect this tab began: post nothing

  const proof = { code, state, code_verifier: kept.verifier }
  // link and reauth go with the token that asked: the state is that session's alone
  if (kept.purpose === 'link') {
    return store<S['StoreMeResponse'] | S['StoreMergeOfferResponse']>('/me/identities/telegram', { method: 'POST', json: proof })
  }
  if (kept.purpose === 'reauth') {
    return store<S['StoreReauthenticatedResponse']>('/me/reauthenticate', { method: 'POST', json: { method: 'telegram', ...proof } })
  }
  const { token } = await store<S['StoreSignInResponse']>('/auth/telegram', {
    method: 'POST',
    json: { ...proof, referral_code: kept.referralCode },
  })
  keepToken(token)
}
```

خطاها، علاوه بر خطاهای پاپ‌آپ:

- کد `422` وقتی Client Secret ذخیره نشده
  (`ورود با redirect برای این وب‌سایت آماده نیست؛ Client Secret تلگرام در پنل وارد نشده است.`)؛
- کد `422` روی `redirect_uri`
  (`آدرس بازگشت باید یک آدرس http یا https روی آدرس وب‌سایت یا یکی از Originهای مجاز آن باشد، بدون #.`) یا روی
  `code_challenge` (نیامده، یا challenge از نوع S256 نیست)، هنگام گرفتن آدرس؛
- کد `422` روی `state` وقتی نیامده، و روی `code_verifier` وقتی نیامده یا ۴۳ تا ۱۲۸ کاراکتر از
  <code dir="ltr">A-Z a-z 0-9 - . \_ \~</code> نیست — در این حالت state هنوز معتبر است؛
- کد `401` وقتی state مصرف شده، بیش از ۱۰ دقیقه از آن گذشته یا مال روند دیگری است، یا verifier همانی نیست که challenge از
  آن ساخته شده (`این درخواست ورود منقضی شده یا قبلا استفاده شده است؛ دوباره وارد شوید.`)، یا تلگرام کد را نپذیرد
  (`تلگرام کد ورود را نپذیرفت؛ دوباره وارد شوید.`).

درخواستی که فیلدهایش درست باشد state خودش را مصرف می‌کند، نتیجه‌اش هر چه باشد: بعد از `401` — یا `502`، وقتی تلگرام در
دسترس نیست — از قدم ۱ و با verifier تازه شروع کنید. در <code dir="ltr">/me/\*</code> همین خطاها، و stateی که Session دیگری
گرفته، `422` روی `code` می‌گیرند و کاربر از حسابش خارج نمی‌شود. گرفتن آدرس هم مثل nonce ممکن است `429` و `503` بگیرد.

## گوگل

کتابخانه Google Identity Services برای nonceی که سایت از فروشگاه گرفته یک `id_token` (همان `credential`) به صفحه می‌دهد.

```tsx
'use client'
import Script from 'next/script'
import { useRef } from 'react'
import { keepToken, store, type S } from '@/lib/store'

// Types: npm i -D @types/google.accounts
export function GoogleButton({ clientId, referralCode }: { clientId: string; referralCode?: string }) {
  const button = useRef<HTMLDivElement>(null)

  async function mount() {
    const { nonce } = await store<S['StoreNonceResponse']>('/auth/nonce', { method: 'POST' })
    google.accounts.id.initialize({
      client_id: clientId, // GET / → sign_in.google.client_id
      nonce,
      callback: async ({ credential }) => {
        try {
          const { token } = await store<S['StoreSignInResponse']>('/auth/google', {
            method: 'POST',
            json: { id_token: credential, nonce, referral_code: referralCode },
          })
          keepToken(token)
        } catch (e) {
          // show (e as StoreError).message; then a fresh nonce for the next try:
          void mount()
        }
      },
    })
    google.accounts.id.renderButton(button.current!, { type: 'standard', theme: 'outline', size: 'large', locale: 'fa' })
  }

  return (
    <>
      <Script src="https://accounts.google.com/gsi/client" strategy="afterInteractive" onReady={() => void mount()} />
      <div ref={button} />
    </>
  )
}
```

حالت پیش‌فرض گوگل، یعنی پاپ‌آپ، را عوض نکنید: در حالت ریدایرکت، credential به جای صفحه به سرور شما می‌رود. حسابی که باز
می‌شود به این ترتیب پیدا می‌شود:

1. حسابی که این حساب گوگل از قبل به آن وصل است.
2. اگر نبود، حسابی که ایمیلش همان ایمیل تاییدشده گوگل است. از آن به بعد با این حساب گوگل هم باز می‌شود، و به صاحبش خبر داده
   می‌شود.
3. اگر این هم نبود، حسابی تازه با همان ایمیل.

ایمیل فقط وقتی تاییدشده حساب می‌شود که خود گوگل مرجع آن باشد: `email_verified` داشته باشد، و یا آدرس
<code dir="ltr">@gmail.com</code> باشد یا مال یک حساب Google Workspace. هر ایمیل دیگری را گوگل یک بار در گذشته تایید کرده و
شاید امروز دامنه‌اش مال کس دیگری باشد؛ پس با آن نه حسابی پیدا می‌شود، نه به حسابی وصل می‌شود، و نه ذخیره می‌شود. چنین
تازه‌واردی تا خودش ایمیلی اضافه نکند ایمیل ندارد
([روش‌های ورود](Store-API-Account.md#روش‌های-ورود-افزودن-و-حذف)). ورود با گوگل نام حساب را عوض نمی‌کند.

سه نوع حساب هیچ‌وقت فقط به خاطر یکی بودن ایمیل باز نمی‌شوند: حسابی که ورود دومرحله‌ای‌اش روشن است، حسابی که به حساب گوگل
دیگری وصل است، و حسابی که در مدیریت فروشگاه نقش دارد ([حسابی که نقشی دارد](Store-API-Account.md#حسابی-که-نقشی-دارد)). ورود با گوگل در این حالت `409` می‌گیرد، با
`این ایمیل از قبل حساب دارد؛ با روش همیشگی‌تان وارد شوید و گوگل را از تنظیمات حساب وصل کنید.` کاربر با روش همیشگی همان حساب
وارد می‌شود و گوگل را از داخل حسابش اضافه می‌کند ([روش‌های ورود](Store-API-Account.md#روش‌های-ورود-افزودن-و-حذف)). بقیه خطاها
مثل تلگرام است: `401`، `403` برای کاربر مسدود، `422` وقتی ورود با گوگل خاموش است یا فیلدی نیامده (`id_token`، `nonce`)،
`429`، و `502` وقتی گوگل در دسترس نیست.

## ثبت‌نام با ایمیل

وقتی `sign_in.email` برابر true است، می‌شود با ایمیل ثبت‌نام کرد. دو مرحله دارد، تا هر ایمیلی که فروشگاه نگه می‌دارد
تاییدشده باشد:

درخواست `POST /auth/register`:
```json
{
  "first_name": "سارا",
  "last_name": "احمدی",
  "email": "sara@example.com",
  "password": "kooh-e damavand 1404",
  "referral_code": "k7m2xq9p",
  "captcha": "0.mT9z3bVr2Q8yKp1sWnA4hD7eLc"
}
```

پاسخ `202` به `POST /auth/register`:
```json
{ "expires_in": 900 }
```

یک کد شش‌رقمی به آن ایمیل می‌رود؛ یا اگر از قبل حساب دارد، ایمیلی که همین را می‌گوید. پاسخ در هر دو حالت یکی است تا معلوم
نشود کدام ایمیل‌ها حساب دارند. متن صفحه بعد را هم همین‌طور بنویسید: «ایمیلی به sara@example.com فرستادیم. کدش را وارد کنید
— یا اگر از قبل حساب دارید، وارد شوید.» با درخواست دوباره، کد تازه‌ای جای کد قبلی را می‌گیرد.

ایمیل‌ها سهمیه دارند ([محدودیت‌ها و مدت اعتبار](#محدودیت‌ها-و-مدت-اعتبار)): هر آدرس ایمیل یک بار در دقیقه و ده بار در روز، و
هر شبکه بیست بار در ساعت (`429`)، به‌علاوه سهمیه ساعتی و روزانه خود فروشگاه و کل نصب (`503` وقتی یکی تمام شده باشد).
درخواستی که ایمیلی نفرستاده — چون رد شده یا ایمیلش نرفته — از این سهمیه‌ها کم نمی‌کند، ولی در سقف کلی درخواست‌های آن شبکه
همچنان شمرده می‌شود. در ایمیل ثبت‌نام هیچ‌کدام از چیزهایی که درخواست‌دهنده نوشته نمی‌آید.

درخواست `POST /auth/register/verify`:
```json
{ "email": "sara@example.com", "code": "۴۸۲۹۱۳" }
```

پاسخ `200` توکن را برمی‌گرداند ([توکن‌ها و Sessionها](#توکن‌ها-و-sessionها)): حساب ساخته شده و کاربر وارد شده — به
فروشگاه گزارش می‌شود و صاحب کد دعوت خبردار می‌شود.

**اگر دو نفر با یک ایمیل فرم ثبت‌نام بفرستند، حساب رمز عبور نمی‌گیرد.** کد به خود ایمیل می‌رود، پس وقتی کسی دارد با ایمیلی
ثبت‌نام می‌کند، هر کس دیگری هم می‌تواند برای همان ایمیل کد بخواهد. اگر ثبت‌نام‌های یک ایمیل با رمزهای متفاوتی فرستاده شده باشند — هر کدام که
اول آمده باشد، حتی آن که در همان یک دقیقه `429` گرفته — فروشگاه نمی‌داند کد آخر مال کدامشان است. این کد باز هم حساب را
می‌سازد، چون ثابت می‌کند ایمیل مال کاربر است، ولی حساب رمز عبور ندارد، و نام و کد دعوتی را هم که در ثبت‌نام‌ها یکی نبوده
نگه نمی‌دارد: `customer.has_password` برابر `false` است (و شاید `first_name` هم `null` باشد). پس بعد از ثبت‌نام
`has_password` را بخوانید و اگر `false` بود همان‌جا از کاربر رمز بخواهید (<code dir="ltr">PUT /me/password</code> با
<code dir="ltr">{ password }</code>، بدون رمز فعلی: [رمز عبور](Store-API-Account.md#رمز-عبور)). کاربری که بدون گذاشتن رمز
برود، بعدا از راه [فراموشی رمز عبور](#فراموشی-رمز-عبور) رمز می‌گذارد. اگر ثبت‌نام با همان رمز تکرار شود، هیچ‌کدام از
این‌ها پیش نمی‌آید.

```ts
const { token, customer } = await store<S['StoreSignInResponse']>('/auth/register/verify', { method: 'POST', json: { email, code } })
keepToken(token)
if (!customer.has_password) {
  const password = await askForPassword() // your form, right after the code: "choose a password to sign in with next time"
  await store<S['StoreMeResponse']>('/me/password', { method: 'PUT', json: { password } })
}
```

| فیلد | قاعده |
|---|---|
| `first_name` | ۱ تا ۶۴ کاراکتر |
| `last_name` | حداکثر ۶۴؛ برای هیچ، خالی بگذارید یا نفرستید |
| `email` | یک آدرس، حداکثر ۱۹۱ کاراکتر؛ با حروف کوچک نگه داشته می‌شود |
| `password` | دست‌کم ۸ کاراکتر، حداکثر ۷۲ بایت (هر حرف فارسی دو بایت است)، بدون کاراکتر NUL؛ دقیقا همان‌طور که تایپ شده پذیرفته می‌شود، با همه فاصله‌هایش |

خطای همه فیلدها با هم می‌آید (`422` زیر هر کدام)، و بعد خطای کپچا. کد فقط شش رقم است، رقم فارسی یا عربی هم قبول است:
فاصله یا خط تیره‌ای را که کاربر تایپ کرده پیش از فرستادن بردارید (کدی با شکل دیگر مثل کد اشتباه رد می‌شود و یک ورود ناموفق
حساب می‌شود). کد ۱۵ دقیقه اعتبار دارد و پنج بار می‌شود امتحانش کرد؛ کد اشتباه، منقضی، استفاده‌شده یا کدی که پنج بارش تمام
شده `422` روی `code` می‌گیرد (`کد درست نیست یا منقضی شده است.`).

کدهای اشتباه برای هر ایمیل سهمیه جداگانه‌ای دارند: ده در ساعت و بیست در روز، که هر کدام پیش از بررسی شمرده می‌شود، و فقط وقتی کدی برای آن
ایمیل منتظر باشد؛ پس وقتی کدی در کار نیست، حدس‌های یک غریبه چیزی از این سهمیه کم نمی‌کند. سهمیه که تمام شد، تا دوباره جا باز شود کدهای
آن ایمیل `429` می‌گیرند (`کدهای اشتباه زیادی برای این ایمیل وارد شد؛ …`)، کد تازه‌ای هم به
آن ایمیل نمی‌رود، و اگر حساب داشته باشد، روزی یک بار به صاحبش خبر داده می‌شود (`email_codes_failed`). `409` یعنی آن ایمیل در
این فاصله حساب گرفته است: کاربر را به ورود با رمز عبور ببرید. `503` یعنی ایمیل فروشگاه کار نمی‌کند؛ `502` یعنی همین یک ایمیل
نرفت.

## رمز عبور و مرحله دوم

درخواست `POST /auth/login`:
```json
{ "email": "sara@example.com", "password": "kooh-e damavand 1404", "captcha": "0.mT9z3bVr2Q8yKp1sWnA4hD7eLc" }
```

- پاسخ `200` — توکن ([توکن‌ها و Sessionها](#توکن‌ها-و-sessionها)).
- پاسخ `202` — رمز عبور درست بود و حساب کد برنامه احراز هویت را هم می‌خواهد. هنوز Sessionی ساخته نشده.
  پاسخ `202` به `POST /auth/login`:
  ```json
  { "two_factor": { "challenge": "206b15971eac2d02cb232593836cd114d37e86e2ba3f36ca53dff03645c8add6", "expires_in": 300 } }
  ```
- پاسخ `401` با `ایمیل یا رمز عبور درست نیست.` — یکی از این دو اشتباه است؛ API هیچ‌وقت نمی‌گوید کدام، و بررسی آدرس
  اشتباه همان‌قدر طول می‌کشد که رمز اشتباه.
- پاسخ `403` برای کاربر مسدود، `422` برای یک فیلد یا کپچا، `429` برای تلاش‌های ناموفق زیاد از این آدرس یا برای این حساب
  ([محدودیت‌ها و مدت اعتبار](#محدودیت‌ها-و-مدت-اعتبار)) — یا، اگر وب‌سایت کپچا دارد، وقتی این شبکه به سقف درخواست‌هایش
  رسیده باشد (`درخواست‌ها زیاد بود؛ …`: هر توکن کپچا پیش از بررسی در این سقف شمرده می‌شود) —، و `503` وقتی کپچا را نشود
  بررسی کرد.

در مرحله دوم، challenge را با کد شش‌رقمی‌ای بفرستید که برنامه همان لحظه نشان می‌دهد، یا با یکی از کدهای بازیابی حساب
([ورود دومرحله‌ای](Store-API-Account.md#ورود-دومرحله‌ای)). رقم فارسی، فاصله و خط تیره اشکالی ندارد؛ در کدهای بازیابی حروف
بزرگ و کوچک هم فرقی نمی‌کند. ورود با پیامک به چنین حسابی هم همین مرحله را دارد ([کد پیامکی](#کد-پیامکی)).

درخواست `POST /auth/login/2fa`:
```json
{ "challenge": "206b15971eac2d02cb232593836cd114d37e86e2ba3f36ca53dff03645c8add6", "code": "۴۸۲ ۹۱۳" }
```

پاسخ `200` توکن را برمی‌گرداند. کد اشتباه `422` روی `code` می‌گیرد
(`کد درست نیست؛ کد شش‌رقمی برنامه احراز هویت یا یکی از کدهای بازیابی را وارد کنید.`)؛ هر challenge پنج کد می‌پذیرد و پنج
دقیقه اعتبار دارد. هر کد فقط یک بار کار می‌کند: از دو ورود با یک کد، فقط یکی وارد می‌شود. `401` یعنی challenge دیگر کار
نمی‌کند (منقضی شده، امتحان‌هایش تمام شده، یا در این فاصله ورود دومرحله‌ای خاموش شده): به مرحله رمز عبور برگردید.

هر کسی به این مرحله برسد رمز عبور را دارد، پس کدهای هر حساب سهمیه جداگانه‌ای دارند، از همه آدرس‌ها با هم: ۱۰ کد اشتباه
در ساعت و ۲۰ در روز، که هر کدام پیش از بررسی شمرده می‌شود (کد درست شمارش خودش را برمی‌گرداند). وقتی سهمیه تمام شود، پاسخ
هر کدی با شکل درست `429` است — شش رقم، یا ده کاراکتر کد بازیابی (هر چیز دیگری همان `422` می‌ماند و از سهمیه کم نمی‌کند)
—، و به کاربر خبر داده می‌شود — روزی یک بار، با اعلان `second_step_locked`
([انواع اعلان](Store-API-Notifications.md#انواع-اعلان)).

```ts
const answer = await store<S['StoreSignInResponse'] | S['StoreTwoFactorResponse']>('/auth/login', {
  method: 'POST',
  json: { email, password, captcha },
})
if ('two_factor' in answer) {
  const code = await askForCode() // your form: six digits, or a recovery code
  const { token } = await store<S['StoreSignInResponse']>('/auth/login/2fa', {
    method: 'POST',
    json: { challenge: answer.two_factor.challenge, code },
  })
  keepToken(token)
} else {
  keepToken(answer.token)
}
```

## فراموشی رمز عبور

1. درخواست `POST /auth/password/forgot` با <code dir="ltr">{ email, captcha? }</code> پاسخ `202` با
   <code dir="ltr">{ "expires_in": 900 }</code> می‌گیرد. به آدرسی که حساب دارد کد فرستاده می‌شود؛ به آدرسی که حساب ندارد،
   ایمیلی که می‌گوید حسابی ندارد — روزی یک بار (اگر همان روز دوباره خواسته شود، چیزی نمی‌رود). پاسخ و سهمیه‌ها در هر دو حالت
   یکی است، پس معلوم نمی‌شود کدام آدرس‌ها حساب دارند ([محدودیت‌ها و مدت اعتبار](#محدودیت‌ها-و-مدت-اعتبار)). اگر ایمیل فروشگاه
   کار نکند `503` می‌گیرید. روی PHP-FPM و LiteSpeed ایمیل بعد از پاسخ فرستاده می‌شود، پس از زمان پاسخ هم چیزی معلوم نمی‌شود، و
   اگر آن ایمیل نرود از سهمیه کم نمی‌شود. جاهای دیگر ایمیل پیش از پاسخ می‌رود و خطایش `502` است.
2. درخواست `POST /auth/password/reset` با `{ email, code, password }` پاسخ `200` با توکن می‌گیرد: رمز عبور گذاشته می‌شود،
   همه Sessionهای حساب تمام می‌شوند و به کاربر خبر داده می‌شود (`password_changed`). اگر ورود دومرحله‌ای روشن باشد
   (بازنشانی آن را روشن نگه می‌دارد)، به جای آن `202` با `{ two_factor }` می‌آید و هنوز چیزی عوض نمی‌شود:
   `POST /auth/login/2fa` مثل بالا رمز عبور را می‌گذارد، Sessionها را تمام می‌کند و کاربر را وارد می‌کند.

این روش برای هر حسابی که ایمیل دارد کار می‌کند، `sign_in.email` هر چه باشد؛ کاربری هم که با گوگل ثبت‌نام کرده و هیچ‌وقت رمز
عبوری نگذاشته، از همین راه رمز می‌گذارد. فقط یک استثنا دارد: حسابی که در مدیریت فروشگاه نقش دارد
([حسابی که نقشی دارد](Store-API-Account.md#حسابی-که-نقشی-دارد)) و ورود دومرحله‌ای ندارد. کد درست هم برای آن `403` می‌گیرد
(`رمز این حساب با کد ایمیلی عوض نمی‌شود، چون در مدیریت فروشگاه نقش دارد؛ …`) و چیزی عوض نمی‌شود: صاحبش با تلگرام یا گوگل وارد
می‌شود، ایمیل را حذف می‌کند و دوباره با رمز تازه اضافه‌اش می‌کند. کد اشتباه `422` روی `code` می‌گیرد و مثل کد ثبت‌نام از سهمیه کدهای اشتباه آن ایمیل
کم می‌کند؛ قاعده رمز عبور هم همان قاعده ثبت‌نام است.

## کد پیامکی

وقتی `sign_in.phone` برابر true است می‌شود با کد پیامکی وارد شد: در وب‌سایت روشن است و پیامکش هم می‌رود. دو قدم دارد، و پاسخ
قدم اول یکی است، چه شماره حساب داشته باشد چه نداشته باشد:

درخواست `POST /auth/phone`:
```json
{ "phone": "۰۹۱۲ ۳۴۵ ۶۷۸۹", "captcha": "0.mT9z3bVr2Q8yKp1sWnA4hD7eLc" }
```

پاسخ `202` به `POST /auth/phone`:
```json
{ "sent": true, "expires_in": 300, "resend_in": 60 }
```

فیلد `phone` یک شماره موبایل ایران است، هر طور که کاربر بنویسد: `09123456789`، `9123456789`،
<code dir="ltr">+989123456789</code>، `00989123456789`، با رقم فارسی یا عربی، با فاصله، خط تیره یا پرانتز بین رقم‌ها. فروشگاه
آن را با قالب E.164 نگه می‌دارد (<code dir="ltr">+989123456789</code>). هر چیز دیگری (تلفن ثابت، شماره کشور دیگر) `422` روی
`phone` می‌گیرد (`شماره موبایل درست نیست؛ یک شماره موبایل ایران را مثل 09121234567 بنویسید.`؛ برای فیلد خالی:
`شماره موبایل را وارد کنید.`).

کد شش‌رقمی به شماره پیامک می‌شود، چه حساب داشته باشد چه نه، و پاسخ هم چیزی از این نمی‌گوید. کد `expires_in` ثانیه (۵ دقیقه)
اعتبار دارد و پنج بار می‌شود امتحانش کرد. `resend_in` (۶۰) فاصله تا کد بعدی همان شماره است؛ درخواست زودتر `429` با
`Retry-After` می‌گیرد (`برای این شماره همین حالا کد فرستاده شد؛ … ثانیه دیگر دوباره امتحان کنید.`). کد تازه فقط وقتی جای کد
قبلی را می‌گیرد که سرویس پیامک آن را پذیرفته باشد؛ اگر پیامک نرود، کد قبلی همچنان کار می‌کند.

درخواست `POST /auth/phone/verify`:
```json
{ "phone": "09123456789", "code": "۴۸۲۹۱۳", "referral_code": "k7m2xq9p" }
```

پاسخ `200` توکن را می‌دهد ([توکن‌ها و Sessionها](#توکن‌ها-و-sessionها)). اگر این شماره، شماره موبایل تاییدشده یکی از کاربران
فروشگاه باشد (در ربات فرستاده، یا در وب‌سایت ثابت کرده)، او با سرویس‌ها و کیف پولش وارد می‌شود. اگر برای فروشگاه تازه باشد،
حسابی فقط با همین شماره ساخته می‌شود (`first_name` و `last_name` برابر `null`: بگذارید نامش را اضافه کند، با `PATCH /me` —
[نام‌ها](Store-API-Account.md#نام‌ها))، به فروشگاه گزارش می‌شود و به صاحب کد دعوت خبر داده می‌شود.

گاهی دو حساب یک شماره دارند: شماره‌ای که در ربات فرستاده شده و بعد به کس دیگری رسیده، یا کسی که در وب‌سایت با شماره ثبت‌نام
کرده و بعد ربات همان شماره را روی حساب تلگرام دیگری ثبت کرده است. در این حالت حسابی که تلگرام دارد باز می‌شود، و اگر هر دو
مثل هم بودند، آنکه دیرتر دیده شده. پاسخ `merge` هم دارد، یعنی پیشنهاد یکی کردن حساب دیگر با این یکی، چون کد، شماره را برای
هر دو ثابت کرده است ([پیشنهاد ادغام](Store-API-Account.md#پیشنهاد-ادغام)). آن را همان‌طور نشان دهید که وقتی کاربر روش ورودی
اضافه می‌کند و معلوم می‌شود مال حساب دیگری است. اگر گفت آن حساب هم مال خودش است، `POST /me/merge` را با توکن تازه بفرستید؛
وگرنه آن حساب دیگر راه ورودی ندارد. وقتی ادغام مجاز نباشد (یکی از حساب‌ها مسدود است، هر دو از یک نوع روش ورود دارند، یا هر
دو نماینده‌اند) یا حساب دیگر ورود دومرحله‌ای داشته باشد، پیشنهادی نمی‌آید.

پاسخ `200` به `POST /auth/phone/verify`، وقتی حساب دیگری هم این شماره را دارد:
```json
{
  "token": "…",
  "customer": { "id": 4210, "telegram": { "id": 123456789, "username": "ali" }, "phone": "+989123456789", "…": "…" },
  "merge": {
    "token": "c1f0…",
    "expires_in": 900,
    "account": { "name": null, "created_at": "2026-09-01T10:00:00+00:00", "services": 1, "orders": 2, "balance": "0.00", "telegram": false, "email": false, "google": false, "phone": true },
    "keeps": "other"
  }
}
```

کد پیامکی راه ورود ضعیف‌تری از تلگرام و گوگل است: اگر سیم‌کارت به نام کس دیگری تعویض شود یا اپراتور شماره را به کس دیگری
بدهد، پیامک به دست او می‌رسد. پس حسابی که ورود دومرحله‌ای دارد به جای توکن پاسخ `202` با یک challenge می‌گیرد، مثل بعد از رمز عبور
([رمز عبور و مرحله دوم](#رمز-عبور-و-مرحله-دوم)): `POST /auth/login/2fa` با کد برنامه احراز هویت Session را باز می‌کند
(`session.method` برابر `phone_2fa`، همراه `merge` اگر باشد). Sessionی که فقط با پیامک وارد شده (`session.method`
برابر `phone`) برای API مدیران فروشگاه ورود قوی نیست.

فرم را دو قدمی بسازید: اول شماره (همراه کپچا، اگر <code dir="ltr">GET /</code> آن را بخواهد)، بعد شش خانه برای کد با شمارش
معکوس از `resend_in`. وقتی به صفر رسید «ارسال دوباره» فعال شود و دوباره `POST /auth/phone` را بفرستد؛ لینکی هم برای برگشتن و
عوض کردن شماره بگذارید. کدی که شش رقم نیست مثل کد اشتباه رد می‌شود و یک ورود ناموفق حساب می‌شود: پیش از فرستادن، فاصله‌ها را
بردارید.

```ts
async function askCode(phone: string, captcha?: string): Promise<number> {
  const sent = await store<S['StoreSmsSentResponse']>('/auth/phone', { method: 'POST', json: { phone, captcha } })
  return sent.resend_in // the «ارسال دوباره» countdown, in seconds
}

async function signInByCode(phone: string, code: string): Promise<S['StoreCustomer']> {
  let answer = await store<S['StoreSignInResponse'] | S['StoreTwoFactorResponse']>('/auth/phone/verify', {
    method: 'POST',
    json: { phone, code, referral_code: localStorage.getItem('referral-code') ?? undefined },
  })
  if ('two_factor' in answer) {
    const appCode = await askForCode() // your form: six digits, or a recovery code
    answer = await store<S['StoreSignInResponse']>('/auth/login/2fa', {
      method: 'POST',
      json: { challenge: answer.two_factor.challenge, code: appCode },
    })
  }
  keepToken(answer.token)
  if (answer.merge) await offerMerge(answer.merge) // your dialog: the other account; POST /me/merge on «yes»
  return answer.customer
}
```

خطاها:

- کد `422` بدون فیلد، وقتی وب‌سایت ورود با پیامک ندارد (`ورود با شماره موبایل برای این وب‌سایت فعال نیست.`): خاموش است،
  پیامک راه‌اندازی نشده، یا سایت نماینده‌ای است که مالک فروشگاه برایش کد نمی‌فرستد. <code dir="ltr">GET /</code> را دوباره
  بخوانید؛
- کد `422` روی `phone`، روی `captcha` ([کپچا](#کپچا))، و روی `code` برای کد اشتباه، منقضی، استفاده‌شده یا پنج بار امتحان‌شده
  (`کد درست نیست یا منقضی شده است.`؛ اگر کدی نیامده باشد: `کدی را که با پیامک فرستاده شد وارد کنید.`)؛
- کد `429` از `POST /auth/phone`، وقتی شماره همین حالا کد گرفته، یا پنج کد این ساعت یا ده کد امروزش تمام شده (روی هم در همه
  فروشگاه‌ها)، یا این شبکه بیست کد این ساعتش را گرفته است؛
- کد `429` از `POST /auth/phone/verify`، وقتی این شبکه ورود ناموفق زیاد داشته، یا سهمیه کدهای اشتباه شماره تمام شده
  (`کدهای اشتباه زیادی برای این شماره وارد شد؛ …`: ده در ساعت و بیست در روز، که هر کدام پیش از بررسی شمرده می‌شود). شمارش
  فقط وقتی است که کدی به شماره رفته و هنوز استفاده نشده باشد؛ پس اگر غریبه‌ای برای شماره‌ای که کدی نخواسته کد حدس بزند، صاحب
  شماره ضرری نمی‌کند. کدهای اشتباه جلوی فرستادن کد تازه را هم نمی‌گیرند: فقط تا وقتی جا باز شود، کدهای آن شماره پذیرفته
  نمی‌شوند؛
- کد `502`، وقتی سرویس پیامک آن را نپذیرفته (`پیامک فرستاده نشد؛ کمی بعد دوباره امتحان کنید.`): از سهمیه‌ای کم نشده و کد
  قبلی، اگر بوده، هنوز کار می‌کند؛ همان لحظه می‌شود دوباره درخواست داد. دلیلش در لاگ فروشگاه است، با شماره پوشیده؛
- کد `503`، وقتی سهمیه پیامک فروشگاه یا کل نصب فعلا تمام شده (`فعلا پیامکی از این فروشگاه فرستاده نمی‌شود؛ …`)، یا کپچا را
  نشده بررسی کرد؛
- کد `403`، وقتی حساب مسدود است (بعد از اینکه کد درست بود).

کاربری که وارد شده هم می‌تواند شماره‌ای به حسابش اضافه کند، آن را بردارد، و با یک کد دوباره ثابتش کند
([روش‌های ورود](Store-API-Account.md#روش‌های-ورود-افزودن-و-حذف)، [ورود تازه](Store-API-Account.md#ورود-تازه)). پیامک برای
کل نصب یک‌جا تنظیم می‌شود ([پیامک](Sms.md)).

## کپچا

اگر `captcha` در <code dir="ltr">GET /</code> برابر `null` نباشد، پنج فرم باید فیلد `captcha` را بفرستند، یعنی توکن ویجت که
برای action همان فرم حل شده است (`x-captcha` در قرارداد API):

| فرم | action |
|---|---|
| `POST /auth/register` | `sign_up` |
| `POST /auth/login` | `sign_in` |
| `POST /auth/password/forgot` | `password_reset` |
| `POST /auth/phone` | `phone_sign_in` |
| `POST /reviews` | `review` ([نظرات](Store-API-Reviews.md#ثبت-نظر)) — وب‌سایت بدون کپچا فقط نظر کاربرانی را می‌پذیرد که وارد شده‌اند |

اگر توکن نیامده باشد یا قبول نشود (برای action دیگری حل شده، روی هاستی حل شده که مال وب‌سایت نیست، یعنی جز آدرس و Originهای
آن، منقضی شده، یا قبلا استفاده شده)، پاسخ `422` روی `captcha` است (`تایید امنیتی انجام نشد؛ دوباره تلاش کنید.`). اگر فروشگاه
همان لحظه نتواند بررسی‌اش کند، پاسخ `503` است (`تایید امنیتی در دسترس نیست؛ کمی بعد دوباره تلاش کنید.`). هر توکن یک بار مصرف
است: بعد از هر پاسخ ویجت را ریست کنید و پیش از فرستادن بعدی منتظر توکن تازه بمانید. توکن ردشده در فرم‌های ورود از سقف
درخواست‌های آن شبکه کم می‌کند (۱۲۰ nonce، state، کد و توکن ردشده در ۱۰ دقیقه)، و در فرم نظر از سهمیه خود نظرات
([نظرات](Store-API-Reviews.md#ثبت-نظر)).

فیلد `captcha` به شکل `{ driver, site_key, challenge_url }` است و یکی از این دو کپچاست:

- **کپچای `turnstile`** — Cloudflare Turnstile. ویجت آن را با `site_key` نشان دهید و action فرم را بدهید (`action` در
  `turnstile.render`، یا `data-action`)؛ `challenge_url` برابر `null` است. هر توکن ۳۰۰ ثانیه اعتبار دارد و فروشگاه آن را با
  Cloudflare بررسی می‌کند.
  ```ts
  // <Script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" onReady={…} />
  declare const turnstile: {
    render(el: HTMLElement | string, o: { sitekey: string; action?: string; callback?: (t: string) => void; 'expired-callback'?: () => void }): string
    reset(widgetId?: string): void
  }

  const widgetId = turnstile.render('#captcha', {
    sitekey: shop.captcha!.site_key!,
    action: 'sign_in', // the form's action
    callback: (token) => setCaptcha(token),
    'expired-callback': () => setCaptcha(undefined),
  })
  // …after every answer to a request that carried it:
  turnstile.reset(widgetId)
  setCaptcha(undefined)
  ```
- **کپچای `altcha`** — [ALTCHA](https://altcha.org)، متن‌باز، بدون سرویس واسط و بدون کلید (`site_key` برابر `null` است)؛ پس
  روی هر هاستی کار می‌کند، حتی جایی که Cloudflare در دسترس نیست. ویجت آن هر بار با action فرم یک چالش تازه از `challenge_url`
  فروشگاه می‌گیرد (`GET /captcha/challenge?action=sign_up`) که هیچ‌وقت کش نمی‌شود. مرورگر بازدیدکننده در یک لحظه آن را حل
  می‌کند و ویجت یک payload (JSON به base64) به فرم می‌دهد که با نام `captcha` فرستاده می‌شود. هر چالش یک بار مصرف است و ۱۵
  دقیقه وقت دارد، و جوابش در فرمی با action دیگر قبول نمی‌شود. `GET /captcha/challenge` وقتی وب‌سایت Turnstile دارد یا اصلا
  کپچا ندارد `404` می‌دهد (`تایید امنیتی این وب‌سایت چالشی از فروشگاه نمی‌گیرد.`)، و برای actionی که ۱ تا ۳۲ کاراکتر از
  <code dir="ltr">A-Z a-z 0-9 - \_</code> نباشد `422` روی `action`.
  ```tsx
  // npm i altcha — the <altcha-widget> web component
  import 'altcha'

  <altcha-widget challengeurl={`${shop.captcha!.challenge_url}?action=sign_up`} ref={widget} />
  // its `statechange` event carries the payload once solved: ev.detail.state === 'verified' → ev.detail.payload
  ```

**فرم‌های خود سایت**، مثل فرم تماس یا عضویت در خبرنامه، هم می‌توانند همین کپچا را داشته باشند، با actionی که خود سایت تعیین
می‌کند (۱ تا ۳۲ کاراکتر از <code dir="ltr">A-Z a-z 0-9 - \_</code>). بک‌اند سایت توکن را همان‌طور که از مرورگر بازدیدکننده
گرفته، سرور به سرور برای فروشگاه می‌فرستد تا بررسی‌اش کند: به حرف خود مرورگر که «کپچا را گذراندم» نمی‌شود اعتماد کرد.

درخواست `POST /captcha/verify`:
```json
{ "token": "0.mT9z3bVr2Q8yKp1sWnA4hD7eLc", "action": "contact", "remoteip": "203.0.113.7" }
```

پاسخ `200` به `POST /captcha/verify`:
```json
{ "passed": false, "action": "sign_in", "hostname": "shop.example.com", "verified_at": "2026-10-08T10:15:00+00:00", "reasons": ["action-mismatch"] }
```

پاسخ همیشه `200` است، چه کپچا قبول شده باشد چه نه. `action` و `hostname` می‌گویند توکن برای کدام action و روی کدام هاست حل
شده، تا جایی که خود کپچا بگوید (ALTCHA هاست را نمی‌گوید). `reasons` دلیل رد است: `hostname-mismatch` (روی هیچ‌کدام از
هاست‌های وب‌سایت حل نشده)، `action-mismatch`، `timeout-or-duplicate` (منقضی شده، یا قبلا استفاده شده)،
`invalid-input-response`، `missing-input-response`، و کدهای خود Cloudflare به همان شکل. هر توکن فقط یک بار پذیرفته می‌شود.

فیلد اختیاری `remoteip` آدرس بازدیدکننده است، همان‌طور که به بک‌اند شما رسیده (IPv4 یا IPv6): فروشگاه توکن‌های ردشده را با
شبکه او می‌شمارد (آدرس IPv6 با <code dir="ltr">/64</code> آن) و در Turnstile آن را همراه توکن به Cloudflare می‌دهد. اگر
نفرستید، همه بازدیدکننده‌ها با آدرس بک‌اند شما شمرده می‌شوند.

خطاها: `409` وقتی وب‌سایت کپچا ندارد (`این وب‌سایت تایید امنیتی ندارد؛ آن را در پنل، تنظیمات وب‌سایت، روشن کنید.`)؛ `422`
روی `token` (نیامده، یا بیش از ۴۰۹۶ کاراکتر است)، روی `action`، یا روی `remoteip` وقتی آدرس IP نیست
(<code>remoteip باید آدرس IP بازدیدکننده باشد (IPv4 یا IPv6).</code>)؛ `503` وقتی نشود بررسی‌اش کرد؛ و `429`
(`درخواست‌های تایید زیادی فرستاده شد؛ …`). این سهمیه پیش از بررسی توکن شمرده می‌شود، پس درخواستی که `429` گرفته به
Cloudflare نمی‌رسد، و دو بخش دارد:

- **سهمیه وب‌سایت**: ۳٬۰۰۰ توکن در ۱۰ دقیقه، قبول‌شده یا نه، چون همه بازدیدکننده‌ها از یک بک‌اند می‌آیند.
- **سهمیه شبکه بازدیدکننده**: ۱۲۰ توکن ردشده در ۱۰ دقیقه از شبکه `remoteip`، یا اگر نفرستاده باشید، از شبکه بک‌اند شما.
  توکنی که قبول شود یا نشود بررسی‌اش کرد از این سهمیه کم نمی‌کند.

این سهمیه مال خود وب‌سایت است و از سقف ورودها کم نمی‌کند، پس رباتی که توکن الکی به فرم‌های شما می‌فرستد جلوی ورود کسی را
نمی‌گیرد. `remoteip` را بفرستید تا ربات سهمیه ۱۲۰تایی شبکه خودش را تمام کند، نه سهمیه همه را؛ و پیش از پرسیدن از فروشگاه،
خودتان هم برای فرم‌هایتان محدودیتی بگذارید.

## مینی‌اپ

مینی‌اپ تلگرام فروشگاه ([دو در](Store-API.md#دو-در)) کاربرش را با چیزی وارد می‌کند که تلگرام موقع باز شدن به آن می‌دهد: داده
راه‌اندازی، `Telegram.WebApp.initData`، که تلگرام با توکن ربات فروشگاه امضایش می‌کند. این امضا را فقط تلگرام می‌تواند بسازد،
چون توکن را دارد؛ مینی‌اپ فقط آن را می‌رساند. با کلید مینی‌اپ این تنها راه ورود است؛ با کلید وب‌سایت، مسیر
`POST /auth/mini-app` وجود ندارد (`404`).

درخواست `POST /auth/mini-app`:
```json
{
  "init_data": "query_id=AAHdF6IQAAAAAN0XohDhrOrc&user=%7B%22id%22%3A123456789%2C%22first_name%22%3A%22Ali%22%7D&auth_date=1793000000&hash=8b1e3c0a7f5d2e9b4c6a1f0e3d7b9c2a5e8f1d4b7a0c3e6f9b2d5a8c1e4f7b0a",
  "referral_code": "k7m2xq9p"
}
```

پاسخ `200` توکن را می‌دهد ([توکن‌ها و Sessionها](#توکن‌ها-و-sessionها)). کاربر همان کاربر فروشگاه با آن حساب تلگرام
است — کاربر خود ربات، با سرویس‌ها و کیف پولش — یا تازه‌واردی که دقیقا همان‌طور که ربات ثبت‌نام می‌کند ثبت می‌شود.

**چطور بررسی می‌شود**، طبق مستندات تلگرام:

- مقدار `init_data` را دقیقا همان‌طور که تلگرام داده بفرستید، حداکثر ۴۰۹۶ بایت. همه فیلدها جز `hash` به ترتیب نام و به شکل
  خط‌های `name=value` با مقدار decodeشده کنار هم می‌آیند و با HMAC-SHA256 امضا می‌شوند. کلید امضا هم خودش HMAC-SHA256 توکن
  ربات با کلید `WebAppData` است، و `hash` باید همین امضا به هگز باشد. اگر فیلدی دو بار آمده باشد، `hash` نباشد، یا امضا با
  توکن ربات دیگری باشد، داده معتبر نیست.
- فیلد `auth_date` زمان ساخته شدن داده در تلگرام است: حداکثر یک روز پیش (۸۶٬۴۰۰ ثانیه)، و حداکثر ۶۰ ثانیه جلوتر از ساعت
  فروشگاه.
- فیلد `user.id` حساب تلگرام است: همان شناسه عددی که ربات کاربرانش را با آن می‌شناسد.

**مدت اعتبار.** با داده راه‌اندازی تا یک روز بعد از باز شدن مینی‌اپ می‌شود وارد شد، ولی تازه بودن ورود از لحظه‌ای حساب
می‌شود که تلگرام داده را ساخته، نه وقتی به فروشگاه رسیده: `session.recent_until` در پاسخ `GET /me` پانزده دقیقه بعد از
`auth_date` است و وقتی گذشت `null` می‌شود. اگر داده قدیمی‌تر باشد، کارهایی که ورود تازه می‌خواهند انجام نمی‌شوند تا کاربر
یک روش ورود را دوباره ثابت کند، با داده راه‌اندازی تازه یا رمز اثر انگشت
([ورود تازه](Store-API-Account.md#ورود-تازه)). عمر خود Session مثل بقیه است
([توکن‌ها و Sessionها](#توکن‌ها-و-sessionها))؛ `method` آن `mini_app` است، که ورود قوی حساب می‌شود. توکنش را نگه دارید و دفعه
بعد با همان ادامه دهید (با `GET /me` مطمئن شوید هنوز معتبر است و `telegram.id` حساب با داده راه‌اندازی یکی است)؛ وگرنه هر بار
باز شدن مینی‌اپ یک Session تازه می‌سازد.

**کد دعوت** آن چیزی است که در پارامتر شروع مینی‌اپ بعد از <code dir="ltr">ref_</code> می‌آید
(`Telegram.WebApp.initDataUnsafe.start_param`، مثلا `ref_k7m2xq9p`): آن را در `referral_code` بفرستید. مثل هر ورود دیگری
([کدهای دعوت در ثبت‌نام](#کدهای-دعوت-در-ثبت‌نام))، فقط تازه‌وارد زیرمجموعه صاحب کد می‌شود.

خطاها:

- پاسخ `401` با `ورود از مینی‌اپ تایید نشد؛ مینی‌اپ را ببندید و دوباره از ربات باز کنید.` — داده معتبر نیست: مال ربات
  دیگری است، دست خورده، بیش از یک روز از آن گذشته، یا جلوتر از ساعت فروشگاه است. دوباره فرستادن همان داده فایده‌ای ندارد؛
  باید مینی‌اپ را دوباره باز کرد.
- پاسخ `403` — کاربر مسدود است.
- پاسخ `422` روی `init_data` — چیزی فرستاده نشده است.
- پاسخ `429` — هر خطا یک ورود ناموفق از آن آدرس شمرده می‌شود ([محدودیت‌ها و مدت اعتبار](#محدودیت‌ها-و-مدت-اعتبار)).
- پاسخ `404` با `این فروشگاه فعلا در دسترس نیست.` — مینی‌اپ خاموش است (یا فروشگاه نماینده بسته شده)؛ وب‌سایت خاموش هم همین
  پاسخ را می‌دهد.

اگر صفحه در مرورگر و بیرون از تلگرام باز شود، داده راه‌اندازی ندارد و کسی نمی‌تواند وارد شود.

## پیش‌نمایش پنل

مالک فروشگاه، یا نماینده در فروشگاه خودش، می‌تواند مینی‌اپ را در پنل از چشم یکی از کاربران فروشگاه ببیند؛ فقط برای تماشا،
چون فروشگاه زنده است. پنل درخواستش را می‌فرستد (<code dir="ltr">POST /api/{panel}/mini-app/preview</code> با `user_id`
کاربر؛ برای کسی که کاربر این فروشگاه نیست یا مسدود است `422`) و توکن یک Session از آن کاربر را به مینی‌اپ می‌دهد، که در
`GET /me` با `session.method` برابر `preview` شناخته می‌شود ([حساب کاربری](Store-API-Account.md#حساب-کاربری)). مینی‌اپ آن را
مثل توکن خودش با هر درخواست می‌فرستد.

- **فقط با کلید مینی‌اپ.** با کلید وب‌سایت این توکن کار نمی‌کند: endpoint کاربر `401` می‌دهد، endpointی که برای مهمان هم باز
  است (کاتالوگ، `POST /reviews`) طوری جواب می‌دهد که انگار توکنی نیامده، و API مدیران فروشگاه هیچ‌وقت آن را نمی‌پذیرد.
- **فقط برای خواندن.** هر درخواستی جز `GET` و `HEAD` پیش از هر کاری `403` می‌گیرد: سفارش، پرداخت، رسید، تیکت و علامت
  «خوانده شد»، گردونه، اکانت تست، کد هدیه، انتقال، نظر، ثابت کردن روش ورود، تغییر حساب یا روش‌های ورودش، و حتی خروج:
  ```json
  { "message": "این پیش‌نمایش است؛ در آن چیزی ذخیره یا فرستاده نمی‌شود.", "request_id": "c8e2f4a6b0d1e3f5" }
  ```
  فقط یک استثنا دارد: قیمت سرویس دلخواه (`POST /custom-services/quote`)، که صفحه ساخت سرویس خودش آن را می‌پرسد و فقط قیمت را
  حساب می‌کند — آن هم نه با `discount_code`، چون هر کد نادرست یکی از دفعه‌های مجاز خود کاربر را مصرف می‌کند.
- **۳۰ دقیقه.** ۳۰ دقیقه بعد از باز شدن تمام می‌شود، هر قدر هم استفاده شده باشد، و هیچ‌وقت تمدید نمی‌شود؛ بعد از آن مثل هر
  Session تمام‌شده‌ای `401` می‌گیرد. هیچ روش ورودی را ثابت نمی‌کند: `session.recent_until` آن `null` است و هیچ‌وقت قوی حساب
  نمی‌شود.
- **به حساب کاربر گذاشته نمی‌شود.** بازدید او شمرده نمی‌شود، در دستگاه‌هایش نمی‌آید
  ([دستگاه‌ها](Store-API-Account.md#دستگاه‌ها)) و در سقف آن‌ها هم حساب نمی‌شود، هیچ‌کدام از Sessionهایش را نمی‌بندد، و به
  خودش هم خبری داده نمی‌شود. اینکه چه کسی آن را به جای کدام کاربر باز کرده، در لاگ فروشگاه می‌ماند.
- **مینی‌اپ خاموش** هم در پیش‌نمایش باز می‌شود: با کلید مینی‌اپ، درخواستی که توکن یک پیش‌نمایش معتبر را دارد،
  <code dir="ltr">GET /</code> هم، طوری جواب می‌گیرد که انگار مینی‌اپ روشن است، تا مالک بتواند پیش از روشن کردن امتحانش کند.
  بدون آن توکن، پاسخ همان `404` با `این فروشگاه فعلا در دسترس نیست.` است.

## کدهای دعوت در ثبت‌نام

درخواست‌های `POST /auth/telegram`، <code dir="ltr">/auth/google</code>، <code dir="ltr">/auth/register</code>،
<code dir="ltr">/auth/phone/verify</code> و <code dir="ltr">/auth/mini-app</code> فیلد `referral_code` را می‌گیرند، یعنی کد
دعوت یک کاربر ([برنامه زیرمجموعه‌گیری](Store-API-After-Buying.md#برنامه-زیرمجموعه‌گیری)). فقط تازه‌وارد، یعنی کسی که حسابش با
همین ورود ساخته می‌شود، زیرمجموعه صاحب کد می‌شود؛ کاربر قبلی فروشگاه هیچ‌وقت زیرمجموعه کس دیگری نمی‌شود. حروف بزرگ و کوچک
در کد فرقی ندارد و رقم فارسی هم قبول است. اگر کد ناشناخته یا مال کاربر مسدود باشد، یا زیرمجموعه‌گیری آن لحظه خاموش باشد،
بی‌خطا نادیده گرفته می‌شود. کدی را که بازدیدکننده با آن آمده نگه دارید و موقع ورود بفرستید:

```ts
// Any page: https://shop.example.com/?ref=k7m2xq9p
const ref = new URLSearchParams(location.search).get('ref')
if (ref) localStorage.setItem('referral-code', ref)
// …later: referral_code: localStorage.getItem('referral-code') ?? undefined
```

## محدودیت‌ها و مدت اعتبار

| چه چیزی | محدودیت |
|---|---|
| ورودهای ناموفق با هر روشی — تلگرام، گوگل، رمز عبور، کد ایمیل یا پیامک، کد مرحله دوم، داده راه‌اندازی مینی‌اپ، رمز عبوری که پیش از یک تغییر دوباره وارد می‌شود، روش ورودی که دوباره ثابت می‌شود (از جمله رمز اثر انگشت) | ۳۰ بار برای هر آدرس کلاینت در ۱۵ دقیقه؛ این بازه با اولین شکست شروع می‌شود و یک ورود موفق آن را نمی‌بندد. IPv6 با <code dir="ltr">/64</code> آن شمرده می‌شود |
| رمزهای ناموفق برای یک آدرس ایمیل، و کدهای ناموفق برای یک ایمیل یا شماره موبایل، وقتی کدی برایش منتظر است | ۵۰ بار در ۱۵ دقیقه، از همه آدرس‌ها با هم |
| کدهای مرحله دوم برای یک حساب | ۱۰ کد اشتباه در ساعت و ۲۰ در روز، از همه آدرس‌ها با هم ([رمز عبور و مرحله دوم](#رمز-عبور-و-مرحله-دوم)) |
| کدهای اشتباه ایمیل‌شده به یک آدرس — و کدهایی که حساب هنگام افزودن ایمیل امتحان می‌کند | ۱۰ در ساعت و ۲۰ در روز، هر کدام پیش از بررسی شمرده می‌شود، فقط وقتی کدی برای آن آدرس منتظر است؛ بعد تا جا باز نشود کد تازه‌ای به آن آدرس نمی‌رود، و حساب آن روزی یک بار خبردار می‌شود |
| درخواست‌هایی که برای ورود به فروشگاه می‌رسد: nonceها، stateهای ریدایرکت، ایمیل‌های درخواست‌شده، توکن‌های کپچای ردشده در فرم‌های ورود | ۱۲۰ بار برای هر آدرس کلاینت در ۱۰ دقیقه |
| ایمیل‌هایی که شبکه یک آدرس کلاینت درخواست می‌کند | ۲۰ در ساعت |
| ایمیل به یک آدرس | یکی در دقیقه، و ۱۰ در روز از همه فروشگاه‌ها با هم |
| کدهایی که کاربر واردشده هنگام افزودن ایمیل درخواست می‌کند | ۵ در روز |
| ایمیلی که به یک آدرس می‌گوید حسابی ندارد | روزی یک بار |
| کد پیامکی به یک شماره | یکی در دقیقه در هر فروشگاه، و ۵ در ساعت و ۱۰ در روز از همه فروشگاه‌ها با هم |
| کدهای پیامکی که شبکه یک آدرس کلاینت درخواست می‌کند | ۲۰ در ساعت |
| کدهای پیامکی که کاربر واردشده درخواست می‌کند — افزودن شماره، یا ثابت کردن دوباره شماره خودش | ۱۰ در روز |
| کدهای پیامکی اشتباه برای یک شماره — و کدهایی که حساب هنگام افزودن یا ثابت کردن آن امتحان می‌کند | ۱۰ در ساعت و ۲۰ در روز، هر کدام پیش از بررسی شمرده می‌شود، فقط وقتی کدی برای شماره منتظر است؛ بعد تا وقتی جا باز شود کدهای آن شماره پذیرفته نمی‌شوند، ولی کد تازه باز هم فرستاده می‌شود |
| کدهای پیامکی که فروشگاه می‌فرستد | ۶۰ در ساعت و ۳۰۰ در روز؛ همه فروشگاه‌های یک نصب با هم، ۱۵۰ در ساعت و ۱٬۰۰۰ در روز. وقتی تمام شود، تا جا باز نشود کدی فرستاده نمی‌شود (`503`) |
| ایمیل‌های ورودی که فروشگاه می‌فرستد | ۶۰ در ساعت و ۳۰۰ در روز؛ همه فروشگاه‌های یک نصب با هم، ۱۵۰ در ساعت و ۱٬۰۰۰ در روز. وقتی تمام شود، تا جا باز نشود کدی فرستاده نمی‌شود (`503`) |
| ورودهایی که یک فروشگاه شروع می‌کند (nonceها؛ stateهای ریدایرکت، چه برای ورود و چه برای کاربر واردشده) | ۵٬۰۰۰ nonce در ۳۰ دقیقه و جداگانه ۵٬۰۰۰ state در ۱۰ دقیقه، که هنگام صادر شدن شمرده می‌شوند؛ بیشتر از هر کدام، `503` تا پایان آن بازه |
| توکن‌های کپچایی که بک‌اند سایت سنجیدنشان را از فروشگاه می‌خواهد | ۳٬۰۰۰ برای هر وب‌سایت در ۱۰ دقیقه، و ۱۲۰ توکن ردشده از شبکه یک بازدیدکننده (شبکه `remoteip`، وگرنه شبکه بک‌اند) در همان بازه — هیچ‌وقت از سهمیه ورودهای بالا |
| یک nonce | ۳۰ دقیقه، یک بار مصرف |
| state یک ریدایرکت | ۱۰ دقیقه |
| کد ایمیل | ۱۵ دقیقه، ۵ بار امتحان؛ کد تازه جایش را می‌گیرد |
| کد پیامکی | ۵ دقیقه، ۵ بار امتحان؛ کد تازه وقتی سرویس پیامک آن را پذیرفت جایش را می‌گیرد — کدی که برای ثابت کردن دوباره حساب است فقط در همان Sessionی که خواسته کار می‌کند |
| challenge یک مرحله دوم | ۵ دقیقه، ۵ کد |
| کلید برنامه احراز هویت که منتظر اولین کدش است | ۱۵ دقیقه، ۵ بار امتحان |
| یک چالش ALTCHA | ۱۵ دقیقه، یک بار مصرف |
| داده راه‌اندازی مینی‌اپ | یک روز بعد از باز شدن مینی‌اپ، برای ورود؛ ۱۵ دقیقه، برای ثابت کردن دوباره روش ورود |
| یک ورود تازه | ۱۵ دقیقه از ورود، یا از آخرین `POST /me/reauthenticate` — از `auth_date` داده راه‌اندازی، اگر همان آن را ثابت کرده ([ورود تازه](Store-API-Account.md#ورود-تازه)) |
| یک پیشنهاد ادغام | ۱۵ دقیقه، یک بار مصرف |
| یک Session | ۳۰ روز بدون استفاده، حداکثر ۱۸۰ روز؛ ۲۰ Session برای هر کاربر |
| پیش‌نمایش پنل از مینی‌اپ | ۳۰ دقیقه از باز شدنش، هر قدر هم استفاده شده باشد ([پیش‌نمایش پنل](#پیش‌نمایش-پنل)) |

هر `429` هدر `Retry-After` دارد (به ثانیه) و مدت انتظار را در پیامش هم می‌گوید. محدودیت‌های هر آدرس عمدا راحت گرفته
شده‌اند، چون اپراتورهای موبایل کاربران زیادی را پشت یک آدرس می‌گذارند؛ جلوی حدس زدن را محدودیت‌های هر حساب می‌گیرد. با این
حال، nonce را فقط وقتی بگیرید که کاربر واقعا می‌خواهد وارد شود، نه با هر بار باز شدن صفحه.

## آنچه مالک فروشگاه تنظیم می‌کند

- **وب‌سایت** — «تنظیمات وب‌سایت › اتصال»: آن را روشن کنید، آدرس سایت و Originهای دیگرش را وارد کنید (موقع ساخت سایت،
  `http://localhost:3000`)، و آدرس پایه را کپی کنید.
- **تلگرام** — در @BotFather، ربات فروشگاه › Bot Settings › Login Widget: آدرس سایت را، و برای روند ریدایرکت آدرس صفحه
  بازگشت را، زیر Allowed URLs اضافه کنید. Client ID (و برای ریدایرکت، Client Secret) را در «تنظیمات وب‌سایت › ورود با
  تلگرام» وارد و روشنش کنید. Client ID را BotFather می‌دهد و لزوما همان شناسه ربات نیست.
- **گوگل** — در Google Cloud Console › APIs & Services › Credentials › Create Credentials › OAuth client ID، از نوع Web
  application (گوگل اول تنظیم صفحه رضایت را می‌خواهد). Origin سایت را زیر Authorized JavaScript origins اضافه کنید — و
  برای کار محلی، `http://localhost` و `http://localhost:3000` — و Client ID را در «ورود با گوگل» وارد کنید (خالی گذاشتنش
  ورود با گوگل را خاموش می‌کند).
- **ایمیل** — اول ایمیل نصب را در پنل مدیریت راه بیندازید («تنظیمات پنل › ایمیل») و با یک ارسال آزمایشی مطمئن شوید می‌رسد.
  بعد «ورود با ایمیل › ثبت‌نام با ایمیل» را روشن کنید. در فروشگاه نماینده، ایمیل را مالک فروشگاه تنظیم می‌کند.
- **پیامک** — اول پیامک نصب را در پنل مدیریت راه بیندازید («تنظیمات پنل › پیامک») و با یک ارسال آزمایشی مطمئن شوید می‌رسد
  ([پیامک](Sms.md)). بعد «تنظیمات وب‌سایت › ورود با موبایل» را روشن کنید. وب‌سایت نماینده فقط وقتی کد پیامک می‌کند که مالک
  فروشگاه اجازه‌اش را به سایت نماینده‌ها داده باشد (از اعتبار مالک).
- **کپچا** — «تنظیمات وب‌سایت › ورود با ایمیل»، کارت «تایید امنیتی»: ALTCHA چیز دیگری لازم ندارد؛ برای Cloudflare
  Turnstile، در داشبورد Cloudflare (بخش Turnstile) یک ویجت برای hostname سایت بسازید و Site Key و Secret Key آن را همین‌جا
  وارد کنید.
- **نظرات** — «تنظیمات وب‌سایت › نظرات»: «نظرات در وب‌سایت» را روشن کنید، وگرنه <code dir="ltr">/reviews</code> پاسخ
  `404` می‌دهد؛ مهمان‌ها فقط تا وقتی کپچا روشن است می‌توانند نظر بنویسند ([نظرات](Store-API-Reviews.md)).
- **مینی‌اپ** — «مینی‌اپ تلگرام» در پنل: آن را روشن کنید. تلگرام مینی‌اپ را فقط از آدرس https باز می‌کند، پس اول آدرس
  خود فروشگاه (`APP_URL`) باید https باشد. در @BotFather کاری لازم نیست: توکن ربات داده راه‌اندازی را امضا می‌کند، و دکمه
  منوی ربات را خود فروشگاه تنظیم می‌کند.

پاپ‌آپ تلگرام فقط روی سایتی باز می‌شود که در @BotFather ثبت شده؛ دکمه گوگل هم فقط روی Origin ثبت‌شده. اگر BotFather آدرس
محیط توسعه شما را نمی‌پذیرد، تلگرام را روی یک دامنه staging امتحان کنید و روی سیستم خودتان از ورود با ایمیل استفاده کنید.

</div>
