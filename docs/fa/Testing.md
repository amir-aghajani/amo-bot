[English](../Testing.md)

<div dir="rtl" lang="fa">

# تست

این صفحه می‌گوید تست‌ها را چطور اجرا کنید، هر نوع تست را چطور بنویسید، و مجموعه تست از تغییر شما چه می‌خواهد. هیچ چیز را نمی‌شود
اینجا با پنل VPN، درگاه پرداخت یا تلگرام واقعی امتحان کرد؛ پس تنها دلیلی که نشان می‌دهد فروشگاه کار می‌کند همین تست‌هاست: حدود
۱۴٬۶۰۰ تست PHP، و بیش از ۱٬۰۰۰ تست برای منطق پنل‌ها.

## اجرای تست‌ها

| دستور | چه چیزی را اجرا می‌کند |
|---|---|
| `vendor/bin/phpunit tests/Feature/GiftCodesTest.php` | یک فایل؛ برای یک تست، <code dir="ltr">--filter testName</code> را هم اضافه کنید |
| `composer test` | کل مجموعه تست PHP در یک پروسه، که چند دقیقه طول می‌کشد ([تکه‌تکه](#اجرای-تکه‌تکه) چند برابر سریع‌تر است) |
| `composer check` | سبک کد، PHPStan و تست‌های PHP |
| `pnpm test` | تست‌های پنل‌ها؛ `pnpm check` نوع‌ها، linter و بقیه را هم اضافه می‌کند |
| `php scripts/docs.php --check` | مستندات: صفحه تولیدشده‌ای که کهنه است، لینکی که به جایی نمی‌رسد |

تست‌ها فقط PHP با افزونه `pdo_sqlite` می‌خواهند: نه سرور دیتابیس، نه شبکه، نه `config.php` خودتان. با `gd`، `sodium` و `zip`
هیچ تستی به خاطر نبودن افزونه از قلم نمی‌افتد (skip)
(`php -d extension=sodium -d extension=zip vendor/bin/phpunit`). پیش از هر Pull request، `composer check` و `pnpm check` را
اجرا کنید ([توسعه](Development.md#بررسی‌ها)).

### اجرای تکه‌تکه

هر پروسه دیتابیس، پوشه و ساعت خودش را دارد، پس مجموعه را می‌شود در چند پروسه کنار هم اجرا کرد؛ مثلا در Bash (در ویندوز، Git
Bash)، هشت تا:

```bash
rm -rf build/shards && mkdir -p build/shards
find tests -name '*Test.php' | awk '{ print > ("build/shards/list" NR % 8) }'
for i in 0 1 2 3 4 5 6 7; do
  php vendor/bin/phpunit --no-progress --do-not-cache-result $(cat build/shards/list$i) > build/shards/out$i.txt 2>&1 &
done; wait
grep -hE '^(OK|Tests:|[0-9]+\) |PHP Fatal)' build/shards/out*.txt
```

گزینه <code dir="ltr">--do-not-cache-result</code> نمی‌گذارد همه با هم روی یک فایل cache بنویسند. تکه‌ای که نه `OK` نوشته و نه
<code dir="ltr">Tests:</code>، تا آخر نرفته است: فایلش را بخوانید.

### وقتی تستی شکست می‌خورد

- ترتیب اجرا تصادفی است. seed آن چاپ می‌شود و <code dir="ltr">--random-order-seed=…</code> دقیقا همان ترتیب را تکرار می‌کند.
- در طول تست، لاگ جایی نوشته نمی‌شود. متد <code dir="ltr">logs()</code> از لحظه‌ای که صدایش بزنید هر چه را لاگ شود نگه می‌دارد:
  برای فهمیدن دلیل شکست، اول تست صدایش بزنید.
- هر warning، deprecation، notice یا خروجی ناخواسته، و تستی که هیچ assertی ندارد، هم اجرا را ناموفق می‌کند.

## زمینه مشترک همه تست‌ها

- **پیکربندی جداگانه** (`TestCase::CONFIG`): دیتابیس SQLite در حافظه، `APP_KEY` ثابت، بدون توکن ربات و بدون اطلاعات ورود به
  پنل. همه فایل‌هایی که برنامه می‌نویسد (`TestCase::FILES`) به پوشه همان اجرا می‌رود، که بعد از هر تست خالی می‌شود.
- **بدون شبکه و بدون انتظار.** هر درخواست خروجی پاسخ «شبکه‌ای نیست» می‌گیرد، تا وقتی تست یک [فیک](#فیک‌ها) بخواهد؛ sleep هم
  واقعا صبر نمی‌کند.
- **نقطه شروع یکسان.** هر تست داخل یک تراکنش اجرا می‌شود که بعد از آن rollback می‌شود. container به همان چیزی برمی‌گردد که بعد از
  boot در آن بود، هیچ Sessionی باز نیست، و هر چه تست به اتصال دیتابیس وصل کرده برداشته می‌شود. پس هیچ تستی اثر تست دیگری را
  نمی‌بیند.
- **ساعت ایستاده است**، روی همان ثانیه‌ای که تست شروع شده، تا وقتی <code dir="ltr">Carbon::setTestNow()</code> جابه‌جایش کند.
  leaseها، throttle و کدهای TOTP همین ساعت را می‌خوانند و تست هم باید همین را بخواند: <code dir="ltr">now()</code>، نه
  <code dir="ltr">time()</code>. (عمر فایل با ثانیه واقعی است: تستی که با آن کار دارد این را در یک کامنت می‌گوید و برای سیستم کند
  جا می‌گذارد. بودجه زمانی یک اجرا هم با ثانیه واقعی است، ولی تست کاری که یک صفحه باز جلو می‌برد آن را با
  <code dir="ltr">Budget::setTestNow()</code> نگه می‌دارد؛ آن وقت یک درخواست روی هر سیستمی کار را تا آخر می‌برد.)
- **فروشگاه در تهران است** (`TestCase::ZONE`)، سه ساعت و نیم جلوتر از UTC که برنامه زمان‌ها را با آن نگه می‌دارد؛ پس کدی که این
  دو را با هم اشتباه بگیرد شکست می‌خورد. زمانی که ذخیره می‌شود یا API برمی‌گرداند به UTC نوشته می‌شود
  («2026-10-20T20:30:00+00:00»)، و زمانی که کاربر می‌خواند به ساعت فروشگاه («۲۹ مهر ۱۴۰۵، ۰۰:۰۰»). متد
  <code dir="ltr">shopTime('2026-10-10 22:30:00')</code> لحظه‌ای را می‌دهد که ساعت فروشگاه این را نشان می‌دهد. برای منطقه زمانی
  دیگر <code dir="ltr">LocalTime::use('America/Havana')</code> را صدا بزنید؛ خودش به حالت قبل برمی‌گردد.
- **همه جدول‌ها پیشوند دارند** (`TestCase::TABLE_PREFIX`، یعنی <code dir="ltr">amo_</code>)، مثل فروشگاهی که دیتابیسش با
  برنامه‌های دیگر مشترک است؛ پس SQLی که نام جدول را بی‌پیشوند بنویسد شکست می‌خورد. تستی که یک دستور SQL را از روی جدولش می‌شناسد،
  نام آن را با <code dir="ltr">sqlTable('orders')</code> می‌نویسد.

## نوشتن تست

نام تست جمله‌ای است که می‌گوید چه چیزی ثابت می‌شود (`testTheMoneyMovesWithALineInEachWalletNamingTheOther`). کلاسش یک docblock
دارد که می‌گوید چه چیزی را پوشش می‌دهد، و ردیف‌هایش از [فیکسچرها](#فیکسچرها) می‌آید. اول کاری را بسنجید که فروشگاه *کرده* (سفارش،
خط دفتر تراکنش تا تومان آخر، درخواستی که به پنل رفته) و بعد چیزی را که گفته است.

**تا شکستش را ندیده‌اید به آن اعتماد نکنید.** همان خطی از محصول را که تست درباره‌اش است خراب کنید، تست را اجرا کنید، و خط را سر
جایش برگردانید. تستی که در هر دو حالت قبول شود چیزی را ثابت نمی‌کند و از نبودنش بدتر است.

### کلاس‌های پایه

| کلاس | برای | چه می‌دهد |
|---|---|---|
| `Tests\TestCase` | unit test که به برنامه نیاز دارد | <code dir="ltr">app()</code>، <code dir="ltr">service()</code>، <code dir="ltr">config()</code>، <code dir="ltr">swap()</code>، <code dir="ltr">logs()</code>، <code dir="ltr">configFile()</code>، <code dir="ltr">scratchDir()</code>، و فیک‌ها |
| `Tests\DatabaseTestCase` | هر چیزی که به دیتابیس دست می‌زند | تراکنش دور هر تست، `Fixtures`، <code dir="ltr">whileListening()</code> |
| `Tests\HttpTestCase` | API | <code dir="ltr">get()</code>، <code dir="ltr">postJson()</code>… (با هدر CSRF)، <code dir="ltr">send()</code> (بدون آن)، <code dir="ltr">upload()</code>، <code dir="ltr">loginAsAdmin()</code>، <code dir="ltr">loginAsAgent()</code>، <code dir="ltr">openShop()</code>، <code dir="ltr">bearer()</code>، <code dir="ltr">loginAsStaff()</code>، <code dir="ltr">storeApi()</code>، <code dir="ltr">unchecked()</code>، <code dir="ltr">decode()</code> |
| `Tests\BotTestCase` | ربات تلگرام | <code dir="ltr">send($this->message(…))</code>، <code dir="ltr">tap()</code>، <code dir="ltr">contact()</code>؛ برای گروه گزارش‌ها <code dir="ltr">groupTap()</code>، <code dir="ltr">groupText()</code>، <code dir="ltr">groupReply()</code>، <code dir="ltr">botMembership()</code>؛ برای مدیریت <code dir="ltr">owner()</code>، <code dir="ltr">tapAs()</code>، <code dir="ltr">sayAs()</code>. بعد، برای دیدن نتیجه: <code dir="ltr">said()</code>، <code dir="ltr">lastSaid()</code>، <code dir="ltr">calls()</code>، <code dir="ltr">params()</code>، <code dir="ltr">popup()</code>، <code dir="ltr">inlineKeyboard()</code>، <code dir="ltr">callbacks()</code>، <code dir="ltr">buttonsUnder()</code>، <code dir="ltr">offered()</code>، <code dir="ltr">windowButtons()</code>، <code dir="ltr">windowLabels()</code>، <code dir="ltr">windowButton($data)</code> |

کلاسی که نه برنامه را لازم دارد و نه دیتابیس را، از `TestCase` خود PHPUnit ارث می‌برد.

### یک endpoint

```php
public function testABatchOfNoCodesIsRefusedUnderItsCountAndMakesNone(): void
{
    $this->loginAsAdmin();

    $answer = $this->postJson('/api/admin/gift-codes', ['count' => 0, 'kind' => 'wallet', 'amount' => '50000', 'batch' => 'نوروز']);

    self::assertSame(422, $answer->getStatusCode(), (string) $answer->getBody());
    self::assertSame(['count'], array_keys($this->decode($answer)['errors']));
    self::assertSame(0, GiftCode::query()->count(), 'nothing was made');
}
```

**هر درخواست و هر پاسخ با `resources/api/openapi.yaml` مقایسه می‌شود** ([قرارداد API](API-Contract.md)): مسیر، query (پارامتری که
عملیات نامش را نبرده تست را ناموفق می‌کند)، هدرها، بدنه، کد وضعیت، content type و تک‌تک فیلدها. فیلدی که در قرارداد نیست تست را
ناموفق می‌کند، و نبودن فیلد اجباری هم. پس عملیات تازه را اول در قرارداد بنویسید. درخواستی که هیچ کلاینتی نمی‌فرستد با
<code dir="ltr">unchecked()</code> فرستاده می‌شود؛ پاسخش باز هم بررسی می‌شود. فقط فیلدهای داخل فهرستی که هیچ تستی پرش نکرده از چشم
این بررسی دور می‌ماند: در پاسخ‌ها، هر فهرست دست‌کم یک ردیف داشته باشد.

آن را از طرف همه کسانی هم بفرستید که اجازه ندارند: نقش دیگر، نماینده دیگر، کاربر فروشگاه دیگر. در این تست‌ها فروشگاه نصب‌شده
حساب می‌شود؛ <code dir="ltr">installed(false)</code> فروشگاهی تازه را بازی می‌کند.

### یک صفحه ربات

```php
public function testAShopThatGivesNoTestsSaysSoAndAsksNoPanel(): void
{
    $this->fakePanel();
    $this->sellingServer();

    $this->send($this->message('/free'));

    self::assertSame(self::text(BotText::TestOff), $this->lastSaid());
    self::assertSame([], $this->panelHttp()->calls());
}
```

تلگرام فیک هر چه را تلگرام واقعی نمی‌پذیرد رد می‌کند: HTML خراب، متن بیش از حد بلند، دکمه نامعتبر. متدهای
<code dir="ltr">windowCall()</code> و <code dir="ltr">buttonsCall()</code> هم اگر صفحه‌ای نشان داده نشده باشد شکست می‌خورند، تا
«این دکمه نیست» درباره صفحه‌ای که اصلا نیامده درست درنیاید. چون ساعت ایستاده، بیست‌ویکمین پیام یک چت برای ربات flood است و جواب
نمی‌گیرد، و <code dir="ltr">send()</code> با همین توضیح شکست می‌خورد: بین زدن دکمه‌ها ساعت را جلو ببرید (تستی که خود flood را
می‌سنجد، <code dir="ltr">$floods</code> را روشن می‌کند).

### یک درگاه پرداخت

هر درگاه تست خودش را دارد، <code dir="ltr">&lt;Name&gt;PaymentsTest</code>: پرداخت‌شده، ردشده، بسته‌شده، پرداخت کمتر از مبلغ، و
callback جعلی، تکراری یا زودتر از موعد. بعد نوبت خط‌هایش در `GatewayAnswersLostTest` است، که همه درگاه‌های آنلاین را با پاسخی
امتحان می‌کند که هیچ‌وقت نرسیده: timeout، یک 200 خالی، صفحه یک پراکسی، JSON سایتی دیگر، یا خطایی که بعد از انجام کار آمده. هیچ‌کدام
حرف درگاه حساب نمی‌شود، و پرسش بعدی پرداخت را فقط یک بار تسویه می‌کند. با <code dir="ltr">answerLost($path, $instead)</code> در هر
تستی می‌شود چنین پاسخی را بازی کرد.

درگاه آنلاین تازه این خط‌ها را آنجا دارد، همه زیر یک نام، یعنی نام سازنده‌اش در `Fixtures` بدون `Method` (`payStar` برای
<code dir="ltr">payStarMethod()</code>): فیکش در `GATEWAYS`، کلیدی که هیچ‌وقت نباید به لاگ برسد در `KEYS`، یک `yield` در
<code dir="ltr">asks()</code> برای هر درخواستی که <code dir="ltr">check()</code> آن می‌فرستد، یکی در
<code dir="ltr">bareYeses()</code> برای بله‌ای که پرداخت یا مبلغی را نام نمی‌برد، و جایش در
<code dir="ltr">gateway()</code>، که مشتری روی فیک پرداخت می‌کند. تست `testEveryOnlineGatewayTheShopHasIsAskedHere` تا
وقتی اولی و سومی نباشند رد می‌شود. دو فهرست دیگر هم آن را می‌خواهند: `Unit\Payments\GatewayRegistryTest` (کلید همه
درایورها، به ترتیب) و برای درگاهی که Webhook دارد `Updates\HeldRequestsTest` (`HeldRequests::WEBHOOKS`).

برای [شبکه](Drivers.md#پرداخت-مستقیم-روی-بلاکچین) تازه‌ای از پرداخت مستقیم روی بلاکچین هم همین‌ها لازم است، بدون تکرار چیزی که همه
شبکه‌ها یک جور انجام می‌دهند: آن کار `ChainGatewayTest` است، روی `FakeNetwork` که از نوع خاصی نیست، و آنچه باید فقط یک بار رخ بدهد
کار `ChainBookTest`. تست خودش، مثل `TronChainPaymentsTest`، می‌گوید کیف پول را چطور می‌خواند (فهرستی که نیمه‌کاره بریده شده،
فهرستی که جلو نمی‌رود، ردیفی که کسی نمی‌تواند بخواند، واریزی که فقط شبیه واریز است) و یک پرداخت را از اول تا آخر می‌برد.
`LateCoinPaymentTest` آنچه را که بعد از تمام شدن پرسش‌های فروشگاه می‌آید در طول چند روز دنبال می‌کند: ساعت را جلو می‌برد و مثل
زمان‌بند <code dir="ltr">OnlinePaymentsTask::run()</code> را اجرا می‌کند. همه چیزهای بالاتر از درگاه، یعنی صفحه، endpoint و گزارش، بدون هیچ شبکه‌ای تست
می‌شوند: trait `Tests\Support\PaysOnChain` درایوری زیر فروشگاه می‌گذارد (`Support\ChainDriver`) که واریزش و حرف شبکه‌اش را خود تست
تعیین می‌کند. کیف پولی که همین حالا خوانده شده دوباره خوانده نمی‌شود و ساعت هم ایستاده است: برای اینکه بررسی بعدی از نو بخواند،
ساعت را بیش از ده ثانیه جلو ببرید.

### کانکتور یک پنل VPN

تست قرارداد هر کانکتور، همه درخواست‌هایش را با توصیف خود پنل مقایسه می‌کند (`PanelDescription`، از روی
<code dir="ltr">tests/Fixtures/&lt;panel&gt;-openapi.json</code>) و هر عملیات را با همه شکل‌های شکست یک درخواست:
<code dir="ltr">PanelFailures::all()</code> هر خطا را می‌دهد، با اینکه آیا پنل ممکن است با وجود آن کار را انجام داده باشد،
و کمک‌دست آن `CatchesPanelFailures` چیزی را که کانکتور throw کرده. قاعده این است: پاسخی که فهمیده نشده هیچ‌وقت به معنی «چیزی آنجا نیست» نیست، و
«شاید انجام شده» هیچ‌وقت «انجام نشده» نیست. اینکه فروشگاه بعد از آن چه می‌کند در `PanelNotUnderstoodTest` و `LostAnswersTest` است.

### دو بار، هم‌زمان، یا نیمه‌کاره

- **یک درخواست دو بار**: `RequestsDoneOnceTest`؛ یک کلید، یک ردیف، و همان پاسخ اول.
- **دو درخواست هم‌زمان**: trait به نام `Tests\Support\EveryMoment` درخواست دوم را کامل بین دو خواندن درخواست اول اجرا می‌کند، در
  تک‌تک لحظه‌های ممکن (`Store\StoreTwoAtOnceTest`).
- **پروسه می‌میرد**، بعد از پاسخ پنل و پیش از ثبت آن: `PanelWritesOnceTest`؛ و در مدیریت ربات، `UnsavedChat` همان دکمه را با همان
  وضعیت قبلی چت دوباره می‌زند.
- **بن‌بست (deadlock)**: trait به نام `Tests\Support\Deadlocks` دستورهای بعدی را همان‌طور ناموفق می‌کند که MariaDB بن‌بست را
  می‌شکند (خطای 1213)، و <code dir="ltr">outermost()</code> مثل بیرونی‌ترین تراکنش دوباره امتحان می‌کند.
- **قفل ردیف**: SQLite چنین قفلی ندارد، پس `ShownLocks` قفلی را که یک خواندن می‌خواهد در SQL آن می‌نویسد.
- **در یک لحظه دقیق**: <code dir="ltr">whileListening($event, $listener, $work)</code>، که بعد از کار listenerهای خود برنامه را
  برمی‌گرداند. هیچ‌وقت listenerی را دستی با <code dir="ltr">forget()</code> برندارید. متد
  <code dir="ltr">withTheTurnOver($work)</code> کار را طوری اجرا می‌کند که انگار نوبت زمان‌بند رو به پایان است.
- **ردی که هیچ‌جا چیزی ننوشته**: `WholeDatabase`، پیش و پس از کار.

### جایگزین‌ها (double)

در طول یک تست فقط یک container هست، مثل یک درخواست واقعی. چیزی را جایگزین کنید که در انتهای زنجیر است (یک transport، مسیر یک
فایل)، نه سرویسی که بقیه نگهش داشته‌اند. متد <code dir="ltr">swap($id, $double, ...$rebuild)</code> برای جایگزین‌های نادر و یک‌باره
است: نام چیزهایی را می‌گیرد که پیش‌تر ساخته شده‌اند و نسخه قبلی را در دست دارند، تا دوباره با جایگزین ساخته شوند.

## فیکسچرها

ردیف‌ها از `Tests\Support\Fixtures` می‌آیند، نه از <code dir="ltr">Model::create()</code> داخل تست. هر سازنده برای چیزهایی که
معمولا به تست ربطی ندارند مقدار پیش‌فرض دارد، و برای بقیه <code dir="ltr">$overrides</code> که آخر از همه اعمال می‌شود.

- **ردیف‌ها**: <code dir="ltr">customer()</code>، <code dir="ltr">webCustomer()</code>، <code dir="ltr">admin()</code>،
  <code dir="ltr">plan()</code>، <code dir="ltr">sellingServer()</code> (روی پنل فیک و آماده فروش)،
  <code dir="ltr">fakeServer()</code>، <code dir="ltr">panelServer()</code>، <code dir="ltr">cardMethod()</code>،
  <code dir="ltr">purchaseOrder()</code>، <code dir="ltr">cardPayment()</code>، <code dir="ltr">receipt()</code>،
  <code dir="ltr">subscription()</code>، <code dir="ltr">agent()</code>، <code dir="ltr">agentBot()</code>،
  <code dir="ltr">website()</code>، <code dir="ltr">customerSession()</code>، <code dir="ltr">ticket()</code>،
  <code dir="ltr">review()</code> و بیشتر.
- **صحنه‌های کامل**: <code dir="ltr">buy()</code> (پرداخت با کیف پول)، <code dir="ltr">renew()</code>،
  <code dir="ltr">paidByCard()</code> (رسیدی که فرستاده و تایید شده)، <code dir="ltr">reportGroup()</code> (وصل‌شده، با همه
  تاپیک‌ها)، و کلید برنامه‌ها (<code dir="ltr">referralProgram()</code>، <code dir="ltr">agencyProgram()</code>،
  <code dir="ltr">extrasOnSale()</code>…).
- **موجودی‌ها از دفتر تراکنش می‌آیند**: <code dir="ltr">wallet($user, $balance)</code> و
  <code dir="ltr">traffic($bot, $gb)</code> همان یک خطی را اضافه می‌کنند که موجودی را به آن عدد می‌رساند.
- **فروشگاه نماینده**: فیکسچر را داخل <code dir="ltr">CurrentBot::run($bot, …)</code> بگذارید، وگرنه در فروشگاه فعلی ساخته
  می‌شود.
- **چه کسی کار را می‌کند**: <code dir="ltr">panelActor()</code> و <code dir="ltr">groupAdminActor()</code> برای سرویسی که مستقیم
  صدا می‌زنید؛ <code dir="ltr">linkOwner($telegramId)</code> یک حساب را در ربات مالک می‌کند.
- **مینی‌اپ**: <code dir="ltr">miniApp()</code> با کلید فروشگاهش، و <code dir="ltr">launchData()</code> که مثل خود تلگرام امضا شده
  (برای داده نامعتبر، `Tests\Support\TelegramLaunch` آن را فیلد به فیلد می‌سازد).
- **برای یک حوزه خاص، trait**: `Tests\Feature\Metering\MeteredServices` (پرداخت به ازای مصرف)، و در `Tests\Support`، `GiftRows`
  (هدیه همراه خرید) و `BackupFiles` (پشتیبانی که گرفته، تغییر داده و برگردانده می‌شود).
- **تصویری که فقط باید تصویر باشد**: `Tests\Support\Pixel::PNG`.
- **قیمت به ارز دیگر**: نرخ را مثل مالک، با <code dir="ltr">RateUpdater::configure()</code> بگذارید
  ([ساختار داخلی: نرخ ارز](Internals-Rates.md#تست‌ها)).

## فیک‌ها

هر فیک جای یکی از طرف‌های بیرونی را می‌گیرد و آنچه را برنامه برایش فرستاده ثبت می‌کند. فیک سرویس HTTP یک handler از Guzzle است که
زیر تنها کلاینت خروجی برنامه می‌نشیند: <code dir="ltr">outgoingFake($class)</code> بار اولی که تست بخواهد آن را سر جایش می‌گذارد و
بعد از تست، کلاینت دوباره آفلاین می‌شود. درگاه‌ها و بیشتر فیک‌های دیگر helper خودشان را برای این کار دارند.

| فیک | به جای | دسترسی با |
|---|---|---|
| `Support\FakeTelegram` | Bot API و long pollهای bot:poll | <code dir="ltr">telegram()</code>: <code dir="ltr">reply()</code>، <code dir="ltr">fail()</code>، <code dir="ltr">on($method, …)</code>، <code dir="ltr">calls()</code>، <code dir="ltr">params()</code>، <code dir="ltr">sentTo()</code> |
| `Support\FakePanel` | هر HTTP خروجی دیگر: یک پنل VPN، Resend | <code dir="ltr">panelHttp()</code>: <code dir="ltr">ok()</code>، <code dir="ltr">fail()</code>، <code dir="ltr">raw()</code>، <code dir="ltr">refuse()</code>، <code dir="ltr">calls()</code>، <code dir="ltr">request()</code>، <code dir="ltr">params()</code>، <code dir="ltr">options()</code>؛ درخواستی که برایش پاسخی در صف نباشد تست را ناموفق می‌کند، مگر با <code dir="ltr">$obliging</code> |
| `Fakes\FakePanelDriver`، `Fakes\FakeProvider` | کانکتور یک پنل VPN، برای همه لایه‌های بالاتر از آن | <code dir="ltr">fakePanel()</code>، بعد سروری با `driver: fake`؛ <code dir="ltr">$failing</code> پیش از انجام کار خطا می‌دهد و <code dir="ltr">$unanswered</code> بعد از آن |
| `Support\FakeCustomPanel`، `FakePackagePanel` | یک «پنل سفارشی» شبیه Marzban، و پنل فروشنده‌ای با پکیج‌های ثابت | <code dir="ltr">outgoingFake(FakeCustomPanel::class)</code>؛ هر کدام را با propertyهای publicش می‌شود عمدا خراب کرد |
| `Support\FakeCubePay`، `FakeZarinpal`، `FakeAtlasPay`، `FakeAban`، `FakeAqayePardakht`، `FakeVariza`، `FakeBluepal`، `FakeRialit`، `FakeRikhtam`، `FakeNowPayments`، `FakeZibal`، `FakeNextPay`، `FakeBitPayIr`، `FakeVandar`، `FakePayPing`، `FakePayStar`، `FakeOxaPay`، `FakeCryptoPay`، `FakeCoinPayments` | API هر درگاه پرداخت | helper هم‌نام خودش (<code dir="ltr">cubePay()</code>، <code dir="ltr">zarinpal()</code>، <code dir="ltr">oxaPay()</code>، <code dir="ltr">coinPayments()</code> …)، و برای PayPing، PayStar و Crypto Pay <code dir="ltr">outgoingFake(FakePayStar::class)</code>. هر کدام مثل درگاه واقعی پرداخت را انجام می‌دهد، می‌بندد یا رد می‌کند، و <code dir="ltr">down()</code> از دسترس خارجش می‌کند؛ آن‌هایی که خودشان به فروشگاه خبر می‌دهند webhook خود را می‌نویسند تا تست بفرستدش (<code dir="ltr">FakeVariza::webhook()</code>، <code dir="ltr">FakeCryptoPay::webhook()</code>، <code dir="ltr">FakeNowPayments::ipn()</code>، <code dir="ltr">FakeRikhtam::deposit()</code>)، و <code dir="ltr">FakeOxaPay::notice()</code> و <code dir="ltr">FakeCoinPayments::notice()</code> بدنه یک اعلان را. <code dir="ltr">FakePayStar::pay()</code> چیزی را که بازگشت مشتری همراه دارد پس می‌دهد، برای <code dir="ltr">OnlinePayments::heardReturn()</code>؛ <code dir="ltr">FakeCoinPayments::clockAhead()</code> ساعتش را از ساعت فروشگاه جدا می‌کند، چون امضایی را که بیش از یک دقیقه از آن گذشته نمی‌پذیرد |
| `Support\FakeStars` | ستاره‌های تلگرام یک ربات: لینک‌هایی که ساخته و فهرست تراکنش‌هایش | <code dir="ltr">FakeStars::under($this-&gt;telegram())</code>: <code dir="ltr">pay()</code> یک لینک را با payload آن می‌پردازد، <code dir="ltr">refund()</code>، <code dir="ltr">fill()</code> فهرست را با فروش‌های دیگر پر می‌کند، و <code dir="ltr">$leftOut</code> موردهایی است که تلگرام از یک صفحه جا می‌اندازد. برای پاسخی که گم می‌شود، <code dir="ltr">outgoingFake(FakeStars::class)</code> همراه <code dir="ltr">telegramAsOutgoing()</code>، که درخواست‌های Bot API را از کلاینت خروجی می‌فرستد. فیکسچر <code dir="ltr">starsMethod()</code> ربات فروشگاه را در حال polling می‌گذارد، چون رباتی که پیام‌ها به آن نمی‌رسد ستاره نمی‌خواهد |
| `Support\FakeTronGrid`، `FakeBscNodes`، `FakeToncenter` | چیزی که سه بلاکچین از آن خوانده می‌شوند: TronGrid، نودهای عمومی BNB Smart Chain همراه یک نود اختصاصی، و toncenter؛ هر کدام روی زنجیره کوچکی مال خود تست | <code dir="ltr">outgoingFake(FakeTronGrid::class)</code>، و روشش از <code dir="ltr">tronChainMethod()</code>، <code dir="ltr">bscChainMethod()</code> و <code dir="ltr">tonChainMethod()</code>. متد <code dir="ltr">pay()</code> همان را می‌فرستد که پرداخت خواسته، و <code dir="ltr">transfer()</code>، <code dir="ltr">gram()</code> و <code dir="ltr">usdt()</code> هر چیز دیگری را: نهایی یا نه، ناموفق، یا از توکنی که فقط همان نام را دارد؛ <code dir="ltr">down()</code> از دسترس خارجش می‌کند (در نودها <code dir="ltr">$down</code>، یکی یکی با هاستشان)، و <code dir="ltr">stall()</code> فهرستی قدیمی را سر جایش نگه می‌دارد که همچنان جواب می‌دهد |
| `Support\FakeNetwork` | یک بلاکچین که از نوع خاصی نیست، یک `Network` بدون HTTP: فهرست بریده، جاافتادگی، تراکنشی که درباره‌اش چیزی نمی‌گوید | در خود تست ساخته و به `ChainGateway` داده می‌شود |
| `Support\FakeTelegramLogin`، `FakeGoogleLogin` | سرویس‌دهنده‌های OpenID | <code dir="ltr">telegramLogin()</code>، <code dir="ltr">googleLogin()</code> |
| `Support\FakeTurnstile`، `AltchaWidget` | بررسی Cloudflare؛ مرورگری که ALTCHA را حل می‌کند | <code dir="ltr">turnstile()</code>؛ <code dir="ltr">AltchaWidget::solve()</code> |
| `Fakes\RecordingMailTransport`، `RecordingSmsSender` | سرور ایمیل، سرویس پیامک | <code dir="ltr">mail()</code>، <code dir="ltr">sms()</code> |
| `Support\FakeRates` | منبع‌های نرخ ارز، هر کدام با پاسخ واقعی خودش (`tests/Fixtures/rates`) | <code dir="ltr">outgoingFake(FakeRates::class)</code>: <code dir="ltr">edit()</code>، <code dir="ltr">answer()</code>، <code dir="ltr">restore()</code>، <code dir="ltr">down()</code> |
| `Support\FakeGitHub`، `FakeRelease` | تازه‌ترین نسخه در GitHub، و نسخه‌ای که برای تست امضا شده | کلاس `UpdateTestCase` در تست‌های به‌روزرسانی |
| `Fakes\ProbedDriver` | دیتابیسی که تست به probe آن جواب می‌دهد | <code dir="ltr">probedDatabase($key)</code> |
| `Fakes\NullSleeper`، `RecordingSleeper` | صبر کردن | از موقع boot سر جایش است؛ دومی وقتی که تست می‌خواهد صبرها را بسنجد |

فیک هر درگاه از روی مستنداتش نوشته شده، نه از روی پاسخ‌های ضبط‌شده: جایی که مستندات چیزی نگفته، docblock فیک می‌گوید چه فرضی کرده
است. فیک‌های سه بلاکچین شکل پاسخ‌هایی را دارند که از خود سرویس‌ها خوانده شده، و درباره آنچه آن پاسخ‌ها نشان نداده‌اند همین را
می‌گویند.

## کنترل‌هایی فراتر از تست‌ها

بعضی تست‌ها به جای فهرستی دستی، خود routeها، قرارداد API، schema یا دکمه‌های ربات را یکی‌یکی می‌گردند. پس هر چیز تازه‌ای تا برایش
موردی ننویسید این تست‌ها را ناموفق می‌کند، و پیام خطا می‌گوید کجا بنویسید. پیش از شروع،
[تست‌هایی که سراغ چیز تازه را می‌گیرند](Extending.md#تست‌هایی-که-سراغ-چیز-تازه-را-می‌گیرند) را ببینید. این‌ها را کنترل می‌کنند:

- **چه کسی اجازه دارد.** تست `RouteGuardsTest` هر route را از همه guardها می‌گذراند، با ردیف فروشگاه دیگر هم.
  `AnotherShopsRowsTest` در هر بدنه و فیلتر API پنل‌ها و API مدیران وب‌سایت، ردیف فروشگاه دیگری را می‌گذارد، و
  `Store\CustomersWallTest` ردیف کاربر دیگری را در Store API: پاسخ باید همان باشد که برای شماره‌ای ناموجود است، و چیزی هم عوض
  نشود. `Store\MiniAppDoorTest` هر در Store API را به routeهای خودش محدود نگه می‌دارد، و `StaffGrantsTest` و
  `Store\StaffGrantDoorsTest` مدیران وب‌سایت را به اجازه‌هایشان.
- **دکمه‌ها.** تست `BotAdmin\DangerousButtonsTest` دکمه‌های بی‌بازگشت مدیریت را از طرف کسانی می‌زند که اجازه ندارند، و
  `CustomerCards\CardGuardTest` همین کار را با همه دکمه‌های کارت کاربر در گروه گزارش‌ها می‌کند. کلاینت تلگرام می‌تواند داده هر
  دکمه‌ای را بفرستد، پس نشان ندادن دکمه جلوی چیزی را نمی‌گیرد.
- **مقدارهای محرمانه.** تست `CommandSecretsTest` (هیچ دستوری موقع خطا چاپشان نمی‌کند)، `Unit\Providers\PanelSecretsTest` (هیچ خطای
  کانکتوری آن‌ها را در خود ندارد، پنل هر طور هم تکرارشان کند)، `BotAdmin\TypedSecretsTest` (آنچه در ربات تایپ شود از چت پاک می‌شود و
  جایی نوشته نمی‌شود)، و `Security\TypedAddressesTest` (مقدار ذخیره‌شده فقط به همان آدرسی می‌رود که برایش داده شده).
- **ذخیره روی تغییر دیگران.** تست‌های `AdminFormsOverOthersTest`، `AdminSettingsOverOthersTest` و `BotAdmin\FormsOverOthersTest`.
- **هزینه هر صفحه.** تست `ListQueriesTest` هر فهرست را یک بار با چند ردیف و یک بار با ردیف‌های زیاد می‌خواند و اگر دومی کوئری
  بیشتری بزند شکست می‌خورد؛ `BotQueryBudgetTest` برای هر صفحه پرکاربرد ربات سقف کوئری و درخواست تلگرام دارد. اگر سقفی را بالا
  می‌برید، بگویید کوئری تازه به چه درد می‌خورد.
- **قیمت‌ها.** تست `PriceLeakWalkTest` به فروشگاه یک شکل نمایش قیمت جداگانه می‌دهد و همه جاهایی را که کاربر قیمت می‌خواند می‌گردد:
  هیچ متنی نباید هنوز تومان کامل بگوید، مگر جایی که خود تست دلیلش را گفته.
- **اسکیمای دیتابیس.** تست `Unit\Database\UpgradesTest` دیتابیس اولین نسخه را با همه فایل‌های ارتقا بالا می‌آورد (یک بار، دو بار، و
  نیمه‌کاره) و با نصب تازه مقایسه می‌کند؛ `Backups\BackupTablesTest` و `Unit\Accounts\AccountMergerReferencesTest` می‌پرسند پشتیبان
  و ادغام با هر جدول چه می‌کنند.
- **ساختار کد.** تست `Unit\Core\LayersTest` هر ماژول را به ماژول‌هایی محدود می‌کند که حق دارد نامشان را ببرد
  ([معماری](Architecture.md#ماژول‌ها))، `Unit\Drivers\DriverFormsTest` فرم هر درایور را با درخواستش یکی نگه می‌دارد،
  `Unit\Http\ApiDescriptionTest` قرارداد API را با routeها، و `BotAdmin\SettingsParityTest` ربات را با همه تنظیمات پنل.
- **توصیف پنل‌ها.** تست `CustomPanelDetectAcceptanceTest` از روی هر توصیف در `tests/Fixtures/custom-detect` یک «پنل سفارشی» می‌سازد و
  نتیجه را با پنل فیکش می‌سنجد؛ `Unit\Providers\Custom\Detect\FixturesShapeTest` هر توصیف را با همان فیک یکی نگه می‌دارد.

**یک فهرست نمونه برای PHP و TypeScript.** چیزهایی که پنل‌ها هم مثل سرور حساب می‌کنند یک بار در `tests/Fixtures` نوشته شده و در هر
طرف تستی آن را می‌خواند؛ پس تغییر یک طرف تا هماهنگ شدن طرف دیگر ناموفق است:

| فیکسچر | چه چیزی را نگه می‌دارد |
|---|---|
| `prices.json` | قیمت چطور نشان داده می‌شود، و قیمت تایپ‌شده چطور خوانده می‌شود («نمایش قیمت») |
| `number-lists.json` | فهرست عددهای تایپ‌شده |
| `amounts.json` | حساب و کتاب مبلغ‌ها |
| `labels.json` | متن هر وضعیت و نوعی که پنل‌ها نشان می‌دهند؛ `Unit\EnumLabelsTest` خطی را که باید بنویسید چاپ می‌کند |
| `bot-texts.json` | متن ربات و ایموجی داخل آن چطور خوانده می‌شود |
| <code dir="ltr">custom-panel-*.json</code> | دستورهای «پنل سفارشی» |

سقف، الگو یا متن خطایی که در PHP یک ثابت است، در تست‌های پنل از خود همان ثابت خوانده می‌شود (`src/test/php.ts`).

**ابزار PHPStan** برنامه، اسکریپت‌ها و تست‌ها را در سطح ۶ می‌خواند، با دو افزونه خود پروژه (`phpstan/src`): یکی نوع‌هایی را برمی‌گرداند
که در متدهای کوئری Eloquent گم می‌شوند، و دیگری، `WholeTextPatternRule`، الگویی را که به <code dir="ltr">$</code> ختم شود نمی‌پذیرد
([قراردادهای کد](Conventions.md#خواندن-ورودی)؛ الگوهای خود تست‌ها استثنا هستند). بخش کد مرده آن روی هر چیزی که هیچ‌جا صدا زده نشود
خطا می‌دهد، و **صدا زدن از تست به حساب نمی‌آید**؛ چند متدی که فقط تست‌ها حق دارند صدا بزنند، با دلیل، در `phpstan.neon` فهرست شده‌اند.

## آنچه هیچ تستی اینجا نشان نمی‌دهد

- **پنل، درگاه یا تلگرام واقعی.** فیک‌ها از روی مستندات نوشته شده‌اند. تغییر در کانکتور یا درگاه را پیش از آنکه کسی به آن تکیه کند با
  نمونه واقعی امتحان کنید، و در Pull request بنویسید امتحان شده یا نه.
- **دیتابیس MySQL و MariaDB.** مجموعه روی SQLite اجرا می‌شود، که قفل ردیف و بن‌بست ندارد و در نوع ستون‌ها آسان‌گیرتر است. اینکه دو
  پروسه واقعا با یک ردیف چه می‌کنند، و ارتقا روی دیتابیسی پر، را باید روی دیتابیس دورریختنی خودتان امتحان کنید (نه دیتابیس یک
  فروشگاه). فقط منبع دیتابیس انتقال تستی برای این کار دارد، که وقتی `AMOBOT_TEST_MYSQL` یک دیتابیس را نام ببرد اجرا می‌شود. قاعده‌هایی که
  نمی‌گذارند پرداخت روی بلاکچین دو بار حساب شود برای 0.15.0 همین‌طور امتحان شدند، روی MariaDB 10.11 و با پروسه‌هایی که با هم مسابقه
  می‌دادند. قاعده‌ها برقرار ماندند و دو ایراد پیدا شد که مجموعه تست نشانشان نمی‌دهد: دو نوشتن که منتظر هم می‌ماندند، و یک update روی JSON که
  MariaDB رد می‌کند ([دیتابیس](Database.md#قیدهای-اسکیما)). حالا `Unit\Database\JsonKeysTest` با خواندن SQL ساخته‌شده برای MySQL مراقب دومی
  است. بعد هر دو راه‌حل دوباره همان‌جا امتحان شدند و درست بودند: در ۶٬۰۰۰ دور اجباری هیچ بن‌بستی پیش نیامد، هر نوع مقداری نوشته و
  دوباره خوانده شد، و `LateCoinPaymentTest` و `TronChainPaymentsTest` آنجا کامل پاس شدند. دستور JSON روی MySQL 8 واقعی هنوز اجرا
  نشده است.
- **ظاهر صفحه‌ها.** هیچ تستی صفحه‌ای را نمی‌کشد: خودتان نگاهش کنید.
- **چند چیز در ویندوز** — مجوز فایل‌ها، لینک‌ها، PHP وب‌سرور — آنجا skip می‌شوند؛ CI روی لینوکس است. تعداد skipشده‌ها را ببینید: تستی
  که اجرا نشده چیزی را ثابت نمی‌کند.

## پنل‌ها

دستور `pnpm test` تست‌های Vitest پنل‌ها را اجرا می‌کند (happy-dom). این تست‌ها منطق خالص `src/lib` را پوشش می‌دهند، یعنی تابع‌ها و
hookهایش: کلاینت API، خطاها، قالب‌بندی و تاریخ شمسی، جستجوی تنظیمات، و hookهای فهرست و فرم. هر تست کنار همان چیزی است که می‌سنجد،
با نام <code dir="ltr">*.test.ts[x]</code>. تستی برای رندر کامپوننت یا صفحه نداریم: صفحه‌های پنل و مینی‌اپ را با نگاه کردن بررسی
می‌کنیم (`pnpm dev`؛ مینی‌اپ در [«پیش‌نمایش»](Mini-App.md#پیش‌نمایش) پنل).

هر تست به جای `fetch` یک سرور فیک دارد (`src/test/server`: <code dir="ltr">server().on(method, path, answer)</code>،
<code dir="ltr">hold()</code>، <code dir="ltr">sent()</code>). درخواستی که هیچ مسیری جوابش را ندهد تست را ناموفق می‌کند، و درخواستی
هم که قرارداد API آن را نپذیرد، حتی به خاطر یک پارامتر query که نامش در آن نیست (`src/test/contract`). ماژول `src/test/render` تابع
<code dir="ltr">providers()</code> را دارد (query client و routerی که hook رویشان کار می‌کند) و <code dir="ltr">until()</code> را؛
ماژول `src/test/rows` یک ردیف کامل API می‌سازد؛ و زمان هم فیک است، پس هیچ چیز واقعا صبر نمی‌کند. جزئیات بیشتر در
[ساختار داخلی: پنل‌ها](Internals-Panels.md) است.

## اجرا در CI

هر push به `main` و هر Pull request به آن روی GitHub Actions اجرا می‌شود (<code dir="ltr">.github/workflows/ci.yml</code>):
`composer check` و بررسی مستندات روی PHP 8.3، 8.4 و 8.5، یعنی همه نسخه‌هایی که فروشگاه ممکن است داشته باشد و هر کدام با کل مجموعه؛
و `pnpm check` پنل‌ها با یک بیلد production. اجرای یک push به `main` که همه این‌ها را بگذراند، در همان اجرا ادامه می‌دهد و
اگر آن commit یک نسخه باشد منتشرش می‌کند ([انتشار نسخه](Releasing.md#انتشار))؛ اجرای یک Pull request با همین بررسی‌ها تمام
می‌شود.

</div>
