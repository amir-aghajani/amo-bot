[English](../Drivers.md)

<div dir="rtl" lang="fa">

# درایورها

هر کاری که فروشگاه با کمک چیزی بیرون از خودش می‌کند یک **درایور** از یک خانواده دارد: پنل VPN که رویش می‌فروشد، راهی که پول
می‌گیرد، دیتابیسش، راه فرستادن ایمیل، راه فرستادن کد ورود با پیامک، کپچای فرم‌های وب‌سایت، ربات دیگری که فروشگاه از آن منتقل
می‌شود، و جاهایی که «نرخ ارز» نرخ را از آن می‌خواند. همه خانواده‌ها روی یک هسته کوچک سوارند، پس درایور تازه یعنی یک کلاس، ثبت
آن و شکل درخواستش. پنل‌ها فرم درایور را از روی توصیفش می‌کشند و کد جداگانه‌ای نمی‌خواهند، مگر جایی که در جدول آمده.

| خانواده | interface | رجیستری (`bootstrap/container.php`) | محل | امروز | کد پنل برای درایور تازه |
|---|---|---|---|---|---|
| پنل‌های VPN | `Providers\Contracts\PanelDriver` (و کلاینتش، `ProviderInterface`) | `panel.drivers` | <code dir="ltr">app/Modules/Providers/Drivers/&lt;Name&gt;/</code> | `3x-ui`، `pasarguard`، `hmpanel`، `marzban`، `rebecca`، `remnawave`، `nxpanel`، `hiddify`، `s-ui`، `guard`، `zagros`، `f-ui`، `w-ui`، `vpn-ui`، `custom` | هیچ |
| درگاه‌های پرداخت | `Payments\Contracts\GatewayDriver` (و درگاهش، `GatewayInterface`) | `payment.drivers` | <code dir="ltr">app/Modules/Payments/Drivers/&lt;Name&gt;/</code> | `wallet`، `outside` (پرداخت بیرون از فروشگاه)، `manual` (کارت به کارت)، `cubepay`، `zarinpal`، `atlaspay`، `abangateway`، `aqayepardakht`، `variza`، `bluepal`، `rialit`، `rikhtam`، `nowpayments`، `zibal`، `nextpay`، `bitpayir`، `vandar`، `payping` | یک آیکون |
| دیتابیس‌ها | `Core\Database\Drivers\DatabaseDriver` | `database.drivers` | <code dir="ltr">app/Core/Database/Drivers/</code> | `mysql`، `sqlite` | هیچ |
| ایمیل | `Core\Mail\MailDriver` | `mail.drivers` | <code dir="ltr">app/Core/Mail/Drivers/</code> | `smtp`، `native`، `resend` | هیچ |
| پیامک | `Core\Sms\SmsDriver` | `sms.drivers` | <code dir="ltr">app/Core/Sms/Drivers/</code> | `ippanel` | هیچ |
| کپچاها | `Core\Captcha\CaptchaDriver` | `captcha.drivers` | <code dir="ltr">app/Core/Captcha/Drivers/</code> | `turnstile`، `altcha` | هیچ |
| درایورهای انتقال (migrator) | `Imports\Contracts\Migrator` | `import.migrators` | <code dir="ltr">app/Modules/Imports/Migrators/&lt;Name&gt;/</code> | `faoxima`، `mirzabot` | هیچ |
| منبع‌های نرخ ارز | `Rates\Contracts\RateSource` | `rates.drivers` | <code dir="ltr">app/Modules/Rates/Drivers/</code> | `wallex`، `nobitex`، `tgju`، `sarfe`، `manual` | هیچ |

بیرون از هسته، بدون فرم و رجیستری، جاهایی هستند که واریز بانکی از آن‌ها به فروشگاه می‌رسد («تایید خودکار واریز»). هر کدام یک
`Payments\Deposits\Contracts\DepositSource` است که بدنه درخواست فرستنده خودش را می‌خواند (در
<code dir="ltr">app/Modules/Payments/Deposits/Sources/</code>، فعلا `forapp` و `rikhtam`) و در `Payments\Deposits\DepositSources`
ثبت شده. فوراپ یک اپلیکیشن گوشی است که پیامک را با کلید فروشگاه به Webhook مشترک واریزها می‌فرستد (<code dir="ltr">find()</code> و
<code dir="ltr">all()</code>). ریختم با کلید خودش به آدرس خودش می‌فرستد (`Controllers\RikhtamWebhookController`، و سمت
فروشگاه در `Deposits\Services\RikhtamDeposits`).

## هسته

**فضای نام `App\Core\Drivers`**: هر درایور یک `Driver` است با <code dir="ltr">key()</code>، نامی که `config.php`، یک ردیف یا یک
درخواست درایور را با آن می‌شناسد، و <code dir="ltr">describe()</code> که یک `Descriptor` می‌دهد: کلید، `label` و `description`
فارسی، `notes` کوتاه (نسخه‌هایی که لازم دارد و نکته‌هایش)، `form` که ادمین پرش می‌کند، و `traits`، یعنی چیزهای دیگری که خانواده‌اش
درباره آن می‌گوید: `installable` برای دیتابیس، `sender` برای ایمیل، `kind` و `builtin` برای درگاه، `mark` و `vendor` و `docs_url` و
قابلیت‌ها برای کانکتور پنل، `mark` و `vendor` برای درایور انتقال. درایورهای هر خانواده در یک `Registry` هستند، با کلیدشان و به ترتیب
ثبت. دو درایور با یک کلید، موقع ساخته شدن کانتینر `LogicException` می‌دهد. کلیدی که درایوری ندارد `UnknownDriverException` است، که
یعنی اشتباه کد یا `config.php`ی که دستی ویرایش شده؛ هیچ‌وقت تقصیر یک درخواست نیست.

**فضای نام `App\Core\Forms`**: فرم درایور یک `Form` از فیلدهای نوع‌دار است: `Text` (یک خط، یک مسیر یا چند خط)، `Number`، `Amount`،
`Numbers` (لیست کوتاهی که تایپ می‌شود)، `Toggle`، `Choice`، `Secret`، `EmailAddress` و `Url`. هر فیلد نامی دارد که صفحه با آن
می‌فرستدش، **کلیدی که زیرش نگه داشته می‌شود** (یک تنظیم `config.php` مثل `DB_HOST`، یا ستون یا کلید JSON یک ردیف)، یک پیش‌فرض و یک
`FieldSpec` که می‌گوید فرم عمومی چطور بکشدش: برچسب، راهنما، placeholder، واحد، لاتین بودن (چپ به راست)، بودن زیر «تنظیمات
پیشرفته»، گزینه‌های انتخاب، و `when`، یعنی فقط وقتی نشان داده، خوانده و لازم می‌شود که فیلدی پیش از آن یکی از مقدارهای فهرست‌شده را
داشته باشد. درایور می‌تواند فیلد خودش را هم بیاورد (مثل `CardNumber` در کارت به کارت)، به شرطی که نوعش یکی از نوع‌های
`Core\Forms\FieldType` باشد که پنل‌ها کشیدنشان را بلدند: `card` (چهار رقم چهار رقم، با کیبورد عددی گوشی)، `host` (نام هاست یا IP که
همان‌طور که سرور نگه می‌دارد مقایسه می‌شود)، `panel_recipe` (دستورهای «پنل سفارشی» در ویرایشگر خودش، که ربات نمی‌کشد). بعد:

- متد <code dir="ltr">Form::check()</code> کل یک ذخیره را می‌خواند: همه فیلدها را بررسی می‌کند و همه ایرادها را با هم، هر کدام زیر
  نام فیلد خودش و به زبان ادمین، می‌دهد؛ پیش از آنکه چیزی نگه داشته شود. <code dir="ltr">checkSent()</code> همین کار را برای ذخیره
  بخشی از فرم (`PATCH`) می‌کند. درایور با <code dir="ltr">values()</code> کار می‌کند (مقدارهای نگه‌داشته‌شده، و پیش‌فرض برای مقداری
  که فیلد قبولش ندارد) و صفحه با <code dir="ltr">present()</code>.
- مقدار `Secret` هیچ‌وقت دوباره نشان داده نمی‌شود. صفحه فقط می‌فهمد چیزی نگه داشته شده یا نه، با راهنمایی که چیز زیادی لو ندهد: ۴
  کاراکتر آخر برای رمزی که دست‌کم ۱۲ کاراکتر دارد، وگرنه فقط نقطه (`Secret::KEPT`)؛ و با
  <code dir="ltr">hint: Secret::hidden()</code> (رمز عبور، رمز ورود دومرحله‌ای) همیشه فقط نقطه. اگر خالی بماند، مقدار قبلی می‌ماند و
  <code dir="ltr">clear_&lt;name&gt;: true</code> پاکش می‌کند. با `missing`، فرمی که این مقدار را نداشته باشد رد می‌شود. با `boundTo` به
  فیلدهای دیگری بسته می‌شود (آدرس سرور، راه رسیدن به آن، حسابی که رویش است) و وقتی یکی از آن‌ها عوض شود، خالی گذاشتنش دیگر رمز قبلی را
  نگه نمی‌دارد: ذخیره با متن `moved` رد می‌شود، تا رمز به جایی یا از راهی نرود که برای آن داده نشده.
- متد <code dir="ltr">describe()</code> همه فیلدها را برای پنل‌ها می‌نویسد (`DriverDescription.fields` در API: نوع، متن‌ها، لازم بودن،
  محرمانه بودن، فیلدهایی که به آن‌ها بسته است، پیشرفته بودن، گزینه‌ها، `when`، حدها و پیش‌فرض).

**پنل‌ها** هر درایوری را فقط از روی همین توصیف می‌کشند، در `resources/panel/src/components/driver-form`: `DriverFields` هر فیلد را با
نوع خودش می‌کشد، قاعده‌های `when` و بخش تاشوی پیشرفته را دارد، و اگر رمز نگه‌داشته‌شده مال آدرسی باشد که عوض شده، پیش از فرستادن همان
متن سرور را نشان می‌دهد که می‌گوید دوباره بنویسیدش. `DriverPicker` درایورهای یک خانواده را با نامشان می‌آورد و توصیف درایور انتخاب‌شده
را زیرش. `draft.ts` هم پیش‌نویسی است که فرم با آن شروع می‌شود و چیزی که می‌فرستد.

**در API**، درخواست هر خانواده یک `oneOf` است با یک شکل بسته برای هر درایور، در `resources/api/openapi.yaml`، تا هر درخواست دقیقا با
فیلدهای درایور خودش سنجیده شود. تست `tests/Unit/Drivers/DriverFormsTest` هر شکل را از دو طرف با فرم درایورش مقایسه می‌کند: همان
فیلدها، همان فیلدهای لازم، یک شکل برای هر درایور ثبت‌شده و نه چیز دیگر. این تست درخواست‌های دیتابیس، ایمیل، پیامک، کانکتور پنل، روش
پرداخت و کپچا را می‌سنجد و فهرست نوع‌های فیلد و کپچاهای توضیح API را هم با کد یکی نگه می‌دارد. بعد از ویرایش توضیح، `pnpm api:types`
نوع‌های پنل‌ها را از نو می‌سازد.

**متن‌ها** (برچسب، توضیح، یادداشت، راهنما و خطاهای درایور) فارسی‌اند و مثل بقیه پروژه نوشته می‌شوند ([مشارکت](Contributing.md#زبان))؛
پنل‌ها آن‌ها را همان‌طور که هستند نشان می‌دهند.

## کانکتور پنل VPN

پنلی که فروشگاه رویش می‌فروشد. قرارداد عمدا به هیچ پنلی وابسته نیست: کانکتور تازه، جز ثبت و شکل درخواستش، بیرون از پوشه خودش به هیچ
ویرایشی نیاز ندارد.

1. **درایور**: `app/Modules/Providers/Drivers/<Name>/<Name>Driver.php`، که `PanelDriver` را پیاده‌سازی می‌کند و خودش هیچ وضعیتی نگه
   نمی‌دارد:
   - متد <code dir="ltr">key()</code>: مقداری که در `servers.driver` می‌نشیند (`3x-ui`، `pasarguard`)؛
   - متد <code dir="ltr">describe()</code>: کارت صفحه افزودن سرور. برچسب، توضیح، `notes` (نسخه‌هایی که پشتیبانی می‌کند) و `traits`:
     `PanelDriver::MARK` (دو حرفی که روی کارت می‌آید)، `VENDOR`، `DOCS`، به‌علاوه
     <code dir="ltr">$this-&gt;capabilities()-&gt;traits()</code>. فرمش اتصال سرور است و از تکه‌هایی ساخته می‌شود که بین همه کانکتورها
     مشترک‌اند:
     - آدرس پنل، با <code dir="ltr">Support\PanelConnection::address(hint, placeholder, pages, pagesRefusal)</code>، که صفحه‌های خود پنل
       را که کانکتور نام می‌برد قبول نمی‌کند (<code dir="ltr">/panel</code> در 3X-UI، <code dir="ltr">/dashboard</code> در PasarGuard)؛
     - راه ورود، با
       <code dir="ltr">...Support\PanelCredentials::fields(token, tokenHint, tokenPattern, tokenMismatch, loginHint)</code>: توکن API، یا نام
       کاربری و رمز یک ادمین. `loginHint` برابر `null` یعنی فقط توکن، مثل W-UI، و
       <code dir="ltr">PanelCredentials::loginAlone(loginHint)</code> یعنی فقط نام کاربری و رمز، مثل Marzban، Zagros و VPN-UI؛
     - فیلدهای خود کانکتور. فیلدی که فقط برای ورود با رمز است `when: PanelCredentials::WITH_PASSWORD` می‌گیرد. مقدار محرمانه
       <code dir="ltr">boundTo: PanelConnection::bound()</code> می‌گیرد (origin آدرس پنل، هاست و پورت پراکسی و بررسی TLS؛ خاموش کردن
       پراکسی چیزی را عوض نمی‌کند) با `moved`ی که با `PanelConnection::MOVED` شروع شود؛
     - بقیه، با <code dir="ltr">...PanelConnection::options(subscriptionHint, subscriptionPlaceholder)</code>: TLS، تایم‌اوت، آدرس دیگر
       برای لینک‌های اشتراک، و پراکسی SOCKS5 برای رسیدن به پنل، همه زیر «تنظیمات پیشرفته».
     - هر فیلد زیر کلید خودش نگه داشته می‌شود: ستونی از `servers` (`api_token`، `username`، `password`، `totp_secret`،
       <code dir="ltr">proxy_\*</code> …)، یا <code dir="ltr">meta.&lt;name&gt;</code> اگر ستونی ندارد؛ پس کانکتور هیچ ستون تازه‌ای
       نمی‌خواهد. فیلدهای خود سرور (نام، چیزی که مشتری می‌گیرد یعنی «تحویل سرویس» در `meta.delivery`، ظرفیت، یادداشت و کلید روشن و
       خاموش) مال `ServerService` است و دور فیلدهای شما می‌آید؛
   - متد <code dir="ltr">capabilities()</code>: یک `DTO\Capabilities`، یعنی پنل بیشتر از حداقل قرارداد چه می‌تواند
     ([پایین‌تر](#آنچه-کانکتور-اعلام-می‌کند))؛
   - متد <code dir="ltr">connect(Server, PanelHttp)</code>: کلاینت پنل یک سرور، ساخته‌شده روی
     <code dir="ltr">PanelConnection::of($server)</code> و <code dir="ltr">PanelCredentials::of($server)</code>.
     <code dir="ltr">ProviderRegistry::forServer()</code> آن را تا وقتی اتصال سرور عوض نشده پنج دقیقه نگه می‌دارد، تا Session یا توکنی
     که گرفته به درخواست‌های بعدی هم برسد.
2. **کلاینت**: <code dir="ltr">&lt;Name&gt;Provider.php</code>، که `Providers\Contracts\ProviderInterface` را پیاده‌سازی می‌کند.
   docblockهای این interface می‌گویند هر متد چه برمی‌گرداند و چه پرتاب می‌کند. کلاینت‌ها به شکل `ClientSpec` وارد و به شکل `ClientInfo`
   خارج می‌شوند ([پایین‌تر](#ورود-و-خروج-کلاینت‌ها)). اینباندها `InboundInfo` هستند، با یک `key` که فقط کانکتور شما معنایش را می‌داند.
   هر پاسخ باید طبق [خواندن پاسخ](#خواندن-پاسخ) خوانده شود، تا پاسخی که فهمیده نشده «چیزی نیست» حساب نشود.
3. **خطاها**: exceptionهای نوع‌دار `Providers\Exceptions`، که هر کدام می‌گوید نوشتن شاید انجام شده باشد یا نه
   ([پایین‌تر](#خطاها-و-نوشتنی-که-شاید-انجام-شده-باشد))، و یک زیرکلاس `PanelApiException` برای خودتان.
4. **ثبت** در `bootstrap/container.php`: <code dir="ltr">$c-&gt;get(&lt;Name&gt;Driver::class)</code> را به `panel.drivers` اضافه کنید.
5. **توضیح درخواست‌ها** در `resources/api/openapi.yaml`: یک `Server<Name>Request` در `oneOf` درخواست `ServerRequest`، با `driver` که تنها
   مقدارش کلید شماست، <code dir="ltr">&lt;&lt;: \*serverFormProperties</code> و فیلدهای خودتان (هر مقدار محرمانه با
   <code dir="ltr">clear_&lt;name&gt;</code> خودش)؛ و یک `Server<Name>TestRequest` (همان، به‌علاوه `id`) در `oneOf`
   درخواست `ServerTestRequest`. بعد `pnpm api:types`.
6. **پنل‌ها** چیزی نمی‌خواهند: کارت از توضیح و traitهای شما ساخته می‌شود و فرم از `DriverFields`.
7. **تست‌ها**:
   - تست درایور، `tests/Unit/Providers/<Name>/<Name>DriverTest.php`: کارت، گزارش همه فیلدهای ردشده با هم، قاعده آدرس، و رمزی که تا وقتی
     آدرس روی همان هاست است می‌ماند و وقتی آدرس به هاست دیگری برود، پراکسی روشن شود یا بررسی TLS عوض شود رد می‌شود (مثل
     `PasarGuardDriverTest`)؛
   - تست‌های client و provider روی پنل فیک، با <code dir="ltr">$this-&gt;panelHttp()</code> (`tests/Support/FakePanel`: پاسخ‌ها را با
     <code dir="ltr">ok()</code>، <code dir="ltr">fail()</code>، <code dir="ltr">raw()</code> و <code dir="ltr">refuse()</code> در صف
     بگذارید و چیزی را که فرستاده شده با <code dir="ltr">calls()</code>، <code dir="ltr">request(i)</code>،
     <code dir="ltr">params(i)</code> و <code dir="ltr">options(i)</code> بخوانید). اگر پنل توضیحی از API خودش منتشر کرده، یک تست قرارداد
     هم که همه درخواست‌های کلاینت شما را با آن بسنجد (مثل `ThreeXuiContractTest` با `tests/Fixtures/3x-ui-openapi.json`، از راه
     `tests/Support/PanelDescription`)، از جمله مسیر <code dir="ltr">configsOf()</code> با یک کانفیگ ساختگی، پاسخ خالی و کلاینتی که
     پیدا نشود؛
   - هر عملیات در برابر همه شکل‌های شکست درخواست، <code dir="ltr">tests/Support/PanelFailures::all()</code>، با اینکه نوشتنی که به آن
     خورده شاید انجام شده باشد یا نه؛ و پاسخ موفقی که چیز خواسته‌شده را ندارد، که آن هم خطاست؛
   - یک تست feature از راه API سرورها و یک فروش (مثل `PasarGuardConnectorTest`)؛
   - بعد `DriverFormsTest` خودش شکل درخواست‌هایتان را با فرمتان می‌سنجد، و `PanelSecretsTest` برای هر مقدار محرمانه فرم یک case می‌خواهد.
8. **امتحان** روی یک پنل واقعی، از shell:
   <code dir="ltr">php bin/console panel:probe &lt;key&gt; &lt;url&gt; -t &lt;token&gt;</code> ([دستورهای کنسول](Console-Commands.md)).

### آنچه کانکتور اعلام می‌کند

فروشگاه فقط چیزی را پیشنهاد می‌دهد که کانکتور اعلام کرده باشد. هر بخش `DTO\Capabilities` تا وقتی کانکتور چیز دیگری نگفته، false یا null
یا «هر چیزی» است:

| چه چیزی | پنل | فروشگاه |
|---|---|---|
| `inbounds` | کلاینت را روی اینباندهایی می‌نشاند که مالک انتخاب کرده | از همان‌ها می‌فروشد؛ بدون آن، سرور یک‌جا فروخته می‌شود |
| `oneInbound` | هر کلاینت را فقط در یک اینباند نگه می‌دارد (سرویس‌های Rebecca) | هر بار از یکی می‌فروشد |
| `names` | در نام کلاینت این طول، کاراکتر و جداکننده را قبول می‌کند (یک `DTO\ClientNameRule`) | نام‌های خودش را با آن جور می‌کند و نام تایپ‌شده‌ای را که جور نیست رد می‌کند |
| `ipLimit` | کلاینت را به <code dir="ltr">ClientSpec::$ipLimit</code> محدود می‌کند | «کاربر اضافه» می‌فروشد |
| `linkRotation` | اطلاعات ورود کلاینت، و در نتیجه لینکش، را تازه می‌کند | «تغییر لینک» دارد |
| `noLinks` | ممکن است لینک اشتراک ندهد (<code dir="ltr">servesSubscriptions()</code> برابر false؛ در 3X-UI، W-UI و VPN-UI وقتی این سرویسشان خاموش است): یک جمله که می‌گوید چرا، و مالک آن وقت چه کند | هر جا لازم است همان را می‌گوید: دلیل سرور، فروش ردشده، بررسی، ربات |
| `configs` | لینک کانفیگ‌های کلاینت را می‌دهد (<code dir="ltr">configsOf()</code>) | سرور می‌تواند کانفیگ تحویل بدهد ([آنچه مشتری می‌گیرد](Servers.md#آنچه-مشتری-می‌گیرد))؛ وگرنه `ServerReadiness::NO_CONFIGS` |
| `credentials` | نام کاربری و رمز کلاینت را می‌دهد (<code dir="ltr">ClientInfo::$credentials</code>؛ هر بخشش اگر معلوم نباشد null) | سرور می‌تواند آن‌ها را تحویل بدهد (`Enums\Delivery`)، وگرنه `ServerService::NO_CREDENTIALS`. آخرین خوانده‌شده را رمزنگاری‌شده نگه می‌دارد (<code dir="ltr">ServiceCredentials::keep()</code>: خواندن بدون رمز، رمز قبلی را پاک نمی‌کند) |
| `switches` | کلاینت را خاموش و دوباره روشن می‌کند و همان‌طور نگه می‌دارد (<code dir="ltr">setClientEnabled()</code>) | پلن «پرداخت به ازای مصرف» را رویش می‌فروشد یا چنین سرویسی را به آن منتقل می‌کند ([کنتور](Internals-Commerce.md#پرداخت-به-ازای-مصرف)) |
| `wholeDayTerms` | زمانی را که منتظر اولین اتصال است به روز کامل و رو به بالا نگه می‌دارد (S-UI، F-UI، W-UI) | وقتی دنبال ویرایشی می‌گردد که جوابش نرسیده، همین یک روز را در نظر دارد (<code dir="ltr">ProvisioningService::tookTerm()</code>) |
| `wholeDays` | مهلت‌ها را هم به روز کامل نگه می‌دارد (Hiddify)؛ `wholeDayTerms` را هم در خودش دارد | مهلتی را هم که کمتر از یک روز دیرتر باشد قبول می‌کند |
| `packages`، `addDays` | پکیج ثابت می‌فروشد (پلن‌های یک فروشنده)؛ روز کامل اضافه می‌کند | پایین‌تر |

**کلاینت پنل پکیجی** کنار `ProviderInterface`، `Contracts\PackagePanel` را هم پیاده‌سازی می‌کند:

- اینباندهایش همان پکیج‌ها هستند، هر کدام `InboundInfo` با یک `DTO\PackageTerms`: نام، `totalBytes` (۰ یعنی نامحدود)، `days` به روز کامل
  (۰ یعنی بدون پایان)، `ipLimit` (۰ یعنی نامحدود) و `price` خود پنل، که مالک می‌بیند ولی با چیزی مقایسه نمی‌شود.
- متد <code dir="ltr">createClient()</code> دقیقا یکی از کلیدهای آن‌ها را می‌گیرد و حجم و زمان را به پکیج می‌سپارد.
  <code dir="ltr">renewClient($name, $packageKey)</code> دوباره می‌خردش (پنل همان وقت اضافه می‌کند یا در صف می‌گذارد).
  <code dir="ltr">addDays($name, $days)</code> اگر `addDays` اعلام شده باشد روز اضافه می‌کند، وگرنه `UnsupportedOperationException`. هر
  کدام کلاینت را به شکلی که بعد از کار خوانده شده برمی‌گرداند.
- هر سه از اعتبار مالک در آن پنل خرج می‌کنند؛ پس جوابی که گم شود <code dir="ltr">mayHaveBeenDone()</code> است و فروشگاه دوباره
  نمی‌فرستدش.
- تنها پرسش فروشگاه <code dir="ltr">ProviderRegistry::sellsPackages($server)</code> است. اگر جواب مثبت باشد، هر پلن با پکیجی با همان حجم،
  روز و دستگاه جفت می‌شود، تمدید یعنی خرید دوباره آن، و هیچ کاری که حجم یا پایان سرویس را تعیین کند پیشنهاد نمی‌شود.

قراردادهای دیگر، هر کدام فقط جایی که پنل لازم دارد:

- قرارداد `Contracts\HasBalance` (مال کلاینت): <code dir="ltr">balance()</code> می‌گوید از حساب خود فروشگاه در آنجا چقدر مانده و مسدود است
  یا نه. همگام‌سازی آن را روی سرور نگه می‌دارد، و سرور مسدود نمی‌فروشد.
- قرارداد `Contracts\EndsInTime` (مال کلاینت): <code dir="ltr">within()</code> و <code dir="ltr">ranOutOfTime()</code>، برای کلاینتی که
  یک پرسشش ممکن است چند درخواست بخواهد؛ تست اتصال به همه‌شان با هم یک مهلت می‌دهد.
- قرارداد `Contracts\SoldOnceTried` (مال درایور): <code dir="ltr">passed()</code> و <code dir="ltr">soldUntriedSince()</code>، برای
  درایوری که سرورش فقط بعد از یک آزمایش موفق، یا با انتخاب مالک برای فروش بدون آن، می‌فروشد.
- قرارداد `Contracts\ShapedPerServer` (مال درایور): <code dir="ltr">capabilitiesOf(Server)</code> برای توانایی‌هایی که به تنظیمات خود
  سرور بستگی دارند، در حالی که <code dir="ltr">capabilities()</code> بیشترین توانایی ممکن می‌ماند، برای صفحه افزودن سرور؛ و
  <code dir="ltr">problemOf(Server)</code> که به زبان مالک می‌گوید چرا سرور هنوز نمی‌تواند بفروشد، یا null. سه کانکتور
  این‌طورند: Hiddify Manager (کانفیگ‌هایش از زیر جایی می‌آید که لینک کاربرهایش شروع می‌شود، پس فقط وقتی فروشگاه آنجا را بداند)، Guard (revoke آن
  لینک را تازه می‌کند ولی کلید کانفیگ‌ها را نه؛ پس سروری که کانفیگ تحویل می‌دهد «تغییر لینک» ندارد) و «پنل سفارشی» (هر چه دستورهایش
  بگویند). پس هر جا سرور را دارید <code dir="ltr">ProviderRegistry::capabilities($server)</code> را بپرسید؛ کلید تنها
  (<code dir="ltr">capabilities('3x-ui')</code>) بیشترین توانایی کانکتور را می‌گوید.

### ورود و خروج کلاینت‌ها

- **در `ClientSpec`** این‌ها هست: نام، سقف حجم، یک `Expiry` (از اولین اتصال، ثابت، یا بدون پایان)، محدودیت IP، شناسه تلگرام یا هیچ،
  کامنت، و `enabled`. هم <code dir="ltr">createClient()</code> و هم <code dir="ltr">updateClient()</code> کلاینت را همان‌طور که `enabled`
  می‌گوید روشن یا خاموش می‌گذارند؛ پس سرویسی که خاموش منتقل شود روی سرور تازه هم خاموش ساخته می‌شود. پنلی که کاربر را فقط روشن
  می‌سازد، مثل PasarGuard، همان لحظه خاموشش می‌کند و اگر نشد کاربر را پس می‌گیرد.
- **در `ClientInfo`** این‌ها هست: نام، روشن بودن، شمارنده‌ها، سقف حجم، پایان، لینک اشتراک، آنلاین بودن، محدودیت IP که پنل نگه می‌دارد یا
  هیچ (همگام‌سازی آن را روی سرویس کپی می‌کند)، و اگر اعلام شده باشد نام کاربری و رمز.
- **چیزی که پنل نمی‌تواند بگوید** در آن‌ها `null` است، یا یک `UnsupportedOperationException`: <code dir="ltr">status()</code>،
  <code dir="ltr">listClients()</code> (آن وقت همگام‌سازی کلاینت به کلاینت می‌پرسد)، <code dir="ltr">rotateClientCredentials()</code> و
  <code dir="ltr">configsOf()</code>.
- **متد <code dir="ltr">findClientByLink()</code>** می‌گوید یک `DTO\ClientLink` (توکن‌های یک لینک اشتراک، یا اطلاعات ورود یک کانفیگ) مال
  کیست؛ برای مشتری‌ای که کلاینت دستی‌ساخته‌ای را به حسابش اضافه می‌کند ([افزودن سرویس با لینک](Service-Claims.md)). هر چه را لینک‌های
  پنلتان در خود دارند تطبیق بدهید و به توکنی که نمی‌توانید درستی‌اش را بسنجید اعتماد نکنید: PasarGuard توکن‌هایش را امضا می‌کند، پس
  کانکتورش از مسیر اشتراک خود پنل می‌پرسد توکن مال کدام کاربر است (<code dir="ltr">…/{token}/info</code>، که با
  `Support\SubscriptionPath` پیدا می‌شود). اگر این پرسش به سقف درخواست‌های پنل بخورد، خطایش را <code dir="ltr">-&gt;quiet()</code> پرتاب
  کنید: امتحان یک مشتری نباید سروری را کنار بگذارد.
- **متد <code dir="ltr">configsOf()</code>** لینک کانفیگ‌های کلاینت را همان‌طور که پنل الان می‌دهد برمی‌گرداند، یکی برای هر اینباند یا
  هاستی که به آن می‌رسد، با هر schemeی. فروشگاه خودش کانفیگی نمی‌سازد و این را فقط برای سرویس فعال می‌پرسد، نه در همگام‌سازی
  (`ServiceConfigs`).
  - از مسیر ادمین بپرسید، نه از آدرس اشتراک عمومی مشتری، که دستگاه می‌شمارد، خواندن را ثبت می‌کند یا جوابش را با اپلیکیشن پرسنده عوض
    می‌کند.
  - نتیجه را از <code dir="ltr">Support\ConfigLinks::clean()</code> بگذرانید (برای بدنه یک اشتراک، چه base64 و چه خط‌های ساده،
    <code dir="ltr">fromBody()</code>). این متد چیزی را که کانفیگ نیست دور می‌ریزد (آدرس وب، لینکی که فقط اشتراک را در یک برنامه نصب
    می‌کند، شبه‌کانفیگی که فقط یک یادداشت است، تکراری) و حداکثر `MOST` (۳۰) تا نگه می‌دارد، هر کدام تا `MAX_LENGTH` (۴۰۰۰) کاراکتر.
    <code dir="ltr">ConfigLinks::carrying()</code> فقط آن‌هایی را نگه می‌دارد که اطلاعات ورود خود کلاینت را دارند، برای پنلی که ممکن
    است کانفیگ کهنه یا کانفیگی بدهد که مال هیچ کلاینتی نیست.
  - کلاینتی که پنل برایش کانفیگ الکی می‌دهد (تمام‌شده، محدودشده) لیست خالی دارد. کلاینتی که پنل ندارد `NotFoundException` است، و نسخه‌ای
    از پنل که این مسیر را ندارد `UnsupportedOperationException`.
  - پنل در هر خواندن بخش‌هایی را تصادفی می‌سازد (sni و short id در Reality، هاست‌های یک pool)؛ هیچ‌وقت کل لینک را با لینک دیگری مقایسه
    نکنید.

### خواندن پاسخ

با پنل فقط از راه `Support\PanelHttp` حرف بزنید: تنها کلاینت خروجی فروشگاه، با قاعده TLS، تایم‌اوت و پراکسی SOCKS5 همان اتصال، بدون دنبال
کردن ریدایرکت. از پاسخ همان‌قدر خوانده می‌شود که حافظه باقی‌مانده PHP برای decode کردنش جا دارد
(<code dir="ltr">PanelHttp::most()</code>: یک‌دوازدهم آن، و حداکثر ۶۴ مگابایت)؛ بیشتر از آن `ResponseTooLargeException` است. برای لیستی که پنل
صفحه‌بندی نمی‌کند، <code dir="ltr">listClients()</code> در این حالت `UnsupportedOperationException` می‌دهد تا فروشگاه کلاینت به کلاینت بپرسد؛
<code dir="ltr">UserPages::each()</code> خودش صفحه‌های کوچک‌تر می‌خواهد. پنلی که کلاینت‌هایش فقط در همان لیست پیدا
می‌شوند، این خطا را با <code dir="ltr">findsClients()</code> علامت می‌زند: هر درخواستی درباره هر کلاینتی همین‌طور ناموفق است و سرور خارج از
دسترس ثبت می‌شود. کلاینت دیگری پراکسی سرور را دور می‌زند. پاسخ را هم با همین بخوانید.
**پاسخی که فهمیده نشده خطاست، نه «چیزی نیست»**؛ وگرنه فروشگاه خیال می‌کند یک کلاینت، یا همه‌شان، از پنل رفته‌اند.

**«دیگر نیست» برگشت ندارد**: سرویس حذف‌شده علامت می‌خورد و هیچ همگام‌سازی دیگری آن را نمی‌خواند. پس فقط وقتی `null` یا `NotFoundException`
بدهید که پنل با جمله خودش گفته باشد این کلاینت را ندارد، و همه آن جمله را بسنجید، نه کلمه‌ای از آن را (<code dir="ltr">no such</code> در
<code dir="ltr">no such table</code> خود SQLite هم هست)؛ یا وقتی لیست نشان بدهد کامل است، یعنی `total` از آنچه خوانده‌اید بیشتر نباشد. اگر جمله
پنل نمی‌گوید کدام ردیف نیست (<code dir="ltr">record not found</code> در جواب یک نوشتن)، اول خود کلاینت را بخوانید.

- متد <code dir="ltr">PanelHttp::json($response, $write, $hints, $hide)</code> شیء یا لیست JSON پاسخ را می‌دهد، حتی پاسخ ردشدن را، که بعد
  خودتان از روی وضعیت و متنش می‌خوانید. ریدایرکت، صفحه وب، JSON نیمه‌کاره و، برای یک خواندن، پاسخ موفق بدون بدنه یا با یک مقدار تنها
  `UnexpectedResponseException` می‌شوند. برای نوشتن (<code dir="ltr">$write</code>) چنین پاسخ موفقی یعنی نوشتن انجام شده و نتیجه
  <code dir="ltr">[]</code> است؛ و پاسخ 2xx با JSON نیمه‌کاره، یا با شکلی جز شکل پنل (<code dir="ltr">unreadable()</code>)، خطایی با
  <code dir="ltr">afterWrite()</code>.
- پارامتر <code dir="ltr">$hints</code> یک `Support\AnswerHints` است: حدس‌های شما درباره علت، به زبان همان پنل. ریدایرکت، مسیر ناشناخته،
  صفحه یک سایت دیگر، یا وضعیتی که حرف بیشتری دارد.
- پنلی که پاکت (envelope) خودش را دارد (3X-UI، S-UI، VPN-UI) اول همان را می‌سنجد و برای هر چیز دیگر
  <code dir="ltr">PanelHttp::unreadable()</code> پرتاب می‌کند.
- متد <code dir="ltr">PanelHttp::rows($answer, 'users')</code> لیستی را که زیر یک کلید پاسخ است می‌دهد: بدون آن کلید خطاست، و با `null`
  (لیست خالی در Go) خالی. <code dir="ltr">PanelHttp::strings()</code> همین کار را برای لیستی از متن‌ها، مثل لینک‌های یک کلاینت، می‌کند
  و <code dir="ltr">Support\UserPages::each()</code> برای لیستی که صفحه به صفحه خوانده می‌شود.
- کلاینتی که با نامش خواسته شده باید همان نام را داشته باشد: پاسخ موفقی که آن نام را ندارد `UnexpectedResponseException` است، نه کلاینتی
  بدون محدودیت؛ و برای نوشتن، با <code dir="ltr">afterWrite()</code>.
- **تست اتصال باید چیزی را که لازم است پیدا کند** (اینباندهای پنل، نسخه‌اش، scopeهای ادمین). تستی که با هر JSONی موفق شود، برای سایت
  دیگری هم موفق می‌شود.
- کلاس `Support\Raw` JSON بی‌نظم را می‌خواند، <code dir="ltr">PanelConnection::origin()</code> آدرس بدون مسیر را می‌دهد،
  `Support\WireGuardKey` کلید خصوصی می‌سازد، و `Support\MarzbanFamily` چیزهایی را دارد که بین نوادگان Marzban مشترک است (زمان و یادداشت و
  شکل کاربر، `detail` در رد شدن، و خاموش کردن یا پس گرفتن کاربر تازه).

**ورود ادمین** کار `Support\PanelSignIn` است: خود ورود را به آن می‌دهید (<code dir="ltr">$trade</code>: نام کاربری و رمز بده، توکن بگیر، یا
مثل VPN-UI کوکی یک Session) و هر درخواست را به شکل تابعی از توکن. یک بار وارد می‌شود و توکن را تا وقتی کلاینت هست نگه می‌دارد، و اگر `Support\PanelTokens` و شناسه
سرور ذخیره‌شده را بگیرد، بین درخواست‌ها هم. توکنی را که پنل با 401 رد کند دور می‌اندازد و یک بار دیگر وارد می‌شود، و خطای ورود را
<code dir="ltr">beforeWrite()</code> علامت می‌زند. کانکتوری که Session خودش را دارد (3X-UI و S-UI، با کوکی) ورودش را داخل
<code dir="ltr">ProviderException::readBefore()</code> می‌گذارد.

**در خطاها هیچ مقدار محرمانه‌ای نیست.** پنل ممکن است چیزی را که گرفته پس بنویسد، و حرفش نشان داده، نگه داشته، گزارش و لاگ می‌شود. مقدارهای
محرمانه خود سرور (رمزهای فرم، مسیر آدرسش، چیزی که درخواست با آن وارد شده) خودکار پوشانده می‌شوند:
<code dir="ltr">PanelHttp::send()</code> به `Support\PanelSecrets` می‌گوید از کدام پنل پرسیده می‌شود، و هر `ProviderException` همان موقع
ساخته شدن پوشانده می‌شود. سه چیز کار شماست:

- مقدار محرمانه‌ای که در ستون خودش نگه داشته می‌شود به `PanelSecrets::COLUMNS` اضافه می‌شود؛
- هدر ورود از روی نامش شناخته می‌شود، پس باید در آن «auth»، «key»، «token» یا «cookie» باشد؛
- مقدار محرمانه مشتری که همراه درخواست می‌رود، در گزینه `PanelHttp::CARRIES` به <code dir="ltr">send()</code> داده می‌شود (توکن یک لینک در
  مسیر یا query)، یا با <code dir="ltr">$hide</code> که می‌دهید پوشانده می‌شود (اطلاعات ورود تازه).

از بدنه‌ای که با JSON شروع شود هیچ چیز نقل نمی‌شود. متن **پیش از** کوتاه شدن پوشانده می‌شود، چون از رمزی که وسطش بریده شده تکه‌ای می‌ماند که
دیگر پیدا نمی‌شود؛ و قاعده‌های شما متن را **پیش از** پوشانده شدن می‌خوانند: پنلی که رمزش «admin» است در `panelMessage` می‌گوید
<code dir="ltr">•••• is limited</code>. پس exception هر چه را قاعده‌هایش لازم دارند همان موقع ساخته شدن حساب می‌کند.

### خطاها، و نوشتنی که شاید انجام شده باشد

| exception | برای |
|---|---|
| `ConnectionException` | هیچ جوابی نیامده. `PanelHttp` می‌سازدش؛ <code dir="ltr">withHint()</code> راه چاره‌ای را اضافه می‌کند که فقط پنل شما می‌داند (مثل Remnawave، برای درخواستی که بی‌جواب رها می‌کند) |
| `AuthenticationException` | اطلاعات ورود فروشگاه: توکنی که نیست یا رد شده (<code dir="ltr">rejectedToken($httpStatus, $hint, $said)</code>)، scope نداشته، ورود ردشده، کد دومرحله‌ای، Session، توکن CSRF |
| `UnexpectedResponseException` | پاسخی که مال API نیست |
| `NotFoundException` | کلاینتی که پنل ندارد؛ نه مسیری که پنل ندارد |
| `UnsupportedOperationException` | کاری که پنل، یا این نسخه‌اش، بلد نیست |
| `PanelApiException` خودتان | پنل گفته نه، و چرا؛ و اگر مالک می‌تواند درستش کند، یک `hint` به زبان خود پنل (منوها و صفحه‌هایش) |

کلاس `ProviderErrorPresenter` هر کدام را برای مالک، که سرورها دست اوست، کامل می‌نویسد و برای بقیه در یک کلمه ساده. دو وضعیت از
`PanelApiException` شما برای فروش معنا دارند: **409** از <code dir="ltr">createClient()</code> یعنی نام گرفته شده، و **403** که کاربر ادمین
دیگری را پنهان می‌کند هم همین‌طور (<code dir="ltr">hidesAnothersClient()</code>: به‌طور پیش‌فرض هر 403؛ اگر پنلتان برای دسترسی نداشته هم
403 می‌دهد، مثل PasarGuard، Rebecca، Zagros و W-UI، بازنویسی‌اش کنید). در هر دو، فروشگاه نام بعدی را امتحان
می‌کند. رد شدنی که کل سرور را از کار انداخته با <code dir="ltr">unavailable()</code> گفته می‌شود (429 در HMPanel، ادمین PasarGuard که همه دسترسی‌اش بسته شده): روی سرور ثبت می‌شود و
سرور مدتی کنار می‌رود.

**«نوشتن انجام شد یا نه»** پرسشی است که فروشگاه از هر خطا دارد: <code dir="ltr">mayHaveBeenDone()</code>. اگر true باشد، پیش از هر کار دیگری
پنل را نگاه می‌کند؛ اگر false باشد، نوشتن را انجام‌نشده می‌داند. خطا خودش جواب می‌دهد:

| شاید انجام شده | انجام نشده |
|---|---|
| تایم‌اوت یا قطع اتصال بعد از فرستادن درخواست | اتصالی که اصلا برقرار نشد، از جمله تایم‌اوت موقع وصل شدن |
| صفحه 5xx (پراکسی از انتظار خسته شده) | هر صفحه یا رد دیگری |
| 5xx با JSON در جواب یک نوشتن؛ exception را با <code dir="ltr">write: $method !== 'GET'</code> بسازید | 5xx با جمله خود پنلی که می‌دانیم نوشتن ناموفق را برمی‌گرداند (`detail` در Rebecca)، یا پاکتش حرف آخر است (`msg` در 3X-UI)؛ دلیلش را در exception بنویسید. بدون آن جمله، جواب مال gateway جلوی پنل است |
| پاسخ موفق با JSON نیمه‌کاره یا با شکلی دیگر | صفحه وب با وضعیت موفق (جز در NX-Panel)، یا ریدایرکت |

چیزی را که خطا نمی‌تواند بداند کانکتور شما علامت می‌زند:

- علامت <code dir="ltr">-&gt;afterWrite()</code>: پنل نوشتن را پذیرفته و قدم بعدش شکست خورده، مثلا خواندن کلاینت بعد از آن.
- علامت <code dir="ltr">-&gt;beforeWrite()</code>: هیچ چیز از نوشتن روی پنل نیست. یا خواندنی پیش از آن شکست خورده (بررسی نام، پیدا کردن
  کلاینت؛ آن را داخل <code dir="ltr">ProviderException::readBefore()</code> بگذارید)، یا کانکتور خودش نوشتن را پس گرفته (کلاینتی که ساخته
  و دوباره حذف شده). بدون این علامت، کلاینتی که از قبل با همان نام آنجا بوده مال فروشگاه حساب می‌شد.
- علامت <code dir="ltr">-&gt;inPart()</code>: تغییر چند نوشتن داشته و شاید فقط بعضی‌شان روی پنل باشد (لینک تازه در NX-Panel، W-UI و
  VPN-UI). در این حالت فروشگاه لینک تازه‌ای را که پیدا می‌کند نشانه انجام کل تغییر نمی‌داند.

اگر روی یک خطا چند علامت بخورد، آخری حساب است: ورودی که بین دو نوشتن یک تغییر شکست خورده، برای دومی <code dir="ltr">beforeWrite()</code>
است و وقتی بالاتر پرتاب شود برای کل تغییر <code dir="ltr">afterWrite()</code>.

### کانکتورها

هر پنل چه رفتار خاصی دارد و کانکتورش با آن چه می‌کند. چهارده کانکتور هر کدام برای یک پنل مشخص‌اند و [«پنل سفارشی»](#پنل-سفارشی) برای هر پنل
دیگر.

- کانکتور **3X-UI** (`Drivers/ThreeXui`) برای نسخه v3 از API پنل است: `ThreeXuiClient` (توکن API به شکل Bearer، یا ورود با کوکی که توکن
  CSRF را پس می‌فرستد و اگر رمزی نگه داشته شده باشد کد TOTP هم می‌دهد؛ بعد از یک رد شدن یک بار دیگر وارد می‌شود)، `ThreeXuiApi` (برای هر
  اندپوینتی که فروشگاه صدا می‌زند یک متد) و `ThreeXuiProvider`. زمان از اولین اتصال همان «expire on first use» خود پنل است. محصول‌های
  دیگری هم با همین پاکت، <code dir="ltr">{success, msg, obj}</code>، جواب می‌دهند؛ پس `obj` هر خواندن با چیزی که خواسته شده سنجیده
  می‌شود: <code dir="ltr">testConnection()</code> با اینباندهای پنل (هر کدام با شناسه و پروتکل؛ پنل تازه هیچ ندارد)، لیست با لیست
  بودنش، تنظیمات با `subEnable`، و مصرف کلاینت با `up` و `down`. فقط <code dir="ltr">client not found</code> خود پنل یعنی کلاینت نیست
  (<code dir="ltr">ThreeXuiApiException::$missing</code>)؛ اگر نوشتن یک record یا مصرف کلاینت را پیدا نکند، اول خود کلاینت خوانده می‌شود.
- کانکتور **PasarGuard** (`Drivers/PasarGuard`، 3.1+): `PasarGuardClient` (کلید API از 5.1، یا نام کاربری و رمز ادمین که با آن توکنی
  می‌گیرد و نگه می‌دارد) و `PasarGuardProvider`. سرور **گروه‌های** آن را می‌فروشد، چون کاربر فقط از راه گروه به اینباند می‌رسد. زمان از
  اولین اتصال *on hold* آن است. برای هر کاربر محدودیت IP ندارد، پس تعداد دستگاه پلن آنجا اعمال نمی‌شود.
  - نام کاربری ۳ تا ۱۲۸ حرف، رقم و <code dir="ltr">_ - . @</code> است و دو تا از این نشانه‌ها کنار هم نمی‌آیند. کاربری که ویرایش خاموش نگهش
    می‌دارد `disabled` است با همان زمانش (اگر هنوز on hold باشد، مدتش برای روشن شدن بعدی می‌ماند). API نمی‌تواند این مدت را پاک کند (۰ یعنی
    «بدون تغییر»، و عدد منفی رد می‌شود)، و PasarGuard از 5.1 به بعد هر کاربر خاموشی را که مدتی دارد با روشن شدن on hold می‌کند. برای همین
    سرویسی که فروشگاه می‌داند منتظر نیست (پایان ثابت دارد یا پایان ندارد) دوباره active می‌شود، تا در اتصال بعدی مدت قدیمی‌اش روی پایانش
    شروع نشود.
  - کاربر با <code dir="ltr">auto_delete_in_days: -1</code> ساخته می‌شود تا پاک‌سازی خود پنل برای کاربرهای تمام‌شده (تنظیم cleanup در 5.6 و
    پیش از آن `USERS_AUTODELETE_DAYS`) حذفش نکند؛ PasarGuard این عدد را فقط موقع ساختن می‌گیرد. هر ویرایش
    <code dir="ltr">data_limit_reset_strategy: no_reset</code> را می‌فرستد. ریست حجم همان <code dir="ltr">POST …/reset</code> پنل است (پیش
    از 5.1 کاربر on hold را active می‌کند؛ ویرایشی که فروشگاه درست بعد از ریست می‌فرستد،
    <code dir="ltr">ProvisioningService::applyTerms()</code>، زمان منتظر را برمی‌گرداند). یادداشت به ۵۰۰ کاراکتر PasarGuard کوتاه می‌شود.
  - پاسخ 403 فقط وقتی یعنی دسترسی نیست (<code dir="ltr">AuthenticationException::insufficientScope()</code>) که پنل به کلید API بگوید
    «Permission denied…». «your account has been disabled» یعنی ورود رد شده. 5xx به شکل JSON در جواب نوشتن، مثل Marzban،
    <code dir="ltr">mayHaveBeenDone()</code> است. بقیه <code dir="ltr">PasarGuardApiException::refused()</code> هستند، با راهنما برای چیزی
    که متن PasarGuard می‌گوید: کاربر ادمین دیگر («You're not allowed» در 3.x و 4.x، تنها 403ی که
    <code dir="ltr">hidesAnothersClient()</code> آن true است و برای فروشگاه یعنی نام گرفته شده)، دسترسی‌ای که نقش ندارد، ادمینی که حجمش تمام
    شده، *Require template*، حدهای یک نقش، خواسته‌هایی که فروشگاه برآورده نمی‌کند (مهلت on hold، محدودیت HWID)، و گروهی که دیگر نیست.
    «Admin is limited — all access blocked» یعنی <code dir="ltr">unavailable()</code>: سرور تا وقتی ادمین حجم بگیرد از کار افتاده. «write
    actions blocked» فقط همان درخواست را رد می‌کند.
  - از 5.0، ادمینی که نقشش فقط کاربرهای خودش را می‌خواند (operator خود پنل) برای کاربر ادمین دیگر «User not found» می‌گیرد؛ پس کلاینتی
    خوانده نمی‌شود، ولی نامی که با 409 رد شود باز هم گرفته‌شده است (بالاتر). چنین نقشی شاید فقط
    <code dir="ltr">GET /api/groups/simple</code> را بخواند: <code dir="ltr">listInbounds()</code> با «Permission denied» به همان می‌رود
    (فقط شناسه و نام، و همه گروه‌ها روشن). گروه خاموش روی پنل این‌طوری دیده نمی‌شود؛ یادداشت کارت می‌گوید آن را از پلن‌های سرور بردارید،
    وگرنه سرویسی که رویش ساخته شود کانفیگ ندارد.
  - برای افزودن سرویس با لینک، لینک به <code dir="ltr">…/{token}/info</code> خود پنل نشان داده می‌شود، زیر مسیر اشتراکی که از لینک یک کاربر
    خوانده شده. اگر بیشتر از یک پوشه باشد، سه پوشه آخر، از بلندترین، با توکن خود همان کاربر امتحان می‌شوند. نسخه 5.6 مسیرهای با نام کاربری
    را برای حذف در 6.0 علامت زده (<code dir="ltr">/api/user/by-id</code> می‌ماند)؛ کانکتور هنوز از آن‌ها استفاده می‌کند.
  - **شکل API آن فرض ماست، ثبت‌شده نیست**: از روی کد PasarGuard نوشته شده، و پروژه نه توضیحی از این API دارد و نه پاسخی از یک پنل واقعی؛ پس
    تست قراردادی هم نیست. اگر چنین پنلی دارید این‌ها را بررسی کنید و هر فرقی را گزارش بدهید:
    - به <code dir="ltr">POST /api/admin/token</code> فرمی با `grant_type` (`password`)، `username` و `password` می‌رود و جوابش
      `access_token` است که از آن به بعد به شکل Bearer فرستاده می‌شود؛ کلید API در `X-Api-Key` می‌رود؛
    - پاسخ <code dir="ltr">GET /api/system</code>: `cpu_usage`، `mem_used`، `mem_total`، `disk_used`، `disk_total` و `uptime_seconds`؛
    - پاسخ <code dir="ltr">GET /api/groups</code>: لیست `groups` با `id`، `name`، `inbound_tags`، `is_disabled` و `total_users`؛
      <code dir="ltr">GET /api/groups/simple</code> همان لیست را فقط با `id` و `name` می‌دهد؛
    - پاسخ <code dir="ltr">GET /api/users</code> با `offset`، `limit`، `sort` (`username`) و `load_sub`: `users` و `total`؛
    - به <code dir="ltr">POST /api/user</code> این‌ها می‌رود و جوابش خود کاربر است: `username`، `group_ids`، `data_limit` (بایت، ۰ یعنی
      نامحدود)، `data_limit_reset_strategy` (`no_reset`)، `auto_delete_in_days` (<code dir="ltr">-1</code>)، `status` (`active` یا
      `on_hold`)، `expire` (ثانیه یونیکس، ۰ یعنی بدون پایان)، `on_hold_expire_duration` (ثانیه) و `note`؛
    - آدرس <code dir="ltr">/api/user/by-username/{username}</code> با `GET` کاربر را می‌دهد. به `PUT` همان فیلدها بدون `username`،
      `group_ids` و `auto_delete_in_days` می‌رود (برای روشن و خاموش کردن فقط `status`، و اگر زمانش هنوز منتظر است
      `on_hold_expire_duration` هم) و جوابش کاربر بعد از تغییر است. `DELETE` حذفش می‌کند. جواب
      <code dir="ltr">POST …/revoke_sub</code> کاربر با لینک تازه است و <code dir="ltr">POST …/reset</code> مصرفش را صفر می‌کند؛
    - پاسخ <code dir="ltr">GET /api/user/{id}/subscription/links</code> متن ساده است، هر خط یک کانفیگ؛
    - پاسخ <code dir="ltr">GET {subscription path}/{token}/info</code>، بدون اطلاعات ورود، `username` کاربر را دارد؛
    - کاربر این‌هاست: `id`، `username`، `status` (`active`، `on_hold`، `disabled`، `limited` یا `expired`)، `used_traffic`، `data_limit`،
      `expire` (ISO 8601 یا ثانیه یونیکس)، `on_hold_expire_duration`، `online_at`، `subscription_url` و `proxy_settings` که برای هر پروتکل
      `id`، `password`، `auth` یا برای WireGuard `private_key` دارد؛
    - دلیل رد شدن در `detail` است: 404 با <code dir="ltr">User not found</code> یعنی چنین کلاینتی نیست، و با
      <code dir="ltr">Not Found</code> یعنی پنل این مسیر را ندارد؛ 409 یعنی نام گرفته شده؛ و 403 همان است که بالاتر گفتیم.
- کانکتور **HMPanel** (`Drivers/HmPanel`، 2.5+)، پنلی روی چند پنل 3x-ui: `HmPanelClient` (API کلید آن زیر <code dir="ltr">/api/v1</code>، با
  کلید <code dir="ltr">hmp_…</code> به شکل Bearer که تنها راه ورود است: <code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint` فقط
  توکن را می‌گیرد) و `HmPanelProvider`.
  - کلاینت با نامش از <code dir="ltr">/v1/clients/lookup</code> پیدا و بعد با شناسه خود HMPanel صدا زده می‌شود، که کلاینت نگهش می‌دارد.
    اینباندها مال پنل‌های 3x-ui آن‌اند، با کلید <code dir="ltr">&lt;panel id&gt;:&lt;inbound id&gt;</code>، و فروشی روی اینباندهای دو پنل
    پیش از فرستادن رد می‌شود، چون هر کلاینت روی یک پنل است. زمان و محدودیت دستگاهش همان 3x-ui است
    (<code dir="ltr">ThreeXui\Support\ExpiryTime</code>).
  - وضعیت سرور ندارد (API کلیدش آماری از هاست نمی‌دهد) و تغییر لینک هم ندارد. لینکی که مشتری می‌دهد را خود پنل پیدا می‌کند و فقط اگر با
    یکی از مقدارهای محرمانه کلاینت (توکن، subscription id یا UUID) جور باشد حساب است، نه با نامش.
  - کلید به‌طور پیش‌فرض دقیقه‌ای ۶۰ درخواست دارد. 429 یک `HmPanelApiException` است که پنل را دور از دسترس حساب می‌کند و سرور کنار می‌رود؛
    ولی اگر در افزودن سرویس با لینک پیش بیاید، فقط همان درخواست بی‌صدا ناموفق می‌شود. کلاینت ادمین دیگر برای این کلید 404 است نه 403، پس
    <code dir="ltr">hidesAnothersClient()</code> برابر false است. خواندن شناسه کلاینت پیش از تغییر داخل
    <code dir="ltr">readBefore()</code> است.
  - **شکل API آن فرض ماست، ثبت‌شده نیست**: پروژه نه توضیحی از آن دارد و نه پاسخی از یک پنل واقعی، پس تست قراردادی نیست و تست‌هایش فقط نشان
    می‌دهند کاری را که فرض کرده می‌کند. اگر چنین پنلی دارید این‌ها را بررسی کنید (همه آدرس‌ها زیر <code dir="ltr">/api</code> هستند) و هر
    فرقی را گزارش بدهید:
    - پاسخ <code dir="ltr">GET /v1/me</code> لیست `scopes` را دارد: `*`، یا `clients.read`، `clients.write`، `clients.renew` و
      `inbounds.read`؛
    - پاسخ <code dir="ltr">GET /v1/inbounds</code> لیست `data` است: `id`، `tag`، `remark`، `protocol`، `port`، `panel.id`، `panel.name` و
      `panel.panelType` (`3x-ui`)؛
    - به <code dir="ltr">POST /v1/clients</code> این‌ها می‌رود و جوابش `id` کلاینت تازه را دارد: `email`، `inboundIds`، `total` (بایت، ۰ یعنی
      نامحدود)، `expiryTime`، `limitIp` و `remark`؛
    - پاسخ <code dir="ltr">GET /v1/clients/{id}</code> یک کلاینت است. به `PATCH` همان آدرس `enable`، `total`، `expiryTime`، `limitIp` و
      `remark` می‌رود (برای روشن و خاموش کردن فقط `enable`) و کلاینت دوباره خوانده می‌شود؛ `DELETE` حذفش می‌کند؛
    - درخواست <code dir="ltr">POST /v1/clients/{id}/reset-usage</code>، بدون بدنه، مصرفش را صفر می‌کند؛
    - پاسخ <code dir="ltr">GET /v1/clients/lookup?key=…</code> کلاینت یک نام، توکن، subscription id یا UUID است؛
    - پاسخ <code dir="ltr">GET /v1/clients/search</code> با `page` (از ۱)، `search` و `limit` (۲۰۰): `data`، لیست کلاینت‌ها از
      تازه‌ترین، و `total`. نام تا آخر نتیجه‌ها جستجو می‌شود، حداکثر ۵ صفحه؛ اگر بیشتر باشد، یا جستجو صفحه‌بندی نشود، معلوم نیست کلاینت از
      پنل رفته باشد؛
    - پاسخ <code dir="ltr">GET /subscriptions/{token}/nodes</code>، با توکن کلاینت یا `id` آن، یک لیست است و کانفیگ در `link` هر مورد؛
    - کلاینت این‌هاست: `id`، `email` (نامش)، `enable` (اگر نبود، `status`ی جز `disabled`)، `upBytes`، `downBytes`، `totalBytes`،
      `expiryTime` (میلی‌ثانیه؛ عدد منفی یعنی زمان از اولین اتصال)، `limitIp`، `subscriptionUrl`، `subToken`، `subId` و `panel.type`
      (`3x-ui`)؛
    - دلیل رد شدن در `message` یا `error` است: 404 با <code dir="ltr">Client not found</code> یا
      <code dir="ltr">Subscription not found</code> یعنی چنین کلاینتی نیست، و اگر با <code dir="ltr">Cannot GET /</code> شروع شود یعنی پنل
      این مسیر را ندارد؛ 403 با <code dir="ltr">Missing scope: …</code> نام scope را می‌گوید؛ و 429 یعنی سهم درخواست این دقیقه تمام شده.
- کانکتور **Marzban** (`Drivers/Marzban`، 0.8+): `MarzbanClient` (نام کاربری و رمز ادمین، تنها راه ورود، چون API آن کلید ندارد؛ پس فرمش
  <code dir="ltr">PanelCredentials::loginAlone()</code> است و با `Support\PanelSignIn` در
  <code dir="ltr">POST /api/admin/token</code> توکن Bearer می‌گیرد) و `MarzbanProvider`.
  - توکن بیشتر از یک درخواست عمر می‌کند. `Support\PanelTokens` (`panel.tokens` در کانتینر) آن را رمزنگاری‌شده با `APP_KEY` در
    `storage/cache/panel-tokens` نگه می‌دارد، در فایلی که نامش هش کلیددار (<code dir="ltr">Encrypter::mac()</code>) همه چیزهایی است که
    توکن برایشان صادر شده: سرور ذخیره‌شده، آدرس پنل، پراکسی و بررسی TLS، نام کاربری و رمز. تا کمی پیش از `exp` در JWT می‌ماند: ۱۰ دقیقه
    زودتر، یا اگر عمرش کوتاه است یک‌دهم آن (اگر چیزی نگوید، یک روز). با 401 دور انداخته می‌شود و یک بار دیگر ورود انجام می‌شود. Marzban هر
    ورود را به ادمین‌هایش در تلگرام خبر می‌دهد، پس فروشگاه کم وارد می‌شود. سروری که پیش از ذخیره امتحان می‌شود توکنش را فقط تا وقتی کلاینت
    هست نگه می‌دارد. ورودهای Guard، Zagros و VPN-UI هم در همین انبار است (پایین‌تر).
  - اینباندها از تنظیمات Xray می‌آیند، با تگ به عنوان کلید (<code dir="ltr">GET /api/inbounds</code> آن‌ها را با پروتکل فهرست می‌کند). کاربر
    با یک proxy از هر پروتکل اینباندهایش ساخته می‌شود، که تنظیماتش را پنل می‌سازد، و با تگ‌ها به تفکیک پروتکل. Marzban این را به شکل
    «اینباندهایی از این پروتکل‌ها که کاربر در آن‌ها نیست» نگه می‌دارد، پس اینباندی که بعدا اضافه شود به کاربر می‌رسد. تگی که پنل ندارد
    پیش از فرستادن هر چیز `MarzbanApiException` است، و اگر خود پنل به خاطر اینباند حذف‌شده یا پروتکل خاموش رد کند، راهنمای «Core
    Settings» را دارد (<code dir="ltr">MarzbanApiException::refused()</code>).
  - کاربر با <code dir="ltr">auto_delete_in_days: -1</code> ساخته می‌شود تا پاک‌سازی خود پنل (`USERS_AUTODELETE_DAYS`) حذفش نکند؛ API این را
    فقط موقع ساختن می‌گیرد. زمان از اولین اتصال *on hold* آن است (`on_hold_expire_duration`) و مهلت `expire` (۰ یعنی هیچ). کاربر فقط active
    یا on hold ساخته می‌شود، پس کاربری که باید خاموش باشد ساخته و بعد disabled می‌شود، و اگر این رد شود دوباره حذف می‌شود.
  - هر ویرایش و هر روشن و خاموش کردن اول کاربر را می‌خواند و `next_plan` او را پس می‌فرستد، چون ویرایش Marzban آن را اگر نیاید برمی‌دارد.
    ویرایش <code dir="ltr">data_limit_reset_strategy: no_reset</code> را می‌فرستد (حجم برای کل دوره است، حتی اگر کاربر از قبل ریست
    داشته). روشن کردنی که برگشت به on hold نیست `data_limit` و `expire` کاربر را هم می‌فرستد، تا `update_user` همان لحظه limited یا expired
    بودن را بسنجد؛ `active` تنها منتظر بررسی بعدی پنل می‌ماند. API نمی‌تواند مدت on hold را پاک کند (۰ یعنی «بدون تغییر»)، پس ویرایشی که
    جای زمان منتظر را می‌گیرد، مدت مانده روی کاربر را با <code dir="ltr">-1</code> می‌پوشاند که Marzban هیچ می‌خواند. مدت روی کاربر خاموش
    بدون مهلت، مثل خود پنل، منتظر خوانده می‌شود.
  - حذف اول کاربر را می‌خواند. کاربری که مال هیچ ادمینی نیست (`admin` برابر null: ساخته ادمین sudo در <code dir="ltr">.env</code>، یا
    ادمینش حذف شده) پیش از حذف خاموش می‌شود، چون Marzban 0.8.2 تا 0.8.4 چنین کاربری را از دیتابیس حذف می‌کند و بعد پیش از برداشتنش از Xray
    با 5xx شکست می‌خورد (issue شماره 1634). 5xxی که بعد از آن کاربر دیگر نباشد (`NotFoundException` در خواندن دوباره) یعنی حذف انجام
    شده. اگر حذف رد شود، یا 5xx بدهد و کاربر هنوز باشد، کاربری که برای حذف خاموش شده به حالت قبلش برمی‌گردد؛ اگر پنل روشنش نکند، خاموش
    می‌ماند و خطا بعد از نوشتن حساب می‌شود (<code dir="ltr">ProviderException::afterWrite()</code>).
  - ریست حجم وضعیت کاربر را به حالت قبل برمی‌گرداند، چون ریست خود Marzban کاربر on hold را active و بی‌پایان می‌کند و در 0.8.x کاربر خاموش
    را هم active (شرط اشتباهی که در شاخه منتشرنشده‌اش درست شده). اگر نتواند وضعیت را برگرداند، خطا بعد از نوشتن است.
  - محدودیت IP برای هر کاربر ندارد. نام کاربری ۳ تا ۳۲ از <code dir="ltr">A-Za-z0-9_</code> است (Marzban بعد از سه تا از این‌ها
    <code dir="ltr">- . @</code> را هم قبول می‌کند که فروشگاه به کار نمی‌برد). تغییر لینک `revoke_sub` است. لینک `subscription_url` است که
    روی آدرس پنل کامل می‌شود. لینکی که مشتری می‌دهد به <code dir="ltr">…/{token}/info</code> خود پنل نشان داده می‌شود: مسیر اشتراک از لینک
    یک کاربر پیدا می‌شود (اگر بلندتر باشد، سه پوشه آخر پیش از توکن)، و حداکثر سه تکه از لینک، هر کدام دست‌کم ۱۵ کاراکتر، امتحان می‌شود.
    اطلاعات ورود کانفیگ هم با proxyهای کاربرها مقایسه می‌شود.
  - وضعیت از <code dir="ltr">/api/system</code> و <code dir="ltr">/api/core</code> می‌آید، بدون دیسک و آپتایم. پنل ادمین sudo هر صفحه ۵۰۰
    کاربر فهرست می‌شود، حداکثر ۱۰۰ صفحه (بیشتر از آن `UnsupportedOperationException` و همگام‌سازی کلاینت به کلاینت می‌پرسد). پنل ادمین‌های
    دیگر فهرست نمی‌شود، چون فقط کاربرهای خودشان را می‌بینند؛ همگام‌سازی و انتقال سرویس به سرویس می‌پرسند، و کاربر ادمین دیگر 403 است با
    راهنمای ورود با ادمین sudo. تست قراردادش همه درخواست‌ها را با `tests/Fixtures/marzban-openapi.json` می‌سنجد.
- کانکتور **Rebecca** (`Drivers/Rebecca`، 1.0+، نواده Marzban که با Go بازنویسی شده): `RebeccaClient` و `RebeccaProvider`. کلید API ادمین
  (<code dir="ltr">rk_…</code>) به شکل Bearer می‌رود، تنها راهی که Rebecca برای ربات‌ها گذاشته (<code dir="ltr">PanelCredentials::fields()</code>
  بدون `loginHint`). ردهای <code dir="ltr">{"detail": …}</code> آن `RebeccaApiException` می‌شوند، با راهنما برای کاربر ادمین دیگر، دسترسی‌ای
  که ادمین کلید ندارد، و سرویسی که نیست یا هاست ندارد. 5xx در جواب نوشتن هم رد شدن است، چون Rebecca آن تغییر را برمی‌گرداند؛
  ولی 5xx بدون `detail` مال gateway جلوی پنل است و نوشتن شاید انجام شده باشد.
  - هر کاربر دقیقا در یک **سرویس** است، پس اینباندها همان سرویس‌ها هستند (<code dir="ltr">GET /api/v2/services</code>، با شناسه به عنوان
    کلید؛ سرویسی که هاست فعال ندارد یا broken است غیرفعال است) و فروشی که چند سرویس داشته باشد پیش از فرستادن هر چیز رد می‌شود
    (<code dir="ltr">RebeccaApiException::severalServices()</code>).
  - زمان از اولین اتصال *on hold* آن است. کاربر فقط active یا on hold ساخته می‌شود، پس کاربر خاموش ساخته و بعد disabled می‌شود و اگر رد شود
    دوباره حذف. هر ویرایش و روشن و خاموش کردن اول کاربر را می‌خواند و یک `PUT` فقط از فیلدهایی که تعیین می‌کند می‌فرستد؛ Rebecca بقیه را
    نگه می‌دارد، از جمله سرویس، لینک و next plan. ویرایش <code dir="ltr">data_limit_reset_strategy: no_reset</code> را هم دارد. `expire` فقط
    برای گذاشتن مهلت، یا به شکل `0` برای برداشتن مهلتی که کاربر داشته می‌رود، چون ادمینی که full access ندارد برای اعتبار نامحدود دسترسی
    جدا می‌خواهد، on hold باشد یا نه (<code dir="ltr">term()</code>). <code dir="ltr">on_hold_expire_duration: 0</code> زمان منتظر را پاک
    می‌کند، کاری که API پنل Marzban نمی‌تواند.
  - ریست حجم کار خود پنل است (کاربر limited دوباره active می‌شود، بقیه همان می‌مانند)، تغییر لینک `revoke_sub` است و حذف، حذف نرم خود پنل.
  - محدودیت IP برای هر کاربر نگه داشته می‌شود، ولی فهرست کاربرها آن را (و زمان منتظر را) ندارد. <code dir="ltr">listClients()</code> کاربر
    on hold، یا خاموش بدون مهلت، را جدا می‌خواند و محدودیت IP بقیه را نامعلوم می‌گوید (<code dir="ltr">ClientInfo::$ipLimit</code> برابر
    null؛ انتقال چنین کلاینتی را جدا می‌خواند). فقط پنل ادمین `sudo` یا `full_access` فهرست می‌شود (نقش در
    <code dir="ltr">GET /api/admin</code>)، هر صفحه ۵۰۰ کاربر و حداکثر ۱۰۰ صفحه. ادمین standard یا reseller فقط کاربرهای خودش را می‌بیند، پس
    همگام‌سازی و انتقالش سرویس به سرویس می‌پرسند.
  - آنلاین بودن از <code dir="ltr">GET /api/users/onlines</code> و وضعیت از <code dir="ltr">/api/system</code> است. لینکی که مشتری می‌دهد
    توکن‌هایش را، و شناسه کانفیگ VLESS یا VMess را به شکل credential key، به <code dir="ltr">…/{identifier}/info</code> خود پنل نشان می‌دهد
    (نام کاربری زیر `user`)، زیر مسیر اشتراکی که از لینک توکنی یک کاربر خوانده شده؛ حداکثر چهار تکه، هر کدام دست‌کم ۱۵ کاراکتر. رمز Trojan
    و Shadowsocks هشی از همان کلید است و با کسی جور نمی‌شود. نام کاربری ۳ تا ۳۲ از <code dir="ltr">A-Za-z0-9_.@-</code> است.
- کانکتور **Remnawave** (`Drivers/Remnawave`، 2.1+، نسخه‌های 3.x هم): `RemnawaveClient` (API آن با NestJS زیر <code dir="ltr">/api</code>، که
  همه پاسخ‌هایش داخل <code dir="ltr">{"response": …}</code> است) و `RemnawaveProvider`. توکن API ساخته‌شده در پنل، یک JWT با HS256
  (<code dir="ltr">eyJ…</code>)، به شکل Bearer تنها راه ورود است: Remnawave توکن ورود خود ادمین را برای API قبول نمی‌کند و ورود با رمزش مرورگر
  می‌خواهد، پس <code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint` است.
  - پنل Remnawave درخواستی را که از پراکسی معکوس HTTPS نیامده باشد (بدون `X-Forwarded-For`، یا با `X-Forwarded-Proto` جز https) بی‌جواب
    رها می‌کند. اگر آدرس <code dir="ltr">http://</code> ساده باشد و روی هاست خود فروشگاه یا شبکه خصوصی آن (`localhost`، IP لوپ‌بک، خصوصی یا
    مشترک `100.64.0.0/10`، نام هاست تک‌کلمه‌ای مثل سرویس Docker، یا نامی با پسوند خصوصی مثل <code dir="ltr">.lan</code>،
    <code dir="ltr">.local</code> و <code dir="ltr">.internal</code>)، کلاینت خودش
    <code dir="ltr">X-Forwarded-For: 127.0.0.1</code> و <code dir="ltr">X-Forwarded-Proto: https</code> را اضافه می‌کند. روی اینترنت، یا برای
    آدرس https، نه؛ توکن و اطلاعات محرمانه مشتری‌ها نباید بدون رمز بروند.
  - اتصالی که بی‌جواب قطع شود، یا TLSی که برقرار نشود (cURL 35) روی آدرس https با پورتی جز 443، همین قاعده را در راهنمایش دارد
    (<code dir="ltr">ConnectionException::withHint()</code>). صفحه 502 یک پراکسی یعنی پنل خاموش است یا پراکسی هدرهای forwarded را
    نمی‌فرستد.
  - برای پنلی که پشت پورتال ورود است (Caddy، TinyAuth)، فرم یک **gate key** اختیاری دارد (`gate_key`، یک `Secret` که مثل توکن بسته است و
    رمزنگاری‌شده در `servers.password` می‌ماند، چون کانکتور فقط‌توکن کار دیگری با این ستون ندارد) و با هر درخواست در `X-Api-Key` می‌رود. 401
    یا 403ی که مال Remnawave نیست، یعنی JSON نیست یا نه `statusCode` مال Nest را دارد و نه `errorCode` خود Remnawave (همان‌طور که TinyAuth جواب
    می‌دهد)، مال پورتال است: `UnexpectedResponseException` با راهنمای gate key.
  - رد شدن‌هایش نوع‌دارند: 401 یعنی توکن رد شده؛ هر 403 یعنی <code dir="ltr">AuthenticationException::insufficientScope()</code> (scope نیست،
    توکن حذف شده، یا توکن ورود ادمین است؛ Remnawave یک نوع ادمین دارد، پس 403 هیچ‌وقت کاربر ادمین دیگر یا نام گرفته‌شده نیست)؛ 404 با
    `A025` یا `A063` یعنی `NotFoundException`؛ «Cannot GET …» از Nest یعنی مسیر نیست (آدرس اشتباه یا پنل پیش از 2.1)؛ و بقیه
    `RemnawaveApiException` با `errorCode`، که برای 5xx در جواب نوشتن <code dir="ltr">mayHaveBeenDone()</code> است (ساختن کاربر بعدش او را
    می‌خواند و اگر آن خواندن شکست بخورد همین‌طور شکست می‌خورد).
  - هر کار اول کاربر را با نام کاربری می‌خواند (<code dir="ltr">/api/users/by-username/{name}</code>، با همان شکل نوشتن) و بعد با `uuid` در
    2.x یا `id` عددی در 3.x صدا می‌زند، هم در مسیر کارها و هم در بدنه <code dir="ltr">PATCH /api/users</code>. اینباندها **internal
    squad**های آن هستند (<code dir="ltr">GET /api/internal-squads</code>، با uuid به عنوان کلید، تگ اینباندهایشان به عنوان تگ و اعضا به
    عنوان کلاینت؛ squad بدون اینباند غیرفعال است)، چند تا برای هر کلاینت، و ویرایش به آن‌ها دست نمی‌زند.
  - پنل Remnawave فقط مهلت دارد (`expireAt`، لازم) و زمان از اولین اتصال ندارد. چنین زمانی از لحظه فروش شروع می‌شود و به شکل مهلتی خوانده
    می‌شود که فروشگاه همان را نگه می‌دارد. «بدون پایان» <code dir="ltr">2099-12-31T00:00:00.000Z</code> است و هر `expireAt` از 2099 به بعد
    بدون پایان خوانده می‌شود. مهلتی را که در آینده نباشد قبول نمی‌کند. ساختن هیچ‌وقت چنین مهلتی ندارد، چون فروشگاه زمانی را می‌فروشد که
    تازه شروع می‌شود و سرویس تمام‌شده را منتقل نمی‌کند ([سرورها](Servers.md)). ویرایشی که همین حالا تمامش می‌کند، مهلت دیرتر کاربر را به ۶۰
    ثانیه بعد کوتاه می‌کند، و اگر مهلت کاربر گذشته یا زودتر است چیزی نمی‌فرستد. ویرایشی که جوابش نرسیده با هر دو شکل شناخته می‌شود
    (<code dir="ltr">ProvisioningService::tookTerm()</code>): زمان از اولین اتصال به شکل مهلتی با همان فاصله از لحظه‌ای که درخواست در راه
    بوده، و مهلت گذشته به شکل زودترین زمانی که پنل قبول می‌کند یا همانی که بود.
  - ساختن یک <code dir="ltr">POST /api/users</code> است، مستقیم با `ACTIVE` یا `DISABLED` و
    <code dir="ltr">trafficLimitStrategy: NO_RESET</code>. ویرایش یک `PATCH` است، باز با `NO_RESET` و بدون دست زدن به squadها. اگر کاربر باید
    خاموش بماند و `EXPIRED` یا `LIMITED` است، اول با action خودش خاموش می‌شود (`PATCH` با `DISABLED` فقط کاربر `ACTIVE` را خاموش می‌کند و سقف
    بالاتر کاربر `LIMITED` را روشن می‌کرد). اگر باید روشن بماند، `DISABLED` با `ACTIVE` فرستاده می‌شود و `EXPIRED` یا `LIMITED` فقط وقتی که
    دوره تازه واقعا کار کند (مصرف زیر سقف، و مهلت دست‌کم ۶۰ ثانیه بعد). <code dir="ltr">setClientEnabled()</code> همان actionهای enable و
    disable است و «از قبل همین‌طور است» (`A029`، `A030`) یعنی انجام شده.
  - کامنت `description` است و شناسه تلگرام `telegramId`، که برای مشتری بدون تلگرام `null` فرستاده می‌شود تا سرویسی که به کس دیگری داده شده
    ردی از صاحب قبلی نداشته باشد. <code dir="ltr">ClientSpec::$ipLimit</code> همان `hwidDeviceLimit` کاربر است (۰ یعنی نامحدود؛ قابلیت
    `ipLimit`) و به <code dir="ltr">ClientInfo::$ipLimit</code> برمی‌گردد؛ null، یعنی پیش‌فرض خود پنل، نامعلوم حساب می‌شود. مصرف
    `userTraffic.usedTrafficBytes` است (در 2.1 و 2.2 روی خود کاربر)، به عنوان دانلود. تغییر لینک <code dir="ltr">actions/revoke</code> است
    (short id، uuid و رمزهای تازه)، ریست کار خود پنل است (کاربر `LIMITED` دوباره active می‌شود) و حذف برگشت ندارد.
  - لینک `subscriptionUrl` است، یا پیشوند خود سرور پیش از `shortUuid`. از لینکی که مشتری می‌دهد حداکثر چهار تکه به عنوان short id پرسیده
    می‌شود (<code dir="ltr">GET /api/users/by-short-uuid/{id}</code>؛ در لاگ و در هر چه خطا از پاسخ نقل کند پوشیده است، چون ریدایرکت پورتال
    ممکن است مسیر را تکرار کند). وگرنه اطلاعات ورود کانفیگ با فهرست کاربرها مقایسه می‌شود: uuid پروتکل VLESS بدون گروه سومش (که route id یک
    هاست ممکن است جایش بنشیند)، رمز Trojan، رمز Shadowsocks و base64 آن (SS2022).
  - فهرست <code dir="ltr">GET /api/users</code> است، هر صفحه ۱٬۰۰۰ تا و حداکثر ۵۰ صفحه (بیشتر از آن `UnsupportedOperationException`). آنلاین
    یعنی `userTraffic.onlineAt` در ۳۰ ثانیه گذشته، مثل داشبورد خودش. وضعیت از <code dir="ltr">/api/system/stats</code> است: حافظه و آپتایم،
    بدون بار CPU (<code dir="ltr">PanelStatus::$cpuPercent</code> برابر null) و دیسک، و هسته `Unknown`. آدرس،
    <code dir="ltr">/api</code>، <code dir="ltr">/auth</code> و <code dir="ltr">/dashboard</code> را قبول نمی‌کند، و مسیر مخفی ورود پورتال هم
    جایش آنجا نیست. نام کاربری ۳ تا ۳۶ از <code dir="ltr">A-Za-z0-9_-</code> است.
- کانکتور **NX-Panel** (`Drivers/NxPanel`، 0.1.0+، که قبلا Nexora بود): `NxPanelClient` (قرارداد ثابت API زیر <code dir="ltr">/api/v1</code>،
  روی آدرس پنل همراه مسیر مخفی‌اش) و `NxPanelProvider`. توکن API ساخته‌شده در پنل، به شکل Bearer، تنها راه ورود است، چون ورود خودش مرورگر و
  مرحله دوم می‌خواهد (<code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint`).
  - توکن به جای ادمینش و در حد scopeهایش کار می‌کند. توکن reseller فقط کاربرهای خودش را می‌بیند و برای بقیه 404 می‌گیرد نه 403، پس
    <code dir="ltr">hidesAnothersClient()</code> برابر false است (403 یعنی نقش یا scope کم است). <code dir="ltr">testConnection()</code>
    مسیر <code dir="ltr">/me</code> را می‌خواند و هر کدام از <code dir="ltr">users:read</code>، <code dir="ltr">users:write</code> و
    <code dir="ltr">templates:read</code> را که کم باشد نام می‌برد (بدون هیچ scope یعنی در حد نقشش آزاد است، و هر
    <code dir="ltr">:write</code> شامل <code dir="ltr">:read</code> هم هست). بعد نسخه <code dir="ltr">/panel/info</code> باید دست‌کم 0.1.0
    باشد. توکنی که اجازه خواندن آن را ندارد بدون بررسی قبول می‌شود، ولی <code dir="ltr">status()</code> ندارد (حافظه، دیسک و آپتایم؛ به جای
    بار CPU، load average، پس بار CPU ندارد؛ هسته `Unknown`).
  - خطاهایش نوع‌دارند: 401 توکن ردشده؛ 403 با نام scope یعنی <code dir="ltr">insufficientScope()</code>؛ 404 از
    <code dir="ltr">/users/{id}</code> با `error` خود پنل یعنی `NotFoundException`، و از هر مسیر دیگر یا از gateway جلوی پنل یعنی آدرس
    اشتباه؛ لیستی که `items` آن `null` است فقط کنار `total` برابر ۰ خالی حساب می‌شود؛ نام گرفته‌شده همیشه 409 است، حتی وقتی 0.1
    آن را با 400 (unique constraint) گفته باشد؛ 409 با `inProgress` یعنی درخواست اول همان `Idempotency-Key` هنوز در جریان است (شاید انجام
    شده، ولی نام گرفته‌شده نیست)؛ 402 سقف کاربر لایسنس یا reseller با راهنمایش؛ 429 سقف درخواست توکن در دقیقه (۱۲۰، مگر بیشتر ساخته شده
    باشد) یعنی <code dir="ltr">unavailable()</code>، مثل پنل قدیمی‌تر از حداقل نسخه. 5xx در جواب نوشتن
    <code dir="ltr">mayHaveBeenDone()</code> است و 2xx بدون JSON هم (پاسخ نیمه‌کاره: `UnexpectedResponseException` با
    <code dir="ltr">afterWrite()</code>). توکن، `q` جستجو و اطلاعات ورود تازه تغییر لینک در هر چه خطا نقل کند پوشیده است.
  - کلاینت کاربری با `name` است و مسیرها شناسه عددی پنل را می‌گیرند. با جستجو پیدا می‌شود: `q`، مرتب بر اساس نام، تا نام دقیق یا نامی که با
    آن شروع می‌شود، حداکثر سه صفحه؛ یا همه صفحه‌ها، حداکثر ۵۰ تا، وقتی `total` صفحه اول نشان بدهد در همین حد تمام می‌شوند، چون نام کوتاه با
    یادداشت بیشتر کاربرها جور می‌شود. شناسه تا وقتی کلاینت هست می‌ماند، پیش از هر نوشتن دوباره خوانده و با نام سنجیده می‌شود.
  - اینباندها **template**های آن هستند (با شناسه به عنوان کلید و تگ اینباندهایشان؛ template بدون اینباند یا endpoint غیرفعال است). موقع
    ساختن باید نام برده شوند (<code dir="ltr">allTemplates: false</code> و `templateIds`)، وگرنه NX-Panel کاربر را روی همه می‌گذارد. چند تا
    برای هر کاربر، و ویرایش به آن‌ها دست نمی‌زند.
  - ساختن یک <code dir="ltr">POST /users</code> با `Idempotency-Key` تازه است. ویرایش کاربر را می‌خواند و یک `PATCH` می‌فرستد (نه `PUT`، که هر
    چه نیاید پاک می‌کند): کلید روشن و خاموش، `volume`، `ipLimit` (قابلیت `ipLimit`: تعداد IP مبدا هم‌زمان روی همه نودها)، زمان، `desc`
    (کامنت؛ `remark` جلوی نام همه کانفیگ‌ها می‌نشست)، `contact.telegram_id` کنار بقیه contactهای کاربر (برای مشتری بدون تلگرام برداشته
    می‌شود)، و اگر کاربر ریست خودکار داشته <code dir="ltr">autoReset: false</code>، چون حجم برای کل دوره است.
  - زمان یا مهلت است (`expiry`، ثانیه یونیکس)، یا مدتی از اولین اتصال (`duration`، تا وقتی `activatedAt` صفر است)، یا هیچ‌کدام. زمان منتظری
    که برای کاربر شروع‌کرده فرستاده شود با <code dir="ltr">activatedAt: 0</code> دوباره منتظر می‌شود.
  - «روشن» یعنی هر چیزی جز خاموش شدن به دست یک آدم. NX-Panel خودش هم کاربر را خاموش می‌کند (`enable` برابر false با `disabledReason` خودش:
    expiry، volume، resale…) و وقتی نوشتنی او را به محدوده‌اش برگرداند روشنش می‌کند؛ پس این خاموشی روشن خوانده می‌شود. کاربری که باید خاموش
    بماند و پنل خودش خاموشش کرده، اول روشن می‌شود تا خاموشی‌اش `manual` شود. ویرایشی که کاربر را روشن نگه می‌دارد، اگر پنل خاموشش کرده و
    حجم و زمان تازه هنوز بیرون از محدوده است، کلید را نمی‌فرستد، تا تغییری که روشن کردن نیست روشنش نکند (تمام شدن سهمیه reseller،
    <code dir="ltr">resale-…</code>، همیشه همین‌طور است).
  - تغییر لینک اول یک `subId` تازه می‌گذارد و لینکی را که پنل جواب می‌دهد با آن می‌سنجد؛ اگر آن را نداشته باشد، شناسه قبلی را برمی‌گرداند و
    `UnsupportedOperationException` می‌دهد. بعد اطلاعات ورود تازه (UUID، رمز، کلیدهای ۱۶ و ۳۲ بایتی Shadowsocks 2022 و کلید خصوصی
    WireGuard که پنل کلید عمومی peer را از آن می‌سازد) روی بقیه `config` کاربر می‌نشیند و flow و method می‌ماند. اگر این رد شود (نه
    <code dir="ltr">mayHaveBeenDone()</code>، و کاربر هنوز باشد)، شناسه قبلی هم برمی‌گردد تا چیزی عوض نشده باشد. نوشتنی که جوابش گم شده یک
    بار از روی کاربر بررسی می‌شود: اگر انجام شده، کار ادامه پیدا می‌کند؛ اگر نه، مثل هر رد دیگری است؛ و اگر معلوم نشود یا شناسه قبلی
    برنگردد، شاید لینک تازه روی کانفیگ‌های قدیمی مانده باشد، که <code dir="ltr">inPart()</code> همین را به فروشگاه می‌گوید.
  - ریست حجم همان ریست گروهی پنل فقط روی همین کاربر است (دوره فعلی؛ `matched` برابر ۰ یعنی کاربر نیست) و حذف برگشت ندارد. لینک `subUrl` است
    (اگر به شکل مسیر باشد، روی پروتکل و هاست و پورت آدرس کامل می‌شود، نه روی مسیر مخفی) یا پیشوند سرور پیش از `subId`. از لینکی که مشتری
    می‌دهد حداکثر چهار تکه جستجو می‌شود (`q` روی subscription id هم می‌گردد) و هر جواب باید `subId` یا `subToken` خود کاربر باشد
    (<code dir="ltr">ClientLink::hasToken()</code>). فقط اطلاعات ورود کانفیگ با UUID، رمز و کلیدهای Shadowsocks سه صفحه اول کاربرها (۳٬۰۰۰
    تا) مقایسه می‌شود؛ لینک هر سایتی تکه‌هایی شبیه توکن دارد و فهرست کل پنل برای هر کدام سهم درخواست‌های توکن را تمام می‌کرد. مقداری که نام
    خود کاربر است با چیزی جور نمی‌شود. 429 در <code dir="ltr">findClientByLink()</code> به شکل `ProviderException` ساده با
    <code dir="ltr">quiet()</code> پرتاب می‌شود.
  - فهرست با offset، هر صفحه ۱٬۰۰۰ تا و حداکثر ۵۰ صفحه است (بیشتر از آن `UnsupportedOperationException`). آنلاین یعنی `onlineAt` در ۹۰ ثانیه
    گذشته. نام ۳ تا ۶۴ از <code dir="ltr">A-Za-z0-9_.@-</code> است و نام کوتاه‌تر با صفر پر می‌شود. تست قراردادش همه درخواست‌ها و پاسخ‌ها را
    با `tests/Fixtures/nxpanel-openapi.json` می‌سنجد.
- کانکتور **Hiddify Manager** (`Drivers/Hiddify`، 10.50+): `HiddifyClient` و `HiddifyProvider`، با `HiddifyTerm` و `HiddifyKeys`. API نسخه 2 آن
  (Flask) زیر مسیر ادمین است که همان آدرس سرور است: API ادمین در <code dir="ltr">/api/v2/admin</code> و نسخه پنل در
  <code dir="ltr">/api/v2/panel</code>، و همه مسیرها با اسلش تمام می‌شوند. UUID ادمین، با حروف کوچک، در `Hiddify-API-Key` تنها راه ورود است
  (<code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint`).
  - هر درخواست <code dir="ltr">User-Agent: Amo-Connector/&lt;version&gt;</code> دارد، چون Hiddify هر agentی را که در فهرست ربات‌هایش باشد، از
    جمله «AmoBot/…» خود فروشگاه، با 400 «invalid» رد می‌کند. آدرس مسیر ادمین را دارد (مسیر دیگر پشت HAProxy به سایت پوششی Hiddify می‌رسد: یک
    صفحه، نه JSON) و پیش از UUID ادمین تمام می‌شود.
  - خطاهایش: 401 (در 14.x) یا 403 «Unathorized» (با همین غلط املایی، پیش از 14) یعنی کلید رد شده؛ هر 403 دیگر یعنی کاربر ادمین دیگر
    (<code dir="ltr">hidesAnothersClient()</code>)؛ فقط «User not found» خود Hiddify یعنی `NotFoundException`؛ مسیری که ندارد (11.x با 500ی جواب
    می‌دهد که 404 مال Werkzeug را نقل می‌کند) یعنی آدرس اشتباه. 400 «invalid request» (مسیر مال ادمین نیست) یا «invalid» (User-Agent) یعنی
    <code dir="ltr">unavailable()</code>؛ 403 نود فرزند در 14.x (کاربرها روی پنل والد مدیریت می‌شوند، و راهنما می‌گوید همان را بدهید) و
    پنل پیش از 10.50 هم همین‌طور. «The user exists» یا کلید تکراری دیتابیس یعنی تداخلی که چیزی نساخته، رسیدن به سقف ادمین راهنمای خودش را
    دارد، و 5xx به هر نوشتن دیگر <code dir="ltr">mayHaveBeenDone()</code> است؛ متنش فقط وقتی نگه داشته می‌شود که جمله کوتاهی از خود Hiddify
    باشد، نه SQL و مقدار و trace. بدنه هیچ پاسخی وارد خطا نمی‌شود، چون فهرست کاربرها کلید خصوصی همه را دارد، و UUID در مسیر یا پیام پوشیده
    است: اطلاعات ورود مشتری همان است.
  - اینباند ندارد (<code dir="ltr">listInbounds()</code> خالی است و سرور یک‌جا فروخته می‌شود) و محدودیت IP هم ندارد. هر کلاینت هر بار با UUID
    تصادفی تازه ساخته می‌شود، پس نامی که آزاد و دوباره ساخته شود لینک کلاینت قبلی را زنده نمی‌کند (13 به بعد کاربر حذف‌شده‌ای را که کنار
    گذاشته، وقتی UUIDش دوباره بیاید دور می‌ریزد) و از روی نام هیچ لینکی درنمی‌آید.
  - کلاینت فقط وقتی ساخته می‌شود که هیچ کاربر ادمین کلید آن نام را نداشته باشد، چون Hiddify هر تعداد کاربر با یک نام را قبول می‌کند. اگر
    داشته باشد، پیش از فرستادن هر چیز با 409 رد می‌شود که فروشگاه نام گرفته‌شده می‌خواندش
    (<code dir="ltr">HiddifyApiException::nameTaken()</code>). UUID از پیش از POST نگه داشته می‌شود، پس ساختی که جوابی نگرفته با همان، و فقط
    با همان، پیدا می‌شود؛ کاربری با همان نام در فهرست، آن نیست، چون نام پیش از POST آزاد بوده، پس نه جستجو به او می‌رسد و نه پس گرفتن.
    خواندنی که پیش از POST شکست بخورد چیزی نفرستاده (<code dir="ltr">beforeWrite()</code>). UUID همه نام‌های فهرست نگه داشته می‌شود تا نام‌های
    بعدی هر کدام یک GET باشند.
  - کلاینت یک نام، کاربر UUID نگه‌داشته‌شده آن است تا وقتی همان نام را دارد؛ وگرنه کاربری با همان نام در فهرست ادمین کلید. اگر چند تا باشند،
    قدیمی‌ترین بر اساس id (که پیش از بقیه ساخته شده: مال خود فروشگاه)، و هیچ‌وقت ردیفی که UUIDش شکل UUID نیست، چون در مسیر همه درخواست‌های
    آن نام می‌نشیند.
  - حجم به گیگابایت و عدد اعشاری است؛ سقف ۱٬۰۰۰٬۰۰۰ گیگابایتی خود Hiddify یعنی نامحدود، با <code dir="ltr">mode: no_reset</code>. مصرف یک عدد کل
    است، به عنوان دانلود.
  - زمان به روز کامل در تقویم خود پنل است (`HiddifyTerm`): `package_days` از `start_date` (تا اولین ترافیک null)، و کاربر تا پایان روز
    <code dir="ltr">start_date + package_days</code> فعال است. «امروز» تاریخ در `meta.panel_timezone` سرور است («ساعت سرور پنل»:
    پیش‌فرض `Asia/Tehran`، یا `UTC`، `Europe/Moscow` و `Asia/Shanghai`). مهلت به پایان روزش گرد می‌شود و نیمه‌شب بعد از آن خوانده می‌شود؛ اگر دوباره
    نوشته شود همان روز است، پس تمدید روی آن دقیق می‌ماند. زمان از اولین اتصال روز کامل و رو به بالاست، از پایان روز اولین ترافیک (همان
    `start_date` که Hiddify آن موقع می‌گذارد؛ یک روز یا کمتر، ۲۴ تا ۴۸ ساعت طول می‌کشد). «بدون پایان» یعنی ۱۰٬۰۰۰ روز از امروز. هر دو فیلد
    همیشه با هم می‌روند، چون پیش از 13، `start_date` فقط همراه `package_days` اثر دارد. آخرین ترافیکی که بیش از یک دقیقه جلوتر از الان باشد
    یعنی منطقه زمانی اشتباه تنظیم شده، پس نامعلوم است.
  - تغییر لینک یک UUID تصادفی تازه است با کلیدهای تازه WireGuard (`wg_pk`، `wg_pub`، `wg_psk`) و SSH (`ed25519_private_key` در قالب OpenSSH، و
    `ed25519_public_key`)، ساخته‌شده به همان روش Hiddify (`HiddifyKeys`، با افزونه sodium در PHP). Hiddify این کلیدها را فقط اولین باری که
    کاربر ذخیره می‌شود می‌سازد، پس بدون این کار کانفیگ‌های قدیمی WireGuard و SSH همچنان کار می‌کردند. بدون sodium، `linkRotation` خاموش است.
  - کامنت و شناسه تلگرام فقط وقتی باشند می‌روند (Hiddify چیزی را که نیاید نگه می‌دارد و نمی‌شود خالی‌اش کرد). ریست حجم
    <code dir="ltr">current_usage_GB: 0</code> است و حذف کار خود Hiddify (13 به بعد کاربر را کنار نگه می‌دارد و UUIDش گرفته‌شده می‌ماند).
  - لینک <code dir="ltr">&lt;domain&gt;/&lt;user path&gt;/&lt;UUID&gt;/</code> است: پیشوند سرور پیش از UUID، وگرنه origin آدرس با مسیر کاربرهایی
    که پنل می‌گوید. 14.x آن را در صفحه کاربرهایش به هر ادمینی می‌گوید (مسیر دامنه اولین لینکش)، و قبلی‌ها در all-configs فقط به super admin
    (`proxy_path_client`). این پاسخ‌ها همه کاربرها را دارند، پس مسیر یک روز بین درخواست‌ها نگه داشته می‌شود (`HiddifyPaths`: فایلی در
    `storage/cache/panel-tokens` که نامش هش کلیددار سرور، آدرس و کلید است؛ <code dir="ltr">testConnection()</code> از نو می‌پرسد).
  - اگر این صفحه‌ها به‌موقع نرسند (تایم‌اوت، قطع اتصال، 5xx)، این هم پنج دقیقه به خاطر می‌ماند تا فروش‌های آن مدت هر کدام منتظرش نمانند: مسیری
    که قبلا گفته شده اگر حداکثر یک هفته از روزش گذشته باشد به کار می‌رود، وگرنه همان خطا پرتاب می‌شود و فروش‌ها فورا بدون لینک می‌مانند. پنلی
    که هیچ‌کدام را نگوید تا وقتی پیشوند سرور پر نشده <code dir="ltr">servesSubscriptions()</code> برابر false دارد، و تا لینکی معلوم نیست، تغییر
    لینک پیش از هر تغییری رد می‌شود.
  - از لینکی که مشتری می‌دهد UUIDهایی که در تکه‌هایش هست خوانده می‌شود (مسیر اشتراک، شناسه یا رمز کانفیگ، کلید Shadowsocks 2022 که base64 همان
    ۱۶ بایت یا ۳۲ رقم hex است)، حداکثر چهار تا و هر کدام به عنوان یک کاربر. کاربر ادمین دیگر رد می‌شود، و کاربر پیداشده فقط وقتی حساب است که
    نامش هم به خودش برسد (<code dir="ltr">named()</code>)، چون هر درخواست بعدی با آن نام به همان می‌رسد.
  - فهرست یک GET از شاخه همان ادمین است (Hiddify صفحه‌بندی ندارد). آنلاین یعنی `last_online` در دو دقیقه گذشته. وضعیت از
    <code dir="ltr">/server_status/</code> است (سهم CPU در تعداد هسته‌هایی ضرب می‌شود که Hiddify بر آن تقسیم کرده؛ هسته `Unknown`). نام ۱ تا
    ۶۴ از <code dir="ltr">A-Za-z0-9_.@-</code> است. تست قراردادش همه درخواست‌ها را با مسیرها و فیلدهایی می‌سنجد که هم در اسکیمای 10.50 هستند و
    هم در 14.
- کانکتور **S-UI** (`Drivers/Sui`، 1.6.8+، پنل sing-box از alireza0): `SuiClient` و `SuiProvider`، با `SuiConfig` و `SuiName`. زیر مسیر پایه وب پنل
  یا <code dir="ltr">/apiv2/&lt;action&gt;</code> با توکن API در هدر `Token` است، یا همان کارها در <code dir="ltr">/api/&lt;action&gt;</code> روی
  Sessionی که نام کاربری و رمز ادمین باز می‌کند (<code dir="ltr">POST /api/login</code>، کوکی `s-ui`؛ اگر تمام شود یک بار دیگر وارد می‌شود).
  همه درخواست‌ها علامت XHR دارند و Origin و Referer ندارند، چون محافظ same-origin پنل همین را می‌خواهد. خواندن‌ها GET با query هستند و نوشتن‌ها
  POST یک فرم `save`. آنچه پنل دیگری که بر پایه S-UI ساخته شده جور دیگری انجام می‌دهد یک
  `SuiVariant` است: کانکتور F-UI همان را extend می‌کند (پایین‌تر).
  - هر پاسخ پاکت <code dir="ltr">{success, msg, obj}</code> با HTTP 200 است، حتی برای توکن ردشده («invalid token»). نامی که گرفته شده
    `SuiApiException` با 409 است، «record not found» در ذخیره، وقتی پنل با آن شناسه کلاینتی نشان ندهد، یعنی `NotFoundException`، 403 خالی یعنی تنظیم دامنه پنل، و 404 خالی یعنی مسیری بیرون از مسیر
    پایه. ردیف‌های پاسخ به هیچ پیام یا لاگی نمی‌رسند. <code dir="ltr">testConnection()</code> `appVersion` را در
    <code dir="ltr">status?r=sys</code> با 1.6.8 می‌سنجد (پیش از آن، ذخیره کلاینت روی چند اینباند شکست می‌خورد) و پنلی را که نسخه‌اش را نگوید
    قبول نمی‌کند.
  - اینباندها مال خود S-UI هستند، با شناسه و تگشان: آن‌هایی که `users` برایشان فهرست می‌شود (حتی خالی)، پس نه tun و direct و cloudflared، نه
    shadowtls پیش از نسخه 3 و نه Shadowsocks مدیریت‌شده. ساختن اول آن‌ها را می‌پرسد و اینباندی که بینشان نباشد پیش از فرستادن هر چیز
    <code dir="ltr">SuiApiException::missingInbound()</code> است؛ خود S-UI کلاینت را روی آن هم ذخیره می‌کرد، با اشتراک خالی.
  - **نام کلاینت در S-UI نام فروشگاه است به‌علاوه یک دنباله مخفی** (`SuiName`: یک `~` و ۱۲ حرف کوچک و رقم، حدود ۶۲ بیت؛ نام‌های فروشگاه `~`
    ندارند، پس دنباله اشتباه گرفته نمی‌شود). نام در S-UI همان شناسه اشتراک و کاربر sing-box هم هست، پس دنباله لینک را غیرقابل حدس می‌کند و
    دنباله تازه یعنی لینک تازه. همه پاسخ‌ها نام فروشگاه را، بدون دنباله، برمی‌گردانند.
  - درخواست‌ها شناسه عددی S-UI را می‌گیرند که در فهرست کلاینت‌ها پیدا می‌شود: اول نام با دنباله، بعد نام فروشگاه همان‌طور که هست (کلاینت قدیمی
    یا اضافه‌شده با لینک)، و از بین چند تا تازه‌ترین. تا وقتی کلاینت هست می‌ماند و در هر خواندن با نام سنجیده می‌شود.
  - خود S-UI اطلاعات ورود نمی‌سازد، پس برای کلاینت تازه هر ۱۵ دسته فرستاده می‌شود (`SuiConfig`، مثل صفحه خودش). ذخیره کل ردیف را می‌نویسد و
    ستونی که نیاید صفر می‌شود؛ پس هر تغییر ردیف کامل را می‌خواند و فقط با همان تغییر پس می‌فرستد، و هر دو شمارنده را فقط برای ریست ۰ می‌فرستد.
    S-UI ذخیره‌ای را هم که دیتابیسش ثبت نکرده انجام‌شده می‌گوید، پس بعد از هر نوشتن کلاینت دوباره خوانده و با فرستاده‌شده مقایسه می‌شود
    (<code dir="ltr">SuiApiException::notKept()</code>).
  - اکشن <code dir="ltr">apiv2/resetTraffic</code> هیچ‌وقت صدا زده نمی‌شود، چون مصرف همه کلاینت‌ها را صفر و همه را روشن می‌کند. ریست حجم همان
    ردیف است با `up` و `down` برابر ۰ (S-UI 1.6.3+).
  - مهلت `expiry` است (ثانیه یونیکس). زمان از اولین اتصال `delayStart` با `resetDays` است، به روز کامل و رو به بالا (مهلت‌هایش دقیق است، پس
    `wholeDays` را اعلام نمی‌کند)؛ کار دقیقه‌ای S-UI با اولین ترافیک آن را مهلت می‌کند و روزها را نگه می‌دارد، و در خواندن دوباره، زمانی که
    این‌طور شروع شده فقط با همان روزهای فرستاده‌شده قبول می‌شود. فهرست کلاینت‌ها این دو را ندارد، پس کلاینت بدون مهلت کامل خوانده می‌شود
    (هر درخواست ۱۰۰ ردیف). محدودیت IP ندارد.
  - تغییر لینک دنباله تازه و مقدارهای محرمانه تازه در همه دسته‌هاست (<code dir="ltr">SuiConfig::renewed()</code>: چیزی که ادمین کنارشان
    گذاشته، مثلا flow خالی‌شده، می‌ماند)، در یک ذخیره که دوباره خوانده می‌شود؛ بعد `closeSessions` برای نام قبلی، که اگر شکست بخورد فقط لاگ
    می‌شود، چون همان ذخیره نام قبلی را از اینباندها برداشته. کامنت `desc` است و `remark` و `group` مال ادمین می‌ماند.
  - لینک پیشوند سرور است، وگرنه `subURI` خود S-UI، وگرنه پروتکل (اگر سرور اشتراک گواهی دارد https)، دامنه اشتراک یا هاست پنل، پورت و مسیرش؛ و
    بعد نام کلاینت در S-UI. <code dir="ltr">servesSubscriptions()</code> همیشه true است. لینکی که مشتری می‌دهد کلاینت را از روی نام
    دنباله‌دارش بین تکه‌های لینک پیدا می‌کند (اگر پوشه اشتراک ۸ کاراکتر یا بیشتر باشد، باید همان پوشه هم باشد). نام بدون دنباله، یعنی کلاینت
    دستی‌ساخته، محرمانه نیست و چنین کلاینتی فقط با کانفیگ پیدا می‌شود. وگرنه اطلاعات ورود کانفیگ با ۲٬۰۰۰ کلاینت اول مقایسه می‌شود. کلاینت
    پیداشده فقط وقتی حساب است که نام فروشگاهی‌اش به خودش برسد، چون هر درخواست بعدی با آن نام به همان می‌رسد؛ وگرنه لینک چیزی پیدا نمی‌کند.
  - آنلاین بودن از `onlines` است. وضعیت CPU، حافظه، دیسک، آپتایم از بوت، و وضعیت و نسخه sing-box است. نام ۱ تا ۵۱ از
    <code dir="ltr">A-Za-z0-9._-</code> است (با دنباله‌اش، ۶۴ کاراکتر S-UI). تست قراردادش همه درخواست‌ها را با چیزی که کد S-UI 1.6.9 قبول می‌کند
    می‌سنجد.
- کانکتور **Guard** (`Drivers/Guard`، بازنویسی GuardCore با Go از ErfJab؛ فقط همین Guard تازه): کلاینتش (Management API زیر
  <code dir="ltr">/api</code>، با کلید API ادمین در `X-API-Key` یا نام کاربری و رمزش در <code dir="ltr">POST /api/admins/token</code>)
  و `GuardProvider`. ورود با رمز، کلید API ادمین را می‌دهد، یا اگر جوابش کلید نداشته باشد توکنی که به شکل Bearer می‌رود. `PanelSignIn` آن را تا
  وقتی کلاینت هست نگه می‌دارد و، برای سرور ذخیره‌شده، در همان انبار توکن‌های Marzban (`PanelTokens`، `panel.tokens`؛ نوع پنل Guard هم بین
  چیزهایی است که برایشان صادر شده): کلید یک روز، و JWT تا کمی پیش از پایانش. چیزی که پنل ردش کند دور انداخته و یک بار دیگر ورود انجام می‌شود.
  - مسیرهای GuardCore قدیمی (<code dir="ltr">/api/subscriptions/{username}</code>، `service_ids`) مال این API نیست، و Guard برای مسیری که
    ندارد صفحه داشبوردش را با 200 می‌دهد؛ پس پاسخی که JSON نباشد داده نیست. ادمین‌ها `owner` یا `seller` هستند و هر دو کار می‌کنند: seller فقط
    subscriptionهای خودش و سرویس‌هایی را که به او داده شده می‌بیند.
  - اینباندها **سرویس‌های** آن‌اند (<code dir="ltr">GET /api/services</code>، با شناسه به عنوان کلید)، چند تا برای هر کلاینت (`services` در
    subscription).
  - کلاینت یک subscription با `username` است که از <code dir="ltr">GET /api/subscriptions?usernames=…</code> خوانده و با نام دقیق سنجیده
    می‌شود. اگر دو ردیف با آن نام باشد، یا فیلتر بیش از یک صفحه را بدون آن برگرداند، همان درخواست با `GuardApiException` شکست می‌خورد، بدون
    اینکه سرور قطع حساب شود. فهرست از قدیمی‌ترین (<code dir="ltr">sort_by=created_at</code>) تا تعداد کلی که گفته خوانده می‌شود و صفحه بدون
    ردیف تمامش می‌کند.
  - با <code dir="ltr">POST /api/subscriptions</code> ساخته می‌شود. اگر Guard با متنش یا روی فیلد نام کاربری بگوید گرفته شده، همان 409 است و
    فروشگاه نام بعدی را امتحان می‌کند. تغییرش یک <code dir="ltr">PUT /api/subscriptions</code> با `usernames` و فقط فیلدهای عوض‌شده است. هر دو
    با حجم و زمانی که فرستاده شده سنجیده می‌شوند: subscription تازه‌ای که پنل با مقدار دیگری ساخته (سقف یک seller) دوباره حذف می‌شود و فروش با
    راهنمایی درباره آن سقف ناموفق می‌شود. ریست و revoke کارهای گروهی خود Guard‌اند و حذف <code dir="ltr">DELETE /api/subscriptions</code>.
  - زمان از اولین اتصال on hold آن است (`limit_expire` منفی، ثانیه‌هایی از اولین استفاده). تغییر لینک `revoke` است: access key تازه، پس لینک
    تازه. محدودیت IP ندارد و وضعیت سرور هم ندارد (Guard مسیری برای آن ندارد). مصرف `total_usage` منهای `reset_usage` است (آپلود و دانلود را جدا
    نمی‌کند). آنلاین یعنی `last_online_at` در دو دقیقه گذشته.
  - نام ۳ تا ۳۰ از <code dir="ltr">a-z0-9_</code> است، فقط با حروف کوچک (<code dir="ltr">ClientNameRule::$lowercase</code>: نام‌های فروشگاه پیش
    از جور شدن کوچک می‌شوند و نام تایپ‌شده را <code dir="ltr">ClientNaming::asTyped()</code> پیش از سنجش). لینکی که مشتری می‌دهد با access key
    لینک یا server key کانفیگ بین همه subscriptionها پیدا می‌شود؛ جور شدن access key بر server key مقدم است، و اگر دو تا با یک قوت جور شوند
    هیچ‌کدام پیدا نمی‌شود.
- کانکتور **Zagros** (`Drivers/Zagros`، 1.1.6+، انشعاب مستقل (hard fork) ZagrosGM از Marzban که کنار Xray هسته‌های دیگری هم اجرا می‌کند
  — sing-box، WireGuard، OpenVPN، SoftEther، SSH و … —، هر کاربر روی هر کدام از آن‌ها با یک حجم، یک مدت و یک لینک): `ZagrosClient`
  (مسیرهایی که از Marzban نگه داشته زیر <code dir="ltr">/api</code> و مسیرهای خودش زیر <code dir="ltr">/api/zagros</code>؛ نام کاربری و رمز
  ادمین، تنها راه ورود، چون API آن کلید ندارد؛ پس فرمش <code dir="ltr">PanelCredentials::loginAlone()</code> است و با `Support\PanelSignIn`
  در <code dir="ltr">POST /api/admin/token</code> توکن Bearer می‌گیرد، که میان درخواست‌ها در `PanelTokens` زیر نوع خودش نگه داشته می‌شود،
  پس هرگز توکنی نیست که کانکتور Marzban برای همان سرور نگه داشته) و `ZagrosProvider`، بر پایه آنچه `Support\MarzbanFamily` برای این
  خانواده دارد.
  - اینباندها مال همه هسته‌ها هستند، همان‌طور که فهرست انتخاب دسترسی پنل برای ادمینی که با آن وارد شده نشانشان می‌دهد
    (<code dir="ltr">GET /api/zagros/access-catalog</code>: با دسترسی «users» او، محدود به اینباندهایی که دسترسی‌هایش اجازه دادنشان را
    می‌دهند)، هر کدام با کلید <code dir="ltr">&lt;core&gt;:&lt;tag&gt;</code>؛ شناسه هسته دونقطه ندارد، تگ ممکن است داشته باشد. ردیف‌های
    Xray همان‌هایی از تنظیمات در حال اجرا هستند (<code dir="ltr">GET /api/inbounds</code>، که پورت، transport و security را می‌گوید) که
    کاتالوگ هم فهرستشان می‌کند: اینباندی که studio ساخته و تنظیمات هنوز اجرایش نمی‌کند، یا پروتکلی دارد که هیچ
    کاربری نمی‌تواند داشته باشد، کاربری نمی‌گیرد و کنار گذاشته می‌شود. اینباند هسته دیگر همان است که کاتالوگ درباره‌اش می‌گوید، با نام هسته‌اش.
  - کاربر با یک proxy از هر پروتکل اینباندهای Xray و تگ‌هایشان به تفکیک پروتکل ساخته می‌شود، مثل Marzban، و با `core_access`: تگ‌هایش روی
    هسته‌های دیگر، هسته به هسته. **هر سه نگاشت به شکل object فرستاده می‌شوند، خالی هم که باشند**: اگر `core_access` نیاید، Zagros
    پیش‌فرض خودش را اضافه می‌کند (همه اینباندهای همه هسته‌های دیگر، *API defaults* آن)، و فهرستی که جای نگاشت بیاید رد می‌شود. اینباندی که
    کاتالوگ دیگر ندارد پیش از فرستادن هر چیز `ZagrosApiException` است (<code dir="ltr">missingInbound()</code>، با همان جمله‌ای که خود پنل
    برایش دارد): خود Zagros تگی را که هسته‌اش دیگر ندارد کنار می‌گذارد و کاربر را بدون آن می‌سازد، بی‌آنکه چیزی بگوید. تگ یا
    هسته‌ای که فقط با رقم نوشته شده، وقتی کلید آرایه باشد عدد است، و به رشته برگردانده می‌شود.
  - **زمان هیچ کاربری on hold گذاشته نمی‌شود** (<code dir="ltr">term()</code>). پنل Zagros هم `on_hold` پنل Marzban را دارد، ولی به کاربری که
    on hold است چیزی برای وصل شدن داده نمی‌شود: پنل همه حساب‌های هر کاربری را که `active` نیست خاموش علامت می‌زند — حساب Xray او را
    هم —، و اشتراکش چنین حساب‌هایی را در آنچه به برنامه می‌دهد نمی‌آورد؛ حساب‌های هسته‌های دیگر روی خود آن هسته‌ها هم خاموش
    می‌شوند. پس زمان از اولین اتصال به شکل مهلتی با همان فاصله از همین لحظه نوشته می‌شود — موقع ساختن، موقع ویرایش، و موقع
    دوباره روشن شدن (<code dir="ltr">switchedOn()</code>) —، و فروشگاه همان را نگه می‌دارد، مثل Remnawave
    (<code dir="ltr">ProvisioningService::tookTerm()</code>): فروشگاه زمان را همان‌طور که پنلش جواب می‌دهد می‌پذیرد، پس کانکتور
    قابلیتی برای این اعلام نمی‌کند.
    کاربری که صاحب پنل منتظر گذاشته، منتظر خوانده می‌شود (<code dir="ltr">MarzbanFamily::waitingTerm()</code>) و نوشتن بعدی
    زمانش را شروع می‌کند، و مدتی که داشت با <code dir="ltr">-1</code> پوشانده می‌شود (<code dir="ltr">noDuration()</code>: API
    نمی‌تواند آن را پاک کند). در حالت‌های دیگر، دوباره روشن کردن فقط `status` را می‌فرستد، و `data_limit` یا `expire` خود کاربر
    را فقط وقتی که حجم تمام شده یا مهلت رسیده باشد، تا پنل همان لحظه بسنجدش: `crud.update_user` هر کدام را که بگیرد، حتی اگر
    عوض نشده باشد، با محدودیت‌های ادمین می‌سنجد — `clamp_user_expiry` مهلت را کوتاه می‌کند، و `max_user_duration_days` و سقف
    مجموع حجم رد می‌کنند. بقیه زمان مثل Marzban است: `expire` (۰ یعنی هیچ)، کاربری که active ساخته می‌شود — پنل
    هیچ کاربری را خاموش نمی‌سازد: کاربری که باید خاموش باشد ساخته و بعد disabled می‌شود، و اگر این رد شود دوباره حذف می‌شود —،
    هر ویرایش و هر روشن و خاموش کردنی که اول کاربر را می‌خواند و `next_plan` او را پس می‌فرستد، <code dir="ltr">data_limit_reset_strategy: no_reset</code>، و
    <code dir="ltr">auto_delete_in_days: -1</code>.
  - **پایانی که یک نوشتن فرستاده همان پایانی است که جواب باید داشته باشد** (<code dir="ltr">keeps()</code>): ادمینی که حساب خودش
    تاریخ پایان دارد ممکن است پایان کاربرهایش بی‌صدا تا همان روز کوتاه شود (`clamp_user_expiry`). کاربر تازه‌ای که با پایان
    دیگری جواب داده شود دوباره حذف می‌شود، و خطایش خطای پیش از نوشتن است — چیزی از کاربر باقی نمانده
    (<code dir="ltr">cutShort()</code>، <code dir="ltr">ZagrosApiException::notKept(deleted: true)</code>) —، یا اگر پنل حذفش
    نکند خطای بعد از نوشتن؛ ویرایشی که چنین جوابی بگیرد خطای بعد از نوشتن است. چیز دیگری از کاربر کوتاه نمی‌شود: محدودیت‌های دیگر ادمین 403 می‌دهند.
  - **نوشتنی که کاربر را دوباره فعال می‌کند `core_access` او را پس می‌فرستد** (<code dir="ltr">grants()</code>)، همان‌طور که
    خوانده شده: ویرایش کاربری که `active` نبود، دوباره روشن کردن، و — در یک `PUT` جدا، درست بعد از آن، که دو بار امتحان
    می‌شود چون بعدا چیزی آن را نمی‌فرستد — ریست خود پنل برای کاربر `limited`. اگر آنجا نیاید، Zagros هر حساب روی هسته‌های دیگر را خودش روشن
    می‌کند و حساب را بدون تنظیماتش به هسته می‌دهد:
    sing-box بعد از آن نمی‌تواند کاربرهایش را بسازد — در همان نوشتنی که کاربر را فعال کرد، و در هر تغییر بعدی هر کاربری، تا
    وقتی آن حساب دوباره کامل نوشته شود —، و WireGuard کلیدهای peer تازه‌ای می‌سازد که مشتری ندارد. وقتی فرستاده شود، این نگاشت همه چیزی است که کاربر روی هسته‌های دیگر به آن
    می‌رسد — هسته‌ای که در آن نیاید حساب‌هایش را از دست می‌دهد —، و داشبورد خود پنل هم موقع ذخیره کاربر همین را می‌فرستد؛ پس
    برای کاربری که پنل نتوانسته دسترسی‌هایش را بخواند (`core_access_error`) هرگز خالی فرستاده نمی‌شود، و با هیچ نوشتن دیگری هم
    فرستاده نمی‌شود. proxyها و اینباندهای کاربر هرگز با یک تغییر فرستاده نمی‌شوند: وقتی نیایند، Zagros نگهشان می‌دارد.
  - **هسته‌ای که خاموش است آخر می‌آید، و نوشتن یک بار دیگر بدون این نگاشت فرستاده می‌شود.** `disable_core` حساب‌ها را نگه
    می‌دارد، پس `core_access` هنوز نام آن هسته را دارد، و پس فرستادنش 502 می‌گیرد
    (<code dir="ltr">core 'x' is not available</code>)، بعد از آنکه `modify_user` کاربر را active ثبت کرده و پیش از آنکه به Xray
    بگوید. <code dir="ltr">apply_grants()</code> در Zagros هسته‌ها را به ترتیبی که فرستاده شده می‌گیرد و هر حساب را پیش از رفتن
    به هسته بعدی ثبت می‌کند؛ پس <code dir="ltr">grants()</code> پیش از چنین نوشتنی کاتالوگ را می‌خواند و هسته‌هایی را که در آن
    نیستند آخر می‌گذارد. بعد <code dir="ltr">write()</code> همان نوشتن را یک بار دیگر بدون نگاشت می‌فرستد، که به Xray می‌گوید و
    فقط حساب‌هایی را روشن می‌کند که هنوز روشن نشده‌اند. به این ترتیب حساب‌های هسته‌های روشن کامل نوشته می‌شوند و فقط حساب هسته
    خاموش بدون تنظیماتش از سر گرفته می‌شود. آن هسته هرگز از نگاشت برداشته نمی‌شود، وگرنه پنل حساب آنجا را حذف می‌کرد. هسته روشنی
    که اینباند ندارد هم در کاتالوگ نیست، ولی چیزی را رد نمی‌کند: نوشتن دومی در کار نیست.
  - وقتی هسته‌ای در کاتالوگ نباشد و جواب گم شود — جوابی نیاید، خوانده نشود، یا 5xxی باشد که نام هسته‌ای را نمی‌گوید —، اول همان
    نگاشت یک بار دیگر فرستاده می‌شود: شاید نوشتن اصلا نرسیده باشد، و بدون نگاشت حساب‌های هسته‌های روشن هم بدون تنظیماتشان از سر
    گرفته می‌شدند. بعد از آن هر جوابی بیاید، جز پذیرفته شدن تغییر، نوشتن بدون نگاشت دنبالش می‌آید: حداکثر سه نوشتن. 4xx، یا
    اتصالی که برقرار نشده، چیزی ننوشته و همان‌طور که هست خطاست. کاتالوگ ادمینی که به بعضی اینباندها محدود است (`restricted`)
    هسته‌های روشن را هم جا می‌اندازد، پس از آن انتظاری نمی‌رود: نگاشت همان‌طور که خوانده شده می‌رود، و جواب گم‌شده مثل هر نوشتن
    دیگری است. نوشتنی هم که روی هسته‌ای که در کاتالوگ هست بایستد، یا با 503 محدودکننده سرعت (که در همان نقطه پیش می‌آید، چه
    `core_access` فرستاده شده باشد چه نه)، دو بار فرستاده می‌شود (<code dir="ltr">ZagrosApiException::failedCore()</code>). خطای
    نوشتن بدون نگاشت، خطای بعد از نوشتن است و با کاری که باید کرد در لاگ می‌آید، چون فروشگاه کاربر را که دوباره بخواند تغییرکرده
    می‌بیند. بعد از ریست، که خودش به Xray گفته، نوشتن بدون نگاشت در کار نیست: رد شدن به خاطر هسته‌ای که در کاتالوگ نیست کار را
    تمام می‌کند و هر خطای دیگری یک بار دیگر امتحان می‌شود.
  - <code dir="ltr">ClientSpec::$ipLimit</code> (قابلیت `ipLimit`) را محدودیتی نگه می‌دارد که برای سرور انتخاب شده —
    `DeviceLimit`، که در `meta.limit_devices_by` می‌ماند («محدودیت تعداد کاربر»: `ip`، که پیش‌فرض است و سروری هم که این مقدار
    را ندارد همان است، `hwid` یا `both`) —: `ip_limit` کاربر (آدرس‌های مبدا هم‌زمان، روی همه هسته‌ها و نودها با هم)،
    `device_limit` او (دستگاه‌هایی که برای خواندن اشتراک ثبت شده‌اند: فقط در مسیر اشتراک پرسیده می‌شود، پس کانفیگ‌های خود
    کاربر به آن محدود نیستند)، یا هر دو. هر ساختن و هر ویرایشی هر دو را می‌نویسد، و آن که انتخاب نشده ۰ است
    (<code dir="ltr">DeviceLimit::fields()</code>؛ Zagros محدودیتی را که نیاید نگه می‌دارد، و ۰ را null جواب می‌دهد)؛ روشن و
    خاموش کردن و ریست هیچ‌کدام را نمی‌نویسند. <code dir="ltr">ClientInfo::$ipLimit</code> همان محدودیت انتخاب‌شده است که از پنل
    خوانده می‌شود؛ اگر فقط آن یکی پر باشد، همان، و اگر زیر `both` دو تا با هم فرق داشته باشند، کوچک‌ترشان
    (<code dir="ltr">DeviceLimit::of()</code>). محدودیتی که هست هیچ‌وقت پنهان نمی‌شود، وگرنه افزودن سرویس با لینک، انتقال، یا
    همگام‌سازی بعد از عوض شدن انتخاب مالک، آن را از دست می‌داد. فقط برای جوابی که هیچ‌کدام را نام نبرد null است، یعنی پنل
    نمی‌گوید. نسخه‌ای که پنل می‌گوید پیش از رفتن در یک راهنما پوشانده (`PanelSecrets`) و به ۴۰ کاراکتر کوتاه می‌شود.
    مصرف `used_traffic` است، یک جمع روی همه
    هسته‌ها، به شکل دانلود. آنلاین یعنی `online_at` در ۹۰ ثانیه گذشته (همان بازه داشبوردش، که هر هسته‌ای تازه‌اش می‌کند).
    تغییر لینک `revoke_sub` است، که از 1.1.6 اطلاعات ورود Xray و هر هسته دیگری را که بتواند هم تازه می‌کند (پیش از آن فقط
    لینک را؛ حداقل نسخه برای همین است) — هسته‌ای که همان موقع در تازه کردن موفق نشود حسابش را نگه می‌دارد، و این فقط در لاگ پنل گفته می‌شود. حذف
    یک `DELETE` است (Zagros ایراد کاربر بی‌صاحب را ندارد که لازم باشد دورش زد). ریست کار خود پنل است؛ کاربر پیش از آن خوانده
    می‌شود و جوابش با کاربر سنجیده می‌شود (`next_plan` کاربر را کنار می‌گذارد، همان‌طور که پنل می‌خواهد).
  - خطاهایش: فقط «User not found» آن `NotFoundException` است. 404 با «Not Found» یا «subscription not found» یعنی آدرس اشتباه (پنل Marzban،
    یا Zagros خیلی قدیمی)، چون مسیر اشتراکش هر GET با دو پوشه یا بیشتر را که هیچ مسیر دیگری نگیرد می‌گیرد، از جمله مسیری از یک نسخه بعدی.
    5xx با JSON در جواب یک نوشتن <code dir="ltr">mayHaveBeenDone()</code> است: هسته‌ای که حسابی را نپذیرد 502 می‌دهد، بعد از آنکه پنل ردیف
    خودش را نوشته، و پنل فقط وقتی بتواند آن را پس می‌گیرد. **403 آن با «You're not allowed» دو معنا دارد**: کاربر ادمینی دیگر، و بخشی که
    دسترسی‌های ادمین راهش را به آن بسته. فقط در جواب خواندن یک کاربر با نامش حتما اولی است، پس فقط آنجا
    <code dir="ltr">hidesAnothersClient()</code> برابر true است، یعنی نام گرفته شده. برای کاربر تازه، 403 محدودیتی است که روی ادمین گذاشته
    شده (<code dir="ltr">refused()</code> به سقف تعداد کاربر، سقف مجموع حجم، بلندترین مدت یا قالب‌هایش راهنمایی می‌کند) یا یک دسترسی، و
    هرگز نامی نیست که باید از آن رد شد؛ نام گرفته‌شده 409 است، هر کس که داشته باشدش.
  - <code dir="ltr">testConnection()</code> سه چیز را می‌سنجد: چیزی که فقط Zagros جوابش را می‌دهد (کاتالوگ؛ پنل Marzban ادمین را وارد می‌کند
    و همه مسیرهایی را که Zagros نگه داشته جواب می‌دهد)، حداقل نسخه (`version` در <code dir="ltr">/api/system</code>،
    <code dir="ltr">tooOld()</code>، <code dir="ltr">unavailable()</code>؛ نسخه‌ای که با کلمه نوشته شده و کانکتور نمی‌تواند بخواندش
    معلوم نیست به اندازه کافی تازه باشد)، و ادمینی که می‌تواند بفروشد (<code dir="ltr">GET /api/admin</code>): اجازه ویرایش کاربرها
    را دارد (`permissions`) و به قالب‌ها محدود نیست (`allowed_template_ids`، که فروشگاه هرگز نامی از آن‌ها نمی‌برد) — وگرنه همین
    حالا <code dir="ltr">AuthenticationException::insufficientScope()</code> می‌گیرد، نه موقع فروش.
  - لینک `subscription_url` است، به شکلی که تنظیمات «Subscriptions» پنل می‌سازد، و اگر فقط مسیر باشد روی آدرس پنل کامل می‌شود. **لینکی که
    مشتری می‌دهد با توکن اشتراک هیچ کلاینتی پیدا نمی‌کند**: توکن نام یک کاربر را دارد، ولی فقط راز پنل توکنی را که خودش امضا کرده از توکنی که
    دستی نوشته شده جدا می‌کند، و Zagros مسیر <code dir="ltr">…/{token}/info</code>ی ندارد که ادمین بتواند از آن بپرسد؛ فقط خود
    اشتراک را دارد، که خواندنش به اسم برنامه
    مشتری ثبت می‌شود و یک دستگاه ثبت می‌کند. پس چیزی از آن پرسیده نمی‌شود، و لینک تازه‌ای که جوابش گم شده نامطمئن است
    (<code dir="ltr">ProvisioningService::foundRotated()</code>). اطلاعات ورود کانفیگ با proxyهای Xray کاربرها مقایسه می‌شود.
    <code dir="ltr">configsOf()</code> همان `links` کاربر است، فقط کانفیگ‌های Xray او: آنچه هسته‌های دیگر می‌دهند فقط در اشتراک است.
  - وضعیت از <code dir="ltr">/api/system</code> و <code dir="ltr">/api/core</code> می‌آید، بدون دیسک و آپتایم، با Xray داخلی به عنوان
    هسته‌اش. پنل ادمین sudo هر صفحه ۲۵۰ کاربر فهرست می‌شود (Zagros دسترسی‌های هر کدام را جدا می‌خواند)، حداکثر ۲۰۰ صفحه؛ پنل ادمین‌های دیگر
    هرگز فهرست نمی‌شود. نام کاربری ۳ تا ۳۲ از <code dir="ltr">A-Za-z0-9_</code> است. تست قراردادش همه درخواست‌ها، و همه جواب‌هایی را که
    تست‌ها در صف می‌گذارند، با `tests/Fixtures/zagros-openapi.json` می‌سنجد، که از روی کد 1.1.6 نوشته شده.
- کانکتور **F-UI** (`Drivers/Fui`، 1.6.10.5+، پنل S-UI با patchهای rahaanet2025): همان کانکتور S-UI است که به آن گفته شده F-UI
  چه چیزی را جور دیگری انجام می‌دهد. F-UI یک نسخه منتشرشده S-UI است (فایل `UPSTREAM` آن می‌گوید کدام commit) با patchهایی که
  مسیرهای API، توکن، Session، پاکت و قاعده‌های یک ذخیره را همان‌طور که هستند می‌گذارند؛ پس `FuiDriver` همان `SuiProvider` را روی
  `SuiClient` با یک `FuiVariant` می‌سازد. خود `SuiVariant`، بدون تغییر، یعنی S-UI. هر variant این‌ها را می‌گوید: نام پنل (در
  پیام‌ها، راهنماها و لاگ)، حداقل نسخه‌اش، اینکه چطور از پنل‌های هم‌خانواده‌اش تشخیص داده می‌شود، اطلاعات ورود کلاینت تازه، اینکه
  کدام اینباندها کلاینت می‌گیرند، و اینکه لینک چطور داده می‌شود. فرم همان <code dir="ltr">SuiDriver::form()</code> است و
  قابلیت‌ها همان قابلیت‌های S-UI.
  - <code dir="ltr">testConnection()</code> اول `settings` را می‌خواند: فقط کد F-UI در جواب آن `fuiIranDomains` را می‌آورد (پنل هر
    کلیدی را که کد خودش نمی‌شناسد نمی‌گوید، پس دیتابیسی که از F-UI به S-UI برگردانده شده قبول نمی‌شود). بعد `appVersion` را با
    1.6.10.5 (چهار بخشی) می‌سنجد: 1.6.10.4 به Hiddify لینک‌های ساده می‌دهد، بدون TrustTunnel، و buildهای اولش ممکن است این
    تنظیم را نداشته باشند. راهنماهایش می‌گویند آخرین نسخه را نصب کنید، نه فقط یک شماره، چون F-UI نسخه‌هایش را با همان شماره
    دوباره build می‌کند. کانکتور S-UI چنین چیزی نمی‌پرسد و F-UI را هم قبول می‌کند؛ کارتش می‌گوید آن را با نوع «F-UI» اضافه کنید.
  - برای کلاینت ۱۸ دسته فرستاده می‌شود: ۱۵ دسته S-UI و، همان‌طور که صفحه F-UI می‌سازدشان، `mieru` و `trusttunnel` (`username` و
    رمزی ۱۶ کاراکتری) و `mtproto` (`name` و یک `secret` از ۳۲ رقم hex). کلاینتی که دسته چنین اینباندی را نداشته باشد بی‌صدا از
    آن بیرون می‌ماند، تا وقتی پنل دفعه بعد راه بیفتد و آن را اضافه کند. تغییر لینک همه این‌ها را تازه می‌کند (secret در mtproto
    پراکسی را باز می‌کند، نام کلاینت هر چه باشد) و دسته‌هایی را که کلاینت ندارد اضافه می‌کند؛ هر تغییر دیگری هم که ردیف را
    می‌فرستد دسته‌های نداشته را اضافه می‌کند، ولی فقط دسته‌های خود F-UI را، و به آن‌هایی که کلاینت دارد دست نمی‌زند
    (<code dir="ltr">SuiVariant::completed()</code>). دسته‌ای که null باشد نداشته حساب می‌شود، چون F-UI موقع راه افتادن همین که
    کلیدش باشد آن را دسته می‌داند و اینباندهایش از آن رد می‌شوند. کانکتور S-UI اطلاعات ورود را همان‌طور که خوانده پس می‌فرستد.
    تنها ستون تازه ردیف، `iranRule` (مسیریابی ایران برای خود آن کلاینت)، مثل
    همه ستون‌ها با کل ردیف پس فرستاده می‌شود.
  - پنل F-UI برای sudoku، cottendns و soar هم `users` فهرست می‌کند، ولی فقط برای اینکه لینکشان در اشتراک کلاینت بیاید
    (<code dir="ltr">isAttachable()</code>، نه <code dir="ltr">hasUser()</code>): تنها کلیدشان مال همه است، مصرفشان به حساب کسی
    نوشته نمی‌شود و هیچ چیز کلاینتی را از آن‌ها قطع نمی‌کند. پس <code dir="ltr">takesClients()</code> کنارشان می‌گذارد، و فروش روی
    یکی از آن‌ها پیش از فرستادن هر چیز <code dir="ltr">missingInbound()</code> است. کلاینتی که ادمین دستی آنجا گذاشته می‌ماند و
    لینک‌های آن هم بین کانفیگ‌هایش هست.
  - هسته F-UI کاربرهای هیچ اینباند mieru، trusttunnel یا mtproto را درجا عوض نمی‌کند (<code dir="ltr">UpdateInboundUsers()</code>
    نوع‌های S-UI را می‌شناسد، جز mixed، socks، http، naive و shadowtls): هر ذخیره‌ای که کاربرهای چنین اینباندی را عوض کند آن را
    دوباره راه می‌اندازد و وقتی بالا آمد جواب می‌دهد؛ برای trusttunnel بعد از خاموش شدنی که حداکثر ۵ ثانیه طول می‌کشد.
  - کانفیگ‌ها لینک‌های خود ردیف‌اند (<code dir="ltr">mierus://</code>، <code dir="ltr">tt://</code>،
    <code dir="ltr">masterdns://</code> و <code dir="ltr">soar://</code> کنار لینک‌های S-UI). لینک
    <code dir="ltr">https://t.me/proxy?…</code> پراکسی تلگرام به شکل <code dir="ltr">tg://proxy?…</code> داده می‌شود، همان‌طور که
    صفحه F-UI بازش می‌کند، چون <code dir="ltr">ConfigLinks::clean()</code> هیچ آدرس وبی را کانفیگ حساب نمی‌کند. لینک اشتراک همان
    لینک S-UI است: برنامه‌ها اشتراک را می‌گیرند و مرورگر صفحه کلاینت را؛ شکل‌های <code dir="ltr">?iran=</code> و
    <code dir="ltr">?format=</code> آن هم در افزودن سرویس با لینک مثل خود لینک قبول می‌شوند. `ClientLink` هیچ‌کدام از schemeهای
    خود F-UI را نمی‌خواند، پس با چنین کانفیگی هیچ سرویسی اضافه نمی‌شود.
  - هر دو کانکتور عددی را که هیچ‌کس تعیین نکرده پیش از حساب کردن با آن محدود می‌کنند: زمانی که منتظر اولین اتصال است حداکثر
    ۲٬۹۳۲٬۸۹۶ روز (حدود ۸٬۰۰۰ سال) خوانده می‌شود، و شمارنده حداکثر نصف آنچه در یک عدد صحیح جا می‌شود؛ تا یک ردیف خراب، فهرست یا
    افزودن سرویس با لینک را از کار نیندازد.
- کانکتور **W-UI** (`Drivers/Wui`، کلید `w-ui`، 3.3.0+، پنل AbolfazlTafakori که با Go برای WireGuard، AmneziaWG، OpenVPN و
  تونل‌های دیگر نوشته شده): `WuiClient` (API آن زیر مسیر مخفی پنل و <code dir="ltr">/api</code>؛ توکن API به شکل Bearer،
  <code dir="ltr">wui_…</code> مالک یا <code dir="ltr">wuo_…</code> یک اپراتور، تنها راه ورود است، چون Session کنار توکنش کوکی هم
  می‌خواهد؛ پس <code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint` است) و `WuiProvider`. از روی کد v3.4.3 نوشته شده.
  - **نام یکتا نیست و هیچ مسیری نام نمی‌گیرد.** <code dir="ltr">byName()</code> جستجو می‌کند
    (<code dir="ltr">GET /api/clients?search=</code>، بخشی از یک نام یا یادداشت، بدون فرق حروف بزرگ و کوچک) و هر ردیف را با نام
    خواسته‌شده می‌سنجد. <code dir="ltr">named()</code>، که همه خواندن‌ها و تغییرها از آن می‌گذرند، برای هیچ ردیف null و برای دو
    ردیف <code dir="ltr">WuiApiException::twoByName()</code> جواب می‌دهد و هیچ‌وقت حدس نمی‌زند. شناسه را تا وقتی کلاینت هست به
    خاطر می‌سپارد: درخواست بعدی یک تغییر <code dir="ltr">GET /api/clients/{id}</code> است، و اگر آنجا 404 یا نام دیگری باشد نام از
    نو جستجو می‌شود. <code dir="ltr">createClient()</code> اول نگاه می‌کند و اگر یکی یا چند تا با آن نام باشد خودش 409 را پرتاب
    می‌کند (<code dir="ltr">taken()</code>)، چون پنل یکی دیگر هم می‌ساخت؛ بعد از ساختن هم یک بار دیگر نگاه می‌کند
    (<code dir="ltr">alone()</code>): از دو تایی که هم‌زمان ساخته شده‌اند، آن که شناسه کوچک‌تری دارد نام را نگه می‌دارد و دیگری با
    شناسه‌اش حذف می‌شود. <code dir="ltr">listClients()</code> نام‌های مشترک را نمی‌آورد، پس همگام‌سازی هر کدام را جدا می‌پرسد و
    جوابش را می‌گیرد. قاعده نام فقط حروف لاتین است، چون جستجو روی SQLite بزرگ و کوچک هیچ خط دیگری را یکی نمی‌گیرد. فهرست را
    `UserPages` صفحه به صفحه می‌خواند، هر صفحه ۲۰۰ تا (عدد بیشتر ۲۵ خوانده می‌شود)، و `username` هر ردیفش شناسه همان ردیف
    گذاشته می‌شود.
  - اینباندها همان تونل‌ها هستند (<code dir="ltr">GET /api/interfaces</code>)، با شناسه به عنوان کلید. برای توکن اپراتور با
    <code dir="ltr">GET /api/operator/servers</code> محدود می‌شوند، چون ادمینی که همه مشتری‌ها را می‌بیند همه تونل‌ها را در فهرست
    دارد. تونل `xray` (اینباند یک نود 3x-ui یا Pasarguard) که `customers` آن false باشد یا `gone` باشد کنار گذاشته می‌شود.
  - **زمان** (<code dir="ltr">term()</code>): زمان از اولین اتصال `startOnFirstUse` با `durationDays` است، به روز کامل، پس
    `wholeDayTerms`: تا وقتی منتظر است به مشتری سرویس داده می‌شود (`status` برابر active) و
    `internal/reconciler/activation.go` ساعت را با اولین handshake راه می‌اندازد. مهلت `expiresAt` است.
    مشتری‌ای که `activatedAt` دارد دیگر هیچ‌وقت منتظر نمی‌شود: پنل این دو فیلد را بی هیچ حرفی دور
    می‌ریزد، پس برایش مهلتی با همان تعداد روز از همین لحظه فرستاده می‌شود. مهلت گذشته برای مشتری تازه رد می‌شود، پس دو دقیقه
    جلوتر از الان گذاشته می‌شود.
  - فیلد `deviceLimit` همان <code dir="ltr">ClientSpec::$ipLimit</code> است: هر وقت فرستاده شود پنل فایل‌ها را به اندازه آن می‌سازد یا
    حذف می‌کند، پس ویرایش فقط وقتی عوض شده باشد می‌فرستدش. `status` فقط وقتی `disabled` است یعنی یک آدم خاموشش کرده؛ `expired` و
    `exhausted` روشن حساب می‌شوند. ویرایش، اگر محدودیت‌های تازه بگذارند مشتری کار کند، `active` می‌فرستد (خود پنل مشتری
    `exhausted` را که حجمش نامحدود شده راه نمی‌اندازد)، و اگر نگذارند چیزی نمی‌فرستد. جواب‌ها با حجم، زمان و محدودیتی که فرستاده
    شده سنجیده می‌شوند (<code dir="ltr">keeps()</code>): اگر جور نباشد، مشتری تازه پس گرفته می‌شود و ویرایش خطای بعد از نوشتن است؛
    تنها علتی که دیده شده، اولین اتصال مشتری بین خواندن و نوشتن است.
  - **تغییر لینک** <code dir="ltr">POST …/rotate-keys {subToken: true}</code> است، در یک transaction، که کلیدهای WireGuard و رمز
    فایل‌هایی را که نام کاربری دارند تازه می‌کند؛ و بعد، در قدم دوم، نوبت چیزهایی است که بعد از قدم اول هنوز کار می‌کنند
    (<code dir="ltr">madeAnew()</code>). فایلی که نه `publicKey` دارد و نه `username` (Xray، sing-box، MASQUE) راز خودش را نگه
    می‌دارد؛ و فایل روی تونل `ikev2` گواهی دستگاه را، که بدون رمز وارد می‌شود و فقط برای نام کاربری دیگری از نو ساخته می‌شود
    (`internal/service/ikev2.go`). فایل نمی‌گوید پروتکلش چیست، پس اگر یکی از فایل‌ها WireGuard نباشد،
    <code dir="ltr">GET /api/interfaces</code> پیش از اولین نوشتن خوانده می‌شود. فایل تازه روی همه تونل‌های مشتری می‌رود، پس اگر
    روی یکی نتواند برود، همان‌جا رد می‌شود، پیش از آنکه پنل بعد از لینک تازه ردش کند
    (<code dir="ltr">tunnelTakenBack()</code>، <code dir="ltr">inboundClosed()</code>): تونلی که به این توکن داده نشده — برای
    ادمینی که همه تونل‌ها در فهرستش هست، از روی <code dir="ltr">GET /api/operator/servers</code> —، و اینباند نودی که `gone` است یا
    `customers` ندارد. به اپراتور محدود این دو گفته نمی‌شود (فهرست `xui` را نمی‌آورد)، و آنجا خطا همچنان
    <code dir="ltr">inPart()</code> است. برای هر دو نوع فایل، <code dir="ltr">replaceFiles()</code> برای هر کاربر یک دستگاه اضافه
    می‌کند (<code dir="ltr">POST …/devices</code>) و فایل‌های قدیمی را حذف می‌کند، برای حداکثر `deviceLimit` کاربر (کاربری بیشتر از آن، مانده تلاشی است که نیمه‌کاره ایستاده). وگرنه لینک
    خود هر کاربر تازه می‌شود (<code dir="ltr">…/subscription/users/{n}/rotate</code>)، تنها کاربر پلن یک‌کاربره هم. **هر خطایی که
    کارش شاید انجام شده باشد <code dir="ltr">inPart()</code> است، خطای قدم اول هم**: لینک تازه‌ای که روی پنل پیدا شود درباره قدم
    دوم چیزی نمی‌گوید. پیشوند لینک پیش از اولین نوشتن خوانده می‌شود، تا بعد از آخری چیزی خوانده نشود. اگر فایلی نباشد فقط
    <code dir="ltr">…/subscription/rotate</code> است، و اگر جوابش گم شود خود لینک تکلیف را روشن می‌کند. درخواست‌ها شمرده نمی‌شوند،
    زمانشان گرفته می‌شود (<code dir="ltr">inTime()</code>): بعد از گذشتن هفت برابر تایم‌اوت اتصال هیچ درخواستی شروع نمی‌شود، چون
    <code dir="ltr">ProvisioningService::holdSeconds()</code> سرویس را هشت برابر آن نگه می‌دارد.
  - **فایلی که `adopted` دارد** کاربری است که W-UI روی یک نود 3x-ui یا Pasarguard پیدا کرده (`internal/nodes/adopt.go`):
    محدودیت‌های کاربر را آنجا برمی‌دارد و خاموش و روشنش می‌کند، ولی هیچ‌وقت نه دوباره می‌سازدش و نه پاکش می‌کند. تغییر لینک او پیش
    از هر نوشتنی رد می‌شود (<code dir="ltr">broughtIn()</code>). حذف مشتری‌ای که هنوز `active` است
    <code dir="ltr">status: disabled</code> می‌فرستد و <code dir="ltr">notYetDeleted()-&gt;afterWrite()</code> پرتاب می‌کند. این خطا
    <code dir="ltr">mayHaveBeenDone()</code> است، پس <code dir="ltr">ProvisioningService::remove()</code> نگاه می‌کند، کلاینت را آنجا
    و خاموش پیدا می‌کند و ردیف را نگه می‌دارد (`ChangeUnsureException`)؛ و یک `WuiApiException` است، پس نه `NotFoundException` است
    (یعنی دیگر نیست) و نه <code dir="ltr">unavailable()</code>. مشتری خاموش وقتی حذف می‌شود که نودش فرصت شنیدن داشته باشد
    (<code dir="ltr">nodesHeard()</code>): با توکن مالک، نود در <code dir="ltr">GET /api/nodes</code> هم `enabled` باشد و هم
    `reachable`، و `lastSeenAt` آن ۵۰ ثانیه (یک دور همگام‌سازی به‌علاوه بیشترین زمانی که یک دور می‌برد) بعد از `updatedAt` مشتری
    باشد، هر دو با ساعت پنل؛ نه از روی `nodeUp` تونل، که نودی که بعدا خاموش شده آن را از آخرین بررسی‌اش نگه می‌دارد. توکن اپراتور
    اجازه این پرسش را ندارد: `updatedAt` با ساعت فروشگاه سنجیده می‌شود، و اگر تا یک ساعت از آن جلوتر باشد «همین الان» حساب
    می‌شود. API نمی‌گوید آخرین بار کی به نود گفته شده، پس شاید به نودی که تازه برگشته هنوز گفته نشده باشد: راهنما می‌خواهد یک
    دقیقه صبر کنید.
  - لینک یک پیشوند است و `subId` مشتری. پیشوند، تا وقتی کلاینت هست، یک بار از <code dir="ltr">GET …/subscription</code> یک مشتری
    خوانده می‌شود، که اپراتور روشن بودن سرویس را هم از `enabled` همان می‌فهمد (<code dir="ltr">servesSubscriptions()</code>؛ توکن
    مالک <code dir="ltr">GET /api/subscription</code> را می‌خواند؛ جواب مثبت ۶۰ ثانیه نگه داشته می‌شود و جواب منفی هیچ‌وقت). W-UI
    پیش از هاست خود درخواست <code dir="ltr">http://</code> می‌نویسد، روی هر چه باشد: <code dir="ltr">reachable()</code> فقط origin
    خود پنل را درست می‌کند، نه چیز دیگری را. <code dir="ltr">findClientByLink()</code> `subId` را بین همه مشتری‌ها تطبیق می‌دهد، جز
    `subId`ی که همان نام خود مشتری است (اپراتور می‌تواند دستی بنویسدش)؛ پنل راز هیچ فایلی را فهرست نمی‌کند.
    <code dir="ltr">configsOf()</code> مسیر <code dir="ltr">GET …/configs?format=links</code> را
    می‌خواند، متنی base64 و تنها جوابی که JSON نیست (<code dir="ltr">WuiClient::links()</code>). 404 آن با
    <code dir="ltr">Nothing on this subscription has a link…</code> لیست خالی است و 500 آن <code dir="ltr">noConfigYet()</code>:
    اینباند نود تا دور بعدی نود لینکی ندارد، و اگر مشتری جز آن چیزی نداشته باشد پنل خطا می‌دهد.
  - رد شدن‌ها <code dir="ltr">{error, code, field}</code> هستند. 401 یعنی توکن، یا اپراتوری که متوقف شده (از روی متنش معلوم می‌شود)؛
    403 یعنی یک دسترسی؛ و 404 فقط با دو جمله کامل `NO_CLIENT` یعنی مشتری نیست. <code dir="ltr">No client 7</code> در مسیرهای لینک
    برای هر خطای دیتابیس پنل گفته می‌شود (<code dir="ltr">EnsureToken()</code>)، پس خطاست
    (<code dir="ltr">saysNoToken()</code>). 5xx با JSON در جواب یک نوشتن <code dir="ltr">mayHaveBeenDone()</code> است، جز 503 با
    `database.busy` که پنل در آن می‌گوید چیزی عوض نشده.
  - <code dir="ltr">testConnection()</code> اول <code dir="ltr">/api/meta</code> را می‌خواند (که فقط W-UI جوابش را می‌دهد؛ برای
    غریبه هم باز است، ولی `version` را فقط به کسی می‌گوید که راهش داده)، بعد یک صفحه از مشتری‌ها را (که درستی توکن را
    نشان می‌دهد و، برای توکن یک ادمین، اینکه اجازه باز کردن آن صفحه را دارد) و بعد حداقل نسخه را می‌سنجد:
    3.3.0 اولین نسخه‌ای است که توکن اپراتورها، `subToken` و `enabled` کنار
    لینک را دارد. آنلاین یعنی `onlineNow`، یا handshakeی در ۱۸۰ ثانیه گذشته: درایورهای Xray، sing-box و MASQUE خود پنل
    بایتی به شمارش اتصال‌هایش گزارش نمی‌دهند (<code dir="ltr">Stats()</code> بدون `RX`)، پس آنجا هیچ اتصالی
    نمی‌شمارد؛ و به همین دلیل، فایل‌های آن‌ها را به یک دستگاه هم
    محدود نمی‌کند.
- کانکتور **VPN-UI** (`Drivers/VpnUi`، 1.9.3+، نواده 3x-ui v2 از Sir-MmD که کنار پروتکل‌های Xray پروتکل‌های دیگری هم دارد و
  اکانت‌هایی بالاتر از اینباندهایش): `VpnUiClient` (فیلدهای فرم می‌فرستد و پاکت 3x-ui، <code dir="ltr">{success, msg, obj}</code>،
  می‌گیرد؛ برای رد شدن هم HTTP 200) و `VpnUiProvider`، با `Protocol` (فرق پروتکل‌هایش با هم) و `Secrets` (اطلاعات ورودی که
  فروشگاه می‌سازد).
  - **راه ورود یک Session است**: پنل توکن API ندارد. <code dir="ltr">POST /login</code> کوکی `vpn-ui` را می‌گذارد، که با
    `Support\PanelSignIn` و `PanelTokens` نگه داشته می‌شود (نوع `vpn-ui`؛ ربات پنل ورودها را گزارش می‌کند). Session ازدست‌رفته زیر
    <code dir="ltr">/panel</code> پاسخ 401 دارد، ولی **زیر <code dir="ltr">/panel/api</code> یک 404 خالی، درست مثل مسیر ناشناخته**.
    کلاینت این 404 را به شکل 401 به `PanelSignIn` می‌دهد، پس یک بار دیگر وارد می‌شود، و 404 خالی برای Session تازه یعنی همان مسیر
    ناشناخته (`UnexpectedResponseException`). پنل چنین درخواستی را پیش از رسیدن به هر handlerی رد می‌کند، پس هیچ نوشتنی دو بار
    فرستاده نمی‌شود. اگر جواب ورود کوکی دیگری بگذارد (3x-ui v2) یا 403 جواب بدهد (محافظ CSRF در 3x-ui v3، یا هاستی جز *Listen Domain*
    پنل)، پنل یا آدرس دیگری است و خطا همین را می‌گوید.
  - **فقط سوپر ادمین قبول است** (<code dir="ltr">superAdmin()</code>: <code dir="ltr">GET /panel/admins/permissions</code> که به کس
    دیگری جواب داده نمی‌شود). پنل <code dir="ltr">/panel/api/clients/list</code> را بی‌صدا به آنچه مال پرسنده است محدود می‌کند، و
    درباره آنچه مال دیگری است عمدا «not found» می‌گوید؛ پس هر «پیدا نشد» درباره یک کلاینت، و هر فهرستی، پیش از باور شدن با همین
    سنجیده می‌شود. قاعده‌هایی که پنل فقط برای نماینده دارد (موجودی‌اش، و کارهایی که بعد از تمام شدن آن
    اجازه ندارد) هیچ‌وقت پیش نمی‌آیند.
  - کلاینت یک **اکانت** است (`email`، بدون فرق حروف بزرگ و کوچک) که از <code dir="ltr">/panel/api/clients/list</code> خوانده می‌شود
    (هر صفحه ۵۰۰ تا؛ تعداد کلی که بین صفحه‌ها عوض شود `UnsupportedOperationException` است، چون شاید ردیفی جا افتاده باشد). نوشتنش
    از راه اینباندهایش است: <code dir="ltr">updateClient/{identity}</code> یک اینباند را نام می‌برد و **کل مدخل** (entry) اکانت
    در همان اینباند را می‌برد که جای مدخل قبلی می‌نشیند؛ پس هر تغییر از <code dir="ltr">GET /inbounds/get/{id}</code> شروع
    می‌شود (<code dir="ltr">entryOn()</code>: مدخل WireGuard که بدون `devices` فرستاده شود کلیدهای مشتری را از دست می‌دهد).
    بعد پنل آنچه را مال خود اکانت است روی اینباندهای دیگرش کپی می‌کند.
  - <code dir="ltr">{identity}</code> بسته به پروتکل است (<code dir="ltr">Protocol::identityKey()</code>: شناسه، رمز، `auth` یا
    email)، رازی از مشتری که کلاینت در هیچ پیامی نمی‌آوردش؛ اگر اسلش داشته باشد در مسیر نوشتنی نیست
    (<code dir="ltr">anchors()</code>، <code dir="ltr">unaddressed()</code>). اطلاعات ورودی که یک مدخل برای پروتکل‌های دیگر دارد
    (`uuid`، `password`، `auth` و …) در هر نوشتن روی اکانت می‌نشیند، پس مقدار کهنه‌اش تغییر لینک را برمی‌گرداند:
    <code dir="ltr">Protocol::own()</code> آن‌ها را برمی‌دارد.
  - **کاری را که پنل انجام‌نداده می‌گذارد کانکتور می‌کند.** دو نوشتن کلاینت فقط اینباندی را که نام می‌برند به پروسه Xray می‌گویند و
    `needRestart` هم false می‌ماند: روی اینباندهای Xray دیگر اکانت، کلاینت تازه، تمدیدشده یا با لینک تازه فقط بعد از راه‌اندازی
    دوباره بعدی Xray کار می‌کند. پس <code dir="ltr">createClient()</code>، ویرایش یا روشن کردنی که اکانت را روشن کند، و
    <code dir="ltr">rotateClientCredentials()</code> هر اینباند Xray دیگر را هم جدا می‌نویسند (<code dir="ltr">push()</code>، با
    مدخل همان‌طور که پنل نگهش داشته). پنل flow یک اینباند VLESS را هم به آن پروسه نمی‌دهد و فقط به مدخلی که ذخیره می‌کند
    اضافه‌اش می‌کند: flow مربوط به Vision از روی اینباند خوانده و فرستاده می‌شود (<code dir="ltr">flowOf()</code>، با قاعده خود پنل).
    اگر بین اینباندهای اکانت تازه یک پروتکل VPN باشد، پنل خودش Xray را دوباره راه می‌اندازد.
  - **خاموش کردن** (<code dir="ltr">stop()</code>). `updateClient` روی اینباندی که نام می‌برد، اگر مدخل نگه‌داشته‌شده آنجا روشن باشد،
    `RemoveUser` هسته Xray را صدا می‌زند و «خاموش» را روی بقیه کپی می‌کند؛ پس دومی دیگر چیزی را برنمی‌دارد. `bulkUpdateClients` هیچ‌کس
    را برنمی‌دارد: <code dir="ltr">RestartXray(false)</code> می‌خواهد، که اگر تنظیمات با تنظیماتی که Xray با آن راه افتاده برابر باشد
    انجام نمی‌شود؛ و وقتی اکانت بعد از آخرین راه افتادن Xray ساخته شده و حالا دوباره خاموش است، برابر هم هست.
    پس اکانتی که روی یک اینباند Xray است با همان یک نوشتن خاموش
    می‌شود، و اکانتی که روی چند تاست با مسیر گروهی (یا اگر محدودیت‌هایش هم عوض می‌شود با همان نوشتن) و `restartXrayService`، یعنی
    <code dir="ltr">RestartXray(true)</code>: Xray از روی دیتابیس از نو ساخته می‌شود. اکانتی که روی تنها یک اینباند Xray است ولی هیچ
    مسیری نمی‌تواند نامش را ببرد هم همین راه را می‌رود (<code dir="ltr">stopsByRestart()</code>). مسیر گروهی از
    مدخلی که از قبل خاموش است، و همراهش از خود اکانت، رد می‌شود (<code dir="ltr">applyBulkClientOp()</code>)؛ پس جایی که ادمین همه
    اینباندها را یکی‌یکی خاموش کرده، خاموش کردن با نوشتن یک مدخل است. اگر جواب نوشتن اول گم شود، نتیجه‌اش روی پنل نگاه می‌شود، و
    اگر اکانت خاموش باشد راه‌اندازی دوباره دنبالش می‌آید. اتصال‌های VPN با همان نوشتن تمام می‌شوند
    (<code dir="ltr">KillDisabledSessions()</code> هر daemon، یا peerهایش که از نو ساخته می‌شوند).
  - **وقتی راه‌اندازی دوباره رد شود یا اصلا به پنل نرسد، خاموش کردن برگردانده می‌شود** (<code dir="ltr">putBack()</code>). پنل اول
    Xray را متوقف می‌کند و بعد راه می‌اندازد، پس بعد از رد شدن شاید Xray خاموش مانده باشد تا نگهبان خود پنل آن را از روی دیتابیس راه
    بیندازد، یا هنوز با همان کلاینت در حال کار باشد. این برگرداندن، خاموش کردنی را که شاید با همان راه افتادن تمام می‌شد به
    خاموش کردنی انجام‌نشده تبدیل می‌کند، و فروشگاه هم همین را می‌گوید. مدخل اینباندی که روشن بوده، همان که پیش از نوشتن خوانده شده،
    با `updateClient` پس نوشته می‌شود، که اکانت را روشن می‌کند و اینباندی را که ادمین برای آن خاموش کرده بود خاموش می‌گذارد (`enable`
    گروهی این‌طور نیست)، و اینباندهای Xray دیگرش مثل هر روشن کردنی نوشته می‌شوند. آن وقت تلاش دوباره، همگام‌سازی و کنتور سرویسی را
    می‌بینند که روشن است.
  - خطای راه‌اندازی دوباره با کلاس خودش پرتاب می‌شود، و خطایی که جوابش گم شده چیزی را برنمی‌گرداند. جایی که اکانت را نشود برگرداند
    — نوشتنش ناموفق بماند یا هیچ مسیری نتواند نامش را ببرد — راه‌اندازی دوباره یک بار دیگر امتحان می‌شود. اگر باز ناموفق باشد، اکانت
    خاموش خوانده می‌شود و کنتور دیگر نمی‌پرسد؛ و ویرایشی که محدودیت‌ها را هم نوشته، آن وقت <code dir="ltr">afterWrite()</code> است.
    اگر <code dir="ltr">setClientEnabled()</code> بخواهد اکانتی را خاموش کند که آنجا از قبل خاموش است، کانکتور باز هم Xray را دوباره
    راه می‌اندازد؛ ویرایشی که اکانت را خاموش می‌گذارد چیزی را دوباره راه نمی‌اندازد.
  - **فروشگاه یک سرویس را به اندازه هشت برابر تایم‌اوت سرور نگه می‌دارد**، و اکانتی که روی اینباندهای زیادی است درخواست‌های زیادی
    می‌خواهد؛ پس حلقه‌ای روی آن‌ها بعد از هفت برابر هیچ درخواستی را شروع نمی‌کند (<code dir="ltr">inTime()</code>، با
    <code dir="ltr">Budget::now()</code>)، ولی فقط در حلقه‌ای که ایستادنش وضعیتی باقی بگذارد که درست به فروشگاه گفته می‌شود و فروشگاه
    با درخواست دوباره می‌تواند درستش کند. تغییر لینک با <code dir="ltr">inPart()</code> می‌ایستد. **آنچه تا آن وقت از یک فروش یا یک روشن کردن مانده، فقط گفتن به
    Xray است**: `ApplyMembershipsFrom` مدخل اکانت را روی همه اینباندها در همان transaction نوشتن اول نوشته، و
    <code dir="ltr">GetXrayConfig()</code> هسته Xray را از روی همان‌ها می‌سازد؛ پس یک `restartXrayService` جای همه نوشتن‌های مانده را
    می‌گیرد (و اگر ناموفق شود <code dir="ltr">afterWrite()</code> است). روشن کردنی که هنوز هیچ مدخل روشنی پیدا نکرده با
    <code dir="ltr">afterWrite()</code> می‌ایستد: شاید نوشتنش روی اینباندی بوده که ادمین خاموش کرده بود. خاموش کردن و حذف، بدون وقت
    کافی برای درخواست‌هایی که کار را مرتب تمام می‌کنند، شروع نمی‌شوند؛ حذفی که شروع شده، و هر برگرداندنی
    (<code dir="ltr">takenBack()</code>، <code dir="ltr">putBack()</code>)، هیچ‌وقت متوقف نمی‌شود.
  - **حذف** جایی که مدخل روشن است `RemoveUser` است. اول مدخل همه اینباندهای Xray خوانده می‌شود؛ جایی که یکی خاموش است شاید کلاینت با
    این حال وصل باشد، پس اول Xray دوباره راه می‌افتد، و خطای آن خطای پیش از حذف است: اکانت سر جایش هست تا دوباره امتحان شود. هیچ چیز
    برای حذف روشن نمی‌شود. اکانتی که روی یک VPN است با مسیر گروهی فقط روی اینباندهای VPN خود خاموش می‌شود، و مدخل‌های Xray روشن
    می‌مانند. <code dir="ltr">remove()</code> سراغ همه اینباندها می‌رود، هر کدام هم که ناموفق شود: اولی شمارنده‌ها و محدودیت‌های اکانت
    را با خودش می‌برد.
  - **اینباندی که فقط برای یک اکانت خاموش شده** (`setMembershipEnable`) مدخلی است که خاموش است در حالی که اکانت روشن است. نوشتن آن
    کل اکانت را خاموش می‌کرد (`UpdateClientStat`)، پس <code dir="ltr">held()</code> اینباندی را برمی‌دارد که اکانت در آن روشن است، و
    تغییر لینک هم روی چنین اینباندی تمام می‌شود. اکانت خاموش همه جا خاموش است: اگر بعد از یک روشن کردن هیچ‌کدام روشن نباشد، آن نوشتن
    روی چنین اینباندی بوده؛ پس بعدی نوشته می‌شود و Xray بدون اولی دوباره راه می‌افتد.
  - مسیر `addClient` فقط یک اینباند را بررسی می‌کند، همان که درخواست به آن فرستاده شده (<code dir="ltr">Protocol::precedence()</code> آن را
    که بیشترین بررسی را دارد اول می‌گذارد: کلید مشترک IKEv2، یکتا بودن نام ورود، یک pool)؛ پس اول از poolهای بقیه پرسیده می‌شود جا
    دارند یا نه (<code dir="ltr">/{id}/addressing</code>). **ناموفق ماندن ساخت اکانت، جواب موفق است با یک خط در لاگ پنل**:
    `ApplyMembershipsFrom` یک transaction است، پس کلاینت در تنظیمات اینباندی که درخواست به آن رفته و در Xray می‌ماند، بدون اکانت، و
    <code dir="ltr">/clients/list</code> آن را ندارد. برای همین اکانت دوباره خوانده می‌شود، و چنین کلاینتی با `delClientByEmail`
    برداشته می‌شود که از روی تنظیمات کار می‌کند (<code dir="ltr">unlisted()</code>).
  - پاسخ «Duplicate email» و «Duplicate username» (نام ورود اکانتی دیگر) همان 409 نام گرفته‌شده است. رد شدن‌ها فقط از روی دلیل انگلیسی داخل
    پرانتز خوانده می‌شوند: جمله پیش از آن به زبان مرورگری است که آخرین درخواست را داده (یک متغیر سراسری پنل).
  - زمان از اولین اتصال همان `expiryTime` منفی `ThreeXui\Support\ExpiryTime` است: چنین اکانتی برای همه پروتکل‌ها روشن است، و کار
    زمان‌بندی‌شده مصرف در پنل آن را با اولین رکوردش مهلت می‌کند، از هر جا که آمده باشد؛ رکورد صفر بایتی Xray هم حساب است،
    پس یعنی در اولین اتصال. <code dir="ltr">-1</code> روی اکانت خاموش علامت *frozen* پنل است، برای اکانتی که پایان ندارد.
  - <code dir="ltr">ClientSpec::$ipLimit</code> در دو فیلد می‌رود: `limitIp` (که Xray نگهش می‌دارد، با آدرس مبدا و فقط برای پروتکل‌های
    Xray) و `userLimitOverride` (سقف دستگاه RADIUS، SSH و MTProto، که هر اینباند را جدا می‌شمارد و `userLimit` اینباند را فقط کمتر
    می‌کند؛ نامحدود، روی یک pool آدرس، ۱۶ است). wg-c، awg، gre و `psk` و `eap-tls` در IKEv2 هیچ‌کدام را رعایت نمی‌کنند
    (<code dir="ltr">userLimitOverrideApplies()</code>). <code dir="ltr">ClientInfo::$ipLimit</code> فقط `limitIp` است. شمارنده‌ها
    همان‌اند که پنل حساب می‌کند، با `trafficMultiplier` اینباند داخلشان. `reset`، تمدید خود پنل، ۰ نوشته می‌شود.
  - ریست حجم `updateClientTraffic` است (با JSON، تنها بدنه‌ای که JSON است)، نه `resetClientTraffic`، که چیزی را که کسی خاموش کرده روشن
    می‌کند، آن هم فقط روی پروسه همان اینباند، و Xray و ده daemon را دوباره راه می‌اندازد. بعد از آن، اکانتی که خاموش است ولی مدخلش
    روشن، همان است که پنل به خاطر حجمش خاموش کرده بود، و روشن می‌شود (<code dir="ltr">change()</code>)؛ اکانتی که پایانش گذشته نه.
    حذف برای هر اینباند یک `delClientByEmail` است، یا `delAccount` برای اکانتی که روی هیچ اینباندی نیست.
  - تغییر لینک اطلاعات ورود مشترک اکانت و `subId` را در هر نوشتن تازه می‌فرستد: اولی آن‌ها را روی خود اکانت تازه می‌کند، بعد نوبت هر
    اینباند Xray دیگر است (اینباند Shadowsocks 2022 کلید خودش را دارد)، و اینباندهای WireGuard و AmneziaWG بدون کلیدهایشان، که پنل از
    نو می‌سازد. مدخلی هم که اطلاعات ورود پروتکل‌های دیگر را دارد نوشته می‌شود، مثلا مدخل VPN یک اکانت تازه
    (<code dir="ltr">Protocol::carriesOthers()</code>): پنل هر وقت تغییری را روی آن اینباند کپی کند، آن‌ها را به اکانت برمی‌گرداند.
    خطایی در این میان <code dir="ltr">inPart()</code> است، و اکانتی هم که بعد از آن هنوز با `subId` قبلی فهرست شود همین‌طور.
  - لینک `subURI` از <code dir="ltr">POST /panel/setting/defaultSettings</code> با `subId` است، و با `subEnable` برابر false لینکی نیست
    (`noLinks`). لینکی که مشتری می‌دهد از روی `subId` با جستجوی پنل پیدا می‌شود، که در نام و پروتکل اینباند هم می‌گردد: حداکثر
    سه تکه ۱۶ کاراکتری یا بلندتر، هر کدام یک صفحه. کانفیگ با شناسه‌هایی پیدا می‌شود که فهرست می‌دهد (برای Shadowsocks هیچ)؛ دو اکانت با یک شناسه
    مال هیچ‌کس نیستند. **`configs` ندارد**: هیچ مسیر ادمینی کانفیگ‌ها را نمی‌دهد و صفحه‌های پنل
    آن‌ها را در مرورگر می‌سازند.
  - <code dir="ltr">testConnection()</code> سه چیز را می‌سنجد: <code dir="ltr">/panel/api/clients/assignable</code> (که هیچ 3x-uiی
    ندارد)، سوپر ادمین بودن، و حداقل نسخه (`current` در `checkUpdate`؛ شاید پنل اول از GitHub بپرسد، حداکثر ده ثانیه). تست قراردادش
    همه درخواست‌ها و جواب‌های در صف را با `tests/Fixtures/vpn-ui-openapi.json` می‌سنجد، که از روی مرجع API و controllerهای 1.9.4 نوشته
    شده (`info.x-source` می‌گوید این دو کجا با هم نمی‌خوانند).
  - نوشتن‌های کلاینت در این پنل کل تنظیمات یک اینباند را می‌خوانند و بدون قفل پس ذخیره می‌کنند: دو نوشتن هم‌زمان روی یک اینباند ممکن
    است مدخل یکی را از بین ببرد.

### پنل سفارشی

«پنل سفارشی» (`Drivers/Custom`، کلید `custom`، که آخر از همه ثبت شده) پنل خاصی نیست: API از نوع HTTP هر پنلی است که مالک آن را در
**دستورهای پنل** (recipe) تعریف کند. صفحه [پنل سفارشی](Custom-Panel.md) برای مالک است و می‌گوید دستورها چه دارند، آزمایش چطور است و فروش
بدون آزمایش چیست؛ بقیه در docblock کلاس‌هاست. چیزهایی که برای کار روی کدش باید بدانید:

- **دستورها** (`Recipe\Recipe`، در API `CustomPanelRecipe`) زیر `meta.recipe` سرور نگه داشته می‌شوند. <code dir="ltr">Recipe::parse()</code>
  آن‌ها را سخت‌گیرانه به بخش‌های نوع‌دار می‌خواند و همه ایرادها را با هم به زبان مالک می‌گوید (`RecipeRefused`).
  <code dir="ltr">canonical()</code> تنها شکلی است که با آن نگه داشته، مقایسه و fingerprint می‌شوند. بخشی که به کار نرفته در آن نمی‌آید؛ پس
  **بخش تازه‌ای هم که اضافه می‌کنید تا به کار نرفته نباید در آن بیاید**، وگرنه همه دستورهای ذخیره‌شده نتیجه آزمایششان را از دست می‌دهند
  (`RecipeCompatTest`). دستورهایی که بخش `packages` دارند مال پنل پکیجی‌اند.
- **توانایی‌هایش همان توانایی‌های دستورهاست** (<code dir="ltr">CustomDriver::capabilitiesOf()</code>) و
  <code dir="ltr">capabilities()</code>، که برای کارت افزودن سرور است، چیز کمی اعلام می‌کند؛ پس توانایی خود سرور سفارشی را بپرسید. اگر سرور
  سرویس «پرداخت به ازای مصرف» داشته باشد، ذخیره‌ای که خاموش و روشن کردن را از دست بدهد رد می‌شود (`SWITCH_KEPT`).
- **کلاینت** (`CustomClient`) درخواست را با مقدارهایش می‌نویسد (`Templates`، `Vars`) و فقط به آدرس سرور می‌فرستد. درخواستی که مقداری خرابش
  کند (شناسه‌ای که `get` نخوانده، مسیری که خالی مانده) فرستاده نمی‌شود. نوشتنی که با ریدایرکت جواب گرفته، ورود به هر شکلی باشد، دوباره
  فرستاده نمی‌شود و <code dir="ltr">afterWrite()</code> است؛ نوشتنی هم که 2xx آن را نشود با آزمون `ok` سنجید همین‌طور. صفحه وب به جای پاسخ با هیچ‌کدام از `errors` دستورها جور نمی‌شود: پاسخ
  غیرمنتظره است، نه «کاربر پیدا نشد».
- **قرارداد روی آن** (`CustomProvider`): هر نوشتن اول کاربر را با `get` می‌خواند (<code dir="ltr">readBefore()</code>)، و بعد از ساخت، ویرایش،
  تغییر لینک، تمدید و افزودن روز دوباره (<code dir="ltr">afterWrite()</code>)، چون به پاسخ خودشان اعتماد نمی‌شود. چیزی که در دستورها نیست
  `UnsupportedOperationException` است. با لینک هیچ کلاینتی روی آن پیدا نمی‌شود.
- **فقط بعد از آزمایش می‌فروشد** (<code dir="ltr">problemOf()</code>)، یا با مجوز آزمایش یا با انتخاب فروش بدون آن، برای دقیقا همان چیزی که
  الان دارد. آزمایش کامل (`Trial\CustomTrial`) مجوز می‌دهد، `CustomPass`: fingerprint دستورها، آدرس و تحویل سرویس، امضاشده با `APP_KEY`.
  ذخیره‌ای که آن را در `recipe_pass` بفرستد، fingerprint را کنار فرم نگه می‌دارد (`KeepsBesideItsForm`، `meta.recipe_pass`). مالک می‌تواند
  بدون آزمایش هم بفروشد (`sell_untried`، `CustomWaiver`)، به شرطی که بررسی‌های خواندنی موفق شوند. با ذخیره دستورها، آدرس یا تحویل سرویس
  دیگری، هر دو از بین می‌روند.
- **آزمایش پشت سر خودش را تمیز می‌کند**: حتی اگر مرورگر قطع کند ادامه می‌دهد (`LongRunning`) تا کاربر آزمایشی حذف شود. در پنل پکیجی یک پکیج
  می‌خرد و یک بار تمدید می‌کند، پس `confirm_cost` می‌خواهد.
- **تست اتصال** نامی را می‌پرسد که هیچ کاربری ندارد و با «پیدا نشد» خود دستورها موفق می‌شود. درباره هر جواب دیگری فقط شکلش را می‌گوید، نه
  مقدارش را. درخواست‌هایش روی هم در `ServerService::PROBE_SECONDS` (۴۵) ثانیه تمام می‌شوند.
- **اعتبار پنل** (<code dir="ltr">balance()</code>، `Services\PanelBalances`) بعد از هر همگام‌سازی خوانده و زیر `meta.panel_balance` نگه داشته
  می‌شود؛ `ProviderRegistry` موقع تشخیص عوض شدن اتصال به آن کاری ندارد.
- **ویرایشگر** در <code dir="ltr">components/servers/custom-recipe/</code> روی <code dir="ltr">lib/custom-panel/</code> است. راهنماها و جای‌نماهایش
  آینه بررسی‌های سرورند (<code dir="ltr">Templates::allowed()</code>)، پس هر دو را با هم عوض کنید. ربات دستورها را نمی‌کشد و سرور سفارشی در
  پنل وب اضافه می‌شود.
- **تست‌هایش**: <code dir="ltr">tests/Unit/Providers/Custom/</code>، `tests/Feature/CustomPanelConnectorTest` و دو دستور کامل که آزمایش را روی
  پنل فیک می‌گذرانند: `tests/Fixtures/custom-panel-marzban.json` و `custom-panel-package.json` ([تست](Testing.md#فیک‌ها)).

**ساختن دستورها از روی توضیح API پنل** («ساخت خودکار»، در <code dir="ltr">Drivers/Custom/Detect/</code>) پنج تکه دارد که `CustomDetect` پشت
<code dir="ltr">POST /servers/custom/detect</code> کنار هم می‌گذارد:

1. کلاس `DescriptionFinder` در جاهای معمول آدرس پنل دنبال توضیح می‌گردد، بدون هیچ اطلاعات ورودی و با دنبال کردن ریدایرکت فقط روی همان هاست؛ یا
   مالک فایل را بارگذاری می‌کند.
2. کلاس `ApiDescription` آن را (OpenAPI 3.0 و 3.1 یا Swagger 2.0، به شکل JSON یا YAML) به یک شکل OpenAPI 3.0 می‌خواند. **به متن اعتماد
   نمی‌شود**: حجم، تعداد مجموعه‌ها و تودرتو بودنش پیش از رسیدن به parser محدود است (`DescriptionText`)، و تعداد گره‌ها، operationها و حافظه‌اش
   حین خواندن (`DescriptionDocument`). YAML بدون شیء، تگ و کلید ادغام خوانده می‌شود، چون parser این آخری را در هر استفاده کپی می‌کند.
3. کلاس `RecipeBuilder` دستورها را می‌سازد (`Roles`، `Access`، `Requests`، `Answers`، `Units`) و برای هر بخش یک `Finding` می‌گذارد: `found`،
   `guessed`، `confirm` (مالک باید تایید کند) یا `missing`. **قاعده‌هایش فقط از کلمه‌ها، شکل‌ها، قالب‌ها و HTTP می‌آیند، نه از نام‌های یک پنل
   خاص.** یک operation فقط وقتی خواندن است که کلمه‌های خودش بگویند (<code dir="ltr">Lexicon::notRead()</code>)، و فقط وقتی ورود است که مسیر یا
   شناسه‌اش ورود را نام ببرد (<code dir="ltr">Lexicon::signsIn()</code>)؛ اطلاعات ورود هیچ‌وقت به یک حدس فرستاده نمی‌شود. مقدار لازمی که چیزی
   برایش ندارد `{{fill_in}}` نوشته می‌شود، که <code dir="ltr">Recipe::parse()</code> تا مالک عوضش نکند ردش می‌کند.
4. کلاس `ServerAddress` «آدرس پنل» را پیشنهاد می‌دهد، همیشه روی همان originی که داده شده. `KnownPanels` هم اگر فروشگاه برای این پنل کانکتوری
   داشته باشد نامش را می‌گوید تا مالک از همان استفاده کند.
5. کلاس `LiveChecks` دستورها را روی خود پنل امتحان می‌کند، **فقط با خواندن**: GETی که operationش خواندن نامیده شده و مسیرش با هیچ نوشتنی یکی
   نیست، تا ۳۰ ثانیه؛ و تا ورود ساخته‌شده قطعی نباشد، هیچ.

مسیر آن بدنه‌ای تا ۳ مگابایت می‌گیرد، در حالی که بقیه ۱ مگابایت (`JsonBodyMiddleware::MOST_ARGUMENT`)، و بدنه فقط بعد از ورود درخواست decode
می‌شود (`LargeJsonBodyMiddleware`). تست‌هایش <code dir="ltr">tests/Unit/Providers/Custom/Detect/</code>،
`tests/Feature/CustomPanelDetectTest` و `CustomPanelDetectAcceptanceTest` هستند.

## درگاه پرداخت

راهی که فروشگاه پول می‌گیرد. هر روش پرداخت یک فروشگاه («روش‌های پرداخت») یک ردیف `payment_methods` است: یک درایور درگاه، برچسبی که دکمه
پیش‌فاکتور نشان می‌دهد، و تنظیمات درایور در `config` همان ردیف.

1. **درایور**: `app/Modules/Payments/Drivers/<Name>/<Name>Driver.php`، که `GatewayDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code>: مقداری که در `payment_methods.driver` می‌نشیند؛
   - متد <code dir="ltr">describe()</code>: برچسب و توضیحی که صفحه «افزودن روش پرداخت» نشان می‌دهد، یادداشت‌ها و فرم تنظیمات روش. هر فیلد در
     `config` ردیف زیر کلید خودش می‌ماند؛ مقدار محرمانه `Secret` است که خالی گذاشتنش نگهش می‌دارد، در ردیف با `APP_KEY` رمزنگاری می‌شود
     (`Payments\MethodSettings`) و خوانا به درایور می‌رسد. traitها: `GatewayDriver::KIND`، یک `Enums\GatewayKind`، یعنی `instant` (همان لحظه که
     مشتری تایید کند تسویه می‌شود، مثل کیف پول)، `manual` (مشتری بیرون از فروشگاه می‌پردازد و رسیدی پذیرفته می‌شود، مثل کارت به کارت) یا
     `online` (مشتری در صفحه درگاه می‌پردازد و درگاه خبر می‌دهد، مثل CubePay؛ پایین‌تر)؛ و `GatewayDriver::BUILTIN` (`true` فقط برای درایوری که
     جزئی از هر فروشگاه است: نه اضافه می‌شود و نه حذف)؛
   - متد <code dir="ltr">summary(settings)</code>: یک خطی که فهرست روش‌ها از تنظیمات آن نشان می‌دهد، یا `null` (کیف پول؛ و کارت به کارت، که
     کارت‌هایش ردیف جدا دارند: فهرست خود کارت‌ها را نشان می‌دهد و هر پرداخت کارتی را که نشان داده شده). روشی که روی سرویس آزمایشی درگاه است و
     پولی در آن جابه‌جا نمی‌شود `GatewayDriver::TEST_MODE` را می‌گوید («حالت آزمایشی: پولی جابه‌جا نمی‌شود»)؛ پرداختی که این‌طور باز شده، وقتی
     روش واقعی شود، بدون پرسیدن از درگاه بسته می‌شود ([پایین‌تر](#درگاه-آنلاین))؛
   - متد <code dir="ltr">currency(settings)</code>: ارزی که از درگاه خواسته می‌شود (`Rates\Enums\Currency`)، تقریبا برای همه تومان، که
     <code dir="ltr">use Drivers\InToman;</code> همین را می‌گوید. درایوری با ارز دیگر (دلار در NOWPayments) برای هر سفارش قیمت دقیق به همان
     ارز، یا تومان تبدیل‌شده، را می‌خواهد (<code dir="ltr">PaymentMethods::asks()</code>) و فقط تا وقتی پیشنهاد می‌شود که نرخ آن ارز آماده
     باشد یا روش نرخ خودش را داشته باشد. برای این، درایور `Contracts\OwnRate` را هم پیاده‌سازی می‌کند:
     <code dir="ltr">ownRate(settings)</code> تومان هر واحد است، یا null برای نرخ فروشگاه (`usd_rate` در NOWPayments، ۰ یعنی هیچ). هیچ‌کدام
     مقدار محرمانه‌ای نمی‌خوانند. درگاه چیزی را که باید بخواهد در `currency`، `currencyAmount` و `currencyRate` از `OnlineRequest` می‌گیرد؛ همان
     ستون‌های خود پرداخت، که دوباره حساب نمی‌شوند ([ساختار داخلی: فروش](Internals-Commerce.md#قیمت-به-ارز-دیگر))؛
   - متد <code dir="ltr">gateway(settings)</code>: درگاه یک ردیف روش، که `GatewayInterface` را پیاده‌سازی می‌کند.
     <code dir="ltr">initiate($payment)</code> می‌گوید مشتری برای پرداخت چه کند (<code dir="ltr">PaymentInitiation::instant()</code>، یا
     <code dir="ltr">transfer()</code> با کارتی که به او نشان داده شده) و <code dir="ltr">settle()</code> سهم درگاه در تسویه است، داخل تراکنش
     آن و فقط با کار دیتابیس: آن تراکنش اگر MySQL به خاطر deadlock لغوش کند دوباره امتحان می‌شود، پس <code dir="ltr">settle()</code> ممکن است
     برای یک پرداخت چند بار اجرا شود. حدهای روش (`min_amount`، `max_amount`) مال فروشگاه است و همه روش‌ها دارند، نه مال درایور.
2. **ثبت** در `bootstrap/container.php`: <code dir="ltr">$c-&gt;get(&lt;Name&gt;Driver::class)</code> را به `payment.drivers` اضافه کنید.
3. **توضیح** در `resources/api/openapi.yaml`: یک <code dir="ltr">&lt;Name&gt;MethodRow</code> (با
   <code dir="ltr">&lt;Name&gt;GatewayConfig</code>) در `oneOf` مال `PaymentMethodRow`، یک
   <code dir="ltr">&lt;Name&gt;MethodRequest</code> در `PaymentMethodUpdateRequest`، و اگر built-in نیست یک
   <code dir="ltr">&lt;Name&gt;MethodCreateRequest</code> در `PaymentMethodCreateRequest`. فرمی
   که همه فیلدهایش در ویرایش اختیاری‌اند (مثل کلید AtlasPay که خالی گذاشتنش نگهش می‌دارد) با ویرایش کیف پول هم جور می‌شود؛ پس
   <code dir="ltr">&lt;Name&gt;MethodRequest</code> آن <code dir="ltr">not: { $ref: '#/components/schemas/WalletMethodRequest' }</code> می‌گیرد تا `oneOf` با یکی جور
   بماند. فرمی که فیلدی دارد که همیشه فرستاده می‌شود (`fee_fixed` در CubePay) این را نمی‌خواهد. بعد `pnpm api:types`.
4. **پنل‌ها**: یک ورودی در `GATEWAYS` (`resources/panel/src/components/payments/gateways/index.tsx`) به آن بدهید، با آیکون و، اگر فهرست باید جز
   خلاصه چیزی بگوید، یک `Note`. وقتی نوع ردیف وجود داشته باشد، type checker خودش آن را می‌خواهد. صفحه انتخاب و فرم روش
   (`gateways/method-form.tsx`) از روی توضیح کشیده می‌شوند، و مقدار محرمانه لازم دکمه «پاک کردن مقدار ذخیره‌شده» ندارد.
5. **تست‌ها**: یک تست unit مثل `tests/Unit/Payments/ManualDriverTest.php`: توضیح و traitها، همه ایرادهای فرم با هم، تنظیم نگه‌داشته‌شده‌ای که
   فرم قبولش ندارد و پیش‌فرض خوانده می‌شود، خلاصه، و <code dir="ltr">initiate()</code> و <code dir="ltr">settle()</code> درگاه. `DriverFormsTest`
   خودش درخواست ساخت و ویرایش و ردیف را با فرم می‌سنجد. و یک case در `tests/Feature/AdminPaymentMethodsApiTest.php` برای اضافه و ویرایش کردنش
   از API پنل‌ها.

درایوری که یکی از این سه نوع باشد همان‌طور که هست در پیش‌فاکتور جا می‌افتد: ربات و وب‌سایت «تسویه شد»، «به این کارت بپردازید» و «در این صفحه
بپردازید» را به یک شکل نشان می‌دهند.

### درگاه آنلاین

مشتری در صفحه درگاه می‌پردازد و درگاه می‌گوید نتیجه چه شد. پانزده درگاه همراه برنامه است: CubePay (`Drivers\CubePay`)، Zarinpal
(`Drivers\Zarinpal`)، مینی‌اپ AtlasPay در تلگرام (`Drivers\AtlasPay`)، AbanGateway (`Drivers\Aban`)، AqayePardakht
(`Drivers\AqayePardakht`)، Variza (`Drivers\Variza`)، Bluepal (`Drivers\Bluepal`)، Rialit (`Drivers\Rialit`)، فاکتور رمزارزی ریختم
(`Drivers\Rikhtam`)، NOWPayments (`Drivers\NowPayments`)، زیبال (`Drivers\Zibal`)، نکست‌پی (`Drivers\NextPay`)، بیت‌پی (`Drivers\BitPayIr`)،
وندار (`Drivers\Vandar`) و پی‌پینگ (`Drivers\PayPing`). درگاه هر کدام `Contracts\OnlineGateway` را پیاده‌سازی می‌کند (نوع `online`)، و اگر رفتار
خاصی داشته باشد یکی از این‌ها را هم:

| درگاهی که | این را هم پیاده‌سازی می‌کند |
|---|---|
| خودش Webhook را امضا می‌کند (Variza، NOWPayments) | `SignedWebhook` ([پایین‌تر](#درگاهی-که-webhook-می‌فرستد)) |
| با Webhook خبر می‌دهد، ولی خبرش امضا ندارد و فقط پرداختی را نام می‌برد (Rialit) | `NamingWebhook`؛ و `RegistersWebhook` اگر فروشگاه آدرسش را از راه API درگاه تنظیم می‌کند |
| فقط با چیزی که بازگشت مشتری نام می‌برد می‌شود از آن پرسید (بیت‌پی)، یا آن به کارش می‌آید (پی‌پینگ) | `NamingReturn` ([پایین‌تر](#آنچه-بازگشت-مشتری-نام-می‌برد))؛ و `NamingByHand` اگر پشتیبانی می‌تواند آن شناسه را بدهد |
| فقط با اطلاعات ورودی که پرداخت با آن باز شده می‌شود از آن پرسید (Zarinpal، زیبال، بیت‌پی) | `CredentialBound` ([پایین‌تر](#روشی-که-بعد-از-باز-شدن-پرداخت-عوض-شده)) |
| صفحه‌اش فقط یک بار باز می‌شود (وندار) | `SingleUsePage` ([پایین‌تر](#بازگشت-مشتری-و-صفحه-پرداخت)) |
| فقط پرداخت‌کننده‌ای را می‌پذیرد که حساب تلگرام دارد (Rialit) | `TelegramPayer` |

دو متد را هر درگاه آنلاین خودش می‌نویسد و دو متد را نه:

- متد <code dir="ltr">open($payment, $request)</code> پرداخت را در درگاه باز می‌کند. این‌ها را دارد: شناسه پرداخت در آنجا
  (<code dir="ltr">$request-&gt;orderId</code>، برای یک پرداخت همیشه همان و هیچ‌وقت مال نصب دیگری نیست)، مبلغ به تومان کامل، آدرس callback، خطی
  که می‌گوید بابت چیست، و شناسه تلگرام و یوزرنیم مشتری. جوابش یک `OnlineInvoice` است: صفحه، تا کی پول می‌گیرد
  (<code dir="ltr">OnlineInvoice::until()</code> پایان خود درگاه را می‌خواند، وگرنه زمان خود درایور؛ `null` یعنی ندارد و فروشگاه صفحه را یک ساعت
  نگه می‌دارد)، شناسه درگاه برای آن، و جزئیاتی که بعدا می‌خواند (روی پرداخت در `invoice`).
  - فروشگاه هر پرداخت را یک بار باز می‌کند (`Services\OnlineInvoices`)، بیرون از هر تراکنشی، و **برای هر پرداخت یک صفحه** نگه می‌دارد: جواب
    <code dir="ltr">open()</code> فقط وقتی می‌ماند که پرداخت هنوز صفحه‌ای ندارد. پس اگر دو صفحه در یک لحظه باز شوند، هر دو همان یکی را نشان
    می‌دهند و فاکتور دیگر در درگاه بی‌استفاده می‌ماند؛ لازم نیست <code dir="ltr">open()</code> یک صفحه را دو بار بدهد. اگر مشتری دوباره بزند
    و صفحه هنوز چند دقیقه وقت داشته باشد همان نشان داده می‌شود، وگرنه پرداخت تازه‌ای باز می‌شود.
- متد <code dir="ltr">check($payment)</code> از درگاه می‌پرسد نتیجه چه شد: <code dir="ltr">OnlineVerdict::paid()</code> (با شماره مرجع)،
  <code dir="ltr">waiting()</code> یا <code dir="ltr">closed()</code>. حرف callback هیچ‌وقت باور نمی‌شود.
  - جواب <code dir="ltr">waiting(moneyIn: true)</code> یعنی درگاه پولی گرفته که هنوز تسویه نکرده (رسیدی در بررسی، یا بخشی از مبلغ). فروشگاه پرداخت
    را علامت می‌زند (`invoice.money_in`) و بیشتر از دو ساعت معمول درباره‌اش می‌پرسد، تا ۴۸ ساعت بعد از بسته شدن صفحه؛ بعد آن را برای پشتیبانی
    نگه می‌دارد (هر دو پیش‌فرض‌اند و مالک در [«زمان‌بندی کارها»](Running-In-Production.md#زمان‌بندی-کارها) عوضشان می‌کند). اگر درگاه درباره چنین
    پرداختی <code dir="ltr">closed()</code> بگوید، همان لحظه برای پشتیبانی نگه داشته می‌شود.
  - جواب <code dir="ltr">waiting(unasked: true)</code> و <code dir="ltr">closed(unasked: true)</code> یعنی اصلا از درگاه پرسیده نشده، چون چیزی
    برای پرسیدن نبوده (بازگشتی که نرسیده؛ پایین‌تر)؛ نه اینکه درگاه گفته پرداختی نشده. صفحه‌ای که این‌طور بسته شود یادداشت خودش را دارد
    (`PaymentService::NOTE_UNASKED`) و همه بررسی‌ها `asked` را false می‌گویند (<code dir="ltr">OnlinePayments::checkAsked()</code>). ربات و
    `unasked` در Store API از <code dir="ltr">OnlinePayments::closedUnasked()</code> می‌خوانند: همان یادداشت، و اینکه از آن موقع بازگشتی چیزی
    نام نبرده باشد. اگر بعدا جوابی برسد، پرداخت «بسته‌شده با پرسیدن» ثبت می‌شود (<code dir="ltr">PaymentService::askedAfterAll()</code>، برای
    پرداختی که از آن موقع ناموفق یا لغو شده).
  - اگر آخرین <code dir="ltr">check()</code> پیش از رها کردن پرداخت exception بدهد، پرداخت با یادداشتی بسته می‌شود که همین را می‌گوید
    (`NOTE_UNANSWERED`، <code dir="ltr">OnlinePayments::close()</code>) و گزارش می‌شود
    (<code dir="ltr">ShopReports::unansweredPayment()</code>). پس درایور برای وضعیتی که نمی‌شناسد exception می‌دهد و نامش را می‌آورد، نه
    <code dir="ltr">waiting()</code>.
  - درگاهی که پول تاییدنشده را بعد از چند دقیقه برمی‌گرداند `ask_until` (`Tasks\OnlinePaymentsTask::ASK_UNTIL`، یک زمان Unix) را بین جزئیات فاکتور
    می‌گذارد و کار زمان‌بندی‌شده تا آن موقع با همان فاصله صفحه باز می‌پرسد (نکست‌پی و پی‌پینگ: پایان صفحه به‌علاوه ۱۲ دقیقه؛ وندار: ۴۲ دقیقه از
    فرستادن، یعنی ۲۰ دقیقه صفحه، ۲۰ دقیقه تایید و ۲ دقیقه حاشیه). هر اجرا اول این‌ها را برمی‌دارد و `LATE_SHARE` از `BATCH` را برای دیرترها
    نگه می‌دارد. ساعت‌های بعد از بسته شدن صفحه، مهلت پول تسویه‌نشده و نگه داشتن سفارش (<code dir="ltr">Payment::keepsOrder()</code>،
    `PayDeadline`) از پایان همان شمرده می‌شوند (<code dir="ltr">OnlinePaymentsTask::askedUntil()</code>).
- متدهای <code dir="ltr">initiate($payment)</code> و <code dir="ltr">settle()</code> برای همه درگاه‌های آنلاین یکی‌اند و از trait
  `Drivers\OnlinePage` می‌آیند. <code dir="ltr">initiate()</code> فقط چیزی را که <code dir="ltr">open()</code> نگه داشته می‌خواند:
  <code dir="ltr">PaymentInitiation::link()</code> با یک `PayLink`، یعنی صفحه، تا کی، مبلغ دقیقی که می‌خواهد (درگاه ممکن است چند تومان اضافه کند،
  با <code dir="ltr">page()</code> در trait) و اگر درگاه کارتی برای نشان دادن در ربات داده، همان کارت. <code dir="ltr">settle()</code> با شماره
  مرجع پرداخت بله می‌گوید، چون درگاه پیش از آن گفته پرداخت شده.

#### پرسیدن از درگاه

متدهای <code dir="ltr">open()</code> و <code dir="ltr">check()</code> با <code dir="ltr">Drivers\GatewayHttp::call()</code> با درگاه حرف می‌زنند:
ریدایرکت دنبال نمی‌شود، JSON خواسته می‌شود، پاسخ بیش از ۱ مگابایت خوانده نمی‌شود، و وضعیت و شیء JSON آن برمی‌گردد. پاسخ با این قاعده‌ها خوانده
می‌شود:

- **پاسخی که فیلدهای خود درگاه را ندارد حرفی نزده.** 404 خالی یا <code dir="ltr">{"status": "ok"}</code> ممکن است مال هر سایتی باشد. پس وضعیت
  HTTP به‌تنهایی نه «پرداخت شد» است، نه «بسته شد» و نه «منتظر است»، و خطای سرور (HTTP 5xx) هم همین‌طور. چنین پاسخی، رد شدن و درگاهی که در
  دسترس نیست `GatewayUnavailableException` هستند: فروشگاه دوباره می‌پرسد.
- **«پرداخت شد» باید با پرداخت جور باشد.** سفارش یا مبلغی جز آنچه خواسته شده، یا نبودن مبلغ جایی که درگاه همیشه می‌گویدش، همان exception را با
  `held: true` می‌دهد.
- مبلغ، کد، شناسه و صفحه‌اش با <code dir="ltr">GatewayHttp::whole()</code>، <code dir="ltr">code()</code>، <code dir="ltr">id()</code> و
  <code dir="ltr">page()</code> خوانده می‌شوند، که عدد یا رقم‌هایش را یکسان می‌گیرند و چیز دیگری نه.
- حرف درگاه از راه <code dir="ltr">said()</code> در جزئیات exception می‌نشیند که برای لاگ است؛ مشتری متن خود exception را می‌خواند. کلیدی که
  درخواست برده در آن پوشیده است؛ کلیدی که در فیلدی با نام تازه فرستاده شود به `SECRET_FIELDS` اضافه می‌شود.

#### پرداختی که برای پشتیبانی نگه داشته می‌شود

نگه داشتن می‌گوید درگاه پول را تایید کرده یا نه، با `unverified` در exception (`Enums\UnverifiedHold`):

- بدون آن: درگاه تاییدش کرده (`PaymentService::NOTE_HELD`)؛
- مقدار `MoneyBack`: درگاه پول را برمی‌گرداند (`NOTE_HELD_MONEY_BACK`: مبلغ وندار پیش از تایید یک‌باره‌اش، <code dir="ltr">-24</code> نکست‌پی،
  137 پی‌پینگ پیش از تایید، و پی‌پینگی که چیزی را که گفته بود در حال تایید است پس بدهد). اگر سفارش در این فاصله بسته شده باشد به مشتری چیزی گفته
  نمی‌شود، و خط گروه گزارش‌ها می‌گوید آن را در درگاه بررسی و لغو کنید؛
- مقدار `Unknown`: درگاه نمی‌گوید (`NOTE_HELD_UNCONFIRMED`: <code dir="ltr">-25</code> و <code dir="ltr">-49</code> نکست‌پی، مبلغ زیبال پیش از
  تایید، <code dir="ltr">-50</code> در Zarinpal و <code dir="ltr">-10</code> در AqayePardakht).

بعد فروشگاه **پرداخت را نگه می‌دارد** (<code dir="ltr">OnlinePayments::isHeld()</code>): دیگر درباره‌اش نمی‌پرسد، یک بار به «خطاها»ی گروه گزارش‌ها
خبر می‌دهد، و تا وقتی هنوز منتظر است (در انتظار، یا ناموفق با صفحه‌اش) سفارشش نه منقضی می‌شود و نه از راه دیگری پرداخت
(<code dir="ltr">Checkout::pay()</code> یک `PaymentHeldException` می‌دهد). متنش، <code dir="ltr">words()</code>، برای نوع `MoneyBack` به مشتری
می‌گوید پولش در راه برگشت است: `MONEY_BACK`، در ربات `BotText::PayOnlineHeldMoneyBack`، و عنوان جداگانه‌ای در صفحه بازگشت.

#### کارهایی که فروشگاه برای همه درگاه‌ها می‌کند

بقیه کار فروشگاه است (`Services\OnlinePayments`، <code dir="ltr">PaymentService::settleOnline()</code>):

- **پرسش‌های یک پرداخت نوبتی‌اند**، با یکی از ۳۲ فایل قفل که از روی شناسه پرداخت انتخاب می‌شود، و پرداخت در هر نوبت از نو خوانده می‌شود؛ پس
  <code dir="ltr">check()</code> و کاری که با جوابش می‌شود یک قدم است.
- **آدرس callback**، <code dir="ltr">/payments/callback/{payment}/{secret}</code>، رمزی مال خود پرداخت دارد. صدا زدنش فقط باعث می‌شود فروشگاه از
  درگاه بپرسد، حداکثر چند بار در دقیقه برای هر پرداخت؛ بیشتر از آن، از روی وضعیت فعلی پرداخت جواب می‌گیرد.
- **زمان‌بند** درباره همه پرداخت‌های پرداخت‌نشده می‌پرسد (`Tasks\OnlinePaymentsTask`)، به‌طور پیش‌فرض تا دو ساعت بعد از بسته شدن صفحه، چون درگاه
  ممکن است دیر پول بگیرد. مشتری و پشتیبانی هم هر وقت بخواهند می‌توانند بپرسند.
- پرداختی که پرداخت شده سفارشش را یک بار تسویه می‌کند و یک بار به مشتری خبر می‌دهد. پولی که درگاه بعد از بسته شدن سفارش گرفته به کیف پول مشتری
  می‌رود.

تست‌ها نسخه فیک API درگاه را زیر کلاینت خروجی فروشگاه می‌گذارند، مثل `Tests\Support\FakeCubePay` و بقیه ([تست](Testing.md#فیک‌ها)).
`GatewayAnswersLostTest` تا وقتی درگاه تازه خط خودش را در آن نداشته باشد رد می‌شود؛ برای جوابی که گم شده، خوانده نمی‌شود یا مال سایت دیگری است.

#### بازگشت مشتری، و صفحه پرداخت

درگاهی که مرورگر مشتری را به آدرس callback برمی‌گرداند (Zarinpal، AbanGateway، AqayePardakht، Variza، Bluepal، NOWPayments، زیبال، نکست‌پی، بیت‌پی،
وندار و پی‌پینگ؛ ریختم فقط در فروشگاهی که آدرسش <code dir="ltr">https://</code> است، چون آدرس دیگری نمی‌پذیرد) صفحه‌ای از نتیجه را به او نشان
می‌دهد: `Controllers\ReturnPage`، تنها صفحه‌ای که PHP می‌سازد، با سیاستی که هیچ اسکریپتی اجرا نمی‌کند. فرقی ندارد با لینک آمده باشد یا با فرمی که
صفحه بانک می‌فرستد؛ هر درخواستی که HTML بخواهد مرورگر است. درخواست‌های سرور درگاه JSON می‌گیرند.

درگاهی که صفحه‌اش فقط برای بازدیدکننده‌ای از دامنه فروشگاه باز می‌شود (AqayePardakht، چون شاپرک Referrer را نگاه می‌کند؛ زیبال و وندار، که خودشان
نگاه می‌کنند) <code dir="ltr">$request-&gt;viaShop()</code> را به عنوان صفحه جواب می‌دهد و صفحه خودش را در `page` جزئیات فاکتور نگه می‌دارد. آدرس
callback با <code dir="ltr">?go=1</code>، تا وقتی درگاه پول می‌گیرد، صفحه‌ای نشان می‌دهد که مشتری را به آن می‌برد
(<code dir="ltr">ReturnPage::go()</code>، که دکمه‌اش origin فروشگاه را به عنوان Referrer می‌فرستد)، و بعد از آن نتیجه را.

درگاهی که صفحه خودش یک بار باز می‌شود (وندار، که آدرس بانکش یک بار مصرف است) `Contracts\SingleUsePage` را پیاده‌سازی می‌کند که فقط یک نشانه است.
با نشان دادن صفحه <code dir="ltr">?go=1</code>، فاکتور پرداخت `led` علامت می‌خورد و پرداخت بعدی همان سفارش با همان روش، چه با زدن دکمه در ربات و چه
با فرستادن دوباره checkout با همان کلید، آن را می‌بندد (<code dir="ltr">PaymentService::openOnline()</code>، `NOTE_REPLACED`) و صفحه تازه‌ای باز
می‌کند. درباره آن که بسته شده هنوز مدتی پرسیده می‌شود، با همان فاصله صفحه باز تا `ask_until`، و اگر پولی رویش پرداخت شده باشد تسویه می‌شود. چنین
درگاهی پولی را که تایید نکرده برمی‌گرداند، پس یادداشت طوری نوشته شده که بعد از تمام شدن پرسش‌ها هم درست بماند: اگر درگاه تاییدش کند تسویه می‌شود
و اگر نه برمی‌گردد. <code dir="ltr">?go=1</code> قدیمی هم `ReturnPage::REPLACED` را نشان می‌دهد، که با همان جمله‌ها می‌گوید صفحه تازه‌ای باز شده.

#### روشی که بعد از باز شدن پرداخت عوض شده

پرداختی که در حالت آزمایشی درگاه باز شده (<code dir="ltr">GatewayRegistry::openedInTest()</code>: `sandbox` یا `test` در فاکتور) وقتی روش واقعی شود
بدون پرسیدن بسته می‌شود (<code dir="ltr">OnlinePayments::askNow()</code>، `PaymentService::NOTE_OPENED_IN_TEST`).

درگاهی که فقط با اطلاعات ورودی که پرداخت با آن باز شده می‌شود از آن پرسید `Contracts\CredentialBound` را پیاده‌سازی می‌کند (Zarinpal، زیبال، بیت‌پی).
<code dir="ltr">open()</code> آن fingerprint این اطلاعات را نگه می‌دارد (<code dir="ltr">GatewayHttp::fingerprint()</code>، با کلیدی از `APP_KEY`،
در `credential_print` فاکتور؛ <code dir="ltr">credentialPrint()</code> مال الان روش را می‌سازد و
<code dir="ltr">GatewayRegistry::credentialPrint()</code> می‌خواندش)، و <code dir="ltr">check()</code> پرداختی را که با اطلاعات دیگری باز شده
نمی‌پرسد و `GatewayUnavailableException` می‌دهد.

اگر این در مدتی پیش بیاید که فروشگاه هنوز درباره پرداخت می‌پرسد (<code dir="ltr">OnlinePayments::stillAsked()</code>)، فاکتورش `credential_moved`
علامت می‌خورد (`OnlinePayments::MOVED`، که <code dir="ltr">foundMoved()</code> می‌خواند).

- پرداختی که با دانستن اینکه پولی پرداخت نشده بسته شده این علامت را نمی‌گیرد (<code dir="ltr">OnlinePayments::closedKnownUnpaid()</code>). یا
  یادداشتش یکی از `PaymentService::CLOSED_KNOWN_UNPAID` است: حرف خود درگاه با همان اطلاعات (`NOTE_LINK_CLOSED`، مال
  <code dir="ltr">askedAfterAll()</code> هم) یا `NOTE_OPENED_IN_TEST`، که با لغو بعدی هم می‌ماند. یا فاکتورش `closed_unpaid`
  دارد (`OnlinePayments::CLOSED_UNPAID`): از قبل با یادداشت خودش ناموفق یا لغو شده بوده، مثلا چون سفارش از راه دیگری پرداخت شده، و درگاه با همان
  اطلاعات گفته بسته شده.
- جوابی با همان اطلاعاتی که پرداخت با آن باز شده علامت را برمی‌دارد، حتی جوابی که پرداخت را نگه می‌دارد، تا گزارش نگه داشتن به اطلاعات قدیمی ربط
  داده نشود (<code dir="ltr">unmarkMoved()</code>: فقط همان یک کلید نوشته می‌شود و `updated_at` همان که بود می‌ماند).

کوئری دیرهنگام `Tasks\OnlinePaymentsTask` چنین پرداختی را بعد از ساعت‌های معمول هم برمی‌دارد، با هر وضعیتی، به سه شرط: روش هنوز اطلاعات دیگری داشته
باشد (`credential_print` فاکتور در SQL با مال الان هر روش مقایسه می‌شود)، پشتیبانی لغوش نکرده باشد، و پرسش‌هایش حداکثر
`OnlinePaymentsTask::MOVED_HOURS` (۲۴) ساعت پیش تمام شده باشد (<code dir="ltr">moved()</code>؛ قدیمی‌ترها همان‌طور می‌مانند). بعد
<code dir="ltr">OnlinePayments::close()</code> آن را «تاییدنشده» برای پشتیبانی نگه می‌دارد (`NOTE_HELD_UNCONFIRMED`،
<code dir="ltr">holdMoved()</code>، که علامت را با خود نگه داشتن می‌نویسد: <code dir="ltr">$marks</code> در <code dir="ltr">hold()</code>):

- این‌ها نگه داشته می‌شوند: پرداخت در انتظاری که بازگشتی چیزی رویش نام نبرده، یا پرداخت ناموفق یا لغوشده‌ای که این علامت را دارد (سفارشش در این
  فاصله با صفحه دیگری پرداخت شده). این‌ها نه: پرداختی که پیش از تغییر رها شده، پرداختی که معلوم بوده پولی نداشته، و پرداختی که اطلاعات قدیمی‌اش
  برگشته.
- گزارش می‌گوید با اطلاعات دیگری باز شده و شاید با کد یا کلید قدیمی پرداخت شده باشد، سفارش در هر وضعی باشد
  (<code dir="ltr">ShopReports::heldPayment()</code>، `OLD_CREDENTIAL`). به مشتری خودبه‌خود چیزی گفته نمی‌شود:
  <code dir="ltr">$money</code> در <code dir="ltr">hold()</code> برای پرداخت ناموفق یا لغوشده false است، و پرداخت در انتظار هنوز منتظر است
  (<code dir="ltr">awaitsSupport()</code>) که اعلانی ندارد. پرداخت بیت‌پی که هنوز در انتظار است و بازگشت‌هایش شناسه‌ای نام برده‌اند، طبق بخش
  بازگشت (پایین‌تر) نگه داشته می‌شود.

در این مدت مشتری می‌خواند که فروشگاه نتیجه را خودکار نمی‌گیرد: `ReturnPage::MOVED` در صفحه بازگشت، `BotText::PayOnlineCredentialMoved` در «بررسی
پرداخت» ربات، و 503 در بررسی Store API (`CheckoutRefusedException::MOVED`). پیش‌فاکتور و سفارش وب‌سایت صفحه‌ای را فقط وقتی دوباره نشان می‌دهند که
<code dir="ltr">GatewayRegistry::offersAgain()</code> برقرار باشد: در همان حالتی باز شده باشد که روش الان دارد، و با همان اطلاعات ورود
(<code dir="ltr">credentialMoved()</code>).

#### درگاهی که Webhook می‌فرستد

درگاهی که به هیچ پرسشی درباره پرداخت جواب نمی‌دهد و به جایش حرفش را امضا می‌کند (Variza) `Contracts\SignedWebhook` را هم پیاده‌سازی می‌کند.
<code dir="ltr">hear($body, $headers)</code> اگر امضا مال روش خودش باشد یک `WebhookWord` می‌دهد (شماره مرجع درگاه برای پرداخت، یا `null` برای
رویدادی که پرداختی را نام نمی‌برد، و حرفی که زده) و اگر نباشد `null`. Webhook هر درایور به یک آدرس می‌آید،
<code dir="ltr">/payments/webhooks/{driver}</code> (`Controllers\GatewayWebhookController`؛ <code dir="ltr">Urls::paymentWebhook()</code> برای یادداشت
فرم). از همه روش‌های آن درایور، در همه فروشگاه‌ها، خواسته می‌شود آن را بشنوند. پرداخت روشی که امضا کرده، که با شماره مرجع پیدا می‌شود، این حرف را در
`heard` فاکتورش نگه می‌دارد، یک بار و تا وقتی پرداخت نشده (<code dir="ltr">OnlinePayments::hear()</code>)، و همان لحظه بررسی می‌شود؛
<code dir="ltr">check()</code> درگاه همان حرف را جواب حساب می‌کند. پاسخ‌ها:

- پاسخ **404** («هیچ روش پرداختی وب‌هوک این آدرس را نمی‌گیرد.»): درایور نصب نشده، یا هیچ روشی از آن Webhook امضاشده نمی‌گیرد (در هیچ فروشگاهی
  چنین روشی نیست، یا مثل بقیه درگاه‌های آنلاین از خود درگاه پرسیده می‌شود)؛
- پاسخ **400** («امضای این درخواست با هیچ روش پرداختی جور نیست.»): هیچ روشی امضایش را نشناخت؛ چیزی عوض نمی‌شود و در لاگ می‌آید؛
- پاسخ **200**: امضا درست بوده، نتیجه هر چه باشد (پرداختش پیدا نشده، برای پشتیبانی نگه داشته شده یا قبلا پرداخت شده)، تا درگاه دیگر نفرستد؛
- پاسخ **503** («این وب‌هوک الان ثبت نشد؛ کمی بعد دوباره بفرستید.»): امضا درست بوده ولی الان نگه داشته نشده
  (<code dir="ltr">OnlinePayments::hear()</code> `null` داده)؛ در لاگ می‌آید و درگاه باید دوباره بفرستد (NOWPayments بعد از خطا این کار را می‌کند،
  به تعدادی که در تنظیم recurrent notifications داشبوردش است).

برای تست، <code dir="ltr">FakeVariza::webhook()</code> یکی می‌نویسد و امضا می‌کند.

درگاهی که هم امضا می‌کند و هم به پرسش جواب می‌دهد (NOWPayments) همان `Contracts\SignedWebhook` را پیاده‌سازی می‌کند، ولی حرفش فقط چیزی است که برای
پرسیدن لازم است: کلید API آن فقط با شناسه‌ای می‌پرسد که درگاه بعد از انتخاب رمزارز می‌سازد، و آن شناسه فقط در اعلانش می‌آید (IPN، یک HMAC-SHA512 از
اعلان با کلیدهای مرتب‌شده، در `x-nowpayments-sig`).

- متد <code dir="ltr">open()</code> آدرس درایور را به عنوان آدرس اعلان به درگاه می‌دهد (`ipn_callback_url`)، پس چیزی را دستی نباید جایی گذاشت.
- متد <code dir="ltr">hear()</code> یک `WebhookWord` با `each` می‌دهد، چون یک فاکتور ممکن است چند پرداخت درگاه داشته باشد (رمزارزی که دوباره انتخاب
  شده، واریزی که دوباره فرستاده شده). پس <code dir="ltr">OnlinePayments::hear()</code> همه حرف‌های متفاوت را در یک لیست نگه می‌دارد، نه فقط اولی
  را. حرف‌ها با فیلد اولشان (شناسه پرداخت) از هم جدا می‌شوند، و حرفی که درباره یکی از آن‌ها چیز بیشتری می‌گوید (نشان واریز دوباره) کنارش می‌ماند؛
  پس لیست فقط بلندتر می‌شود و نوشتنش با طولش محافظت می‌شود. اگر بعد از `OnlinePayments::TRIES` بار نشود نگهش داشت، چون درخواست‌های دیگر هم‌زمان
  حرف خودشان را می‌نوشتند، همان 503 بالاست.
- متد <code dir="ltr">check()</code> درباره هر پرداخت شنیده‌شده جدا از درگاه می‌پرسد و خود حرف را باور نمی‌کند. اگر درگاه درباره یکی نتواند جواب
  بدهد، بقیه همچنان حساب‌اند، و اگر هیچ‌کدام نباشد تا وقتی صفحه باز است منتظر می‌ماند. جواب «پرداخت شد» چیزهای دیگری را هم که درگاه روی فاکتور دارد
  می‌آورد (<code dir="ltr">OnlineVerdict::paid($reference, besides: …)</code>) و `OnlinePayments` آن‌ها را به گروه گزارش‌ها می‌گوید
  (<code dir="ltr">ShopReports::paidBesides()</code>). پرداختی که درگاه درباره‌اش جواب نداده پول معلومی نیست و در `besides` نمی‌آید.
- شماره مرجع پرداخت، شناسه همان پرداخت انجام‌شده می‌شود. حرف بعدی که فاکتور را نام ببرد آن را از `invoice.invoice_id` پیدا می‌کند، و
  <code dir="ltr">OnlinePayments::hear()</code> فقط درباره همان حرف می‌پرسد: چه پرداخت شده باشد و چه نگه داشته شده، به همان شکل خبر می‌دهد، ولی نه
  تسویه می‌کند و نه نگه می‌دارد.
- متد <code dir="ltr">OnlinePayments::close()</code> پیش از بستن پرداختی که چنین حرف‌هایی شنیده یک بار دیگر می‌پرسد
  (<code dir="ltr">check()</code>؛ اگر همان‌جا تسویه شود به مشتری گفته می‌شود). اگر درگاه باز هم نتواند جواب بدهد، پرداخت در انتظار می‌ماند، در هر
  بررسی دیرهنگام دوباره پرسیده می‌شود، و وقتی <code dir="ltr">ScheduleSettings::reviewHours()</code> از بسته شدن صفحه گذشت نگه داشته می‌شود.

برای تست، <code dir="ltr">FakeNowPayments::ipn()</code> اعلانی می‌نویسد و مثل نمونه PHP یا Node.js مستندات درگاه امضا می‌کند.

درگاهی که Webhook آن امضا ندارد و فقط پرداختی را نام می‌برد (Rialit، که اصلا آدرس callback نمی‌گیرد) `Contracts\NamingWebhook` را پیاده‌سازی می‌کند،
یک `OnlineGateway` با یک متد بیشتر. <code dir="ltr">reference($body, $headers)</code> شماره مرجع پرداختی را که Webhook درباره‌اش است می‌دهد، همانی که
<code dir="ltr">open()</code> داده؛ `null` برای رویدادی که درباره پرداختی نیست (تست داشبوردش)، و `InvalidArgumentException` برای بدنه‌ای که
اصلا مال Webhook این درگاه نیست.

- خود درخواست به همان آدرس <code dir="ltr">/payments/webhooks/{driver}</code> می‌آید و هیچ‌وقت باور نمی‌شود. کنترلر از درگاه اولین روش آن درایور می‌خواهد
  بخواندش (همه درگاه‌های یک درایور یکسان می‌خوانند)، پرداخت آن شماره را بین روش‌های آن درایور در همه فروشگاه‌ها پیدا می‌کند و همان لحظه در فروشگاه
  خودش بررسی می‌کند (<code dir="ltr">OnlinePayments::check()</code>). فقط پرداختی که صفحه‌اش باز شده، پرداخت نشده (در انتظار، ناموفق یا لغوشده؛ پول
  دیررسیده هم تسویه‌اش می‌کند) و برای پشتیبانی نگه داشته نشده.
- برای هر پرداخت حداکثر شش بار در دقیقه (<code dir="ltr">online-webhook|&lt;payment&gt;</code> در rate limiter)، پس رگبار Webhook جعلی چیزی از درگاه
  نمی‌پرسد. اگر درگاه در دسترس نباشد چیزی عوض نمی‌شود و زمان‌بند خودش به پرسیدن ادامه می‌دهد.
- پاسخ‌ها: **404** مثل بالا؛ **400** («این درخواست وب‌هوک این درگاه نیست.») برای بدنه‌ای که مال درگاه نیست؛ و **200** برای هر چیزی به شکل آن، نتیجه
  هر چه باشد. برای تست، <code dir="ltr">FakeRialit::webhook()</code> یکی با هدرهایش می‌نویسد.

#### آنچه بازگشت مشتری نام می‌برد

درگاهی که برای پرسیدن درباره پرداخت به چیزی نیاز دارد که بازگشت مشتری نام می‌برد (بیت‌پی: verify آن شناسه تراکنش می‌خواهد که فقط در آدرس بازگشت است،
و با شناسه فروشگاه هم نمی‌شود پیدایش کرد)، یا آن کمکش می‌کند (پی‌پینگ: `paymentRefId` در verify، که گزارشش هم ممکن است بگوید) `Contracts\NamingReturn`
را پیاده‌سازی می‌کند، یک `OnlineGateway` با یک متد بیشتر: <code dir="ltr">named($payment, $params)</code> query و فرم بازگشت را می‌خواند و حرفی را که
باید نگه داشته شود می‌دهد (فیلد اولش شناسه‌ای که باید از درگاه پرسید)، یا `null` اگر بازگشت چیزی از این پرداخت نام نبرده (مثلا شناسه پرداخت دیگری).

- این حرف پیش از پرسیدن روی پرداخت نگه داشته می‌شود، هر حرف متفاوت جدا (<code dir="ltr">OnlinePayments::heardReturn()</code>، از راه
  <code dir="ltr">keep()</code> با `returned`)، تا پرسش‌های بعدی (زمان‌بند، «بررسی پرداخت»، پشتیبانی) هم آن را داشته باشند.
- تازه‌ترین `OnlinePayments::RETURNS_MOST` (۵) تا می‌مانند و تازه‌تر جای قدیمی‌ترین را می‌گیرد. درباره آن که کنار رفته یک بار دیگر، کنار بقیه، پرسیده
  می‌شود (<code dir="ltr">checkBeside()</code>) و در `heard_dropped` فاکتور شمرده می‌شود.
- بازگشت به پرداختی که قبلا پرداخت شده جواب «پرداخت شد» می‌گیرد. بازگشتی که وقتی پرسش‌های پرداخت به سقف خورده برسد بدون پرسیدن نگه داشته می‌شود
  (<code dir="ltr">keepReturn()</code>)، و درباره آن که کنار می‌زند دیگر پرسیده نمی‌شود.
- شناسه‌ای که دیگر چیزی درباره‌اش نمی‌پرسد در لاگ و در «خطاها»ی گروه گزارش‌ها گفته می‌شود، حداکثر سه بار در روز برای هر پرداخت، تا پشتیبانی اگر
  درگاه قبول می‌کند دستی بدهدش (<code dir="ltr">OnlinePayments::unaskedReturn()</code>، <code dir="ltr">ShopReports::unaskedReturn()</code>: شناسه‌اش
  در درگاه، شناسه تراکنش، دلیل، و اینکه از کجا آمده: بازگشت، پشتیبانی، یا کنار رفته برای یکی تازه‌تر). این وقتی است که موقع رسیدن به سقف کنار رفته،
  نشده نگهش داشت (چون درخواست‌های دیگر هر بار مال خودشان را نوشتند)، یا وقتی کنار بقیه پرسیده می‌شده درگاه در دسترس نبوده.

بازگشت مرورگر مشتری است و هر کسی می‌تواند آدرسش را بنویسد، پس این حرف هیچ‌وقت باور نمی‌شود: <code dir="ltr">check()</code> فقط با آن از درگاه می‌پرسد
و جوابی را می‌پذیرد که همین پرداخت را نام ببرد. اگر هیچ حرفی نگه داشته نشده باشد، بیت‌پی تا صفحه باز است
<code dir="ltr">waiting(unasked: true)</code> و بعد <code dir="ltr">closed(unasked: true)</code> می‌دهد و پی‌پینگ به جایش از گزارشش می‌پرسد. حرف‌هایی که
درگاه تا گذشتن مهلت پول تسویه‌نشده هنوز نمی‌تواند درباره‌شان جواب بدهد پرداخت را نگه می‌دارند (`NOTE_UNFOLLOWED_RETURNS`،
<code dir="ltr">OnlinePayments::close()</code>): پرداخت‌های در انتظار بیت‌پی که با کلیدی جز کلید الان روش باز شده‌اند و fingerprint
کلیدشان (`credential_print`) نمی‌گذارد پرسیده شوند. پرداخت ناموفق یا لغوشده به همین شکل، مثل بالا، بعد از ساعت‌های دیرهنگامش و تا `MOVED_HOURS` بعد از آن
نگه داشته می‌شود.

درگاهی که پشتیبانی می‌تواند شناسه بازگشتش را دستی بدهد `Contracts\NamingByHand` را پیاده‌سازی می‌کند، یک `NamingReturn` با
<code dir="ltr">typed($payment, $id)</code>: همان حرفی که بازگشتی با <code dir="ltr">$id</code> نگه می‌داشت، و `null` اگر چنین شناسه‌ای نباشد (بیت‌پی:
«شماره تراکنش» که پنلش نشان می‌دهد). <code dir="ltr">GatewayRegistry::namedByHand()</code> چنین درایوری را می‌شناسد و
<code dir="ltr">PaymentActions::transaction()</code> شناسه را می‌خواند (رقم فارسی هم قبول است)، مثل حرف یک بازگشت نگه می‌دارد و با آن می‌پرسد. این همان
<code dir="ltr">POST /payments/{id}/transaction</code> است، که هر جا `check` باشد `actions.transaction` هم هست، و در پنل‌ها «ثبت شماره تراکنش» و در ربات
«🔢 ثبت شماره تراکنش».

- پاسخ 503 می‌گوید شناسه نگه داشته شد یا نه: `PaymentsController::GATEWAY_DOWN_KEPT`، یا `GATEWAY_DOWN_UNKEPT` اگر نشد
  (<code dir="ltr">GatewayUnavailableException::$lost</code>). برای پرداختی که با اطلاعات ورودی باز شده که روش دیگر ندارد
  (<code dir="ltr">GatewayRegistry::credentialMoved()</code>) `GATEWAY_MOVED_KEPT` یا `GATEWAY_MOVED_UNKEPT` است، همان‌طور که
  <code dir="ltr">POST …/check</code> به جای `GATEWAY_DOWN`، `GATEWAY_MOVED` می‌دهد.
- پرداختی که این‌طور تسویه شود نام کسی را که شناسه را داده دارد (reviewer در <code dir="ltr">settleOnline()</code>، که در لاگ هم می‌آید).

#### پرداخت‌کننده و آدرس Rialit، و ریختم

درگاهی که فقط پرداخت‌کننده دارای حساب تلگرام را می‌پذیرد (Rialit، که آن‌ها را با شناسه تلگرامشان می‌شناسد) `Contracts\TelegramPayer` را پیاده‌سازی
می‌کند که نشانه‌ای بدون متد است. <code dir="ltr">GatewayRegistry::lacksPayer()</code> آن را می‌خواند: فهرست روش‌ها در پیش‌فاکتور چنین روشی را به مشتری
بدون تلگرام (مثلا کسی که با پیامک وارد وب‌سایت شده) نشان نمی‌دهد، و اگر با این حال با آن پرداخت کند پیش از ساخته شدن سفارش رد می‌شود (**422** روی
`method_id`). اگر چنین پرداختی به خود درگاه برسد، آن هم ردش می‌کند.

درگاهی که فروشگاه آدرس Webhook آن را خودش با API درگاه تنظیم می‌کند (Rialit) `Contracts\RegistersWebhook` را هم پیاده‌سازی می‌کند.
<code dir="ltr">webhook()</code> می‌گوید درگاه الان Webhookهایش را کجا می‌فرستد (`null` یعنی هیچ جا) و <code dir="ltr">hook($url)</code> آن‌ها را به
<code dir="ltr">$url</code> می‌فرستد. هر دو اگر پاسخ درگاه دلیلش را بگوید `GatewayUnavailableException` را با `refusal`
می‌دهند (`Enums\GatewayRefusal`: `Key`، `Ip`، `Blocked`، `Limited`، `Invalid`، `Trouble`). <code dir="ltr">GatewayRegistry::registersWebhook()</code> چنین
درایوری را می‌شناسد (از درگاهی بدون تنظیمات می‌پرسد) و فهرست روش‌ها آن را در `registers_webhook` ردیف می‌گوید.

بقیه کار فروشگاه است (`Services\GatewayWebhooks`): آدرس درگاه با آدرس خود فروشگاه (<code dir="ltr">Urls::paymentWebhook()</code>) مقایسه و `ours`،
`none`، `elsewhere` یا `unknown` می‌شود. اگر آدرسی نباشد، مال فروشگاه ثبت می‌شود: بعد از هر ذخیره روش (<code dir="ltr">afterSave()</code>، که آدرس
دیگری را عوض نمی‌کند) یا با درخواست (<code dir="ltr">register()</code>، که آدرس دیگر را فقط با <code dir="ltr">$replace</code> عوض می‌کند). اگر درگاه کاری
را نکند به زبان مالک گفته می‌شود و ذخیره را ناموفق نمی‌کند. درهایش `GET` و `POST` روی <code dir="ltr">/payment-methods/{id}/webhook</code> هستند، و
بخش Webhook پنل‌ها (`components/payments/gateways/webhook.tsx`) و صفحه روش در ربات نشانش می‌دهند.

پرداخت‌های رمزارزی ریختم (`Drivers\Rikhtam`) هم مثل هر درگاه آنلاین پرسیده می‌شوند، روی تنها آدرس ریختم (`RikhtamApi`، که هر کار با فیلد `a` آن
مشخص می‌شود: `crypto_create` و `crypto_status`، و برای واریزها `hook`، `bg_pending` و `bg_attach`)، با «کلید امنیتی» درگاه، همان کلیدی که واریزهای
ریختم فروشگاه با آن شنیده می‌شود. خبر پرداخت یک فاکتور به آدرس ریختم فروشگاه می‌آید (<code dir="ltr">/webhooks/rikhtam/{bot}</code>،
`Controllers\RikhtamWebhookController`، کنار واریزها). کلید داخل بدنه باید مال واریزها یا یک روش رمزارزی باشد
(<code dir="ltr">RikhtamGateway::accepts()</code>، در زمان ثابت) و فقط باعث می‌شود فروشگاه، بین روش‌هایی که آن کلید بازشان می‌کند، پرداختی را که شماره
مرجعش آن فاکتور است بررسی کند.

## درایور دیتابیس

دیتابیسی که فروشگاه رویش کار می‌کند: MySQL / MariaDB برای فروشگاه، SQLite برای تست‌ها و کامپیوتر توسعه‌دهنده.

1. **درایور**: `app/Core/Database/Drivers/<Name>Driver.php`، که `DatabaseDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code>: مقداری که در `DB_CONNECTION` می‌نشیند؛
   - متد <code dir="ltr">describe()</code>: برچسب، توضیح و یادداشت‌ها (نسخه‌هایی که لازم دارد)؛ فرم تنظیمات اتصال، هر کدام زیر تنظیم خودش در
     `config.php` (`DB_HOST`، `DB_PORT` …؛ `DB_DATABASE`، یعنی `DatabaseDriver::DATABASE`، مشترک است: نام دیتابیس در MySQL و فایل در SQLite؛ تا مقدار نگیرد
     به هیچ دیتابیسی وصل نمی‌شود، هر پیش‌فرضی هم که فیلدش پیشنهاد کند)، و رمز به شکل `Secret` بسته به
     فیلدهایی که می‌گویند دیتابیس کجاست؛ و trait `DatabaseDriver::INSTALLABLE`، یعنی نصب‌کننده وب پیشنهادش می‌دهد یا نه؛
   - متد <code dir="ltr">extensions()</code>: افزونه‌های PHP که لازم دارد. در فهرست پیش‌نیازها می‌آیند و probe بدون آن‌ها رد می‌شود؛
   - متد <code dir="ltr">connection(config)</code>: اتصال illuminate/database با آن تنظیمات: charset، Session با UTC، strict mode و گزینه‌های PDO.
     تنها جایی که اتصال تعریف می‌شود، هم برای فروشگاه و هم برای probe؛
   - متد <code dir="ltr">probe(config)</code>: کوتاه وصل می‌شود و می‌گوید چه جواب داد (<code dir="ltr">ProbeResult::probe($connection, $minimum)</code>:
     نسخه، که اگر از حداقل شما پایین‌تر باشد رد می‌شود، و جدول‌های اسکیمای فعلی)، یا به زبان ادمین چرا فروشگاه رویش کار نمی‌کند
     (`ProbeFailedException`). تا بله نگوید چیزی در `config.php` نوشته نمی‌شود؛
   - متد <code dir="ltr">localDate(column, offset)</code>: SQL روز یک ستون UTC به وقت فروشگاه، برای داشبورد؛
   - متد <code dir="ltr">releaseNames(schema, table)</code>: چیزهایی که `db:rebuild` پیش از کنار رفتن یک جدول حذف می‌کند، یعنی نام‌هایی که مال کل
     دیتابیس‌اند نه جدول (کلیدهای خارجی در MySQL، ایندکس‌ها در SQLite)؛
   - متد <code dir="ltr">keys(connection)</code>: ایندکس‌ها و کلیدهای خارجی همه جدول‌ها، یک‌جا. از روی آن معلوم می‌شود جدولی که نصب
     وسط ساختنش قطع شده چه کم دارد.
2. **ثبت** در `bootstrap/container.php`: به `database.drivers` اضافه‌اش کنید، و افزونه PDO آن را به `suggest` در `composer.json`.
3. **توضیح درخواست**: یک `Database<Name>Request` در `oneOf` مال `DatabaseRequest` (`driver` با کلید شما و فیلدهایتان، هر مقدار محرمانه با
   <code dir="ltr">clear_&lt;name&gt;</code> خودش)، بعد `pnpm api:types`. مرحله دیتابیس نصب‌کننده و «تنظیمات پنل › دیتابیس» آن را از روی توضیحش
   می‌کشند.
4. **تست‌ها**: یک تست unit مثل `tests/Unit/Database/Drivers/MySqlDriverTest.php`: توضیح و فیلدها به ترتیب، رد شدن هر فیلد به فارسی زیر نام خودش، رمزی
   که می‌ماند یا عوض یا پاک می‌شود، اتصالی که می‌سازد، روز داشبورد، نام‌های بازسازی، و خطایی که از روی خطای سرور نوشته می‌شود. `DriverFormsTest`
   خودش درخواست را با فرم می‌سنجد؛ `tests/Unit/Database/SchemaTest.php` نمی‌گذارد `database/schema.php` از چیزی که همه دیتابیس‌ها قبول می‌کنند بیرون
   بزند؛ و `Tests\Fakes\ProbedDriver` (<code dir="ltr">probedDatabase()</code>) درایوری است که تست به جای probe آن جواب می‌دهد.
5. **مرجع را از نو بسازید**: `php scripts/docs.php` تنظیماتش را به [مرجع config.php (انگلیسی)](../Config-Reference.md#database) اضافه می‌کند.

برای PostgreSQL چیزهایی لازم است که قرارداد هنوز ندارد: تنظیم sequenceها بعد از کپی بازسازی (شناسه‌های کپی‌شده جلوتر از آن‌ها هستند)، و جستجویی که
به بزرگی و کوچکی حروف حساس نباشد (<code dir="ltr">Page::whereContains()</code> به collation در MySQL تکیه کرده).

## درایور ایمیل

راهی که ایمیل‌های فروشگاه می‌روند: کد ثبت‌نام و بازنشانی رمز وب‌سایت، و اعلان برای مشتری‌ای که تلگرام به او نمی‌رسد.

1. **درایور**: `app/Core/Mail/Drivers/<Name>.php`، که `MailDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code>: مقداری که در `MAIL_TRANSPORT` می‌نشیند (`none` درایور نیست؛ یعنی بدون ایمیل)؛
   - متد <code dir="ltr">describe()</code>: برچسب و توضیح؛ فرم تنظیمات <code dir="ltr">MAIL_\*</code> خودش، هر کدام زیر تنظیم خودش در `config.php`،
     و رمز یا کلید به شکل `Secret`، بسته به فیلدهای حسابی که مال آن است اگر باشند، و با `missing` اگر بدون آن کار نمی‌کند؛ و trait
     `MailDriver::SENDER`، یعنی ایمیل‌هایش از چه آدرسی می‌توانند بروند، به زبان مالک؛
   - متد <code dir="ltr">transport(values)</code>: transport کتابخانه symfony/mailer از آن تنظیمات، یا `MailSettingsException` اگر چیزی از آن‌ها
     درنیاید (دلیلش در لاگ می‌آید و ایمیلی نمی‌رود). API ایمیل، transportی از خود برنامه است روی تنها کلاینت خروجی فروشگاه،
     `GuzzleHttp\ClientInterface` (مثل `Core\Mail\ResendTransport`)، تا تست‌ها مثل بقیه درخواست‌ها به آن جواب بدهند.
2. **ثبت** در `bootstrap/container.php`: به `mail.drivers` اضافه‌اش کنید. `Core\Mail\Mailer` خودش مقدارهای محرمانه همه درایورهای ایمیل را از حرف سرور
   ایمیل برمی‌دارد.
3. **توضیح درخواست**: کلیدش در enum `MailTransport`، و یک `Mail<Name>Request` در `oneOf` مال `ConfigMailRequest` (`transport`، فیلدهایش،
   `from_address` و `from_name`)، بعد `pnpm api:types`. «تنظیمات پنل › ایمیل» آن را از روی توضیحش می‌کشد.
4. **تست‌ها**: transport آن در `tests/Unit/Core/MailTransportTest.php` (و اگر transport از خود برنامه است تست جدا، مثل `ResendTransportTest`)، و یک ذخیره
   در `tests/Feature/MailSettingsApiTest.php`. `DriverFormsTest` خودش درخواست را با فرم می‌سنجد.
5. **مرجع را از نو بسازید**: `php scripts/docs.php` تنظیماتش را به [مرجع config.php (انگلیسی)](../Config-Reference.md#mail) اضافه می‌کند.

## درایور پیامک

راهی که کدهای یک‌بارمصرف با پیامک می‌روند: ورود با شماره موبایل در وب‌سایت ([پیامک](Sms.md)).

1. **درایور**: `app/Core/Sms/Drivers/<Name>.php`، که `SmsDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code>: مقداری که در `SMS_DRIVER` می‌نشیند (`none` درایور نیست؛ یعنی بدون پیامک)؛
   - متد <code dir="ltr">describe()</code>: برچسب، توضیح و یادداشت‌ها، و فرم تنظیمات <code dir="ltr">SMS_\*</code> خودش، هر کدام زیر تنظیم خودش در
     `config.php`. کلید `Secret` با `missing` است و اگر فرم آدرس API دارد، بسته به آن (مثل IPPanel، با
     <code dir="ltr">Secret::byOrigin()</code>)؛
   - متد <code dir="ltr">sender(values)</code>: `SmsSender`ی از آن تنظیمات، یا `SmsSettingsException` اگر چیزی از آن‌ها درنیاید (دلیلش در لاگ می‌آید و
     کدی نمی‌رود). <code dir="ltr">sendCode($to, $code)</code> فقط کد را می‌فرستد؛ متن دورش الگوی تاییدشده سامانه پیامک است و
     <code dir="ltr">$to</code> به شکل E.164. روی تنها کلاینت خروجی فروشگاه، `GuzzleHttp\ClientInterface`، می‌فرستد (مثل `Core\Sms\IpPanelSender`:
     بدون دنبال کردن ریدایرکت، با مهلتی که بازدیدکننده بتواند صبر کند). اگر سامانه قبول نکند
     <code dir="ltr">SmsFailedException::because($reason)</code> می‌دهد: حرف خود سامانه، کوتاه، و هیچ‌وقت کلید یا exception کلاینت، که درخواست و
     همراهش کلید را دارد. اگر سامانه اعتبار حساب را می‌گوید، sender آن `ReportsCredit` را هم پیاده‌سازی می‌کند (<code dir="ltr">credit()</code>،
     یک `SmsCredit` به واحد سامانه)، که «تنظیمات پنل › پیامک» نشانش می‌دهد.
2. **ثبت** در `bootstrap/container.php`: به `sms.drivers` اضافه‌اش کنید. <code dir="ltr">SmsSenders::fromConfig()</code> در هر پروسه یک بار senderی را که
   `config.php` نام برده می‌سازد: همان `sms.sender` کانتینر، که `Core\Sms\Sms` با آن می‌فرستد.
3. **توضیح درخواست**: کلیدش در enum `SmsDriver`، و یک `Sms<Name>Request` در `oneOf` مال `ConfigSmsRequest` (`driver`، فیلدهایش و `agents`)، بعد
   `pnpm api:types`. «تنظیمات پنل › پیامک» آن را از روی توضیحش می‌کشد.
4. **تست‌ها**: یک تست unit مثل `tests/Unit/Core/Sms/IpPanelTest.php`: کارت و فرم، درخواستی که می‌فرستد (آدرس، هدرها، بدنه)، جواب‌ها و ردهای سامانه، در
   دسترس نبودنش، و اینکه کلید در هیچ خطایی نیست. sender ساخته‌شده از `config.php` در `tests/Unit/Core/Sms/SmsSendersTest.php`، و یک ذخیره در
   `tests/Feature/SmsSettingsApiTest.php`. جاهای دیگر، تست‌ها با `Tests\Fakes\RecordingSmsSender` می‌فرستند که در همه تست‌ها `sms.sender` کانتینر است
   (<code dir="ltr">TestCase::sms()</code>). `DriverFormsTest` خودش درخواست را با فرم می‌سنجد.
5. **مرجع را از نو بسازید**: `php scripts/docs.php` تنظیماتش را به [مرجع config.php (انگلیسی)](../Config-Reference.md#sms) اضافه می‌کند.

## درایور کپچا

کپچایی که وب‌سایت فروشگاه می‌تواند در فرم‌هایش بگذارد: ثبت‌نام، ورود با رمز، بازنشانی رمز، ثبت نظر، و هر فرمی از خود سایت که backend آن توکنش را برای
سنجیدن به فروشگاه می‌دهد ([کپچا](Store-API-Sign-In.md#کپچا)).

1. **درایور**: `app/Core/Captcha/Drivers/<Name>.php`، که `CaptchaDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code>: مقداری که وب‌سایت نگه می‌دارد (`websites.captcha_driver`) و `captcha.driver` در
     <code dir="ltr">GET /</code> می‌گوید؛
   - متد <code dir="ltr">describe()</code>: برچسب، توضیح و یادداشت‌ها، و فرمی که فیلدهایش در `captcha_config` رمزنگاری‌شده وب‌سایت می‌مانند؛ مقدار محرمانه
     بسته به کلید عمومی همراهش است؛
   - متد <code dir="ltr">siteKey(values)</code>: کلید عمومی که صفحه ویجت را با آن می‌کشد، و `null` اگر ندارد؛
   - متد <code dir="ltr">verify(values, CaptchaAttempt)</code>: سنجیدن توکن. یک `CaptchaVerdict` می‌دهد: قبول شد یا نه، برای کدام action و هاست حل شده، و
     اگر نه چرا، با کدهای دلیل [کپچا](Store-API-Sign-In.md#کپچا). `Verifier` آن را با action فرم و هاست‌های وب‌سایت می‌سنجد. در attempt توکن، action،
     هاست‌های وب‌سایت و، اگر معلوم باشد، آدرس بازدیدکننده هست (`visitor`: فرستنده فرم ورود، یا `remoteip` که backend سایت می‌دهد)؛ Turnstile آن را به
     Cloudflare می‌دهد. اگر نشود توکن را سنجید چون سرویس‌دهنده در دسترس نیست، `CaptchaUnavailableException` یعنی `503`، نه رد شدن؛
   - کپچایی که ویجتش چالش را از فروشگاه می‌گیرد `IssuesChallenges` را هم پیاده‌سازی می‌کند: <code dir="ltr">challenge(values, action)</code>، روی
     `GET /captcha/challenge`.
2. **ثبت** در `bootstrap/container.php`: به `captcha.drivers` اضافه‌اش کنید.
3. **توضیح**: کلیدش در enum `CaptchaDriver` و در enum `captcha.driver` وب‌سایت، و یک `Website<Name>Request` در `oneOf` مال `WebsiteCaptchaRequest`، بعد
   `pnpm api:types`. «تنظیمات وب‌سایت» فرمش را از روی توضیحش می‌کشد.
4. **تست‌ها**: یک تست unit مثل `tests/Unit/Core/Captcha/TurnstileTest.php` یا `AltchaTest.php`: توکنی که روی هاست سایت برای action فرم حل شده قبول می‌شود و
   توکنی که جای دیگر یا برای action دیگری حل شده نه، ردهای سرویس‌دهنده، و سرویس‌دهنده‌ای که در دسترس نیست. اگر سرویس‌دهنده بیرونی دارد، نسخه فیکش در
   `tests/Support` (مثل `FakeTurnstile`). فرم‌های وب‌سایت با آن در `tests/Feature/Store/CaptchaTest.php`. و `DriverFormsTest`، که درخواست را با فرم و فهرست
   کپچاهای توضیح API را با ثبت‌شده‌ها می‌سنجد.
5. **به توسعه‌دهنده وب‌سایت بگویید** صفحه چطور آن را می‌کشد، در [کپچا](Store-API-Sign-In.md#کپچا).

## درایور انتقال

ربات دیگری که فروشگاه از آن آورده می‌شود («انتقال از ربات دیگر»، [انتقال از ربات دیگر](Importing.md)). درایور انتقال (migrator) دیتابیس یک ربات را
می‌شناسد و به رکوردهای خود انتقال ترجمه می‌کند. چیزی نمی‌نویسد، جایی را صدا نمی‌زند و چیزی از آن ربات اجرا نمی‌کند. هسته داده را می‌خواند (فایل پشتیبان
ربات یا دیتابیسش، `Imports\Sources`)، کنار می‌گذارد، انتخاب‌های مالک را نگه می‌دارد و همه چیز را با سرویس‌های خود فروشگاه می‌نویسد؛ هر چیز فقط یک بار، هر
چند بار که انتقال اجرا شود ([معماری](Architecture.md#انتقال-از-ربات-دیگر)). درایور تازه یعنی پوشه‌اش، ثبتش و تست‌هایش.

1. **درایور**: `app/Modules/Imports/Migrators/<Name>/<Name>Migrator.php`، که `Imports\Contracts\Migrator` را پیاده‌سازی می‌کند (که خودش یک `Driver` است):
   - متد <code dir="ltr">key()</code>: مقداری که در `imports.migrator` می‌نشیند (`faoxima`، `mirzabot`) و لینک چیزهایی که انتقال‌ها آورده‌اند
     (`import_links`) زیر آن می‌ماند. بعد از انتشار هیچ‌وقت عوضش نکنید، وگرنه انتقال بعدی نمی‌فهمد قبلی چه آورده؛
   - متد <code dir="ltr">describe()</code>: کارتی که «ربات قبلی» نشان می‌دهد: نام ربات، توضیح فارسی چیزهایی که می‌آید، `notes` (نسخه‌هایی که می‌خواند و
     چیزهایی که نمی‌آید)، traitهای `Migrator::MARK` (دو حرف روی کارت) و `Migrator::VENDOR` (صفحه پروژه ربات)، و یک `Form` خالی، چون اینکه داده از کجا
     بیاید کار هسته است؛
   - متد <code dir="ltr">tables()</code>: جدول‌هایی که می‌خواند، با نام و هر کدام یک `Staging\Table`: ستون‌هایی که کنار گذاشته می‌شوند (`null` یعنی همه) و
     آن‌هایی که محرمانه‌اند (رمز پنل، توکن ربات)، که با `APP_KEY` رمزنگاری می‌شوند و خوانا برمی‌گردند. چیز دیگری کنار گذاشته نمی‌شود؛ فقط چیزی را که به
     کار می‌برید نام ببرید، و جدولی را که فقط برای «آنچه منتقل نمی‌شود» شمرده می‌شود فقط با id. نام اول همان‌طور که نوشته‌اید پیدا می‌شود و بعد بدون
     توجه به بزرگی و کوچکی حروف (MySQL در Windows نام‌ها را کوچک نگه می‌دارد)؛
   - متد <code dir="ltr">recognize(Schema)</code>: آیا دیتابیس مال این ربات است، فقط از روی جدول‌ها و ستون‌ها. <code dir="ltr">Recognition::yes()</code>
     (با نسخه، اگر از اسکیما معلوم باشد)، یا <code dir="ltr">no($missing)</code> با جدول‌ها یا `table.column`هایی که پیدا نشده و مالک در خطا می‌خواند.
     - ربات را از خویشاوندانش هم جدا کنید، چون ممکن است همه جدول‌های آن را داشته باشند. دیتابیسی که جدول‌های ربات شما و نشانه‌های یک خویشاوند را دارد
       <code dir="ltr">no([])</code> است و چیزی کم ندارد: درایور MirzaBot دیتابیسی را که `wallet_ledger` مال Faoxima یا روش ورود پنل‌های
       آن (`pasarguard_auth_mode`، `xui_api_mode`) را داشته باشد قبول نمی‌کند، و درایور خود Faoxima یکی از همین‌ها را می‌خواهد.
     - اگر درایوری که انتخاب شده داده را رد کند، هسته از بقیه می‌پرسد (<code dir="ltr">Imports::read()</code>) و اگر یکی قبول کند به مالک نام می‌برد
       («این داده‌های … است، نه …؛ …»، `ImportRefusals::ANOTHER_BOT`). اگر هیچ‌کدام قبول نکنند، <code dir="ltr">no([])</code> فقط می‌گوید داده مال این
       ربات نیست (`NOT_ITS`) و <code dir="ltr">no($missing)</code> چیزی را که نیست نام می‌برد (`NOT_THIS_BOT`). پس درایوری برای خویشاوند یک ربات موجود،
       نشانه‌های خودش را به <code dir="ltr">recognize()</code> آن ربات هم یاد می‌دهد؛
   - متد <code dir="ltr">survey(Staged)</code>: `Survey\Survey` صفحه بررسی، به زبان مالک. تعداد هر کدام از `Survey::KINDS` همان‌طور که generatorها می‌دهند،
     جمع موجودی‌ها، پنل‌ها، گروه‌های مشتری (`SurveyGroup`)، ادمین‌ها (`SurveyAdmin`)، چیزهایی که نمی‌آیند (`LeftBehind`) و هشدارها. هر پنل یک
     `Records\ImportedPanel` است: کلید، نام، نوع، آدرس، کانکتوری که با آن حرف می‌زند (<code dir="ltr">PanelDriver::key()</code>، یا `null` با دلیلش) و
     `connection`، یعنی مقدارهایی که فرم سرور همان کانکتور می‌گیرد، با مقدارهای محرمانه‌اش (هسته جدا از survey و رمزنگاری‌شده نگهش می‌دارد و هیچ صفحه‌ای
     آن را نمی‌گیرد)؛
   - متدهای generator، یعنی <code dir="ltr">customers()</code>، <code dir="ltr">plans()</code>، <code dir="ltr">services()</code>،
     <code dir="ltr">discountCodes()</code>، <code dir="ltr">giftCodes()</code>، <code dir="ltr">channels()</code>، <code dir="ltr">cards()</code>،
     <code dir="ltr">testUsage()</code>، <code dir="ltr">paymentMethods()</code>، <code dir="ltr">methodRules()</code>،
     <code dir="ltr">cashbackRules()</code>، <code dir="ltr">settings()</code>، <code dir="ltr">tutorials()</code>، <code dir="ltr">tickets()</code> و
     <code dir="ltr">emojis()</code>، هر کدام با <code dir="ltr">(Staged $staged, int $after = 0)</code>. رکوردهای `Imports\Records` را با کلیدهای همیشه
     صعودی، از بعد از <code dir="ltr">$after</code>، می‌دهند (رباتی که از هشت نوع آخر چیزی ندارد از `Contracts\GivesNothingElse` استفاده می‌کند که از هر
     کدام هیچ می‌دهد). هسته وقتی وقت قدمش تمام شود می‌ایستد و بعدا از آخرین کلیدی که نوشته ادامه می‌دهد.
     - کلید، ردیف کنارگذاشته‌ای است که رکورد از آن می‌آید (seq در <code dir="ltr">Staged::rows()</code>). برای جدول کوچکی که کامل خوانده
       (<code dir="ltr">Staged::all()</code>) و به ترتیب خودش چیده می‌شود، مثل پلن‌های Faoxima و MirzaBot، جایش در همان ترتیب است، از ۱. نسخه
       کنارگذاشته‌شده عوض نمی‌شود، پس هر دو درست ادامه پیدا می‌کنند.
     - **ردیفی که نمی‌تواند بخواند «ناخوانا» داده می‌شود**، نه با صفر یا هیچ، که رایگان یا بدون محدودیت درمی‌آمد:
       <code dir="ltr">ImportedPlan::$readable</code>، <code dir="ltr">ImportedDiscountCode::$readable</code> و
       <code dir="ltr">ImportedGiftCode::$readable</code> برابر false، <code dir="ltr">ImportedCustomer::$balanceRefused</code>، یا نام کلاینت خالی. گزارش
       آن را «خوانده نشد» می‌گوید. این هیچ‌وقت دلیل ایستادن نیست.
   - هر رکورد کلید خود ربات دیگر را دارد (<code dir="ltr">$key</code>) و هسته یادش می‌ماند از آن چه ساخته شده؛ انتقال بعدی از همان ربات آن را می‌شناسد و
     دوباره نمی‌آورد (اگر مالک حذفش کرده باشد هم برنمی‌گرداند). پس کلید چیزی است که آن را می‌شناساند و عوض نمی‌شود: شناسه ربات برای مشتری یا سرویس، خود
     کد برای کد، شماره برای کارت، چت برای کانال؛ نه جایی در یک ترتیب.
   - رکورد می‌گوید ربات چه داشته: مشتری‌ای که آنجا خرید کرده (<code dir="ltr">ImportedCustomer::$boughtBefore</code>: اینجا تازه‌وارد نیست)، پنلی که فروش
     تازه نداشته و ظرفیتش (<code dir="ltr">ImportedPanel::$active</code>، <code dir="ltr">$capacity</code>)، پلنی که فقط نماینده‌ها می‌دیدند یا دیگر
     نمی‌فروخته (<code dir="ltr">ImportedPlan::$agentsOnly</code>، <code dir="ltr">$selling</code>: هر دو خاموش می‌آیند، مالک هر چه بگوید). هسته تصمیم
     می‌گیرد چه بیاید (کلیدهای مالک، فرم‌ها و قاعده‌های فروشگاه؛ کارت همیشه خاموش می‌آید) و بقیه را می‌شمارد و گزارش می‌کند (`Enums\ProblemReason`).
     exceptionی که از <code dir="ltr">survey()</code> یا یک generator بیرون بیاید کل انتقال را ناموفق می‌کند (`Imports::BROKEN`، در لاگ)، چون هر قدم روی
     همان ردیف می‌ایستاد.
2. **ثبت** در `bootstrap/container.php`: <code dir="ltr">$c-&gt;get(&lt;Name&gt;Migrator::class)</code> را به `import.migrators` اضافه کنید.
3. **پنل‌ها** چیزی نمی‌خواهند، چون کارت از توضیح شما می‌آید. اگر می‌خواهید زیر بارگذاری بگویید پشتیبان خود ربات کجاست، با کلیدش در `BACKUP_FROM` بنویسید
   (`resources/panel/src/components/imports/start-card.tsx`).
4. **تست‌ها**:
   - پوشه <code dir="ltr">tests/Unit/Imports/&lt;Name&gt;/</code>، روی `Tests\Fakes\ArrayStaged` که یک `Staged` در حافظه از ردیف‌های شماست: شناختن (دیتابیس
     خود ربات بله، خویشاوندانش نه، و درایور آن‌ها هم این یکی را نه)، survey (تعدادها، پنل‌ها با کانکتور و اتصالشان که با فرم سرور کانکتور سنجیده می‌شود،
     گروه‌ها، ادمین‌ها، چیزهایی که نمی‌آیند، هشدارها)، نگاشت هر generator و حالت‌های مرزی‌اش، و ادامه دادن بعد از یک کلید؛
   - فایل‌های dump از اسکیمای واقعی ربات با ردیف‌های ساختگی، در <code dir="ltr">tests/Fixtures/imports/&lt;name&gt;/</code>: یکی به شکل پشتیبان خود ربات و
     یکی `mysqldump`، مثل `backup-php.sql` و `backup-mysqldump.sql` در Faoxima، که از اول تا آخر خوانده و نوشته می‌شوند
     (`tests/Feature/Imports/FaoximaEndToEndTest.php`)؛
   - تست‌های هسته و API از `Tests\Fakes\FakeMigrator` استفاده می‌کنند که همان رکوردهایی را که به آن بدهید می‌دهد.

درایورهای امروز **MirzaBot** و **Faoxima** از یک خانواده‌اند: Faoxima از MirzaBot درآمده، و ربات‌های این خانواده مشتری‌ها، مقدارها و قیمت نماینده‌ها را یک
جور نگه می‌دارند و تقریبا همان حرف‌ها را برای مالک دارند. چیزهای مشترکشان در `Migrators/MirzaBot` است تا درایور هر انشعاب دیگری از MirzaBot هم از آن استفاده
کند:

- کلاس `Cell`: خواندن مقدارها به شکلی که این خانواده می‌نویسد: «none» و «null» یعنی هیچ، عددهایی که متن‌اند (رقم فارسی، جداکننده هزارگان)، زمان Unix، لیست با
  ویرگول، و <code dir="ltr">chat()</code>، چتی که عضویت کانال اجباری در آن بررسی می‌شده؛
- کلاس `Line`: جدول‌های اصلی که همه دیتابیس‌های این خانواده دارند (<code dir="ltr">missing()</code>، که هر <code dir="ltr">recognize()</code> از آن شروع
  می‌کند)، و کانال‌های اجباری و کارت‌های بانکی؛
- کلاس `People`: مشتری‌ها (`user`) با کیف پول، سطح نمایندگی (`n` و `n2`، گروه‌های «نماینده عادی» و «نماینده پیشرفته») و معافیت شماره، و ادمین‌ها (`admin`) با
  نقششان. مشتری فقط وقتی مال یک ربات نماینده (`botsaz`) است که هیچ چیز به خود ربات وصلش نکند: موجودی، سطح نمایندگی، ردیف ادمین، ربات نمایندگی خودش یا
  فاکتوری از خود ربات؛ چون `user.bottype` آخرین ربات نماینده‌ای است که باز کرده و هیچ‌وقت پاک نمی‌شود، و مشتری‌های ربات نماینده کیف پولشان در فایل‌های همان
  ربات است. <code dir="ltr">census()</code> آن‌ها را در یک `Census` می‌شمارد: عددها، گروه‌ها و ادمین‌های صفحه بررسی، و هشدارهایی که بین این خانواده مشترک
  است، با حرف خود هر ربات درباره اعتبار نماینده‌ها و تخفیف اختصاصی مشتری‌ها (<code dir="ltr">warnings($credit, $personal)</code>)؛
- کلاس `Twins`: محصول نماینده‌ها با جفت مشتری‌هایش (همان حجم، روز و پنل‌ها)، که قیمت نماینده همان پلن می‌شود؛
- کلاس `Sold`: هر محصول یا سرویس با کدام پلن فروخته شده؛ سرویس با نام محصولش روی همان پنل، وگرنه با حجم و روزش؛
- ویژگی (trait) `LinePanels`: چیزی که `Panels` هر ربات از ردیف‌های `marzban_panel` یکسان جواب می‌دهد: پنل‌هایی که کلاینت دارند و آن‌هایی که دستی می‌فروختند،
  پنل از روی کد، کانکتور هر نوع (`DRIVERS` کلاس)، و پنل‌ها به شکلی که انتقال می‌گیرد، با مقدارهای فرم سرور. کلاس خود ربات راه ورود به پنل
  (<code dir="ltr">way()</code>)، باز بودن برای فروش تازه (<code dir="ltr">open()</code>)، فروش خرید اضافه (<code dir="ltr">sells()</code>) و اکانت تستش
  (<code dir="ltr">test()</code>) را می‌گوید. از این‌ها قیمت خرید اضافه برای مشتری‌های یک پنل (<code dir="ltr">extraPrice()</code>)، پنل‌هایی که قیمت خرید
  اضافه‌شان نمی‌آید (<code dir="ltr">extrasLeft()</code>)، پنل‌هایی که فقط به بعضی مشتری‌ها نشان داده می‌شدند (<code dir="ltr">hiding()</code>) و پنل‌های
  Hiddify که کلید ادمین در لینکشان بوده (<code dir="ltr">adminKeyInLinks()</code>) درمی‌آید؛
- کلاس `Notes`: بقیه حرف‌های مشترک: قیمت نماینده‌های پیشرفته، پرداخت‌های منتظر تایید، درخواست‌های مانده برای حذف سرویس یا برگشت پول
  (<code dir="ltr">refunds()</code>)، و نکته‌های پنل‌ها (لینک‌هایی که از خود ربات می‌گذشت، لینک Hiddify با کلید ادمین، 3X-UI با ورود قدیمی، گواهی‌هایی که
  هیچ‌وقت بررسی نشده، ساعت Hiddify، نسخه‌ای که NX-Panel و S-UI لازم دارند، و پنل‌هایی که کانکتور دارند ولی ربات آدرس یا کلیدشان را نگه نداشته)؛
- کلاس `Config`: تنظیمات ربات، برای هر دامنه یک map (`setting`، `pay`، `shop`، `topic`)، در هر جدولی که نسخه‌اش نگهشان می‌دارد؛
- کلاس `Payments` (با `Gateway`، یعنی یک روش پرداخت با نامی که ربات به آن می‌دهد): درگاه‌های آنلاینی که روشن بوده با کلیدشان، به شکل روش پرداخت فروشگاه یا
  چیزی که نمی‌آید؛ حدها و راهنمای کارت به کارت؛ مشتری‌هایی که کارت از آن‌ها پنهان بوده یا فقط به آن‌ها نشان داده می‌شده؛ و کش‌بک؛
- کلاس `PlanTerms`: چیزهایی که پلن جز حجم، روز و قیمت دارد: تعداد دستگاه، و ترتیب دسته‌بندی‌ها؛
- کلاس `ShopSettings`: تنظیمات کل فروشگاه که اینجا هم جایی دارند، هر گروه از «تنظیمات ربات» یک رکورد، با هشدار چیزهایی که خاموش، در نزدیک‌ترین حد، یا اصلا
  نیامده‌اند؛
- کلاس `Tutorials`: راهنماهای «📚 آموزش» آن (و لینک اپلیکیشن‌های MirzaBot)، بدون فایل‌هایشان؛
- کلاس `Tickets`: گفتگوهای پشتیبانی (`support_message`)، برای هر کد پیگیری مشتری یکی، با تعداد آن‌هایی که هنوز منتظر پشتیبانی‌اند.

هر ربات migrator، `Panels` (ردیف‌های `marzban_panel` از راه `LinePanels`: کانکتور هر نوع و راه ورودش) و `Catalog` (محصول‌ها به شکل پلن با `Twins`، و چیزی که با
هر کدام فروخته شده، یک `Sold`) خودش را دارد. **MirzaBot** (`Migrators/MirzaBot`) همه نسخه‌ها را از شاخه قدیمی 5.x تا 0.9.3 و بعدش می‌خواند؛ جدول‌هایش در 0.9.3
حروف بزرگشان را از دست دادند و `Names` هر دو شکل را می‌خواند. **Faoxima** (`Migrators/Faoxima`) نسخه‌های 1.x آن است. هیچ‌کدام نسخه‌شان را در دیتابیس نگه نمی‌دارند.
درایور یک انشعاب دیگر همین سه و تست‌هایش را می‌نویسد و نشانه‌هایش را به <code dir="ltr">recognize()</code> خویشاوندانش یاد می‌دهد.

## منبع نرخ ارز

جایی که «نرخ ارز» نرخ را از آن می‌خواند ([ساختار داخلی: نرخ ارز](Internals-Rates.md#منبع‌ها)): API عمومی یک صرافی یا سایت قیمت، یا عدد خود مالک
(`manual`). فقط `Rates\Services\RateUpdater` از آن می‌پرسد (کار «به‌روزرسانی نرخ ارز»، و «دریافت دوباره» و «تست» مالک)، نه درخواست مشتری.

1. **درایور**: `app/Modules/Rates/Drivers/<Name>Source.php`، که `Rates\Contracts\RateSource` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code>: نامی که زنجیره یک ارز (<code dir="ltr">currencies.&lt;CODE&gt;.sources</code>) و وضعیت سلامت منبع با آن می‌شناسندش؛
   - متد <code dir="ltr">describe()</code>: برچسب و توضیح فارسی، یادداشت‌ها، فرم (آدرسی که از آن پرسیده می‌شود، مثل `base_url` در tgju؛ بیشترشان ندارند) و
     trait `sides`: `RateSide`هایی که می‌دهد؛
   - متد <code dir="ltr">symbols()</code>: نماد هر ارز فهرست در این منبع، مگر مالک چیز دیگری بنویسد (`USDT` با `USDTTMN`)، فقط برای ارزهایی که بازارشان را
     دارد؛
   - متد <code dir="ltr">quotes($values, $symbols)</code>: یک پاسخ، با درخواست‌هایی که <code dir="ltr">Drivers\RateHttp::get()</code> می‌فرستد (تایم‌اوت
     کوتاه، بدون ریدایرکت، پاسخ محدود، User-Agent عمومی). برای هر ارز <code dir="ltr">$symbols</code> که قیمت داده یک `RateQuote`، **به تومان برای هر
     واحد**: ریال همین‌جا بر ده تقسیم می‌شود، و قیمت به تتر یا دلار در تتر یا دلار به تومان همان پاسخ ضرب می‌شود (بازار ثابت خودش، با `via`). هر سمت یک متن
     عددی مثبت است و ارزی که واحدش را نمی‌شناسد نمی‌آید. اگر برای هیچ‌کدام قیمتی نداشت، در دسترس نبود یا پاسخش از سقف گذشت، `RateSourceException` می‌دهد.
     محدودیتی که خود منبع بگوید (`Retry-After`) برای اجراهای بعدی نگه داشته می‌شود.
2. **ثبت** در `bootstrap/container.php`: <code dir="ltr">$c-&gt;get(&lt;Name&gt;Source::class)</code> را به `rates.drivers` اضافه کنید. برای اینکه در زنجیره
   پیش‌فرض یک ارز باشد، در `RateSettings::CHAIN` نامش را بیاورید (پیش‌فرض نوبیتکس، والکس و Sarfe است، هر کدام که بازار آن ارز را دارد).
3. **پنل‌ها** فرمش را از روی توضیحش می‌کشند (`DriverFields` در کارت منبع‌های صفحه نرخ ارز)، و صفحه منبع‌های ربات فیلدهایش را یکی‌یکی می‌پرسد. API تنظیمات
   مقدارهایش را به شکل map با نام فیلد می‌گیرد (<code dir="ltr">sources.&lt;key&gt;</code>)، پس شکل درخواست تازه‌ای لازم نیست؛ فرمش را در توضیح `sources` در
   `RatesSettingsRequest` بنویسید.
4. **تست‌ها**: پاسخ واقعی‌اش در <code dir="ltr">tests/Fixtures/rates/</code>، که `tests/Support/FakeRates` می‌دهدش، و caseهایش در
   `tests/Unit/Rates/RateSourcesTest`: واحد هر قیمت در پاسخ واقعی، بازاری که نیست یا بسته است، شکست، و سقف پاسخ. `DriverFormsTest` این خانواده را نمی‌سنجد.

</div>
