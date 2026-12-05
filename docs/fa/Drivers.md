[English](../Drivers.md)

<div dir="rtl" lang="fa">

# درایورها

آنچه فروشگاه از راه دیگران انجام می‌دهد یک **درایور** از یک خانواده است: پنل VPN که روی آن می‌فروشد، روشی که با آن
پول می‌گیرد، دیتابیسی که روی آن اجرا می‌شود، راهی که ایمیل‌هایش فرستاده می‌شوند، راهی که کدهای ورودش با پیامک فرستاده
می‌شوند، کپچایی که فرم‌های یک وب‌سایت می‌پرسند، ربات دیگری که یک انتقال فروشگاه را از آن می‌آورد. همه خانواده‌ها روی یک هسته کوچک بنا شده‌اند، پس یک درایور تازه یعنی یک کلاس، ثبت آن و شکل درخواستش — پنل‌ها
فرمش را از روی توصیف آن رسم می‌کنند، بدون هیچ کدی از آن خودشان، جز جایی که یک خانواده در ادامه چیز دیگری بگوید.

| خانواده | interface | رجیستری (`bootstrap/container.php`) | محل | امروز | کد پنل برای درایور تازه |
|---|---|---|---|---|---|
| پنل‌های VPN | `Providers\Contracts\PanelDriver` (و کلاینتش، `ProviderInterface`) | `panel.drivers` | <code dir="ltr">app/Modules/Providers/Drivers/&lt;Name&gt;/</code> | `3x-ui`، `pasarguard`، `hmpanel`، `marzban`، `rebecca`، `remnawave`، `nxpanel`، `hiddify`، `s-ui` | هیچ |
| درگاه‌های پرداخت | `Payments\Contracts\GatewayDriver` (و درگاهش، `GatewayInterface`) | `payment.drivers` | <code dir="ltr">app/Modules/Payments/Drivers/&lt;Name&gt;/</code> | `wallet`، `outside` (پرداخت بیرون از فروشگاه)، `manual` (کارت به کارت)، `cubepay`، `zarinpal`، `atlaspay`، `abangateway`، `plisio`، `aqayepardakht`، `variza`، `bluepal`، `rialit`، `rikhtam`، `nowpayments` | یک آیکون |
| دیتابیس‌ها | `Core\Database\Drivers\DatabaseDriver` | `database.drivers` | <code dir="ltr">app/Core/Database/Drivers/</code> | `mysql`، `sqlite` | هیچ |
| ایمیل | `Core\Mail\MailDriver` | `mail.drivers` | <code dir="ltr">app/Core/Mail/Drivers/</code> | `smtp`، `native`، `resend` | هیچ |
| پیامک | `Core\Sms\SmsDriver` | `sms.drivers` | <code dir="ltr">app/Core/Sms/Drivers/</code> | `ippanel` | هیچ |
| کپچاها | `Core\Captcha\CaptchaDriver` | `captcha.drivers` | <code dir="ltr">app/Core/Captcha/Drivers/</code> | `turnstile`، `altcha` | هیچ |
| درایورهای انتقال (migrator) | `Imports\Contracts\Migrator` | `import.migrators` | <code dir="ltr">app/Modules/Imports/Migrators/&lt;Name&gt;/</code> | `faoxima`، `mirzabot` | هیچ |

کنار هسته، بدون فرم و رجیستری: جاهایی که واریزهای بانک از آن‌ها به فروشگاه می‌رسند («تایید خودکار واریز»)، هر کدام یک
`Payments\Deposits\Contracts\DepositSource` که بدنه درخواست فرستنده خودش را می‌خواند
(<code dir="ltr">app/Modules/Payments/Deposits/Sources/</code>، امروز `forapp` و `rikhtam`) و در
`Payments\Deposits\DepositSources` فهرست شده است — اپلیکیشن گوشی‌ای که پیامک را با کلید فروشگاه به Webhook مشترک
واریزها می‌فرستد (فوراپ، <code dir="ltr">find()</code> و <code dir="ltr">all()</code>)، یا ریختم، که با کلیدی از آن خودش
به آدرسی از آن خودش می‌فرستد (`Controllers\RikhtamWebhookController`، و طرف فروشگاه در
`Deposits\Services\RikhtamDeposits`).

## هسته

**فضای نام `App\Core\Drivers`** — هر درایور یک `Driver` است: <code dir="ltr">key()</code> آن (نامی که `config.php`،
یک ردیف یا یک درخواست با آن به درایور اشاره می‌کند) و <code dir="ltr">describe()</code>، که یک `Descriptor` است:
کلیدش، یک `label` و `description` فارسی، `notes` کوتاه (نسخه‌هایی که لازم دارد، محدودیت‌ها و نکته‌هایش)، `form` که از
ادمین می‌خواهد پرش کند، و `traits` — آنچه خانواده‌اش جدا از این‌ها درباره آن می‌گوید (`installable` یک دیتابیس، `sender`
یک درایور ایمیل، `kind` و `builtin` یک درگاه، `mark`، `vendor`، `docs_url` و قابلیت‌های یک کانکتور پنل، `mark` و `vendor` یک درایور انتقال). درایورهای یک
خانواده یک `Registry` هستند، بر اساس کلید، به ترتیبی که ثبت شده‌اند: دو درایور با یک کلید، وقتی کانتینر آن را می‌سازد،
یک `LogicException` است، و کلیدی که هیچ درایوری ندارد یک `UnknownDriverException` — اشتباه کد، یا اشتباه یک `config.php`
که دستی ویرایش شده، هرگز اشتباه یک درخواست.

**فضای نام `App\Core\Forms`** — فرم یک درایور یک `Form` از فیلدهای نوع‌دار است: `Text` (یک خط، یک مسیر یا چند خط)،
`Number`، `Amount`، `Numbers` (یک لیست کوتاه که به‌صورت متن تایپ می‌شود)، `Toggle`، `Choice`، `Secret`، `EmailAddress`
و `Url`. هر فیلد نامی دارد که یک صفحه آن را با آن می‌فرستد، **کلیدی که زیر آن نگه داشته می‌شود** — یک تنظیم
`config.php` (`DB_HOST`)، یک ستون یا یک کلید JSON از یک ردیف —، مقدار پیش‌فرضش، و یک `FieldSpec` که می‌گوید یک فرم
عمومی آن را چطور رسم کند: برچسبش، راهنمایش، placeholder، واحد، اینکه لاتین است یا نه (چپ به راست رسم می‌شود)، اینکه
زیر «تنظیمات پیشرفته» قرار می‌گیرد یا نه، گزینه‌های یک انتخاب، و `when` — فقط تا وقتی فیلدی پیش از آن یکی از مقدارهای
فهرست‌شده را دارد، نشان داده، خوانده و الزامی می‌شود. یک درایور می‌تواند فیلدی از آن خودش بیاورد — `CardNumber` درایور
کارت به کارت — که نوعش یکی از نوع‌های `Core\Forms\FieldType` است، که پنل‌ها رسم هر کدامشان را بلدند (`card`: در
گروه‌های چهارتایی، با صفحه‌کلید عددی گوشی). بعد:

- متد <code dir="ltr">Form::check()</code> یک ذخیره کامل را می‌خواند: هر فیلد بررسی می‌شود، و همه ردها یک‌جا، هر کدام
  زیر نام فیلد خودش و به زبان ادمین، پیش از اینکه چیزی نگه داشته شود؛ <code dir="ltr">checkSent()</code> همین کار را برای
  یک ذخیره جزئی (یک `PATCH`) می‌کند. <code dir="ltr">values()</code> چیزی است که درایور با آن کار می‌کند — مقدار هر فیلد
  که از روی آنچه نگه داشته شده خوانده می‌شود، و مقداری که فیلد ردش می‌کرد به‌صورت پیش‌فرضش — و
  <code dir="ltr">present()</code> چیزی که یک صفحه نشان می‌دهد.
- یک `Secret` هرگز دوباره نشان داده نمی‌شود: صفحه فقط می‌فهمد که آیا یکی نگه داشته شده، و راهنمایی می‌گیرد که چیز
  زیادی را لو نمی‌دهد — ۴ کاراکتر آخر رمزی که دست‌کم ۱۲ کاراکتر دارد، وگرنه فقط نقطه‌ها (`Secret::KEPT`)، و با
  <code dir="ltr">hint: Secret::hidden()</code> (یک رمز عبور، یک رمز ورود دومرحله‌ای) فقط نقطه‌ها، هر طولی که داشته باشد.
  اگر خالی بماند، همان مقدار نگه‌داشته‌شده را نگه می‌دارد، و `clear_<name>: true` آن را خالی می‌کند. با `missing`، فرمی
  که بدون آن بماند رد می‌شود. با `boundTo`، به فیلدهای دیگری وابسته است — آدرس یک سرور، راهی که درخواست تا آنجا می‌رود،
  حساب روی آن — و وقتی یکی از آن‌ها تغییر کند، فیلد خالی دیگر رمز ذخیره‌شده را نگه نمی‌دارد: ذخیره با متن `moved` رد
  می‌شود، تا رمز عبور نگه‌داشته‌شده هرگز به جایی، یا از راهی، فرستاده نشود که برای آن داده نشده بود.
- متد <code dir="ltr">describe()</code> هر فیلد را برای پنل‌ها بیرون می‌نویسد (`DriverDescription.fields` در API:
  نوعش، متن‌هایش، اینکه الزامی است، محرمانه است، به کدام فیلدها وابسته است، پیشرفته است، گزینه‌هایش، `when`، حدها و
  پیش‌فرض).

**پنل‌ها** هر درایوری را فقط از روی همین توصیف رسم می‌کنند: `resources/panel/src/components/driver-form` —
`DriverFields` (هر فیلد بر اساس نوعش، قاعده‌های `when`، بخش تاشوی پیشرفته، و برای رمزی که برای آدرسی نگه داشته شده
که تغییر کرده، متن خود سرور که می‌گوید دوباره تایپش کنید، پیش از اینکه چیزی فرستاده شود)، `DriverPicker` (درایورهای
یک خانواده با نامشان، و توصیف درایور انتخاب‌شده زیر آن) و `draft.ts` (پیش‌نویسی که فرم از آن شروع می‌کند، و آنچه
می‌فرستد).

**در API**، درخواست هر خانواده به‌صورت یک `oneOf` توصیف می‌شود، با یک شکل بسته برای هر درایور، در
`resources/api/openapi.yaml` — تا درخواست دقیقا با فیلدهای درایور خودش سنجیده شود — و
`tests/Unit/Drivers/DriverFormsTest` هر شکل را با فرم درایورش تطبیق می‌دهد، در هر دو جهت: همان فیلدها، همان فیلدهای
الزامی، یک شکل برای هر درایور ثبت‌شده و برای هیچ چیز دیگر. این تست درخواست‌های دیتابیس، ایمیل، پیامک، کانکتور پنل، روش
پرداخت و کپچا را پوشش می‌دهد، و فهرست نوع‌های فیلد و کپچاهای توصیف را با فهرست‌های کد تطبیق می‌دهد. پس از ویرایش توصیف،
`pnpm api:types` نوع‌های پنل‌ها را دوباره می‌سازد.

**متن‌ها** — برچسب، توصیف، یادداشت‌ها، راهنماها و ردهای یک درایور — فارسی‌اند، به همان شیوه‌ای که در بقیه کد نوشته
می‌شود ([مشارکت](Contributing.md#زبان)): پنل‌ها آن‌ها را همان‌طور که هستند نشان می‌دهند.

## کانکتور پنل VPN

پنلی که فروشگاه روی آن می‌فروشد. این قرارداد عمدا به هیچ پنلی وابسته نیست: کانکتور تازه به هیچ ویرایشی بیرون از پوشه
خودش نیاز ندارد، جز ثبتش و شکل درخواستش.

1. **درایور** — `app/Modules/Providers/Drivers/<Name>/<Name>Driver.php`، که `PanelDriver` را پیاده‌سازی می‌کند، یک
   تعریف بدون وضعیت (stateless):
   - متد <code dir="ltr">key()</code> — آنچه `servers.driver` نگه می‌دارد (`3x-ui`، `pasarguard`)؛
   - متد <code dir="ltr">describe()</code> — کارت انتخاب‌گر افزودن سرور: برچسب، یک توصیف، `notes` (نسخه‌هایی که پشتیبانی
     می‌کند)، و `traits`: `PanelDriver::MARK` (دو حرفی که کارت با آن‌ها رسم می‌شود)، `VENDOR`، `DOCS`، به‌علاوه
     <code dir="ltr">$this-&gt;capabilities()-&gt;traits()</code>. فرمش اتصال سرور است، که از فهرست‌هایی ساخته می‌شود
     که همه کانکتورها در آن شریک‌اند:
     <code dir="ltr">Support\PanelConnection::address(hint, placeholder, pages, pagesRefusal)</code> (آدرس پنل، که
     صفحه‌های خود پنل را که کانکتور شما نام می‌برد رد می‌کند — <code dir="ltr">/panel</code> در 3X-UI،
     <code dir="ltr">/dashboard</code> در PasarGuard)، بعد
     <code dir="ltr">...Support\PanelCredentials::fields(token, tokenHint, tokenPattern, tokenMismatch, loginHint)</code>
     (یک توکن API، یا نام کاربری و رمز عبور یک ادمین — با `loginHint` برابر `null` فقط توکن عرضه می‌شود)، بعد فیلدهای خودش — فیلدی که فقط برای روش رمز عبور است
     `when: PanelCredentials::WITH_PASSWORD` می‌گیرد، و یک رمز <code dir="ltr">boundTo: PanelConnection::bound()</code>
     (آدرس پنل با origin آن، هاست و پورت پراکسی، و بررسی TLS؛ خاموش کردن پراکسی چیزی را عوض نمی‌کند) با `moved`ی که با
     `PanelConnection::MOVED` شروع می‌شود —، بعد <code dir="ltr">...PanelConnection::options(subscriptionHint, subscriptionPlaceholder)</code> (TLS، timeout،
     آدرسی دیگر برای لینک‌های اشتراک، و پراکسی SOCKS5 که ممکن است پنل از راه آن در دسترس باشد، زیر «تنظیمات
     پیشرفته»). هر فیلد زیر کلیدش نگه داشته می‌شود: یک ستون از `servers` (`api_token`، `username`، `password`،
     `totp_secret`، <code dir="ltr">proxy_\*</code> …)، یا <code dir="ltr">meta.&lt;name&gt;</code> برای فیلدی که ستونی
     ندارد — کانکتور به هیچ ستونی از آن خودش نیاز ندارد. فیلدهای خود سرور (نام، ظرفیت، یادداشت‌ها و کلید روشن/خاموش آن)
     مال `ServerService` هستند، دور فیلدهای شما؛
   - متد <code dir="ltr">capabilities()</code> — یک `DTO\Capabilities`: `inbounds` (کلاینت‌ها روی اینباندهایی قرار
     می‌گیرند که مالک فروشگاه انتخاب می‌کند؛ بدون آن، سرور یکجا فروخته می‌شود)، `linkRotation` (اطلاعات ورود یک
     کلاینت، و در نتیجه لینکش، می‌تواند عوض شود — وگرنه «تغییر لینک» در کار نیست) و `ipLimit` (پنل کلاینت را به
     `ClientSpec::$ipLimit` محدود می‌کند — وگرنه «کاربر اضافه» روی آن فروخته نمی‌شود)، و `names` (یک
     `DTO\ClientNameRule`: طول، کاراکترها و جداکننده‌هایی که پنل در نام یک کلاینت می‌پذیرد — به‌طور پیش‌فرض هر چیزی؛
     فروشگاه نام‌های خودش را با آن جور می‌کند و نامی را که تایپ شده و پنل نمی‌پذیرد رد می‌کند)، `oneInbound` (هر کلاینت فقط
     در یک اینباند است، مثل کاربر Rebecca در یک سرویس: سرور هر بار از یکی می‌فروشد)، `wholeDayTerms` (پنل مدت منتظر اولین
     اتصال را روز کامل و رو به بالا گرد‌شده نگه می‌دارد و مهلت‌هایش دقیق است — مال S-UI) و `wholeDays` (مهلت‌ها را هم روز کامل
     نگه می‌دارد — مال Hiddify؛ `wholeDayTerms` را هم در بر دارد): ویرایشی که پاسخش هرگز نرسید وقتی انجام‌شده حساب می‌شود
     که پنل مدت منتظر را تا یک روز بلندتر نشان بدهد، یا مدتی را که در این فاصله شروع شده به اندازه روزهای کاملش از لحظه‌ای که
     درخواست در راه بود (با `wholeDays` تا یک روز دیرتر از آن هم، شمرده از روز اولین اتصال)، و با `wholeDays` پایانی را که
     فرستاده شده کمتر از یک روز دیرتر (<code dir="ltr">ProvisioningService::tookTerm()</code>). کانکتوری که
     <code dir="ltr">servesSubscriptions()</code> آن می‌تواند false بدهد `noLinks` را می‌گذارد: چرا پنلش لینکی نمی‌دهد و
     مالک آن وقت چه کند، یک جمله که فروشگاه هر جا این را بگوید می‌گوید — دلیل سرور، فروش ردشده، بررسی، ربات (مال 3X-UI و
     Hiddify؛ ویژگی `no_links` توضیح کانکتور). آنچه یک کانکتور ادعا نکند، فروشگاه ارائه نمی‌دهد؛
   - متد <code dir="ltr">connect(Server, PanelHttp)</code> — کلاینت پنل یک سرور، که روی
     <code dir="ltr">PanelConnection::of($server)</code> و <code dir="ltr">PanelCredentials::of($server)</code> ساخته
     می‌شود. <code dir="ltr">ProviderRegistry::forServer()</code> آن را تا وقتی اتصال سرور همان بماند پنج دقیقه نگه
     می‌دارد، تا Session یا توکنی که برایش وارد شده به فراخوانی‌های بعدی هم برسد.
2. **کلاینت** — <code dir="ltr">&lt;Name&gt;Provider.php</code>، که `Providers\Contracts\ProviderInterface` را
   پیاده‌سازی می‌کند: <code dir="ltr">testConnection()</code>، <code dir="ltr">status()</code>،
   <code dir="ltr">listInbounds()</code>، <code dir="ltr">servesSubscriptions()</code>، <code dir="ltr">createClient()</code>،
   <code dir="ltr">updateClient()</code>، <code dir="ltr">rotateClientCredentials()</code>،
   <code dir="ltr">setClientEnabled()</code>، <code dir="ltr">deleteClient()</code>، <code dir="ltr">findClient()</code>،
   <code dir="ltr">listClients()</code>، <code dir="ltr">findClientByLink()</code>،
   <code dir="ltr">resetClientTraffic()</code>. کلاینت‌ها به‌صورت یک `ClientSpec` وارد می‌شوند (نام، سقف حجم،
   یک `Expiry` — شمرده‌شده از اولین اتصال، ثابت، یا هرگز —، یک محدودیت IP، شناسه تلگرام یا هیچ، یک کامنت، و `enabled`: هم
   <code dir="ltr">createClient()</code> و هم <code dir="ltr">updateClient()</code> کلاینت را همان‌طور که این فیلد
   می‌گوید روشن یا خاموش می‌گذارند — سرویسی که در حالت خاموش منتقل شده روی سرور تازه‌اش خاموش ساخته می‌شود؛ پنلی که
   کاربر را فقط روشن می‌سازد، همان‌طور که PasarGuard می‌سازد، کاربر تازه را فورا خاموش می‌کند، و اگر این کار رد شود
   کاربر را پس می‌گیرد) و به‌صورت یک `ClientInfo` بیرون می‌آیند (نام، روشن بودن، شمارنده‌ها، سقف حجم، انقضا، لینک
   اشتراک، حضور، محدودیت IP که پنل نگه می‌دارد یا هیچ — همگام‌سازی آن را روی سرویس کپی می‌کند)؛
   <code dir="ltr">findClientByLink()</code> می‌گوید یک `DTO\ClientLink` — توکن‌های یک لینک اشتراک، یا اطلاعات ورود یک
   کانفیگ — مال کیست، برای کاربری که کلاینتی را که دستی ساخته شده مال خودش اعلام می‌کند
   ([افزودن سرویس با لینک](Service-Claims.md)): هر چه لینک‌های پنل شما با خود دارند را تطبیق دهید، و هرگز به توکنی که
   خودتان نمی‌توانید تایید کنید اعتماد نکنید — PasarGuard توکن‌هایش را امضا می‌کند، پس کانکتور آن به جای خواندن توکن،
   از مسیر اشتراک خود پنل (<code dir="ltr">…/{token}/info</code>) می‌پرسد توکن مال کدام کاربر است؛ اینباندها
   `InboundInfo` هستند با یک `key` مبهم (opaque) که کانکتور شما می‌فهمد. آنچه یک پنل نمی‌تواند پاسخ دهد یک `null` روی
   DTO است، یا یک `UnsupportedOperationException` (<code dir="ltr">status()</code>، <code dir="ltr">listClients()</code>
   — آن‌وقت همگام‌سازی کلاینت به کلاینت می‌پرسد —، <code dir="ltr">rotateClientCredentials()</code>). با پنل از راه
   `Support\PanelHttp` حرف بزنید، تنها کلاینت خروجی فروشگاه، با قاعده TLS اتصال، timeoutها و پراکسی SOCKS5، بدون دنبال
   کردن ریدایرکت‌ها — هرگز کلاینت دیگری، که پراکسی سرور را دور می‌زند؛ این کلاینت پاسخی را هم که API نیست می‌خواند
   (<code dir="ltr">PanelHttp::redirected()</code>، <code dir="ltr">notTheApi()</code>)، و `Support\Raw` JSON پنل را که
   نوع‌هایش دقیق نیست می‌خواند.
3. **خطاهایش** exceptionهای نوع‌دار `Providers\Exceptions` هستند: `ConnectionException` (ساخته‌شده با
   <code dir="ltr">fromTransport()</code>: DNS، رد شدن اتصال، timeout، TLS، پراکسی — هرگز با تکرار آدرس پنل یا اطلاعات
   ورود پراکسی؛ <code dir="ltr">withHint()</code> راه چاره پنل شما را برای علتی که فقط خودش می‌شناسد اضافه می‌کند، مثل
   راهنمای Remnawave برای درخواستی که بی‌جواب رها می‌کند)، `AuthenticationException` (سازنده‌های نام‌دارش: توکن جاافتاده یا ردشده، scope جاافتاده، ورود ردشده، کد
   ورود دومرحله‌ای، Session، توکن CSRF)، `UnexpectedResponseException` (مسیر پایه اشتباه، ریدایرکت، HTML به‌جای API)،
   `NotFoundException` (کلاینتی که پنل ندارد — هرگز مسیری که پنل ندارد)، `UnsupportedOperationException`، و یک زیرکلاس
   `PanelApiException` از آن خودتان برای «پنل نه گفت، چون …» — خطایی با `httpStatus` برابر 403 از
   <code dir="ltr">findClient()</code> (کاربر ادمینی دیگر، روی پنلی که ادمینش فقط کاربرهای خودش را می‌بیند) برای فروشگاه یعنی
   نام گرفته شده، و کلاینت تازه نام بعدی را می‌گیرد — وقتی <code dir="ltr">hidesAnothersClient()</code> آن بگوید رد یعنی
   کاربر ادمینی دیگر: به‌طور پیش‌فرض هر 403؛ اگر پنل شما برای دسترسی‌ای که ادمینش ندارد هم 403 می‌دهد آن را بازنویسی کنید،
   همان‌طور که PasarGuard و Rebecca می‌کنند (فقط «You're not allowed» آن‌ها کاربر دیگری را پنهان می‌کند). ردی برای دسترسی‌ای که
   ادمین ندارد آن‌وقت فروش را همان لحظه ناموفق می‌کند. خطایی با `httpStatus` برابر 409 از <code dir="ltr">createClient()</code>
   («already exists» پنل) بدون پرسیدن از پنل نام گرفته‌شده است — پنلی که ممکن است کاربر ادمینی دیگر را پنهان کند، همان‌طور که
   PasarGuard 5 از ادمینی که فقط به کاربرهای خودش محدود است پنهان می‌کند. ردی که کل سرور را از کار می‌اندازد، نه فقط همان
   درخواست را، این را با <code dir="ltr">unavailable()</code> می‌گوید (429 در HMPanel، ادمین PasarGuard که همه دسترسی‌اش بسته
   است): روی سرور ثبت می‌شود و سرور مدتی کنار گذاشته می‌شود. به آن‌هایی که یک تنظیم قابل اصلاح را توصیف می‌کنند یک
   `hint` به زبان خود پنلتان (منوهایش، صفحه‌هایش) بدهید: `ProviderErrorPresenter` هر خطا را برای مالک فروشگاه، که
   سرورها را اداره می‌کند، شرح می‌دهد، و برای هر کس دیگری با یک کلمه ساده. نوشتنی که کلاینت را در پاسخ برمی‌گرداند
   (<code dir="ltr">createClient()</code>، <code dir="ltr">updateClient()</code>،
   <code dir="ltr">rotateClientCredentials()</code>) و *بعد از* اینکه پنل آن را پذیرفت شکست می‌خورد — خواندن کلاینت که
   پس از آن می‌آید شکست می‌خورد — خطایش را با علامت <code dir="ltr">-&gt;afterWrite()</code> پرتاب می‌کند
   (<code dir="ltr">ProviderException::afterWrite()</code>): آن‌وقت <code dir="ltr">mayHaveBeenDone()</code> آن true
   است، پس فروشگاه از پنل می‌پرسد کلاینت در چه وضعی است، به‌جای اینکه نوشتن را انجام‌نشده بگیرد و دوباره انجامش دهد. برعکس،
   خواندنی که <code dir="ltr">createClient()</code> شما *پیش از* نوشتنش انجام می‌دهد (بررسی نام، مسیر لینک پنل) و تایم‌اوت
   می‌شود نوشتنی نیست که شاید انجام شده باشد: آن را با علامت <code dir="ltr">-&gt;beforeWrite()</code> پرتاب کنید، تا فروشگاه
   دنبال کلاینتی نگردد — کاربری با همان نام که از قبل روی پنل است مال فروشگاه نیست.
4. **ثبت آن** در `bootstrap/container.php`: <code dir="ltr">$c-&gt;get(&lt;Name&gt;Driver::class)</code> را به
   `panel.drivers` اضافه کنید.
5. **توصیف درخواست‌هایش** در `resources/api/openapi.yaml`: یک `Server<Name>Request` در `oneOf` مربوط به `ServerRequest`
   — `driver` با کلید شما به‌عنوان تنها مقدارش، <code dir="ltr">&lt;&lt;: \*serverFormProperties</code>، و فیلدهای
   خودتان، هر رمز با <code dir="ltr">clear_&lt;name&gt;</code> خودش — و یک `Server<Name>TestRequest` (همان، همراه `id`)
   در `oneOf` مربوط به `ServerTestRequest`. بعد `pnpm api:types`.
6. **پنل‌ها** به هیچ چیز نیاز ندارند: کارت انتخاب‌گر از توصیف و traitهای شما می‌آید، و فرم از `DriverFields`.
7. **تست‌ها**:
   - فایل `tests/Unit/Providers/<Name>/<Name>DriverTest.php` — کارتش، همه فیلدهای ردشده که یک‌جا گزارش می‌شوند، قاعده
     آدرس، رمز ذخیره‌شده‌ای که تا وقتی آدرس روی همان هاست بماند نگه داشته می‌شود و وقتی آدرس به هاست دیگری برود، پراکسی
     روشن شود یا بررسی TLS تغییر کند رد می‌شود (مثل `PasarGuardDriverTest`)؛
   - تست‌های client و provider در برابر پنل فیک — <code dir="ltr">$this-&gt;panelHttp()</code>
     (`tests/Support/FakePanel`: پاسخ‌ها را با <code dir="ltr">ok()</code>، <code dir="ltr">fail()</code>،
     <code dir="ltr">raw()</code>، <code dir="ltr">refuse()</code> در صف بگذارید؛ آنچه فرستاده شده را با
     <code dir="ltr">calls()</code>، <code dir="ltr">request(i)</code>، <code dir="ltr">params(i)</code>،
     <code dir="ltr">options(i)</code> بخوانید) —، و وقتی پنل توصیفی از API خود منتشر می‌کند، یک تست قرارداد که هر
     درخواستی را که کلاینت شما به آن می‌فرستد با آن توصیف تطبیق می‌دهد (همان‌طور که `ThreeXuiContractTest` با
     `tests/Fixtures/3x-ui-openapi.json` می‌کند)؛
   - یک تست feature از راه API سرورها و یک فروش (مثل `PasarGuardConnectorTest`)؛
   - و بعد `DriverFormsTest` خودش شکل‌های درخواست شما را با فرمتان تطبیق می‌دهد.
8. **امتحانش کنید** روی یک پنل واقعی از یک شل:
   <code dir="ltr">php bin/console panel:probe &lt;key&gt; &lt;url&gt; -t &lt;token&gt;</code>
   ([دستورهای کنسول](Console-Commands.md)).

نه کانکتوری که وجود دارند:

- کانکتور **3X-UI** (`Drivers/ThreeXui`) نسخه v3 از API پنل را هدف می‌گیرد: `ThreeXuiClient` (یک توکن API به‌صورت
  Bearer، یا ورود با کوکی — توکن CSRF دوباره فرستاده می‌شود، و وقتی رمزی نگه داشته شده یک کد TOTP هم —، که پس از یک رد
  یک بار دوباره وارد می‌شود)، `ThreeXuiApi` (یک متد برای هر اندپوینتی که فروشگاه صدا می‌زند)، `ThreeXuiProvider`.
  مدتی که از اولین اتصال شمرده شود همان «expire on first use» خود پنل است.
- کانکتور **PasarGuard** (`Drivers/PasarGuard`، 3.1+): `PasarGuardClient` (یک کلید API، 5.1+، یا نام کاربری و رمز عبور
  یک ادمین که با توکنی معاوضه می‌شود که کلاینت نگه می‌دارد) و `PasarGuardProvider`. **گروه‌هایش** چیزی است که یک سرور
  می‌فروشد (کاربر فقط از راه گروه‌ها به اینباندها می‌رسد)، مدتی که از اولین اتصال شمرده شود همان *on hold* آن است، و
  محدودیت IP برای هر کاربر ندارد، پس تعداد دستگاه یک پلن آنجا اعمال نمی‌شود. نام کاربری ۳ تا ۱۲۸ حرف، رقم و
  <code dir="ltr">_ - . @</code> است، و هرگز دو تا از این نشانه‌ها کنار هم نمی‌آیند؛ کاربری که در یک ویرایش خاموش نگه داشته
  می‌شود `disabled` است با مدتش (کاربری که هنوز on hold است مدتش را برای روشن شدن دوباره نگه می‌دارد). API آن هم
  نمی‌تواند این مدت را پاک کند (۰ یعنی «بدون تغییر»، و مقدار منفی رد می‌شود)، و PasarGuard 5.1 به بعد هر کاربر خاموشی را که
  مدتی دارد با روشن شدن on hold می‌کند: سرویسی که فروشگاه می‌داند منتظر نیست — پایان ثابت دارد، یا پایانی ندارد — دوباره فعال
  می‌شود، تا هرگز مدت قدیمی‌اش را در اتصال بعدی روی پایانش شروع نکند. کاربر با <code dir="ltr">auto_delete_in_days: -1</code>
  ساخته می‌شود، تا پاک‌سازی خود پنل برای کاربرهای تمام‌شده (تنظیم cleanup در 5.6، و پیش از آن `USERS_AUTODELETE_DAYS`) هرگز
  حذفش نکند — PasarGuard روزهای خود کاربر را فقط هنگام ساختنش می‌گذارد —، و هر ویرایش
  <code dir="ltr">data_limit_reset_strategy: no_reset</code> را می‌فرستد. ریست حجم همان <code dir="ltr">POST …/reset</code> خود
  پنل است (پیش از 5.1 کاربر on hold را فعال می‌کند؛ ویرایشی که فروشگاه درست بعد از ریست می‌فرستد —
  <code dir="ltr">ProvisioningService::applyTerms()</code> — مدت منتظر را برمی‌گرداند). یادداشت تا ۵۰۰ کاراکتر PasarGuard کوتاه
  می‌شود. پاسخ 403 فقط وقتی نبود دسترسی است
  (<code dir="ltr">AuthenticationException::insufficientScope()</code>) که پنل به یک کلید API بگوید «Permission denied…»؛
  «your account has been disabled» ورود ردشده است؛ و بقیه <code dir="ltr">PasarGuardApiException::refused()</code> هستند، با
  راهنمایی برای آنچه کلمه‌های PasarGuard نام می‌برند — کاربر ادمینی دیگر («You're not allowed» در 3.x تا 4.x، تنها 403ی که
  <code dir="ltr">hidesAnothersClient()</code> آن true است: برای فروشگاه یعنی نام گرفته شده)، دسترسی‌ای که نقش ندارد، ادمینی که
  حجمش تمام شده، *Require template*، حدهای یک نقش، خواسته‌هایی که فروشگاه هرگز برآورده نمی‌کند (زمان انتظار on hold، محدودیت
  HWID)، گروهی که دیگر نیست. «Admin is limited — all access blocked» همان <code dir="ltr">unavailable()</code> است: سرور تا وقتی
  ادمین حجم بگیرد از کار افتاده است؛ «write actions blocked» فقط همان درخواست را رد می‌کند. از 5.0 ادمینی که نقشش فقط کاربرهای
  خودش را می‌خواند (نقش operator خود پنل) برای کاربر ادمین دیگر «User not found» می‌شنود: کلاینتی پیدا نمی‌شود، و نامی که با
  409 رد شود باز هم گرفته‌شده است (بالا). چنین نقشی ممکن است فقط <code dir="ltr">GET /api/groups/simple</code> را بخواند:
  <code dir="ltr">listInbounds()</code> با «Permission denied» به آن برمی‌گردد (شناسه و نام، هر گروه روشن — گروهی که روی پنل
  خاموش است دیده نمی‌شود، و توضیحات کارت می‌گوید آن را از پلن‌های سرور بردارید، وگرنه سرویس روی آن بدون کانفیگ ساخته می‌شود). لینکی که ادعا
  می‌شود به <code dir="ltr">…/{token}/info</code> خود پنل نشان داده می‌شود، زیر مسیر اشتراکی که از لینک یک کاربر خوانده می‌شود
  — اگر بیش از یک پوشه باشد، سه پوشه آخر، از بلندترین، با پرسیدن توکن خود همان کاربر امتحان می‌شوند. نسخه 5.6 مسیرهای
  مبتنی بر نام کاربری را برای حذف در 6.0 علامت زده (<code dir="ltr">/api/user/by-id</code> همان است که می‌ماند)؛ کانکتور هنوز
  از آن‌ها استفاده می‌کند.
- کانکتور **HMPanel** (`Drivers/HmPanel`، 2.5+)، پنلی بالای چند پنل 3x-ui: `HmPanelClient` (API کلید آن زیر
  <code dir="ltr">/api/v1</code>، با یک کلید <code dir="ltr">hmp_…</code> به‌صورت Bearer — تنها راه ورود: متد
  <code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint` فقط توکن را عرضه می‌کند) و `HmPanelProvider`. کلاینت
  با نامش از راه <code dir="ltr">/v1/clients/lookup</code> پیدا می‌شود و بعد با شناسه خود HMPanel صدا زده می‌شود، که
  کلاینت نگه می‌دارد؛ اینباندها مال پنل‌های 3x-ui آن هستند، با کلید <code dir="ltr">&lt;panel id&gt;:&lt;inbound id&gt;</code>،
  و فروشی روی اینباندهای دو پنل پیش از فرستادن رد می‌شود (هر کلاینت روی یک پنل است). مدت و محدودیت دستگاهش همان 3x-ui
  است که منتقل می‌شود (<code dir="ltr">ThreeXui\Support\ExpiryTime</code>). وضعیت ندارد (API کلیدش آمار هاست ندارد) و
  تغییر لینک هم ندارد؛ لینکی که ادعا می‌شود را خود پنل جستجو می‌کند و فقط با یکی از رازهای کلاینت — توکن، Sub ID یا
  UUID آن — حساب می‌شود، هرگز با نامش. کلید به‌طور پیش‌فرض در دقیقه 60 درخواست جواب می‌گیرد: پاسخ 429 خطای
  نوع `HmPanelApiException` است که پنل را دور از دسترس حساب می‌کند، پس سرور مدتی کنار گذاشته می‌شود.
- کانکتور **Marzban** (`Drivers/Marzban`، 0.8+): `MarzbanClient` (نام کاربری و رمز یک ادمین، تنها راه ورود — API آن
  کلید ندارد، پس فرمش فیلدهای رمز <code dir="ltr">PanelCredentials::fields()</code> است زیر یک انتخاب که فقط همین راه را
  عرضه می‌کند —، که در <code dir="ltr">POST /api/admin/token</code> با یک توکن Bearer معاوضه می‌شود) و `MarzbanProvider`.
  توکن از یک درخواست بیشتر عمر می‌کند: `MarzbanTokens` آن را در `storage/cache/panel-tokens` (همان `panel.tokens` کانتینر)
  نگه می‌دارد، رمزنگاری‌شده با `APP_KEY`، در فایلی که نامش هش کلیددار (<code dir="ltr">Encrypter::mac()</code>) همه
  چیزهایی است که توکن برایشان صادر شده — سرور ذخیره‌شده، آدرس پنل، پراکسی و بررسی TLS، نام کاربری و رمز —، تا فاصله‌ای پیش
  از `exp` که JWT آن نام می‌برد: ۱۰ دقیقه، یا یک‌دهم عمرش وقتی کوتاه‌تر باشد (عمر یک‌روزه، وقتی چیزی نام نمی‌برد)؛ پاسخ 401
  آن را کنار می‌گذارد و یک بار دیگر وارد می‌شود. پنل Marzban هر ورود را به ادمین‌های تلگرامش گزارش می‌دهد، پس فروشگاه کم
  وارد می‌شود؛ سروری که پیش از ذخیره امتحان می‌شود، توکنش را فقط برای عمر همان کلاینت نگه می‌دارد. اینباندها مال تنظیمات
  Xray هستند، با تگشان به‌عنوان کلید (<code dir="ltr">GET /api/inbounds</code> آن‌ها را بر اساس پروتکل فهرست می‌کند): کاربر
  با یک proxy از هر پروتکلی که اینباندهایش دارند ساخته می‌شود، تنظیماتش برای ساختن به پنل سپرده می‌شود، همراه تگ‌ها بر اساس
  پروتکل (که Marzban آن‌ها را به شکل اینباندهایی از همان پروتکل‌ها نگه می‌دارد که کاربر از آن‌ها کنار گذاشته شده، پس اینباندی
  که بعدا اضافه شود به او هم می‌رسد) — تگی که پنل ندارد، پیش از فرستادن هر چیزی یک `MarzbanApiException` است، و رد خود پنل
  برای اینباندی که دیگر نیست یا پروتکلی که خاموش است راهنمای «Core Settings» را دارد
  (<code dir="ltr">MarzbanApiException::refused()</code>). کاربر با <code dir="ltr">auto_delete_in_days: -1</code> ساخته
  می‌شود، تا پاک‌سازی خود پنل برای کاربرهای تمام‌شده (`USERS_AUTODELETE_DAYS`) هرگز حذفش نکند — API این را فقط هنگام ساختن
  کاربر می‌گذارد. مدتی که از اولین اتصال شمرده شود *on hold* آن است (`on_hold_expire_duration`)، و مهلت، `expire` آن (۰ یعنی
  هیچ)؛ کاربر فقط فعال یا on hold ساخته می‌شود، پس کاربری که خاموش خواسته شده ساخته و بعد `disabled` می‌شود — و اگر آن رد شود،
  دوباره حذف می‌شود. هر ویرایش و روشن و خاموش کردن اول کاربر را می‌خواند و `next_plan` او را پس می‌فرستد (ویرایش Marzban next
  plan را که فرستاده نشود برمی‌دارد)؛ ویرایش <code dir="ltr">data_limit_reset_strategy: no_reset</code> را می‌فرستد (حجم یک
  بار در هر دوره است، هر ریستی که کاربر پذیرفته‌شده داشت)، و روشن کردنی که برگشت به on hold نیست `data_limit` و `expire` کاربر
  را هم می‌فرستد، که <code dir="ltr">update_user</code> همان لحظه می‌سنجد (limited یا expired)، جایی که `active` تنها منتظر
  بررسی بعدی پنل می‌ماند. API آن نمی‌تواند مدت on hold را پاک کند (۰ را «بدون تغییر» می‌خواند)، پس ویرایشی که مدت منتظری را
  عوض می‌کند، مدتی را که روی کاربر مانده با <code dir="ltr">-1</code> می‌پوشاند، که Marzban آن را هیچ می‌خواند؛ مدتی روی کاربر خاموش بدون مهلت منتظر
  خوانده می‌شود، همان‌طور که خود پنل می‌خواند. حذف اول کاربر را می‌خواند: کاربری که مال هیچ ادمینی نیست (`admin` برابر null —
  ساخته‌شده با ادمین sudo فایل <code dir="ltr">.env</code>، یا ادمینش حذف شده) پیش از حذف خاموش می‌شود، چون Marzban 0.8.2 تا 0.8.4 چنین کاربری را
  از دیتابیسش حذف می‌کند و بعد پیش از برداشتنش از Xray با خطای 5xx ناموفق می‌شود (issue شماره 1634 آن)؛ خطای 5xx که بعدش
  کاربر دیگر نباشد (یک `NotFoundException` در خواندن دوباره) یعنی حذف انجام شده. ریست حجم وضعیت کاربر را همان‌طور که بود
  برمی‌گرداند — ریست خود Marzban کاربر on hold را فعال و بی‌پایان می‌کند، و در 0.8.x کاربر خاموش را هم فعال (یک آزمون وضعیت
  اشتباه، که در شاخه توسعه منتشرنشده آن درست شده). محدودیت IP برای هر کاربر ندارد؛ نام کاربری ۳ تا ۳۲ از <code dir="ltr">A-Za-z0-9_</code> است (Marzban بعد از سه تا از
  این‌ها <code dir="ltr">- . @</code> را هم می‌گیرد، که نام‌های فروشگاه بدون آن‌ها هستند)؛ تغییر لینک `revoke_sub` است. لینک
  همان `subscription_url` است، کامل‌شده روی آدرس پنل؛ لینکی که ادعا می‌شود به <code dir="ltr">…/{token}/info</code> خود پنل
  نشان داده می‌شود — مسیر اشتراک از روی لینک یک کاربر پیدا می‌شود، و وقتی بیشتر باشد سه پوشه آخر پیش از توکن امتحان
  می‌شوند —، حداکثر سه بخش لینک، هر کدام ۱۵ کاراکتر یا بیشتر؛ و اطلاعات ورود یک کانفیگ با proxyهای کاربرها تطبیق داده
  می‌شود. وضعیت از <code dir="ltr">/api/system</code> و <code dir="ltr">/api/core</code> می‌آید، بدون دیسک و آپتایم. پنل یک
  ادمین sudo هر صفحه ۵۰۰ کاربر فهرست می‌شود، حداکثر ۱۰۰ صفحه (بیشتر از آن، `UnsupportedOperationException`: همگام‌سازی
  کلاینت به کلاینت می‌پرسد)؛ پنل ادمین دیگر هرگز — فقط کاربرهای خودش را می‌بیند —، پس همگام‌سازی و انتقال سرویس به سرویس
  می‌پرسند، و کاربر ادمینی دیگر یک 403 است با راهنمای وصل شدن با ادمین sudo. تست قراردادش هر درخواست را با
  `tests/Fixtures/marzban-openapi.json` تطبیق می‌دهد.
- کانکتور **Rebecca** (`Drivers/Rebecca`، 1.0+، از نسل Marzban و بازنوشته با Go): `RebeccaClient` (کلید API
  <code dir="ltr">rk_…</code> یک ادمین به‌صورت Bearer — تنها راهی که Rebecca ربات‌ها را راه می‌دهد: متد
  <code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint`؛ ردهای <code dir="ltr">{"detail": …}</code> آن
  خطای `RebeccaApiException` می‌شوند، با راهنما برای کاربر ادمینی دیگر، اجازه‌ای که ادمین کلید ندارد و سرویسی که دیگر نیست یا هاست
  ندارد) و `RebeccaProvider`. هر کاربر دقیقا در یک **سرویس** است، پس سرویس‌ها همان اینباندها هستند
  (<code dir="ltr">GET /api/v2/services</code>، با شناسه به‌عنوان کلید؛ سرویسی که هاست فعال ندارد یا broken است غیرفعال است)، و
  فروشی که چند سرویس را نام ببرد پیش از فرستادن هر چیزی رد می‌شود
  (<code dir="ltr">RebeccaApiException::severalServices()</code>). مدتی که از اولین اتصال شمرده شود *on hold* آن است؛ کاربر
  فقط فعال یا on hold ساخته می‌شود، پس کاربری که خاموش خواسته شده ساخته و بعد `disabled` می‌شود — و اگر آن رد شود، دوباره حذف
  می‌شود. هر ویرایش و روشن و خاموش کردن اول کاربر را می‌خواند و یک `PUT` از فیلدهایی که تنظیم می‌کند می‌فرستد — Rebecca آنچه
  نیامده را نگه می‌دارد، از جمله سرویس، لینک و next plan ها؛ ویرایش
  <code dir="ltr">data_limit_reset_strategy: no_reset</code> را می‌فرستد —، و `expire` را فقط برای گذاشتن یک مهلت یا، به شکل `0`، برای
  برداشتن مهلتی که کاربر داشت: ادمینی که full access نیست برای اعتبار نامحدود اجازه لازم دارد، on hold باشد یا نه
  (<code dir="ltr">term()</code>)؛ <code dir="ltr">on_hold_expire_duration: 0</code> مدت منتظر را پاک می‌کند، کاری که API
  پنل Marzban نمی‌تواند. ریست حجم کار خود پنل است (کاربر limited به فعال برمی‌گردد، بقیه همان می‌مانند)؛ تغییر لینک
  `revoke_sub` است؛ حذف، حذف نرم خود پنل است. محدودیت IP برای هر کاربر نگه داشته می‌شود، ولی فهرست کاربرها آن را (و مدت
  منتظر را) ندارد: <code dir="ltr">listClients()</code> کاربر on hold، یا خاموش بدون مهلت، را جدا می‌خواند، و درباره بقیه
  می‌گوید محدودیت IP معلوم نیست (<code dir="ltr">ClientInfo::$ipLimit</code> برابر null — انتقال آن‌وقت هر چنین کلاینتی را جدا
  می‌خواند). فقط پنل ادمین `sudo` یا `full_access` فهرست می‌شود (نقش در <code dir="ltr">GET /api/admin</code>)، هر صفحه ۵۰۰
  کاربر، حداکثر ۱۰۰ صفحه؛ ادمین معمولی یا ریسلر کاربرهای خودش را می‌بیند، پس همگام‌سازی و انتقال سرویس به سرویس می‌پرسند.
  حضور آنلاین از <code dir="ltr">GET /api/users/onlines</code> است؛ وضعیت از <code dir="ltr">/api/system</code>. لینکی که
  ادعا می‌شود توکن‌هایش را، و شناسه کانفیگ VLESS یا VMess را که همان کلید کاربر است، به
  <code dir="ltr">…/{identifier}/info</code> خود پنل نشان می‌دهد (نام کاربری زیر `user`)، زیر مسیر اشتراکی که از لینک توکن
  یک کاربر خوانده می‌شود — حداکثر چهار بخش، هر کدام ۱۵ کاراکتر یا بیشتر؛ رمز Trojan و Shadowsocks هشی از کلید است و با هیچ
  کاربری جور نمی‌شود. نام کاربری ۳ تا ۳۲ از <code dir="ltr">A-Za-z0-9_.@-</code> است.
- کانکتور **Remnawave** (`Drivers/Remnawave`، 2.1+، نسخه‌های 3 هم): `RemnawaveClient` (API آن با NestJS زیر
  <code dir="ltr">/api</code>، که هر پاسخش داخل <code dir="ltr">{"response": …}</code> است؛ یک توکن API ساخته‌شده در پنل —
  یک JWT با HS256، <code dir="ltr">eyJ…</code> — به‌صورت Bearer، تنها راه ورود: Remnawave توکن ورود خود ادمین را برای
  درخواست‌های API رد می‌کند، و ورود با رمزش مرورگر می‌خواهد، پس <code dir="ltr">PanelCredentials::fields()</code> بدون
  `loginHint` است) و `RemnawaveProvider`. پنل Remnawave درخواستی را که از ریورس‌پراکسی HTTPS نگذشته باشد (بدون
  `X-Forwarded-For`، یا با `X-Forwarded-Proto` غیر از https) بی‌جواب رها می‌کند: کلاینت به آدرس
  <code dir="ltr">http://</code> ساده روی هاست فروشگاه یا شبکه خصوصی آن (`localhost`، یک IP لوپ‌بک، خصوصی یا مشترک
  `100.64.0.0/10`، نام هاستی تک‌کلمه‌ای — مال یک سرویس Docker —، یا نامی با پسوند خصوصی مثل <code dir="ltr">.lan</code>، <code dir="ltr">.local</code>، <code dir="ltr">.internal</code>) خودش <code dir="ltr">X-Forwarded-For: 127.0.0.1</code> و
  <code dir="ltr">X-Forwarded-Proto: https</code> را اضافه می‌کند؛ از راه اینترنت، یا به آدرس https، هیچ — توکن و رازهای
  مشتری‌ها نباید بی‌رمز بروند. اتصالی که بی‌جواب قطع شود، یا دست‌دادن TLS ناموفق (cURL 35) روی آدرس https که پورتی جز 443 نام
  می‌برد، همین قاعده را
  به‌عنوان راهنما دارد (<code dir="ltr">ConnectionException::withHint()</code>)؛ صفحه 502 یک پراکسی می‌گوید پنل خاموش است یا
  پراکسی هدرهای forwarded را نمی‌فرستد. برای پنلی پشت دروازه ورود (Caddy، TinyAuth)، **کلید دروازه** اختیاری فرم
  (`gate_key`، یک `Secret` که مثل توکن وابسته است، رمزنگاری‌شده در `servers.password` نگه داشته می‌شود، ستونی که کانکتور
  فقط‌توکن کار دیگری با آن ندارد) با هر درخواست به‌صورت `X-Api-Key` می‌رود؛ پاسخ 401 یا 403 که مال Remnawave نیست — JSON نیست، یا JSON است
  بدون `statusCode` خود Nest و بدون `errorCode` خود Remnawave، همان‌طور که TinyAuth به درخواستی که JSON می‌خواهد جواب
  می‌دهد — مال دروازه است (`UnexpectedResponseException` با راهنمای کلید دروازه). ردهایش نوع‌دارند: 401 توکن ردشده، هر 403
  <code dir="ltr">AuthenticationException::insufficientScope()</code> (دسترسی جاافتاده، توکن حذف‌شده، توکن ورود یک ادمین —
  پنل Remnawave یک نوع ادمین دارد، پس 403 هرگز کاربر ادمینی دیگر یا نام گرفته‌شده نیست)، 404 با `A025` یا `A063` همان
  `NotFoundException`، «Cannot GET …» از Nest مسیری که ندارد (آدرس اشتباه، پنل پیش از 2.1)، و بقیه یک
  `RemnawaveApiException` با `errorCode` آن، که برای 5xx به یک نوشتن با <code dir="ltr">afterWrite()</code> علامت می‌خورد
  (ساختنش کاربر تازه را دوباره می‌خواند، و وقتی آن خواندن شکست بخورد همین‌طور شکست می‌خورد). هر کار اول کاربر را با نام
  کاربری‌اش می‌خواند (<code dir="ltr">/api/users/by-username/{name}</code>، همان‌طور که نوشته شده) و بعد با `uuid` آن در 2.x یا
  `id` عددی‌اش در 3.x به آن اشاره می‌کند — در مسیر کارها و بدنه <code dir="ltr">PATCH /api/users</code>. اینباندها
  **اسکوادهای داخلی** آن هستند (<code dir="ltr">GET /api/internal-squads</code>، با uuid به‌عنوان کلید، تگ اینباندهایشان به‌عنوان
  تگ، اعضا به‌عنوان کلاینت‌ها؛ اسکواد بدون اینباند غیرفعال)، چند تا برای هر کلاینت، که ویرایش نگهشان می‌دارد. پنل Remnawave
  یک مهلت نگه می‌دارد (`expireAt`، الزامی) و مدتی از اولین اتصال ندارد: چنین مدتی در لحظه فروش شروع می‌شود (اکنون به‌علاوه
  ثانیه‌هایش) و به شکل مهلتی خوانده می‌شود که فروشگاه از آن پیروی می‌کند؛ «هرگز» همان
  <code dir="ltr">2099-12-31T00:00:00.000Z</code> است، و هر `expireAt` از 2099 به بعد «هرگز» خوانده می‌شود. مهلتی را که در آینده
  نباشد رد می‌کند: ویرایشی که مدتی را همین حالا تمام می‌کند، مهلت دیرتر خود کاربر را به اکنون به‌علاوه ۶۰ ثانیه کوتاه می‌کند، و
  وقتی مهلت کاربر گذشته یا زودتر تمام می‌شود هیچ مهلتی نمی‌فرستد. ویرایشی که پاسخش هرگز نرسید روی پنل با هر دو شکل شناخته
  می‌شود (<code dir="ltr">ProvisioningService::tookTerm()</code>): مدت از اولین اتصال به شکل مهلتی به همان فاصله از لحظه‌ای که
  درخواست در راه بود، و مهلت گذشته به شکل زودترین زمانی که پنل می‌پذیرد، یا همان‌طور که بود. ساختن یک <code dir="ltr">POST /api/users</code> است، مستقیم
  `ACTIVE` یا `DISABLED`، با <code dir="ltr">trafficLimitStrategy: NO_RESET</code>؛ ویرایش یک `PATCH` است، با `NO_RESET` هم،
  و اسکوادها دست‌نخورده — اگر خاموش بماند، کاربر `EXPIRED` یا `LIMITED` اول با کار خودش خاموش می‌شود (`PATCH`
  با `DISABLED` فقط کاربر `ACTIVE` را خاموش می‌کند، و سقف بالاتر کاربر `LIMITED` را روشن می‌کرد)؛ اگر روشن بماند، کاربر
  `DISABLED` با `ACTIVE` فرستاده می‌شود، و کاربر `EXPIRED` یا `LIMITED` فقط وقتی که دوره تازه کار کند (حجم زیر سقف، مهلت ۶۰
  ثانیه یا بیشتر دورتر). <code dir="ltr">setClientEnabled()</code> همان کارهای enable و disable است، و «همین حالا هم همین‌طور
  است» (`A029`، `A030`) انجام‌شده حساب می‌شود. کامنت همان `description` است، و شناسه تلگرام `telegramId` — برای کاربری که شناسه ندارد null فرستاده می‌شود،
  پس سرویسی که به کاربر دیگری داده شود ردی از شناسه صاحب قبلی نگه نمی‌دارد. <code dir="ltr">ClientSpec::$ipLimit</code>
  هنگام ساختن و ویرایش همان `hwidDeviceLimit` کاربر است (صفر یعنی بدون محدودیت؛ قابلیت `ipLimit`)، و همان‌طور به‌عنوان
  <code dir="ltr">ClientInfo::$ipLimit</code> خوانده می‌شود — null، یعنی پیش‌فرض خود پنل، ناگفته حساب می‌شود؛ مصرف همان <code dir="ltr">userTraffic.usedTrafficBytes</code> است (در 2.1 تا 2.2 روی خود کاربر)، به‌عنوان دانلود؛
  تغییر لینک <code dir="ltr">actions/revoke</code> است (شناسه کوتاه، uuid و رمزهای تازه)؛ ریست کار خود پنل است (کاربر `LIMITED`
  به فعال برمی‌گردد)؛ حذف برای همیشه است. لینک همان `subscriptionUrl` است، یا پیشوند خود سرور پیش از `shortUuid`. لینکی که
  ادعا می‌شود حداکثر چهار بخشش را به‌عنوان شناسه کوتاه می‌پرسد (<code dir="ltr">GET /api/users/by-short-uuid/{id}</code>، که
  در لاگ و در هر بخشی از پاسخ که خطایی نقل کند پوشانده می‌شود — ریدایرکت یک دروازه ممکن است مسیر را تکرار کند)، وگرنه اطلاعات ورود کانفیگ را با فهرست کاربرها تطبیق می‌دهد — uuid پروتکل VLESS بدون گروه سومش (که شناسه
  مسیر یک هاست ممکن است جایش بنشیند)، رمز Trojan، رمز Shadowsocks و base64 آن (SS2022). فهرست، <code dir="ltr">GET /api/users</code>
  هر صفحه ۱۰۰۰ تاست، حداکثر ۵۰ صفحه (بیشتر از آن، `UnsupportedOperationException`)؛ حضور آنلاین
  <code dir="ltr">userTraffic.onlineAt</code> در ۳۰ ثانیه گذشته است (پنجره داشبوردش)؛ وضعیت از
  <code dir="ltr">/api/system/stats</code> است — حافظه و آپتایم، بدون بار CPU (<code dir="ltr">PanelStatus::$cpuPercent</code>
  برابر null) و دیسک، و هسته `Unknown`. آدرس، <code dir="ltr">/api</code>، <code dir="ltr">/auth</code> و
  <code dir="ltr">/dashboard</code> را رد می‌کند؛ مسیر مخفی صفحه ورود یک دروازه جایی در آن ندارد. نام کاربری ۳ تا ۳۶ از
  <code dir="ltr">A-Za-z0-9_-</code> است.
- کانکتور **NX-Panel** (`Drivers/NxPanel`، 0.1.0+ — پیش از آن Nexora): `NxPanelClient` (قرارداد ثابت API آن زیر
  <code dir="ltr">/api/v1</code>، روی آدرس پنل همراه مسیر مخفی‌اش؛ یک توکن API ساخته‌شده در پنل به‌صورت Bearer، تنها راه ورود —
  ورود خود پنل مرورگر و مرحله دوم ورود می‌خواهد، پس <code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint` است) و
  `NxPanelProvider`. توکن جای ادمین خودش کار می‌کند، در محدوده دسترسی‌هایش: توکن یک نماینده کاربرهای خودش را می‌بیند و برای
  کاربر نماینده دیگر 404 می‌گیرد، هرگز 403، پس <code dir="ltr">hidesAnothersClient()</code> برابر false است (403 یعنی نقش یا
  دسترسی‌ای که توکن ندارد). <code dir="ltr">testConnection()</code> مسیر <code dir="ltr">/me</code> را می‌خواند و هر کدام از
  <code dir="ltr">users:read</code>، <code dir="ltr">users:write</code> و <code dir="ltr">templates:read</code> را که در
  دسترسی‌هایش نیست نام می‌برد (توکن بدون هیچ دسترسی مشخصی در محدوده نقشش بی‌محدودیت است؛ هر <code dir="ltr">:write</code>
  همان <code dir="ltr">:read</code> را هم دارد)، بعد نسخه <code dir="ltr">/panel/info</code> را با 0.1.0 می‌سنجد — توکنی
  که نمی‌تواند آن را بخواند بدون بررسی پذیرفته می‌شود، و آن‌وقت <code dir="ltr">status()</code> آن پشتیبانی نمی‌شود (حافظه،
  دیسک و آپتایم؛ میانگین بار، پس بدون بار CPU؛ هسته `Unknown`). خطاهایش نوع‌دارند: 401 توکن ردشده، 403ی که یک دسترسی را نام
  ببرد <code dir="ltr">insufficientScope()</code>، 404 مسیر <code dir="ltr">/users/{id}</code> همان `NotFoundException` (برای هر
  مسیر دیگر، آدرس اشتباه)، نام گرفته‌شده یک 409 است هر نسخه‌ای که گفته باشد (از جمله 400 مربوط به unique constraint در 0.1)،
  409 همراه `inProgress` یعنی `Idempotency-Key`ی که درخواست اولش هنوز در جریان است (شاید انجام شده، هرگز نام گرفته‌شده)، 402
  سقف کاربر لایسنس یا یک نماینده همراه راهنمایش، 429 سقف درخواست در دقیقه توکن (۱۲۰ مگر با سقف بالاتری ساخته شده باشد) —
  <code dir="ltr">unavailable()</code>، همان‌طور که پنل قدیمی‌تر از حداقل نسخه —، و 5xx به یک نوشتن
  <code dir="ltr">mayHaveBeenDone()</code>، همان‌طور که 2xxی به یک نوشتن که JSON نیست (پاسخی که نیمه‌کاره رسیده:
  یک `UnexpectedResponseException` با <code dir="ltr">afterWrite()</code>)؛ توکن، `q` یک جست‌وجو و اطلاعات ورود تازه یک تغییر
  لینک در هر بخشی از پاسخ که خطایی نقل کند پوشانده می‌شوند. هر کلاینت یک کاربر با `name` است، و مسیرهایش شناسه عددی پنل را
  می‌گیرند: با جست‌وجو پیدا می‌شود (`q`، مرتب‌شده بر اساس نام تا نام دقیق یا نامی که با آن شروع می‌شود، حداکثر سه صفحه — و
  وقتی `total` صفحه اول نشان بدهد که همه در ۵۰ صفحه تمام می‌شوند، همه صفحه‌ها: نام کوتاه با توضیح بیشتر کاربرها جور درمی‌آید)،
  تا وقتی کلاینت زنده است نگه داشته می‌شود، پیش از هر نوشتن دوباره خوانده می‌شود و با نام سنجیده می‌شود. اینباندها **تمپلیت‌های** آن هستند (با شناسه به‌عنوان کلید، تگ اینباندهایشان به‌عنوان
  تگ؛ تمپلیت بدون اینباند یا اندپوینت غیرفعال)، که هنگام ساختن نام برده می‌شوند (<code dir="ltr">allTemplates: false</code>،
  `templateIds`: اگر نیاید، NX-Panel کاربر را روی همه آن‌ها می‌گذارد)، چند تا برای هر کاربر، که ویرایش نگهشان می‌دارد. ساختن
  یک <code dir="ltr">POST /users</code> با یک `Idempotency-Key` تازه است؛ ویرایش کاربر را می‌خواند و یک `PATCH` می‌فرستد —
  هرگز `PUT`، که آنچه نیامده را پاک می‌کند — از کلید روشن و خاموش، `volume`، `ipLimit` (قابلیت `ipLimit`: تعداد آدرس‌های
  مبدا هم‌زمان، روی همه نودها)، مدت، `desc` (کامنت؛ `remark` پیش از نام هر کانفیگ می‌آمد) و
  <code dir="ltr">contact.telegram_id</code> کنار مخاطب‌های دیگر کاربر (برای کاربری که شناسه ندارد برداشته می‌شود). مدت یک
  مهلت است (`expiry`، ثانیه یونیکس)، یا مدتی از اولین اتصال (`duration`، تا وقتی `activatedAt` صفر است)، یا هیچ‌کدام؛ مدت
  منتظری که به کاربری فرستاده شود که شروع کرده بود با <code dir="ltr">activatedAt: 0</code> دوباره منتظر می‌شود. «روشن» یعنی
  هر چیزی جز خاموشی به دست یک نفر: NX-Panel کاربر را خودش خاموش می‌کند (`enable` برابر false با `disabledReason`ی از خودش —
  expiry، volume، resale…) و وقتی نوشتنی آن را دوباره در محدوده‌اش بگذارد روشنش می‌کند، پس آن خاموشی روشن خوانده می‌شود، و
  کاربری که خاموش نگه داشته می‌شود و پنل خودش خاموشش کرده بود اول روشن می‌شود، تا خاموشی `manual` باشد؛ ویرایشی که کاربر را روشن
  نگه می‌دارد کلید روشن و خاموش را برای کاربری نمی‌فرستد که پنل خودش خاموش کرده و سقف حجم و مدت تازه هنوز بیرون از محدوده‌اش
  می‌گذارند (تمام شدن سهمیه یک نماینده، <code dir="ltr">resale-…</code>، همیشه این‌طور است)، تا تغییری که روشن کردن نیست هرگز
  آن را روشن نکند. تغییر لینک یک
  `subId` تازه می‌گذارد و لینکی را که پنل بعد از آن جواب می‌دهد با آن می‌سنجد — لینکی که آن را ندارد شناسه قبلی را برمی‌گرداند و
  `UnsupportedOperationException` پرتاب می‌کند —، بعد اطلاعات ورود تازه (یک UUID، یک رمز، کلیدهای Shadowsocks 2022 به طول ۱۶ و
  ۳۲ بایت، و یک کلید خصوصی WireGuard، که پنل کلید عمومی peer را از آن می‌سازد) روی بقیه `config` کاربر، که flow و method آن
  می‌ماند — اگر رد شود (بدون <code dir="ltr">mayHaveBeenDone()</code>، و کاربر هنوز هست)، شناسه قبلی هم برگردانده می‌شود، تا
  ردشدن چیزی را عوض نکرده باشد. ریست حجم همان ریست گروهی پنل است فقط روی
  همان کاربر (دوره فعلی؛ `matched` برابر صفر یعنی کاربر دیگر نیست)؛ حذف برای همیشه است. لینک همان `subUrl` است — لینکی که
  به شکل مسیر نوشته شده روی scheme، هاست و پورت آدرس کامل می‌شود، هرگز روی مسیر مخفی‌اش — یا پیشوند خود سرور پیش از
  `subId`. لینکی که ادعا می‌شود حداکثر چهار بخشش را جست‌وجو می‌کند (`q`، که شناسه‌های اشتراک را پیدا می‌کند)، و هر جواب با
  `subId` یا `subToken` خود کاربر سنجیده می‌شود (<code dir="ltr">ClientLink::hasToken()</code>)؛ فقط اطلاعات ورود یک کانفیگ با
  UUID، رمز و کلیدهای Shadowsocks کاربرهای سه صفحه اول (۳٬۰۰۰ کاربر) تطبیق داده می‌شود — لینک وب هر سایتی بخش‌هایی شبیه توکن
  دارد، و فهرست کل پنل برای هر کدام سهمیه درخواست‌های توکن را خرج می‌کرد (مقداری که همان نام خود کاربر است با هیچ چیزی جور
  نمی‌شود). 429 در <code dir="ltr">findClientByLink()</code> به‌صورت یک `ProviderException` ساده دوباره پرتاب می‌شود، نه
  <code dir="ltr">unavailable()</code>: ادعای سرویس کاربرها هیچ سروری را در backoff نمی‌گذارد. فهرست هر صفحه ۱۰۰۰
  تا با offset است، حداکثر ۵۰ صفحه (بیشتر از آن، `UnsupportedOperationException`)؛ حضور آنلاین `onlineAt` در ۹۰ ثانیه گذشته
  است. نام ۳ تا ۶۴ از <code dir="ltr">A-Za-z0-9_.@-</code> است، و نام کوتاه‌تر با صفر پر می‌شود. تست قراردادش هر درخواست و
  پاسخ را با `tests/Fixtures/nxpanel-openapi.json` تطبیق می‌دهد.
- کانکتور **Hiddify Manager** (`Drivers/Hiddify`، 10.50+): `HiddifyClient` (API نسخه 2 آن با Flask زیر مسیر ادمین — آدرس
  سرور: API ادمین در <code dir="ltr">/api/v2/admin</code>، نسخه پنل در <code dir="ltr">/api/v2/panel</code> —، که هر مسیرش با
  اسلش تمام می‌شود؛ UUID یک ادمین به‌صورت `Hiddify-API-Key`، با حروف کوچک، تنها راه ورود، پس
  <code dir="ltr">PanelCredentials::fields()</code> بدون `loginHint` است؛ هر درخواست
  <code dir="ltr">User-Agent: Amo-Connector/&lt;version&gt;</code> را می‌گوید، چون Hiddify عاملی را که فهرست ربات‌هایش می‌شناسد،
  از جمله «AmoBot/…» خود فروشگاه، با 400 «invalid» رد می‌کند) و `HiddifyProvider`، همراه `HiddifyTerm` و `HiddifyKeys`. آدرس
  مسیر ادمین را نگه می‌دارد (هر مسیر دیگری پشت HAProxy آن به سایت پوششی Hiddify می‌رسد: یک صفحه، نه JSON) و پیش از UUID ادمین
  تمام می‌شود. خطاهایش: 401 (در 14.x) یا 403 «Unathorized» (با همین غلط املایی، پیش از 14) کلید ردشده؛ هر 403 دیگر کاربر ادمینی
  دیگر (<code dir="ltr">hidesAnothersClient()</code>)؛ فقط «User not found» خود Hiddify یک `NotFoundException`؛ مسیری که ندارد
  (11.x به آن با 500ی جواب می‌دهد که 404 مربوط به Werkzeug را نقل می‌کند) آدرس اشتباه؛ 400 «invalid request» (مسیری که مال ادمین
  نیست) یا «invalid» (همان User-Agent) <code dir="ltr">unavailable()</code>، همان‌طور که 403های یک نود فرزند در 14.x (کاربرها روی
  پنل والد مدیریت می‌شوند، با راهنمای دادن همان) و پنل پیش از 10.50؛ «The user exists»، یا
  کلید تکراری دیتابیس، UUID تکراری‌ای که چیزی نساخته؛ رسیدن ادمین به سقفش همراه راهنمایش؛ و 5xx به هر نوشتن
  دیگر <code dir="ltr">mayHaveBeenDone()</code>، که کلمه‌هایش فقط وقتی نگه داشته می‌شوند که جمله کوتاهی از خود Hiddify باشند
  (بدون دستور SQL، مقدارها یا trace). بدنه هیچ پاسخی وارد خطا نمی‌شود — یک فهرست کلیدهای خصوصی همه کاربرها را دارد —، و هر UUID
  در یک مسیر یا پیام پوشانده می‌شود: اطلاعات ورود مشتری است. اینباند ندارد (<code dir="ltr">listInbounds()</code> خالی است، پس
  سرور یک‌جا فروخته می‌شود) و محدودیت IP هم ندارد. هر کلاینت هر بار با یک UUID تصادفی تازه ساخته می‌شود
  (<code dir="ltr">HiddifyKeys::uuid4()</code>)، پس نامی که آزاد شود و دوباره ساخته شود هرگز لینک کلاینت قبلی را برنمی‌گرداند
  (13 به بعد کاربر حذف‌شده‌ای را که کنار نگه داشته، وقتی UUID آن دوباره فرستاده شود پاک می‌کند) و هیچ لینکی از روی نام به دست
  نمی‌آید؛ و فقط وقتی ساخته می‌شود که هیچ کاربر ادمین کلید آن نام را نداشته باشد — Hiddify هر تعداد کاربر را با یک نام می‌پذیرد
  —: اگر کسی آن را داشته باشد، پیش از فرستادن هر چیزی با 409ی رد می‌شود که فروشگاه نام گرفته‌شده می‌خواند
  (<code dir="ltr">HiddifyApiException::nameTaken()</code>). UUID از پیش از POST نگه داشته می‌شود، پس ساختنی که جوابی نگرفت با
  همان پیدا می‌شود، و فقط با همان: کاربری با همان نام در فهرست آن نیست (نام پیش از POST آزاد بود)، پس نه جست‌وجو و نه پس
  گرفتن به آن نمی‌رسد؛ خواندنی پیش از POST که شکست بخورد چیزی نفرستاده (<code dir="ltr">beforeWrite()</code>). فهرست UUID هر
  نامی را که دارد نگه می‌دارد، پس نام‌های بعدی هر کدام یک GET است. کلاینت یک نام، کاربر UUID نگه‌داشته‌شده آن است تا وقتی همان نام را دارد، وگرنه کاربری با همان نام در فهرست
  ادمین کلید — از چند تا، قدیمی‌ترین بر اساس شناسه (که پیش از هر کاربر دیگری با آن نام ساخته شده: مال خود فروشگاه)، و هرگز
  ردیفی که UUIDش شکل UUID ندارد (در مسیر هر فراخوانی با آن نام می‌رود). سقف حجم گیگابایت به شکل عدد اعشاری است، و سقف
  ۱٬۰۰۰٬۰۰۰ گیگابایت خود Hiddify یعنی بدون سقف، با <code dir="ltr">mode: no_reset</code>؛ مصرف یک عدد کل است، به‌عنوان دانلود.
  مدت روز کامل روی تقویم خود پنل است (`HiddifyTerm`): `package_days` از `start_date` (تا اولین ترافیک null)، و کاربر تا پایان روز
  <code dir="ltr">start_date + package_days</code> فعال است، و «امروز» تاریخ در `meta.panel_timezone` سرور است («ساعت سرور پنل»:
  به‌طور پیش‌فرض `Asia/Tehran`، یا `UTC`، `Europe/Moscow` یا `Asia/Shanghai`)؛ مهلت به پایان روزش گرد می‌شود و به شکل نیمه‌شب
  بعد از آن خوانده می‌شود — دوباره که نوشته شود همان روز است، پس تمدید روی آن دقیق می‌ماند —، مدت از اولین اتصال روز کامل و رو
  به بالا گرد‌شده است، شمرده‌شده از پایان روز اولین ترافیک (همان `start_date` که Hiddify آن موقع می‌گذارد: مدت یک روز یا کمتر
  ۲۴ تا ۴۸ ساعت طول می‌کشد)، «هرگز» ۱۰٬۰۰۰ روز از امروز است، و هر دو فیلد همیشه با هم می‌روند (پیش از 13، `start_date` فقط همراه
  `package_days` اعمال می‌شود). آخرین ترافیکی که بیش از یک دقیقه جلوتر از الان باشد یعنی منطقه زمانی طور دیگری تنظیم شده:
  نامشخص. تغییر لینک یک UUID تصادفی تازه است همراه کلیدهای تازه WireGuard (`wg_pk`، `wg_pub`، `wg_psk`) و SSH
  (`ed25519_private_key` در قالب OpenSSH، `ed25519_public_key`)، ساخته‌شده همان‌طور که Hiddify می‌سازد (`HiddifyKeys`، با افزونه
  sodium در PHP): Hiddify این‌ها را فقط هنگام اولین ذخیره کاربر می‌سازد، پس بدون آن‌ها کانفیگ‌های قبلی WireGuard و SSH کار
  می‌کردند؛ بدون sodium، `linkRotation` خاموش است. کامنت و شناسه تلگرام هر کدام وقتی باشند فرستاده می‌شوند (Hiddify آنچه را
  نیامده نگه می‌دارد، و نمی‌تواند خالی‌اش کند). ریست حجم <code dir="ltr">current_usage_GB: 0</code> است؛ حذف کار خود Hiddify است
  (13 به بعد کاربر را کنار نگه می‌دارد و UUID آن گرفته‌شده می‌ماند). لینک
  <code dir="ltr">&lt;domain&gt;/&lt;user path&gt;/&lt;UUID&gt;/</code> است: پیشوند خود سرور پیش از UUID، وگرنه مبدا آدرس با
  مسیر کاربرانی که پنل می‌گوید — 14.x در صفحه کاربرانش به هر ادمینی (مسیر اولین link domain آن)، نسخه‌های قبلی به سوپر ادمین در
  all-configs (`proxy_path_client`) —، پاسخ‌هایی که همه کاربرها را دارند، پس مسیر یک روز میان درخواست‌ها نگه داشته می‌شود
  (`HiddifyPaths`: فایلی زیر `storage/cache/panel-tokens` که نامش هش کلیددار سرور، آدرس و کلید است؛
  <code dir="ltr">testConnection()</code> دوباره می‌پرسد)، و اگر یکی از این صفحه‌ها به‌موقع نرسد (timeout، اتصال قطع‌شده، 5xx)
  پنج دقیقه نگه داشته می‌شود تا فروش‌های این مدت هر کدام منتظرش نمانند: مسیری که پیش‌تر گفته شده، اگر تا یک هفته بعد از روزش
  گذشته باشد، تا آن وقت به کار می‌رود، وگرنه خطا همان‌طور که آمده پرتاب می‌شود و فروش‌ها فورا بدون لینک می‌مانند؛ پنلی که هیچ‌کدام را نگوید <code dir="ltr">servesSubscriptions()</code> برابر false دارد تا
  پیشوند سرور پر شود، و تا وقتی لینکی شناخته نیست، لینک تازه (تغییر لینک) پیش از هر تغییری رد می‌شود. لینکی که ادعا می‌شود همان UUIDهایی است
  که بخش‌هایش دارند — مسیر اشتراک، شناسه یا رمز یک کانفیگ، کلید Shadowsocks 2022 (base64 از ۱۶ بایت یا از ۳۲ رقم hex آن) —،
  حداکثر چهار تا، که هر کدام به شکل یک کاربر خوانده می‌شود؛ کاربر ادمین دیگر کنار گذاشته می‌شود، و کاربری که پیدا شود فقط
  وقتی حساب می‌شود که همان کاربری باشد که نامش پیدا می‌کند (<code dir="ltr">named()</code>)، چون هر فراخوانی بعدی با آن نام به
  همان می‌رسید. فهرست یک GET از زیرمجموعه ادمین
  است (Hiddify صفحه‌بندی ندارد)؛ حضور آنلاین `last_online` در دو دقیقه گذشته است؛ وضعیت از <code dir="ltr">/server_status/</code>
  است (سهم CPU دوباره در تعداد هسته‌هایی ضرب می‌شود که Hiddify بر آن تقسیم کرده بود؛ هسته `Unknown`). نام ۱ تا ۶۴ از
  <code dir="ltr">A-Za-z0-9_.@-</code> است. تست قراردادش هر درخواست را با مسیرها و فیلدهایی تطبیق
  می‌دهد که هم اسکیمای 10.50 و هم اسکیمای 14 توصیف می‌کنند.
- کانکتور **S-UI** (`Drivers/Sui`، 1.6.8+، پنل sing-box از alireza0): `SuiClient` (زیر مسیر پایه وب پنل:
  <code dir="ltr">/apiv2/&lt;action&gt;</code> با یک توکن API در هدر `Token`، یا همان کارها در
  <code dir="ltr">/api/&lt;action&gt;</code> روی Sessionی که نام کاربری و رمز یک ادمین باز می‌کند —
  <code dir="ltr">POST /api/login</code>، کوکی `s-ui`، و وقتی منقضی شود یک بار دوباره وارد می‌شود —؛ هر درخواست با علامت XHR،
  بدون Origin یا Referer، همان‌طور که محافظ same-origin پنل می‌خواهد؛ خواندن‌ها GET با query هستند، و نوشتن‌ها POST یک فرم
  `save`) و `SuiProvider`، همراه `SuiConfig` و `SuiName`. هر پاسخ همان پاکت (envelope) <code dir="ltr">{success, msg, obj}</code> با HTTP 200
  است، حتی پاسخ توکن ردشده («invalid token»): نامی که در استفاده است یک `SuiApiException` با 409 است (نام گرفته‌شده)، «record not
  found» همان `NotFoundException`، 403 خالی تنظیم دامنه پنل، 404 خالی مسیری بیرون از مسیر پایه آن؛ ردیف‌های هیچ پاسخی به پیام یا
  لاگ نمی‌رسند. <code dir="ltr">testConnection()</code> مقدار `appVersion` در <code dir="ltr">status?r=sys</code> را با 1.6.8
  می‌سنجد (پیش از آن، ذخیره کلاینتی روی چند اینباند ناموفق می‌شد) و پنلی را که آن را نمی‌گوید رد می‌کند. اینباندها مال خود S-UI
  هستند با شناسه‌شان، با تگشان به‌عنوان تگ: آن‌هایی که `users` رویشان فهرست می‌شود (فهرست خالی هم)، پس نه tun، direct یا
  cloudflared، نه shadowtls پیش از نسخه 3 و نه Shadowsocks مدیریت‌شده؛ ساختن اول آن‌ها را می‌پرسد، و اینباندی که میانشان نیست
  پیش از فرستادن هر چیزی <code dir="ltr">SuiApiException::missingInbound()</code> است (S-UI کلاینت را روی آن هم ذخیره می‌کرد، با
  اشتراکی خالی). **نام کلاینت روی S-UI همان نام فروشگاه است با یک دنباله مخفی** (`SuiName`: یک `~` و ۱۲ حرف کوچک و رقم، حدود ۶۲
  بیت — هیچ نامی از فروشگاه `~` ندارد، پس دنباله هرگز اشتباه گرفته نمی‌شود): نام S-UI شناسه اشتراک و کاربر sing-box آن هم هست، پس دنباله لینک‌ها را غیرقابل حدس نگه می‌دارد و دنباله تازه یعنی لینک
  تازه؛ هر پاسخ نام فروشگاه را گزارش می‌کند، بدون دنباله. درخواست‌ها شناسه عددی S-UI را می‌گیرند، که در فهرست کلاینت‌ها پیدا
  می‌شود — آنکه دنباله دارد، وگرنه نام فروشگاه همان‌طور که هست (کلاینتی قدیمی‌تر یا ادعاشده)، بعد تازه‌ترین — و تا وقتی کلاینت
  زنده است نگه داشته می‌شود و در هر خواندن با نام سنجیده می‌شود. پنل S-UI اطلاعات ورود نمی‌سازد: برای کلاینت تازه هر ۱۵ دسته
  فرستاده می‌شود (`SuiConfig`، همان‌طور که صفحه خود پنل می‌سازد). هر ذخیره کل ردیف را می‌نویسد — ستونی که نیامده صفر می‌شود —،
  پس هر تغییر کل ردیف را می‌خواند و آن را فقط با آنچه عوض می‌کند پس می‌فرستد، و هرگز هر دو شمارنده را صفر نمی‌فرستد مگر برای
  ریست؛ S-UI ذخیره‌ای را که دیتابیسش نتوانسته ثبت کند هم انجام‌شده جواب می‌دهد، پس کلاینت بعد از هر نوشتن دوباره خوانده و با
  آنچه فرستاده شده سنجیده می‌شود (<code dir="ltr">SuiApiException::notKept()</code>). <code dir="ltr">apiv2/resetTraffic</code>
  هرگز صدا زده نمی‌شود — مصرف همه کلاینت‌ها را صفر و همه را روشن می‌کند —: ریست حجم همان ردیف است که با `up` و `down` برابر صفر
  پس فرستاده می‌شود (S-UI 1.6.3+). مهلت همان `expiry` است (ثانیه یونیکس)؛ مدت از اولین اتصال `delayStart` همراه `resetDays`
  است، روز کامل و رو به بالا گرد‌شده (مهلت‌هایش دقیق است، پس `wholeDays` را ادعا نمی‌کند)، که کار دقیقه‌ای S-UI آن را در
  اولین ترافیک به مهلت تبدیل می‌کند و روزهایش را نگه می‌دارد (خواندن دوباره مدتی را که این‌طور شروع شده فقط با همان روزهای
  فرستاده‌شده می‌پذیرد)؛ فهرست
  کلاینت‌ها هر دو را ندارد، پس کلاینتی که مهلت ندارد کامل خوانده می‌شود (هر درخواست ۱۰۰ ردیف). محدودیت IP ندارد. تغییر لینک یک
  دنباله تازه و رازهای تازه در هر دسته (<code dir="ltr">SuiConfig::renewed()</code>: آنچه ادمین کنارشان گذاشته، مثلا flowی که
  عمدا خالی شده، می‌ماند) در یک ذخیره است، که دوباره خوانده می‌شود، بعد <code dir="ltr">closeSessions</code> برای نام قبلی —
  که اگر ناموفق شود فقط لاگ می‌شود، چون همان ذخیره نام قبلی را از اینباندها برمی‌دارد. کامنت همان `desc` است؛ `remark` و `group` مال ادمین می‌مانند. لینک، پیشوند خود سرور است، وگرنه `subURI` پنل، وگرنه
  scheme (وقتی سرور اشتراک گواهی دارد https)، دامنه اشتراک یا هاست پنل، پورت و مسیر آن، پیش از نام کلاینت روی S-UI؛
  <code dir="ltr">servesSubscriptions()</code> همیشه true است. لینکی که ادعا می‌شود کلاینت را با نام دنباله‌دارش روی S-UI میان بخش‌های لینک
  پیدا می‌کند (وقتی پوشه اشتراک ۸ کاراکتر یا بیشتر است، آن پوشه هم باید آنجا باشد) — نام بدون دنباله، یعنی کلاینتی که دستی
  ساخته شده، رمز نیست، پس چنین کلاینتی فقط با یک کانفیگ پیدا می‌شود —، وگرنه اطلاعات ورود کانفیگ را با مال ۲٬۰۰۰
  کلاینت اول تطبیق می‌دهد؛ کلاینت پیدا شده فقط وقتی حساب است که همانی باشد که نام فروشگاهی‌اش به آن می‌رسد، چون هر تماس بعدی
  با آن نام به همان می‌رسد (وگرنه لینک چیزی را ادعا نمی‌کند). حضور آنلاین از `onlines` پنل است؛ وضعیت CPU، حافظه، دیسک، آپتایم از زمان بوت و وضعیت و نسخه sing-box
  است. نام ۱ تا ۵۱ از <code dir="ltr">A-Za-z0-9._-</code> است (با دنباله‌اش، همان ۶۴ کاراکتر S-UI). تست قراردادش هر درخواست را با
  آنچه سورس S-UI 1.6.9 می‌پذیرد تطبیق می‌دهد.

## درگاه پرداخت

روشی که فروشگاه با آن پول می‌گیرد. هر روش پرداخت یک فروشگاه («روش‌های پرداخت») یک ردیف از `payment_methods` است: یک
درایور درگاه، برچسبی که دکمه پیش‌فاکتور نشان می‌دهد، و تنظیمات درایور در `config` آن ردیف.

1. **درایور** — `app/Modules/Payments/Drivers/<Name>/<Name>Driver.php`، که `GatewayDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code> — آنچه `payment_methods.driver` نگه می‌دارد؛
   - متد <code dir="ltr">describe()</code> — برچسب و توصیفی که انتخاب‌گر «افزودن روش پرداخت» نشان می‌دهد، یادداشت‌ها، و
     فرم تنظیمات یک روش (هر فیلد در `config` ردیف زیر کلیدش نگه داشته می‌شود؛ رمز یک `Secret` است، که فیلد خالی آن را
     نگه می‌دارد و ردیف آن را رمزنگاری‌شده با `APP_KEY` نگه می‌دارد — `Payments\MethodSettings` —، و خوانا به درایور
     داده می‌شود). traitهایش: `GatewayDriver::KIND` — یک `Enums\GatewayKind`: `instant` (همان لحظه‌ای که کاربر تایید
     می‌کند تسویه می‌شود، مثل کیف پول)، `manual` (کاربر بیرون از فروشگاه می‌پردازد و یک رسید پذیرفته می‌شود، مثل کارت به
     کارت) یا `online` (کاربر در صفحه درگاه می‌پردازد و درگاه آن را اعلام می‌کند، مثل CubePay و بقیه — پایین‌تر) — و
     `GatewayDriver::BUILTIN` (`true` فقط برای درایوری که بخشی از هر فروشگاه است: هرگز اضافه نمی‌شود، هرگز حذف نمی‌شود)؛
   - متد <code dir="ltr">summary(settings)</code> — تنها خطی که لیست روش‌ها از روی تنظیماتش درباره آن نشان می‌دهد، یا
     `null` (کیف پول؛ کارت به کارت، که کارت‌هایش ردیف‌هایی جداگانه‌اند — لیست آن‌ها را نشان می‌دهد، و هر پرداخت کارتی را
     که به کاربر نشان داده شده). روشی که روی سرویس آزمایشی درگاهش تنظیم شده، جایی که هیچ پولی جابه‌جا نمی‌شود،
     `GatewayDriver::TEST_MODE` را می‌گوید («حالت آزمایشی: پولی جابه‌جا نمی‌شود»)؛
   - متد <code dir="ltr">gateway(settings)</code> — درگاه یک ردیف روش، که `GatewayInterface` را پیاده‌سازی می‌کند:
     <code dir="ltr">initiate($payment)</code> می‌گوید کاربر برای پرداخت آن پرداخت قدم بعد چه کند
     (<code dir="ltr">PaymentInitiation::instant()</code>، یا <code dir="ltr">transfer()</code> با کارتی که به او نشان
     داده شد)، و <code dir="ltr">settle()</code> سهم آن در تسویه یک پرداخت است، داخل تراکنش تسویه — فقط کار دیتابیسی:
     وقتی MySQL آن تراکنش را به خاطر deadlock لغو کند دوباره امتحان می‌شود، پس <code dir="ltr">settle()</code> ممکن است
     برای یک پرداخت بیش از یک بار اجرا شود. حدهای یک روش (`min_amount`، `max_amount`) مال فروشگاه‌اند، نه درایور: هر
     روشی آن‌ها را دارد.
2. **ثبت آن** در `bootstrap/container.php`: <code dir="ltr">$c-&gt;get(&lt;Name&gt;Driver::class)</code> را به
   `payment.drivers` اضافه کنید.
3. **توصیف آن** در `resources/api/openapi.yaml`: یک <code dir="ltr">&lt;Name&gt;MethodRow</code> (همراه
   <code dir="ltr">&lt;Name&gt;GatewayConfig</code> آن) در `oneOf` مربوط به `PaymentMethodRow`، یک
   <code dir="ltr">&lt;Name&gt;MethodRequest</code> در `oneOf` مربوط به `PaymentMethodUpdateRequest`، و — مگر اینکه
   درایور built-in باشد — یک <code dir="ltr">&lt;Name&gt;MethodCreateRequest</code> در `oneOf` مربوط به
   `PaymentMethodCreateRequest`. فرمی که همه فیلدهایش در ویرایش اختیاری‌اند (رمزهایی که وقتی خالی بمانند نگه داشته
   می‌شوند، مثل کلید AtlasPay) با به‌روزرسانی کیف پول هم جور درمی‌آید: <code dir="ltr">&lt;Name&gt;MethodRequest</code>
   آن <code dir="ltr">not: { $ref: '#/components/schemas/WalletMethodRequest' }</code> را می‌گوید، تا `oneOf` همچنان فقط
   با یکی جور شود — فرمی با فیلدی که هر ذخیره می‌فرستد (`fee_fixed` در CubePay) به آن نیازی ندارد. بعد
   `pnpm api:types`.
4. **پنل‌ها**: یک ورودی در `GATEWAYS` (`resources/panel/src/components/payments/gateways/index.tsx`) به آن بدهید —
   آیکونش و، اگر لیست باید کنار خلاصه‌اش چیزی بگوید، یک `Note`؛ وقتی نوع ردیف وجود داشته باشد، type checker آن را
   می‌خواهد. انتخاب‌گر و فرم روش (`gateways/method-form.tsx`) از روی توصیف رسم می‌شوند — رمز الزامی دکمه «پاک کردن مقدار
   ذخیره‌شده» را ارائه نمی‌دهد.
5. **تست‌ها**: یک تست unit مثل `tests/Unit/Payments/ManualDriverTest.php` — توصیف و traitهایش، ردهای فرمش به‌صورت
   یک‌جا، تنظیم نگه‌داشته‌شده‌ای که فرم ردش می‌کند و به‌صورت پیش‌فرضش خوانده می‌شود، خلاصه‌اش، و
   <code dir="ltr">initiate()</code> و <code dir="ltr">settle()</code> درگاهش؛ `DriverFormsTest` خودش درخواست‌های ساخت و
   به‌روزرسانی و ردیف را با فرمش تطبیق می‌دهد؛ یک case در `tests/Feature/AdminPaymentMethodsApiTest.php` برای افزودن و
   ویرایش آن از راه API پنل‌ها.

درایوری از یکی از این سه نوع همان‌طور که هست در پیش‌فاکتور جا می‌شود: ربات و وب‌سایت «تسویه شد»، «به این کارت
بپردازید» و «در این صفحه بپردازید» را به یک شکل نمایش می‌دهند.

### درگاه آنلاین

کاربر در صفحه درگاه می‌پردازد — صفحه CubePay (`Drivers\CubePay`)، Zarinpal (`Drivers\Zarinpal`)، مینی‌اپ AtlasPay در
تلگرام (`Drivers\AtlasPay`)، AbanGateway (`Drivers\Aban`)، Plisio (`Drivers\Plisio`)، AqayePardakht
(`Drivers\AqayePardakht`)، Variza (`Drivers\Variza`)، Bluepal (`Drivers\Bluepal`)، Rialit (`Drivers\Rialit`)، فاکتور
رمزارزی ریختم (`Drivers\Rikhtam`)، NOWPayments (`Drivers\NowPayments`)، یازده درگاهی که همراه برنامه می‌آیند — و درگاه می‌گوید نتیجه چه شد.
درگاهش `Contracts\OnlineGateway` را پیاده‌سازی می‌کند (نوع `online`):

- متد <code dir="ltr">open($payment, $request)</code> پرداخت را روی درگاه باز می‌کند — شناسه پرداخت آنجا
  (<code dir="ltr">$request-&gt;orderId</code>، که برای یک پرداخت همیشه یکی است، و هرگز مال نصب دیگری نیست)، مبلغ به
  تومان کامل، آدرسی که درگاه به آن Callback می‌زند، خطی که می‌گوید بابت چه پرداخت می‌شود، شناسه تلگرام و یوزرنیم کاربر —
  و یک `OnlineInvoice` پاسخ می‌دهد: صفحه، تا کی پول می‌گیرد (<code dir="ltr">OnlineInvoice::until()</code> پایانی را
  که درگاه گفته می‌خواند، وگرنه زمانی از خود درایور؛ `null` برای هیچ: فروشگاه صفحه را یک ساعت نگه می‌دارد)، شناسه درگاه
  برای آن، و جزئیاتی که بعدا دوباره می‌خواند (روی پرداخت به‌صورت `invoice` نگه داشته می‌شود). فروشگاه هر پرداخت را یک
  بار باز می‌کند (`Services\OnlineInvoices`)، بیرون از هر تراکنشی، و **برای هر پرداخت یک صفحه** نگه می‌دارد: آنچه
  <code dir="ltr">open()</code> پاسخ داده فقط تا وقتی پرداخت هنوز صفحه‌ای ندارد نگه داشته می‌شود، پس اگر دو صفحه در یک
  لحظه باز شوند هر دو همان یکی را که نگه داشته شده نشان می‌دهند — فاکتور دیگر در درگاه بی‌استفاده می‌ماند، و
  <code dir="ltr">open()</code> هرگز لازم نیست یک صفحه را دو بار پاسخ دهد. اگر دوباره زده شود در حالی که صفحه‌اش هنوز چند
  دقیقه وقت دارد، همان صفحه نشان داده می‌شود، وگرنه یک پرداخت تازه باز می‌شود؛
- متد <code dir="ltr">check($payment)</code> از درگاه می‌پرسد نتیجه چه شد — <code dir="ltr">OnlineVerdict::paid()</code>
  (با شماره مرجعش)، <code dir="ltr">waiting()</code> یا <code dir="ltr">closed()</code> — و هرگز حرف یک Callback را
  باور نمی‌کند. <code dir="ltr">waiting(moneyIn: true)</code> می‌گوید درگاه پولی بابت آن گرفته که هنوز تسویه نکرده است
  (رسیدی در حال بررسی، مبلغی که بخشی از آن پرداخت شده): فروشگاه پرداخت را علامت می‌زند (`invoice.money_in`) و بعد از دو
  ساعت معمول هم درباره‌اش می‌پرسد، تا ۴۸ ساعت پس از بسته شدن صفحه‌اش — بعد آن را برای پشتیبانی نگه می‌دارد (هر دو
  پیش‌فرض‌اند و مالک فروشگاه آن‌ها را در [«زمان‌بندی کارها»](Running-In-Production.md#زمان‌بندی-کارها) تعیین می‌کند). پرداختی
  که این علامت را دارد و درگاه بعد درباره‌اش <code dir="ltr">closed()</code> پاسخ می‌دهد، همان لحظه برای پشتیبانی نگه
  داشته می‌شود؛
- متدهای <code dir="ltr">initiate($payment)</code> و <code dir="ltr">settle()</code> برای همه درگاه‌های آنلاین یکسان‌اند،
  پس از یک trait می‌آیند، `Drivers\OnlinePage`: <code dir="ltr">initiate()</code> آنچه را <code dir="ltr">open()</code>
  نگه داشته می‌خواند و هیچ چیزی را صدا نمی‌زند — <code dir="ltr">PaymentInitiation::link()</code> با یک `PayLink`:
  صفحه، تا کی، مبلغ دقیقی که می‌خواهد (درگاه ممکن است چند تومان از طرف خودش اضافه کند، از راه
  <code dir="ltr">page()</code> در trait) و، اگر درگاه کارتی برای نمایش در ربات داده باشد، یک کارت —؛
  <code dir="ltr">settle()</code> با شماره مرجع پرداخت پاسخ مثبت می‌دهد (درگاه پیش از اجرای آن گفته که پرداخت شده).

متدهای <code dir="ltr">open()</code> و <code dir="ltr">check()</code> از راه
<code dir="ltr">Drivers\GatewayHttp::call()</code> با درگاه حرف می‌زنند — بدون دنبال کردن ریدایرکت، با درخواست JSON، و
با برگرداندن وضعیت و شیء JSON آن — و وقتی درگاه در دسترس نیست یا رد می‌کند، `GatewayUnavailableException` را با آنچه
گفته به‌عنوان جزئیات پرتاب می‌کنند (جزئیات مال لاگ است؛ کاربر متن خود exception را می‌خواند) — متن خود درگاه هم به
همان شکل با <code dir="ltr">GatewayHttp::said()</code> کوتاه می‌شوند —، و وقتی پاسخش با پرداخت جور نیست (سفارش یا
مبلغی غیر از آنچه خواسته شد) با `held: true`. آن‌وقت فروشگاه **پرداخت را برای پشتیبانی نگه می‌دارد**
(<code dir="ltr">OnlinePayments::isHeld()</code>): دیگر درباره‌اش پرسیده نمی‌شود، به «خطاها»ی گروه گزارش‌ها یک بار خبر
داده می‌شود، و — تا وقتی هنوز منتظر است، در انتظار یا شکست‌خورده با صفحه‌اش — سفارشش نه منقضی می‌شود و نه از راه دیگری
پرداخت می‌شود (<code dir="ltr">Checkout::pay()</code> یک `PaymentHeldException` پرتاب می‌کند). بقیه چیزها کار فروشگاه
است (`Services\OnlinePayments`، <code dir="ltr">PaymentService::settleOnline()</code>): پرسیدن‌ها درباره یک پرداخت به
نوبت انجام می‌شوند — یکی از ۳۲ فایل قفل، بر اساس شناسه پرداخت؛ و پرداخت وقتی نوبتش شد از نو خوانده می‌شود، پس
<code dir="ltr">check()</code> و کاری که فروشگاه با پاسخش می‌کند یک قدم‌اند و دو پرسش هم‌زمان هرگز چیزی را که دیگری در
دست دارد تسویه نمی‌کنند —، آدرس Callback، <code dir="ltr">/payments/callback/{payment}/{secret}</code> — با رمزی مال خود
پرداخت؛ فراخوانی آنجا فقط باعث می‌شود فروشگاه از درگاه بپرسد، حداکثر چند بار در دقیقه برای یک پرداخت، و به فراخوانی
بیش از آن از روی وضعیت فعلی پرداخت پاسخ داده می‌شود —، زمان‌بند که هر از گاهی درباره هر پرداختی که هنوز پرداخت نشده
می‌پرسد (`Tasks\OnlinePaymentsTask`) به‌طور پیش‌فرض تا دو ساعت پس از بسته شدن صفحه‌اش — درگاه ممکن است دیر پول بگیرد —، «بررسی» ربات
و وب‌سایت برای کاربر و بررسی پنل‌ها برای پشتیبانی؛ پرداخت پرداخت‌شده سفارشش را یک بار تسویه می‌کند و یک بار به کاربر خبر
می‌دهد، و پولی که درگاه پس از بسته شدن سفارشش گرفته به کیف پول کاربر می‌رود. تست، نسخه‌ای فیک از API درگاه را زیر
کلاینت خروجی فروشگاه می‌گذارد، همان‌طور که `Tests\Support\FakeCubePay`، `FakeZarinpal`، `FakeAtlasPay`، `FakeAban`،
`FakePlisio`، `FakeAqayePardakht`، `FakeVariza`، `FakeBluepal`، `FakeRialit`، `FakeRikhtam` و `FakeNowPayments` می‌کنند. درگاهی که مرورگر
کاربر را به آن آدرس برمی‌گرداند (Zarinpal، AbanGateway، Plisio، AqayePardakht، Variza، Bluepal، NOWPayments؛ و ریختم در فروشگاهی که
آدرسش <code dir="ltr">https://</code> است، تنها آدرسی که می‌پذیرد) برای مرورگر صفحه‌ای از نتیجه می‌گیرد (`Controllers\ReturnPage`، تنها صفحه‌ای
که PHP پاسخ می‌دهد، با سیاستی که هیچ اسکریپتی اجرا نمی‌کند) — چه با یک لینک بیاید چه با فرمی که صفحه بانک می‌فرستد: هر
درخواستی که HTML بخواهد مرورگر است —؛ به فراخوانی‌های سرور آن درگاه با JSON پاسخ داده می‌شود.
درگاهی که کلیدش را در query آدرس می‌گیرد (Plisio) کلید را به <code dir="ltr">GatewayHttp::call()</code> می‌دهد تا از
پیام‌هایش بیرون نگه داشته شود. درگاهی که صفحه‌اش فقط برای بازدیدکننده‌ای از دامنه فروشگاه باز می‌شود (AqayePardakht:
شاپرک Referrer را بررسی می‌کند) <code dir="ltr">$request-&gt;viaShop()</code> را به‌عنوان صفحه‌اش پاسخ می‌دهد و صفحه
خودش را در جزئیات فاکتور به‌صورت `page` نگه می‌دارد: آدرس Callback با <code dir="ltr">?go=1</code>، تا وقتی درگاه پول
می‌گیرد، صفحه‌ای به کاربر نشان می‌دهد که او را به آن صفحه می‌برد (<code dir="ltr">ReturnPage::go()</code>، که دکمه‌اش
Origin فروشگاه را به‌عنوان Referrer می‌فرستد)، و بعد از آن، نتیجه را.

درگاهی که به هیچ پرسشی درباره پرداخت پاسخ نمی‌دهد و به‌جایش حرفش را امضا می‌کند (Variza) `Contracts\SignedWebhook` را
هم پیاده‌سازی می‌کند: <code dir="ltr">hear($body, $headers)</code> وقتی امضا مال روش خودش باشد یک `WebhookWord` پاسخ
می‌دهد — شماره مرجع درگاه برای پرداخت (`null` برای رویدادی که هیچ پرداختی را نام نمی‌برد) و آنچه گفته —، و وقتی نباشد
`null`. Webhook آن به یک آدرس برای درایورش می‌آید، <code dir="ltr">/payments/webhooks/{driver}</code>
(`Controllers\GatewayWebhookController`؛ <code dir="ltr">Urls::paymentWebhook()</code> برای یادداشت فرم): از هر روش
آن درایور، در هر فروشگاه، خواسته می‌شود آن را بشنود؛ پرداخت روشی که آن را امضا کرده، که با شماره مرجعش پیدا می‌شود، این
حرف را به‌صورت `heard` فاکتورش نگه می‌دارد — یک بار، تا وقتی پرداخت نشده است
(<code dir="ltr">OnlinePayments::hear()</code>) — و همان لحظه بررسی می‌شود، و <code dir="ltr">check()</code> درگاهش
آن حرف را به‌عنوان پاسخ می‌خواند. پاسخ‌ها:

- پاسخ **404** («هیچ روش پرداختی وب‌هوک این آدرس را نمی‌گیرد.») — درایور نصب نشده، یا هیچ روشی از آن Webhook امضاشده
  نمی‌گیرد (چنین روشی در هیچ فروشگاهی نیست، یا درگاهی است که به‌جایش از آن پرسیده می‌شود، مثل همه درگاه‌های آنلاین
  دیگر)؛
- پاسخ **400** («امضای این درخواست با هیچ روش پرداختی جور نیست.») — هیچ روشی آن را امضا نکرده: چیزی تغییر نمی‌کند، و
  لاگ این را می‌گوید؛
- پاسخ **200** — امضاشده، نتیجه هر چه باشد (پرداختی که نام می‌برد پیدا نشد، برای پشتیبانی نگه داشته شده، یا پیش‌تر
  پرداخت شده است)، تا درگاه از فرستادن دوباره‌اش دست بکشد؛
- پاسخ **503** («این وب‌هوک الان ثبت نشد؛ کمی بعد دوباره بفرستید.») — امضاشده، ولی الان نگه داشته نشد
  (<code dir="ltr">OnlinePayments::hear()</code> مقدار `null` برگرداند)، و لاگ این را می‌گوید، تا درگاه آن را دوباره
  بفرستد (NOWPayments پس از خطا این کار را می‌کند، به تعدادی که اعلان‌های تکراری داشبوردش می‌گوید).

متد <code dir="ltr">FakeVariza::webhook()</code> برای یک تست Webhookی می‌نویسد و امضا می‌کند.

درگاهی که حرفش را امضا می‌کند ولی به پرسش هم جواب می‌دهد (NOWPayments) همین‌طور `Contracts\SignedWebhook` را پیاده‌سازی
می‌کند، و حرفش فقط چیزی است که برای پرسیدن لازم است: کلید API آن فقط با شناسه‌ای درباره یک پرداخت می‌پرسد که درگاه پس از
انتخاب رمزارز می‌سازد، و این شناسه فقط در اعلان آن می‌رسد (IPN، یک HMAC-SHA512 از اعلان با کلیدهای مرتب‌شده، در
`x-nowpayments-sig`). <code dir="ltr">open()</code> آدرس درایور را به‌عنوان آدرس اعلان (`ipn_callback_url`) به درگاه می‌دهد، پس چیزی وارد
نمی‌شود؛ <code dir="ltr">hear()</code> یک `WebhookWord` با `each` برمی‌گرداند — یک فاکتور ممکن است چند پرداخت درگاه داشته باشد (رمزارزی که دوباره
انتخاب شده، واریزی که دوباره فرستاده شده) —، پس <code dir="ltr">OnlinePayments::hear()</code> هر حرف متفاوت را در یک فهرست نگه می‌دارد، نه فقط
اولی را — حرف‌ها با اولین فیلدشان (شناسه پرداخت) از هم جدا می‌شوند، و حرفی که درباره یکی از شنیده‌شده‌ها چیز بیشتری می‌گوید
(نشان واریز دوباره در یک اعلان) کنارش نگه داشته می‌شود، پس فهرست فقط بلندتر می‌شود و نوشتن روی آن با طولش محافظت
می‌شود؛ حرفی که پس از <code dir="ltr">OnlinePayments::TRIES</code> بار (فراخوانی‌های دیگر در همان حال حرف خودشان را نگه
داشتند) نگه داشته نشود همان پاسخ 503 بالاست —؛ و <code dir="ltr">check()</code> درباره هر پرداخت شنیده‌شده جدا از درگاه
می‌پرسد، هرگز حرف اعلان را باور نمی‌کند، پرداختی که درگاه نمی‌تواند درباره‌اش جواب بدهد جلوی حساب شدن بقیه را نمی‌گیرد، و
وقتی هیچ‌کدام نیست تا وقتی صفحه باز است منتظر می‌ماند. وقتی پرداخت‌شده باشد، آنچه درگاه جز آن روی فاکتور دارد را هم
برمی‌گرداند (<code dir="ltr">OnlineVerdict::paid($reference, besides: …)</code>)، که `OnlinePayments` به گروه گزارش‌ها
خبر می‌دهد (<code dir="ltr">ShopReports::paidBesides()</code>)؛ شماره مرجع پرداخت شناسه پرداخت پرداخت‌شده می‌شود، پس حرف
بعدی که فاکتور را نام ببرد آن را با `invoice.invoice_id` پیدا می‌کند، و <code dir="ltr">OnlinePayments::hear()</code>
فقط درباره همان حرف از درگاه می‌پرسد — پرداخت‌شده یا نگه داشته شده، همین‌طور خبر داده می‌شود، و هرگز تسویه یا نگه داشته
نمی‌شود. <code dir="ltr">OnlinePayments::close()</code> پیش از بستن پرداختی که چنین حرف‌هایی برایش شنیده شده یک بار دیگر
می‌پرسد، و پرداختی را که درگاه هنوز نمی‌تواند درباره‌اش جواب بدهد نگه می‌دارد. متد
<code dir="ltr">FakeNowPayments::ipn()</code> برای یک تست اعلانی می‌نویسد و امضا می‌کند، همان‌طور که مثال PHP یا Node.js
مستندات درگاه امضا می‌کند.

درگاهی که Webhook آن را هیچ چیز امضا نمی‌کند و فقط پرداختی را نام می‌برد (Rialit، که اصلا آدرس Callback نمی‌گیرد)
`Contracts\NamingWebhook` را پیاده‌سازی می‌کند، یک `OnlineGateway` با یک متد بیشتر:
<code dir="ltr">reference($body, $headers)</code> شماره مرجع درگاه برای پرداختی را که Webhook درباره آن است پاسخ می‌دهد —
همانی که <code dir="ltr">open()</code> داده —، برای رویدادی درباره هیچ پرداختی (آزمایش داشبورد آن، رویدادی که پرداختی
ندارد) `null`، و برای بدنه‌ای که اصلا Webhook آن درگاه نیست `InvalidArgumentException` پرتاب می‌کند. Webhook آن به همان
آدرس، <code dir="ltr">/payments/webhooks/{driver}</code>، می‌آید و هرگز باور نمی‌شود: کنترلر از درگاه اولین روش آن درایور
می‌خواهد آن را بخواند (درگاه‌های یک درایور یکسان می‌خوانند)، پرداخت آن شماره مرجع را میان روش‌های آن درایور در همه
فروشگاه‌ها پیدا می‌کند — فقط پرداختی که صفحه‌اش باز شده، پرداخت‌نشده (در انتظار، ناموفق یا لغوشده: پولی که دیر گرفته شده
باز هم آن را تسویه می‌کند) و برای پشتیبانی نگه داشته نشده —، و همان لحظه در فروشگاه خودش بررسی‌اش می‌کند
(<code dir="ltr">OnlinePayments::check()</code>)، حداکثر شش بار در دقیقه برای هر پرداخت
(<code dir="ltr">online-webhook|&lt;payment&gt;</code> در rate limiter)، پس سیلی از Webhookهای جعلی چیزی از درگاه
نمی‌پرسد. درگاهی که در دسترس نیست چیزی را تغییر نمی‌دهد — زمان‌بند خودش ادامه می‌دهد و می‌پرسد. پاسخ‌هایش: **404** مثل
بالا، **400** («این درخواست وب‌هوک این درگاه نیست.») برای بدنه‌ای که مال آن درگاه نیست، و **200** برای هر چیزی که شکل آن
را دارد، نتیجه هر چه باشد. <code dir="ltr">FakeRialit::webhook()</code> یکی را با هدرهایش برای تست می‌نویسد.

درگاهی که فقط پرداخت‌کننده‌ای با حساب تلگرام را می‌پذیرد (Rialit، که پرداخت‌کننده‌هایش را با شناسه تلگرامشان می‌شناسد)
`Contracts\TelegramPayer` را پیاده‌سازی می‌کند، نشانه‌ای بدون متد: <code dir="ltr">GatewayRegistry::paidByTelegram()</code>
آن را می‌خواند، فهرست روش‌های پیش‌فاکتور چنین روشی را برای کاربری که حساب تلگرام ندارد (کسی که با پیامک وارد وب‌سایت شده)
نشان نمی‌دهد، و پرداخت با آن به هر حال، پیش از ساخته شدن سفارش رد می‌شود (**422** روی `method_id`). اگر چنین پرداختی به
خود درگاه برسد، درگاه هم آن را رد می‌کند.

درگاهی که فروشگاه آدرس Webhook آن را خودش، از راه API خود درگاه، تنظیم می‌کند (Rialit) `Contracts\RegistersWebhook` را هم
پیاده‌سازی می‌کند: <code dir="ltr">webhook()</code> می‌گوید درگاه الان Webhookهایش را کجا می‌فرستد (`null` برای هیچ جا)، و
<code dir="ltr">hook($url)</code> آن‌ها را به <code dir="ltr">$url</code> می‌فرستد — هر دو، وقتی جواب درگاه دلیلش را
بگوید، `GatewayUnavailableException` را همراه `refusal` آن پرتاب می‌کنند (`Enums\GatewayRefusal`: `Key`، `Ip`، `Blocked`،
`Limited`، `Invalid`، `Trouble`). <code dir="ltr">GatewayRegistry::registersWebhook()</code> چنین درایوری را تشخیص
می‌دهد (با پرسیدن از درگاهی که بدون تنظیمات ساخته شده)، و فهرست روش‌ها آن را به‌صورت `registers_webhook` ردیف می‌گوید. بقیه
کار فروشگاه است (`Services\GatewayWebhooks`): آدرس درگاه کنار آدرس خود فروشگاه (<code dir="ltr">Urls::paymentWebhook()</code>)
به‌صورت `ours`، `none`، `elsewhere` یا `unknown` خوانده می‌شود؛ آدرس فروشگاه جایی که آدرسی نیست ثبت می‌شود — بعد از هر ذخیره
روش (<code dir="ltr">afterSave()</code>، که هرگز آدرس دیگری را جایگزین نمی‌کند)، یا با درخواست
(<code dir="ltr">register()</code>، که آدرس دیگر را فقط با <code dir="ltr">$replace</code> جایگزین می‌کند) —؛ و آنچه درگاه انجام نداد با
جمله‌های مالک فروشگاه گفته می‌شود و هرگز ذخیره را ناموفق نمی‌کند. <code dir="ltr">GET</code> و
<code dir="ltr">POST /payment-methods/{id}/webhook</code> درهای آن‌اند؛ بخش Webhook پنل‌ها
(<code dir="ltr">components/payments/gateways/webhook.tsx</code>) و صفحه روش در ربات آن را نشان می‌دهند.

از پرداخت‌های رمزارزی ریختم (`Drivers\Rikhtam`) هم مثل هر درگاه آنلاینی پرسیده می‌شود، روی تنها آدرس ریختم (`RikhtamApi`،
که هر کار با فیلد `a` آن نام برده می‌شود: `crypto_create`، `crypto_status`، و برای طرف واریزها `hook`، `bg_pending` و
`bg_attach`)، با «کلید امنیتی» درگاه — همان کلیدی که واریزهای ریختم فروشگاه با آن شنیده می‌شوند. خبر ریختم از پرداخت شدن
یک فاکتور به آدرس ریختم فروشگاه می‌آید (<code dir="ltr">/webhooks/rikhtam/{bot}</code>،
`Controllers\RikhtamWebhookController`، کنار واریزهایش): کلید بدنه‌اش باید کلید واریزها یا کلید یک روش رمزارزی باشد
(<code dir="ltr">RikhtamGateway::accepts()</code>، در زمان ثابت)، و فقط باعث می‌شود فروشگاه پرداختی را که شماره مرجعش آن
فاکتور است، میان روش‌هایی که آن کلید را دارند، بررسی کند.

## درایور دیتابیس

دیتابیسی که فروشگاه روی آن اجرا می‌شود: MySQL / MariaDB برای فروشگاه، SQLite برای تست‌ها و دستگاه یک توسعه‌دهنده.

1. **درایور** — `app/Core/Database/Drivers/<Name>Driver.php`، که `DatabaseDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code> — آنچه `DB_CONNECTION` نگه می‌دارد؛
   - متد <code dir="ltr">describe()</code> — برچسب، توصیف و یادداشت‌هایش (نسخه‌هایی که لازم دارد)، فرمش (تنظیمات
     اتصالش، هر کدام زیر تنظیم `config.php` خودش — `DB_HOST`، `DB_PORT` …؛ `DB_DATABASE` مشترک است: نام دیتابیس در
     MySQL و فایل در SQLite —، و رمز عبور یک `Secret` وابسته به فیلدهایی که می‌گویند دیتابیس کجاست)، و trait
     `DatabaseDriver::INSTALLABLE`: اینکه نصب‌کننده وب آن را ارائه می‌کند یا نه؛
   - متد <code dir="ltr">extensions()</code> — افزونه‌های PHP که لازم دارد: فهرست پیش‌نیازها آن‌ها را نشان می‌دهد، و
     probe بدون یکی از آن‌ها رد می‌شود؛
   - متد <code dir="ltr">connection(config)</code> — اتصال illuminate/database برای آن تنظیمات: charset، یک Session با
     UTC، strict mode، گزینه‌های PDO آن — تنها توصیف آن، هم برای فروشگاه و هم برای probe؛
   - متد <code dir="ltr">probe(config)</code> — اتصالی کوتاه و گفتن اینکه چه چیزی پاسخ داد
     (<code dir="ltr">ProbeResult::probe($connection, $minimum)</code>: نسخه، که زیر کف شما رد می‌شود، و جدول‌های اسکیمای
     فعلی)، یا اینکه چرا فروشگاه نمی‌تواند روی آن اجرا شود، به زبان ادمین (`ProbeFailedException`) — تا وقتی این متد بله
     نگوید چیزی در `config.php` نوشته نمی‌شود؛
   - متد <code dir="ltr">localDate(column, offset)</code> — SQL روز یک ستون UTC در منطقه زمانی فروشگاه، برای داشبورد؛
   - متد <code dir="ltr">releaseNames(schema, table)</code> — آنچه `db:rebuild` پیش از اینکه جدولی کنار برود حذف
     می‌کند: نام‌هایی که مال دیتابیس‌اند نه جدول (کلیدهای خارجی MySQL، ایندکس‌های SQLite).
2. **ثبت آن** در `bootstrap/container.php`: آن را به `database.drivers` اضافه کنید. افزونه PDO آن را به `suggest` در
   `composer.json` اضافه کنید.
3. **توصیف درخواستش**: یک `Database<Name>Request` در `oneOf` مربوط به `DatabaseRequest` (`driver` با کلید شما، و
   فیلدهایتان، هر رمز با <code dir="ltr">clear_&lt;name&gt;</code> خودش)، بعد `pnpm api:types`. مرحله دیتابیس
   نصب‌کننده و «تنظیمات پنل › دیتابیس» آن را از روی توصیفش رسم می‌کنند.
4. **تست‌ها**: یک تست unit مثل `tests/Unit/Database/Drivers/MySqlDriverTest.php` — توصیف و فیلدهایش به ترتیب، هر فیلد
   که به فارسی زیر نام خودش رد می‌شود، رمزی که نگه داشته، جایگزین یا پاک می‌شود، اتصالی که توصیف می‌کند، روز داشبورد،
   نام‌های یک بازسازی، ردی که از روی خطای سرور نوشته می‌شود. `DriverFormsTest` خودش درخواستش را با فرمش تطبیق می‌دهد؛
   `tests/Unit/Database/SchemaTest.php` فایل `database/schema.php` را در محدوده آنچه هر دیتابیس می‌پذیرد نگه می‌دارد؛
   `Tests\Fakes\ProbedDriver` (<code dir="ltr">probedDatabase()</code>) نقش درایوری را بازی می‌کند که یک تست به probe آن
   پاسخ می‌دهد.
5. **ساختن دوباره مرجع**: `php scripts/docs.php` تنظیمات آن را به
   [مرجع config.php (انگلیسی)](../Config-Reference.md#database) اضافه می‌کند.

دیتابیس PostgreSQL به چیزهایی هم نیاز خواهد داشت که قرارداد هنوز پوشش نمی‌دهد: تنظیم sequenceهایش پس از کپی یک
بازسازی (شناسه‌های کپی‌شده آن‌ها را عقب جا می‌گذارند)، و جستجویی که به بزرگی و کوچکی حروف حساس نباشد
(<code dir="ltr">Page::whereContains()</code> به collation در MySQL تکیه دارد).

## درایور ایمیل

راهی که ایمیل‌های فروشگاه فرستاده می‌شوند — کدهای ثبت‌نام و بازنشانی رمز عبور یک وب‌سایت، و اطلاع‌رسانی‌هایی برای
کاربری که تلگرام به او نمی‌رسد.

1. **درایور** — `app/Core/Mail/Drivers/<Name>.php`، که `MailDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code> — آنچه `MAIL_TRANSPORT` نگه می‌دارد (`none` درایور نیست: یعنی بدون ایمیل)؛
   - متد <code dir="ltr">describe()</code> — برچسب و توصیفش، فرمش (تنظیمات <code dir="ltr">MAIL_\*</code> خودش، هر کدام
     زیر تنظیم `config.php` خودش نگه داشته می‌شود؛ رمز عبور یا کلید یک `Secret` است — وابسته به فیلدهای حسابی که مال
     آن است، وقتی چنین فیلدهایی باشند —، با `missing` وقتی بدون آن کار نمی‌کند)، و trait `MailDriver::SENDER`: ایمیل‌هایش
     از کدام آدرس می‌توانند فرستاده شوند، با متنی برای مالک فروشگاه؛
   - متد <code dir="ltr">transport(values)</code> — transport کتابخانه symfony/mailer که آن تنظیمات می‌سازند، یا یک
     `MailSettingsException` وقتی هیچ transportی نمی‌سازند (لاگ دلیلش را می‌گوید، و هیچ ایمیلی فرستاده نمی‌شود). یک API
     ایمیل، transportی از خود برنامه است روی تنها کلاینت خروجی فروشگاه، `GuzzleHttp\ClientInterface` (همان‌طور که
     `Core\Mail\ResendTransport` هست)، تا تست‌ها مثل هر فراخوانی دیگری به آن پاسخ دهند.
2. **ثبت آن** در `bootstrap/container.php`: آن را به `mail.drivers` اضافه کنید. `Core\Mail\Mailer` رمزهای همه
   درایورهای ایمیل را از هر چه یک سرور ایمیل خودش بگوید بیرون می‌کشد.
3. **توصیف درخواستش**: کلیدش در enum مربوط به `MailTransport`، و یک `Mail<Name>Request` در `oneOf` مربوط به
   `ConfigMailRequest` (`transport`، فیلدهایش، `from_address` و `from_name`)، بعد `pnpm api:types`. «تنظیمات پنل ›
   ایمیل» آن را از روی توصیفش رسم می‌کند.
4. **تست‌ها**: transport آن در `tests/Unit/Core/MailTransportTest.php` (و یک تست جداگانه برای transportی از خود برنامه،
   مثل `ResendTransportTest`)؛ یک ذخیره در `tests/Feature/MailSettingsApiTest.php`. `DriverFormsTest` خودش درخواستش را با
   فرمش تطبیق می‌دهد.
5. **ساختن دوباره مرجع**: `php scripts/docs.php` تنظیمات آن را به
   [مرجع config.php (انگلیسی)](../Config-Reference.md#mail) اضافه می‌کند.

## درایور پیامک

راهی که کدهای یکبار مصرف فروشگاه با پیامک فرستاده می‌شوند — ورود با شماره موبایل در یک وب‌سایت ([پیامک](Sms.md)).

1. **درایور** — `app/Core/Sms/Drivers/<Name>.php`، که `SmsDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code> — آنچه `SMS_DRIVER` نگه می‌دارد (`none` درایور نیست: یعنی بدون پیامک)؛
   - متد <code dir="ltr">describe()</code> — برچسب، توصیف و یادداشت‌هایش، و فرمش: تنظیمات <code dir="ltr">SMS_\*</code>
     خودش، هر کدام زیر تنظیم `config.php` خودش؛ کلید یک `Secret` با `missing` است، وابسته به آدرس API وقتی فرم چنین
     فیلدی دارد (مثل کلید IPPanel، با <code dir="ltr">Secret::byOrigin()</code>)؛
   - متد <code dir="ltr">sender(values)</code> — `SmsSender`ی که آن تنظیمات می‌سازند، یا یک `SmsSettingsException` وقتی
     هیچ فرستنده‌ای نمی‌سازند (لاگ دلیلش را می‌گوید، و هیچ کدی فرستاده نمی‌شود). متد
     <code dir="ltr">sendCode($to, $code)</code> آن فقط خود کد را می‌فرستد — متن دور آن الگوی تاییدشده سامانه پیامک است،
     و <code dir="ltr">$to</code> به شکل E.164 — روی تنها کلاینت خروجی فروشگاه، `GuzzleHttp\ClientInterface` (همان‌طور که
     کلاس `Core\Sms\IpPanelSender` می‌فرستد: بدون دنبال کردن redirect، با مهلتی که بازدیدکننده بتواند صبر کند)، و وقتی سامانه
     آن را نپذیرد <code dir="ltr">SmsFailedException::because($reason)</code> می‌اندازد: حرف خود سامانه، کوتاه، و هرگز
     کلید؛ و نه exception کلاینت، که درخواست و همراهش کلید را دارد. فرستنده‌ای که سامانه‌اش اعتبار حساب را می‌گوید،
     رابط `ReportsCredit` را هم پیاده‌سازی می‌کند (<code dir="ltr">credit()</code>، یک `SmsCredit` به واحد خود سامانه)،
     که «تنظیمات پنل › پیامک» نشانش می‌دهد.
2. **ثبت آن** در `bootstrap/container.php`: آن را به `sms.drivers` اضافه کنید.
   <code dir="ltr">SmsSenders::fromConfig()</code> فرستنده‌ای را که `config.php` نام می‌برد، یک بار در هر پروسه، می‌سازد:
   همان `sms.sender` کانتینر، که `Core\Sms\Sms` از راه آن می‌فرستد.
3. **توصیف درخواستش**: کلیدش در enum مربوط به `SmsDriver`، و یک `Sms<Name>Request` در `oneOf` مربوط به
   درخواست `ConfigSmsRequest` (`driver`، فیلدهایش و `agents`)، بعد `pnpm api:types`. «تنظیمات پنل › پیامک» آن را از
   روی توصیفش رسم می‌کند.
4. **تست‌ها**: یک تست واحد مثل `tests/Unit/Core/Sms/IpPanelTest.php` — کارت و فرمش، درخواستی که می‌فرستد (آدرس،
   هدرها و بدنه‌اش)، پاسخ‌ها و ردهای سامانه، در دسترس نبودنش، و نبودن کلید در هیچ خطایی —، ساخته شدن فرستنده‌اش از روی
   فایل `config.php` در `tests/Unit/Core/Sms/SmsSendersTest.php`، و یک ذخیره در `tests/Feature/SmsSettingsApiTest.php`. جاهای
   دیگر، تست‌ها از راه `Tests\Fakes\RecordingSmsSender` می‌فرستند، که در هر تست `sms.sender` کانتینر است
   (<code dir="ltr">TestCase::sms()</code>). `DriverFormsTest` خودش درخواستش را با فرمش تطبیق می‌دهد.
5. **ساختن دوباره مرجع**: `php scripts/docs.php` تنظیمات آن را به
   [مرجع config.php (انگلیسی)](../Config-Reference.md#sms) اضافه می‌کند.

## درایور کپچا

کپچایی که وب‌سایت یک فروشگاه می‌تواند در فرم‌هایش بخواهد — ثبت‌نام، ورود با رمز عبور، بازنشانی رمز عبور، ثبت نظر، و
هر فرمی از خود سایت که backend آن توکنش را برای سنجش به فروشگاه می‌دهد ([کپچا](Store-API-Sign-In.md#کپچا)).

1. **درایور** — `app/Core/Captcha/Drivers/<Name>.php`، که `CaptchaDriver` را پیاده‌سازی می‌کند:
   - متد <code dir="ltr">key()</code> — آنچه وب‌سایت نگه می‌دارد (`websites.captcha_driver`) و `captcha.driver` در پاسخ
     <code dir="ltr">GET /</code> می‌گوید؛
   - متد <code dir="ltr">describe()</code> — برچسب، توصیف و یادداشت‌هایش، و فرمش: فیلدهایش در `captcha_config`
     رمزنگاری‌شده وب‌سایت زیر کلیدهایشان نگه داشته می‌شوند — و رمز، وابسته به کلید عمومی‌ای که همراهش است؛
   - متد <code dir="ltr">siteKey(values)</code> — کلید عمومی که صفحه ویجت را با آن رسم می‌کند، و `null` برای کپچایی که
     کلید عمومی ندارد؛
   - متد <code dir="ltr">verify(values, CaptchaAttempt)</code> — سنجش یک توکن: یک `CaptchaVerdict` (اینکه قبول شد یا نه،
     action و هاستی که برایشان حل شده، و دلیل رد، با کدهای دلیل [کپچا](Store-API-Sign-In.md#کپچا))؛ `Verifier` آن را با
     action فرم و هاست‌های وب‌سایت تطبیق می‌دهد. شیء attempt توکن، action، هاست‌های وب‌سایت و آدرس بازدیدکننده را، وقتی
     معلوم باشد، با خود دارد (`visitor`: فرستنده یک فرم ورود، یا `remoteip` که backend یک سایت نام می‌برد) — Turnstile
     آن را به Cloudflare می‌دهد. یک `CaptchaUnavailableException` وقتی نشد توکن را سنجید — سرویس‌دهنده‌اش در دسترس نیست
     — یک `503` است، هرگز یک رد.
   - کپچایی که ویجتش چالشش را از فروشگاه می‌گیرد `IssuesChallenges` را هم پیاده‌سازی می‌کند:
     <code dir="ltr">challenge(values, action)</code>، که در `GET /captcha/challenge` سرو می‌شود.
2. **ثبت آن** در `bootstrap/container.php`: آن را به `captcha.drivers` اضافه کنید.
3. **توصیف آن**: کلیدش در enum مربوط به `CaptchaDriver` و در enum مربوط به `captcha.driver` وب‌سایت، و یک
   `Website<Name>Request` در `oneOf` مربوط به `WebsiteCaptchaRequest`، بعد `pnpm api:types`. «تنظیمات وب‌سایت» فرمش را
   از روی توصیفش رسم می‌کند.
4. **تست‌ها**: یک تست unit مثل `tests/Unit/Core/Captcha/TurnstileTest.php` یا `AltchaTest.php` — توکنی که روی هاست
   سایت برای action فرم حل شده قبول می‌شود، توکنی که جای دیگری یا برای action دیگری حل شده نه، ردهای سرویس‌دهنده،
   سرویس‌دهنده‌ای که در دسترس نیست؛ نسخه‌ای فیک از سرویس‌دهنده‌اش در `tests/Support` وقتی یکی را صدا می‌زند (مثل
   `FakeTurnstile`)؛ فرم‌های وب‌سایت با آن در `tests/Feature/Store/CaptchaTest.php`؛ و `DriverFormsTest`، که شکل
   درخواستش را با فرمش، و فهرست کپچاهای توصیف را با کپچاهای ثبت‌شده، تطبیق می‌دهد.
5. **به توسعه‌دهندگان وب‌سایت‌ها بگویید**: یک صفحه چطور آن را رسم می‌کند، در [کپچا](Store-API-Sign-In.md#کپچا).

## درایور انتقال

ربات دیگری که فروشگاهی از آن آورده می‌شود («انتقال از ربات دیگر»، [انتقال از ربات دیگر](Importing.md)): درایور انتقال
(migrator) دیتابیس یک ربات را می‌شناسد و آن را به رکوردهای خود انتقال ترجمه می‌کند. هیچ چیزی نمی‌نویسد، جایی را صدا نمی‌زند
و هیچ چیزی از ربات دیگر را اجرا نمی‌کند: هسته داده‌ها را می‌خواند — فایل پشتیبان ربات یا دیتابیسش (`Imports\Sources`) —،
در نسخه‌ای جدا نگه می‌دارد، انتخاب‌های مالک را نگه می‌دارد و همه چیز را با سرویس‌های خود فروشگاه می‌نویسد، هر چیز یک بار،
هرچند بار که انتقال اجرا شود ([معماری](Architecture.md#انتقال-از-ربات-دیگر)). درایور انتقال تازه یعنی پوشه‌اش، ثبتش و
تست‌هایش.

1. **درایور** — فایل <code dir="ltr">app/Modules/Imports/Migrators/&lt;Name&gt;/&lt;Name&gt;Migrator.php</code> که
   `Imports\Contracts\Migrator` را پیاده‌سازی می‌کند (یک `Driver`):
   - متد <code dir="ltr">key()</code> — آنچه `imports.migrator` نگه می‌دارد (`faoxima`، `mirzabot`)، و کلیدی که پیوندهای آنچه
     انتقال‌ها آورده‌اند (`import_links`) زیر آن نگه داشته می‌شوند: بعد از انتشار هرگز عوض نمی‌شود، وگرنه انتقال بعدی دیگر
     نمی‌داند انتقال قبلی چه آورده؛
   - متد <code dir="ltr">describe()</code> — کارتی که «ربات قبلی» نشان می‌دهد: نام ربات به‌عنوان برچسب، توصیفی فارسی از
     آنچه منتقل می‌شود، `notes` (نسخه‌هایی که می‌خواند، آنچه نمی‌آید)، traitهای `Migrator::MARK` (دو حرفی که کارت با آن
     رسم می‌شود) و `Migrator::VENDOR` (صفحه پروژه ربات)، و یک `Form` خالی — اینکه داده‌ها از کجا بیاید کار هسته است؛
   - متد <code dir="ltr">tables()</code> — جدول‌هایی که می‌خواند، با نامشان، هر کدام یک `Staging\Table`: ستون‌هایی که از آن
     نگه داشته می‌شود (`null` یعنی همه) و آن‌هایی که محرمانه‌اند — رمز یک پنل، توکن یک ربات —، که با `APP_KEY` رمزنگاری‌شده
     نگه داشته و ساده خوانده می‌شوند. چیز دیگری نگه داشته نمی‌شود: فقط آنچه به کار می‌برید را نام ببرید، و جدولی را که فقط
     برای «آنچه منتقل نمی‌شود» شمرده می‌شود فقط با id آن. نام‌های منبع اول همان‌طور که می‌نویسید تطبیق داده می‌شوند، بعد
     بدون حساسیت به حروف بزرگ و کوچک (MySQL روی Windows نام‌ها را با حروف کوچک نگه می‌دارد)؛
   - متد <code dir="ltr">recognize(Schema)</code> — اینکه دیتابیسی مال همان ربات است، فقط از روی جدول‌ها و ستون‌هایش:
     <code dir="ltr">Recognition::yes()</code> (همراه نسخه، وقتی اسکیما آن را بگوید)، یا <code dir="ltr">no($missing)</code>
     — جدول‌ها یا <code dir="ltr">table.column</code> هایی که دنبالشان گشته، که مالک در پیام ناموفق شدن می‌خواند. ربات را
     از خویشاوندانش تشخیص دهید، که دیتابیسشان ممکن است همه جدول‌هایی را که دنبالشان می‌گردد داشته باشد: دیتابیسی با
     جدول‌های ربات شما و نشانه‌های یکی از خویشاوندانش <code dir="ltr">no([])</code> است، بی آنکه چیزی کم داشته باشد —
     درایور MirzaBot دیتابیسی را که `wallet_ledger` برنامه Faoxima یا روش‌های ورود پنل‌هایش (`pasarguard_auth_mode`،
     `xui_api_mode`) را دارد نمی‌پذیرد، و درایور خود Faoxima یکی از آن‌ها را لازم دارد. وقتی درایور انتخاب‌شده داده‌ها را
     نپذیرد، هسته از همه درایورهای دیگر می‌پرسد (<code dir="ltr">Imports::read()</code>): درایوری که آن را بپذیرد به مالک
     نام برده می‌شود («این داده‌های … است، نه …؛ …»، <code dir="ltr">ImportRefusedException::ANOTHER_BOT</code>)؛ اگر هیچ‌کدام
     نپذیرد، <code dir="ltr">no([])</code> فقط می‌گوید داده‌ها مال آن ربات نیست (`NOT_ITS`) و
     <code dir="ltr">no($missing)</code> آنچه کم است را نام می‌برد (`NOT_THIS_BOT`). پس درایور خویشاوند رباتی که از قبل خوانده
     می‌شود، نشانه‌های خودش را به <code dir="ltr">recognize()</code> آن ربات هم یاد می‌دهد؛
   - متد <code dir="ltr">survey(Staged)</code> — `Survey\Survey` صفحه بررسی، هر کلمه‌اش به زبان مالک: تعداد هر کدام از
     `Survey::KINDS` همان‌طور که generatorها خواهند داد، جمع موجودی‌ها، پنل‌ها — `Records\ImportedPanel`: کلید، نام، نوع،
     آدرس، کانکتوری که با آن حرف می‌زند (<code dir="ltr">PanelDriver::key()</code>، یا `null` همراه دلیلش) و `connection`،
     مقدارهایی که فرم سرور همان کانکتور می‌گیرد، با رمزهایش (هسته آن را جدا از survey رمزنگاری‌شده نگه می‌دارد و هیچ صفحه‌ای
     آن را نمی‌گیرد) —، گروه‌های کاربران (`SurveyGroup`)، مدیران (`SurveyAdmin`)، آنچه نمی‌آید (`LeftBehind`) و هشدارها؛
   - متدهای generator — <code dir="ltr">customers()</code>، <code dir="ltr">plans()</code>،
     <code dir="ltr">services()</code>، <code dir="ltr">discountCodes()</code>، <code dir="ltr">giftCodes()</code>،
     <code dir="ltr">channels()</code>، <code dir="ltr">cards()</code>، <code dir="ltr">testUsage()</code>،
     <code dir="ltr">paymentMethods()</code>، <code dir="ltr">methodRules()</code>، <code dir="ltr">cashbackRules()</code>،
     <code dir="ltr">settings()</code>، <code dir="ltr">tutorials()</code>، <code dir="ltr">tickets()</code> و
     <code dir="ltr">emojis()</code>، هر کدام <code dir="ltr">(Staged $staged, int $after = 0)</code> —
     رکوردهای `Imports\Records` را زیر کلیدهایی اکیدا صعودی می‌دهند، از بعد از <code dir="ltr">$after</code> (رباتی که از هشت نوع
     آخر چیزی ندارد از `Contracts\GivesNothingElse` استفاده می‌کند، که از هر کدام هیچ نمی‌دهد تا درایور مال خودش را داشته
     باشد): هسته وقتی زمان قدمش تمام شود می‌ایستد و بعدا از آخرین کلیدی که نوشته
     ادامه می‌دهد. کلید همان ردیفی است که رکورد از آن می‌آید (seq در
     <code dir="ltr">Staged::rows()</code>)، یا — برای جدول کوچکی که یک‌جا خوانده (<code dir="ltr">Staged::all()</code>) و به
     ترتیبی از آن خودش چیده می‌شود، مثل پلن‌های Faoxima و MirzaBot — جای آن در همان ترتیب، از ۱: نسخه نگه‌داشته‌شده هرگز تغییر
     نمی‌کند، پس هر دو یکسان ادامه پیدا می‌کنند. ردیفی که خوانده نشود کنار گذاشته می‌شود، یا با آنچه دارد داده می‌شود — هرگز
     دلیلی برای ایستادن نیست.
   - هر رکورد شناسه خود ربات دیگر برای آن چیز را دارد (<code dir="ltr">$key</code>)، که هسته همراه آنچه از آن ساخته شده به
     یاد می‌سپارد: انتقال بعدی از همان ربات آن را می‌شناسد و دیگر نمی‌آورد (و اگر مالک حذفش کرده باشد، برنمی‌گرداند) —
     پس کلید چیزی است که آن چیز با آن شناخته می‌شود و می‌ماند: شناسه ربات برای یک کاربر یا سرویس، خود کد برای یک کد، شماره
     برای یک کارت، چت برای یک کانال؛ هرگز جایی که جابه‌جا می‌شود. رکورد می‌گوید ربات چه داشت — کاربری که آن‌جا خرید کرده بود
     (<code dir="ltr">ImportedCustomer::$boughtBefore</code>: این‌جا کاربر تازه نیست)، پنلی که فروش تازه‌اش بسته بود و ظرفیتش
     (<code dir="ltr">ImportedPanel::$active</code>، <code dir="ltr">$capacity</code>)، پلنی که فقط نماینده‌هایش می‌دیدند یا
     دیگر نمی‌فروخت (<code dir="ltr">ImportedPlan::$agentsOnly</code>، <code dir="ltr">$selling</code>: هر دو خاموش می‌آیند،
     هرچه مالک بگوید) — و هسته تصمیم می‌گیرد چه چیزی از آن
     بیاید (کلیدهای مالک، فرم‌ها و قانون‌های فروشگاه: کارت همیشه خاموش می‌آید)، و بقیه را می‌شمارد و گزارش می‌کند
     (`Enums\ProblemReason`). ردیفی که خوانده نشود کنار گذاشته می‌شود؛ خطایی که از <code dir="ltr">survey()</code> یا یک
     generator بیرون بیاید کل انتقال را ناموفق می‌کند (`Imports::BROKEN`، نوشته‌شده در لاگ)، چون هر قدم روی همان ردیف
     می‌ایستاد.
2. **ثبت آن** در `bootstrap/container.php`: <code dir="ltr">$c-&gt;get(&lt;Name&gt;Migrator::class)</code> را به
   `import.migrators` اضافه کنید.
3. **پنل‌ها** به هیچ چیز نیاز ندارند: کارتش از توصیف شما می‌آید. اینکه پشتیبان خود ربات کجا پیدا می‌شود را می‌شود با کلیدش
   در `BACKUP_FROM` (`resources/panel/src/components/imports/start-card.tsx`) زیر بارگذاری گفت.
4. **تست‌ها**:
   - پوشه <code dir="ltr">tests/Unit/Imports/&lt;Name&gt;/</code> — روی `Tests\Fakes\ArrayStaged`، یک `Staged` درون حافظه از
     ردیف‌هایی که به آن می‌دهید: شناختن (دیتابیس همان ربات بله، دیتابیس خویشاوندانش نه — و درایور خویشاوندان به دیتابیس
     این ربات نه)، survey (تعدادها، پنل‌ها با کانکتورها و اتصال‌هایشان — هر اتصال با فرم سرور کانکتورش سنجیده می‌شود —،
     گروه‌ها، مدیران، آنچه نمی‌آید، هشدارها)، نگاشت هر generator و حالت‌های مرزی‌اش، و ادامه دادن بعد از یک کلید؛
   - فایل‌های dump نمونه از اسکیمای واقعی ربات با ردیف‌های ساختگی، در <code dir="ltr">tests/Fixtures/imports/&lt;name&gt;/</code>
     — با فرمت پشتیبان خودش و یک `mysqldump`، مثل `backup-php.sql` و `backup-mysqldump.sql` برای Faoxima — که از اول تا
     آخر از راه sourceها خوانده و نوشته می‌شوند (`tests/Feature/Imports/FaoximaEndToEndTest.php`)؛
   - تست‌های هسته و API از `Tests\Fakes\FakeMigrator` استفاده می‌کنند، درایور انتقالی که رکوردهایی را که به آن داده شده
     می‌دهد.

درایورهای امروز **MirzaBot** و **Faoxima** هستند، از یک نسل: Faoxima از MirzaBot ساخته شده، و ربات‌های این نسل کاربران،
مقدارها و قیمت نماینده‌هایشان را یکسان نگه می‌دارند و تقریبا همان چیزها را باید به مالک بگویند. آنچه مشترک دارند در
`Migrators/MirzaBot` است، تا درایور هر انشعاب دیگری از MirzaBot هم از آن استفاده کند:

- کلاس `Cell` — خواندن مقداری که این نسل می‌نویسد: جای‌نگه‌دارها («none»، «null») یعنی هیچ، عددهایی که به شکل متن نگه
  داشته شده‌اند (رقم فارسی، جداکننده هزارگان)، زمان‌های unix، فهرست‌های جداشده با ویرگول، و <code dir="ltr">chat()</code>،
  چتی که عضویت در کانال اجباری در آن بررسی می‌شد؛
- کلاس `Line` — جدول‌های اصلی‌ای که هر دیتابیس این نسل دارد (<code dir="ltr">missing()</code>، همان که هر
  <code dir="ltr">recognize()</code> از آن شروع می‌کند)، و کانال‌های اجباری و کارت‌های بانکی‌اش که یکسان خوانده می‌شوند؛
- کلاس `People` — کاربران (`user`) با کیف پول، سطح نمایندگی (`n` و `n2`، گروه‌های «نماینده عادی» و «نماینده پیشرفته») و
  شماره‌های معاف، و مدیران (`admin`) با نقششان. کاربر فقط وقتی مال یک ربات نماینده (`botsaz`) است که هیچ چیزی او را به خود
  ربات وصل نکند — موجودی، سطح نمایندگی، ردیفی در مدیران، ربات نماینده‌ای از آن خودش، فاکتوری از خود ربات —: ستون
  <code dir="ltr">user.bottype</code> آخرین ربات نماینده‌ای را که باز کرده نام می‌برد و هرگز پاک نمی‌شود، و کاربران ربات
  نماینده کیف پولشان را در فایل‌های همان ربات دارند. متد <code dir="ltr">census()</code> آن‌ها را در یک `Census` می‌شمارد —
  عددها، گروه‌ها و مدیران صفحه بررسی، و هشدارهایی که هر ربات این نسل یکسان می‌گوید، با حرف خود هر ربات درباره خرید اعتباری
  نماینده‌هایش و تخفیف اختصاصی کاربرانش در جای خودش (<code dir="ltr">warnings($credit, $personal)</code>)؛
- کلاس `Twins` — محصول نماینده‌ها جفت‌شده با همتای کاربری‌اش با همان حجم، روز و پنل‌ها، به‌عنوان قیمت نماینده همان پلن؛
- کلاس `Sold` — هر محصول یا سرویس زیر کدام پلن فروخته شده: سرویس از روی نام محصولش روی پنل خودش، وگرنه از روی حجم و
  روزش روی همان پنل؛
- ویژگی (trait) `LinePanels` — آنچه `Panels` هر ربات درباره ردیف‌های `marzban_panel` یکسان جواب می‌دهد: پنل‌هایی که کاربر دارند و
  آن‌هایی که فروش دستی داشتند، پنل از روی کدش، کانکتور هر نوع (`DRIVERS` همان کلاس)، و پنل‌ها همان‌طور که انتقال آن‌ها را
  می‌آورد، با مقدارهای فرم سرور؛ کلاس خود ربات راه ورودش به پنل (<code dir="ltr">way()</code>)، باز بودن پنل برای فروش
  تازه (<code dir="ltr">open()</code>)، فروختن یک خرید اضافه آن‌جا (<code dir="ltr">sells()</code>) و اکانت تستی که می‌داد
  (<code dir="ltr">test()</code>) را می‌گوید. از این‌ها قیمت یک خرید اضافه برای کاربران پنل
  (<code dir="ltr">extraPrice()</code>)، پنل‌هایی که قیمت خرید اضافه‌شان نمی‌آید (<code dir="ltr">extrasLeft()</code>)،
  پنل‌هایی که فقط به بعضی کاربران نشان داده می‌شدند (<code dir="ltr">hiding()</code>) و پنل‌های Hiddify که لینکشان کلید ادمین
  را در خود داشت (<code dir="ltr">adminKeyInLinks()</code>) به دست می‌آید؛
- کلاس `Notes` — بقیه آنچه یکسان گفته می‌شود: قیمت‌های جدای نماینده پیشرفته، پرداخت‌های منتظر تایید، درخواست‌های حذف سرویس یا
  برگشت پول که رسیدگی نشده بود (<code dir="ltr">refunds()</code>)، و پنل‌ها (لینک‌هایی که از ربات می‌گذشت، لینک‌های Hiddify که
  کلید ادمین را در خود داشتند، 3X-UI با روش ورود قدیمی، گواهی‌هایی که هرگز بررسی نشد، ساعت Hiddify، نسخه‌ای که NX-Panel و
  S-UI لازم دارند، و پنل‌هایی که کانکتوری با آن‌ها حرف می‌زند ولی اضافه نمی‌شوند، چون ربات آدرس یا کلیدی از آن‌ها نگه
  نداشته)؛
- کلاس `Config` — تنظیمات ربات، یک نقشه برای هر دامنه (`setting`، `pay`، `shop`، `topic`)، در هر جدولی که نسخه‌اش آن‌ها را
  نگه دارد؛
- کلاس `Payments` (با `Gateway`، یک روش پرداخت همان‌طور که ربات نامش را می‌برد) — درگاه‌های آنلاینی که با کلیدشان روشن داشت،
  به‌عنوان روش‌های فروشگاه یا آنچه نمی‌آید، حد مبلغ و راهنمای روش کارت به کارتش، کاربرانی که کارت‌هایش را از آن‌ها پنهان
  می‌کرد یا فقط به آن‌ها نشان می‌داد، و کش‌بکش؛
- کلاس `PlanTerms` — آنچه پلن جز حجم، روز و قیمت محصولش نگه می‌دارد: تعداد کاربرش، و ترتیب دسته‌بندی‌هایش؛
- کلاس `ShopSettings` — تنظیمات کل ربات که فروشگاه جایی برایشان دارد، هر گروه از «تنظیمات ربات» یک رکورد، با هشدارهای آنچه
  خاموش، با نزدیک‌ترین حد یا اصلا نیامد؛
- کلاس `Tutorials` — آموزش‌های «📚 آموزش» آن (و لینک‌های برنامه MirzaBot)، بدون فایل‌هایشان؛
- کلاس `Tickets` — گفت‌وگوهای پشتیبانی‌اش (`support_message`)، هر کدام کد پیگیری یک کاربر، با تعداد آن‌هایی که هنوز منتظر
  پشتیبانی‌اند.

هر کدام درایور، `Panels` (ردیف‌های `marzban_panel` آن، از راه `LinePanels`: کانکتور هر نوع و راه ورودش) و `Catalog`
(محصول‌هایش به‌عنوان پلن، از راه `Twins`، و آنچه زیر هر کدام فروخته شده، یک `Sold`) خودش را دارد: **MirzaBot** (`Migrators/MirzaBot`، هر نسخه از
نسخه‌های قدیمی 5.x تا 0.9.3 و بعدتر — جدول‌هایش در 0.9.3 حروف بزرگشان را از دست دادند، و `Names` نام را به هر دو شکل
می‌خواند —، که نسخه‌اش را در دیتابیس نگه نمی‌دارد) و **Faoxima** (`Migrators/Faoxima`، نسخه 1.x آن، که آن هم نسخه‌اش را
نگه نمی‌دارد). درایور یک انشعاب دیگر همین سه را با تست‌هایش می‌نویسد، و نشانه‌هایش را به <code dir="ltr">recognize()</code>
خویشاوندانش یاد می‌دهد.

</div>
