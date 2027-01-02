[English](../Internals-Commerce.md)

<div dir="rtl" lang="fa">

# ساختار داخلی: فروش

پلن‌ها و قیمت‌ها، تخفیف‌ها و جایزه‌ها، سفارش‌ها، پیش‌فاکتور، پرداخت و تسویه، کیف پول، زیرمجموعه‌گیری، نمایندگی و خود کاربران:
<code dir="ltr">app/Modules/{Catalog,Orders,Payments,Discounts,Rewards,Referrals,Agency,Users}</code>. این صفحه می‌گوید این‌ها چطور به
هم وصل‌اند و چرا. آنچه مالک فروشگاه می‌بیند در صفحه خود هر بخش است ([پلن‌ها](Plans.md)،
[سفارش‌ها و پرداخت‌ها](Orders-And-Payments.md)، [تخفیف‌ها](Discounts.md)، [زیرمجموعه‌گیری](Referrals.md) و…).

## ماژول‌ها

| ماژول | صاحب چیست | اول این‌ها را باز کنید |
| --- | --- | --- |
| Catalog | پلن‌ها، دسته‌بندی‌ها، و اینکه همین حالا چه چیزی را می‌شود فروخت | `PlanService`، `ServerSelector`، <code dir="ltr">PlanCategoryService::catalogue()</code> |
| Orders | چرخه عمر سفارش، تنها جای قیمت‌گذاری، کلید درخواست‌ها | `OrderService`، `Pricing`، `DTO\Quote` |
| Payments | روش‌های پرداخت و درایور درگاه‌ها، تسویه، پیش‌فاکتور | `Checkout`، `PaymentService`، `PaymentActions` |
| Discounts | کدها، فروش‌های ویژه، تخفیف اختصاصی کاربر، سطوح وفاداری | `DiscountCodes`، `Discounts`، `Loyalty` |
| Rewards | دادن جایزه، کدهای هدیه، گردونه شانس، کش‌بک، قرعه‌کشی شبانه؛ و هدیه‌های همراه پلن ([پایین‌تر](#هدیه-همراه-خرید)) | <code dir="ltr">Rewards::give()</code>، `Cashback`، `LuckyWheel`؛ `GiftPromises`، `OrderGifts`، `GiftGiving` |
| Referrals | کد دعوت، پورسانت، هدیه شروع، جایزه دعوت، هشدار زیرمجموعه‌گیری فیک | `ReferralService`، `ReferralGifts` |
| Agency | سطح‌ها و درخواست‌های نمایندگی، ربات نماینده‌ها، حجم پیش‌خریدشان | `AgencyActions`، `TrafficPool`، `AgentBots` |
| Metering | سرویس‌های «پرداخت به ازای مصرف»: کنتور، برداشت‌ها و سفارش ماهانه‌شان ([پایین‌تر](#پرداخت-به-ازای-مصرف)) | `Meter`، `MeterUsageTask`، `UsageRollup` |
| Users | کاربران، دفتر تراکنش کیف پول، گروه‌ها، تصویرهای آپلودشده | `Customers`، `WalletService`، `UserActions` |
| Rates | نرخ‌هایی که قیمت یا پرداخت ارزی می‌خواند ([ساختار داخلی: نرخ ارز](Internals-Rates.md)) | `ExchangeRates`، `Support\Converter` |

هر ردیف این ماژول‌ها مال یک فروشگاه است (`BelongsToBot`: ربات اصلی یا ربات یک نماینده)، پس همین سرویس‌ها کار همه فروشگاه‌ها را راه
می‌اندازند. سرورها، سطح‌های نمایندگی و دفتر حجم نماینده‌ها مال کل نصب‌اند. اینکه کدام ماژول اجازه دارد نام کدام را بیاورد، نقشه دقیقش در
`tests/Unit/Core/LayersTest` است. دو انتخاب را بدانید:

- **پیش‌فاکتور در Payments است، نه Orders.** پرداخت یعنی کسری کیف پول و قدم بعدی درگاه، روی `PaymentService` که سفارش پرداخت‌شده را به
  `OrderService` می‌دهد. Orders هیچ سرویسی از Payments را صدا نمی‌زند.
- **وفاداری در Discounts است.** تخفیف هر سطح یکی از تخفیف‌های خودکار است و کش‌بک اضافه‌اش را `Rewards\Services\Cashback` می‌خواند.
  Rewards به Discounts وابسته است و هیچ‌وقت برعکس. جدول کاربران سطح‌ها را نشان می‌دهد و با آن‌ها فیلتر می‌کند، بی‌آنکه Users نامی از
  Discounts ببرد: قرارداد `Contracts\CustomerTiers` مال Users است، با <code dir="ltr">tiersOf()</code> (سطح کاربران یک صفحه در یک کوئری
  تجمیعی) و <code dir="ltr">narrow()</code> (محدود کردن کوئری کاربران به <code dir="ltr">loyalty=&lt;tier id&gt;</code> یا `none`).
  `Discounts\Services\LoyaltyStandings` آن را پیاده می‌کند (در `bootstrap/container.php` وصل شده) و `UserDirectory` از همین راه
  `loyalty` هر `UserRow` را می‌دهد. کسی که از امتیازهای مشتری‌ها کنار گذاشته شده (`Perks`) آنجا و در شمارش `LoyaltyTiers` هیچ سطحی
  ندارد. کسی که چیزی نخریده در همان سطحی شمرده می‌شود که فیلتر او را در آن می‌گذارد، یعنی سطحی که
  <code dir="ltr">Loyalty::tierFor()</code> برای ۰ تومان می‌دهد (اگر دو سطح از ۰ شروع شوند، که فرم نمی‌پذیرد ولی جدول می‌پذیرد، دومی).

## مسیر خرید

```text
catalogue ── PlanCategoryService::catalogue() → ServerSelector::offers()     what can be sold today
price ────── Pricing::purchase() → Quote                                    base, automatic discount, code
gifts ────── GiftPromises::purchase() → GiftPromise                         what comes with it, at that price
checkout ─── Checkout::pay()                                                one for the bot and the website
  order ──── OrderService::openPurchase() → open()                          find or make, under the user's row lock
               OrderGifts::keep()                                           its gifts written with it
  payment ── PaymentService::createForOrder()                               within the method's bounds
               wallet: settle() in one transaction (debit, payment → paid, order → paid), then deliver()
               card:   a pending payment shown a card (PaymentCards::pick()); the receipt later → approve() → settle()
deliver() ── claim (paid → processing) → ReferralService::reward()
               → OrderGifts::decide() → ProvisioningService → fulfilled() in the same transaction
               then OrderRewards::delivered(): cashback, loyalty and the gifts still due, after the commit
               and ReferralService::purchased(), however the delivery ended
```

ربات (`Telegram\Handlers\CheckoutScreen`) و سایت (`Store\Services\CustomerCheckout`) فقط `CheckoutResult` را نشان می‌دهند و خودشان
قاعده‌ای ندارند. تمدید، شارژ، حجم نماینده و خرید اضافه هم از همین راه می‌روند، هر کدام با <code dir="ltr">open\*()</code> خودش.

## قیمت‌گذاری

قیمت فقط در `Orders\Services\Pricing` حساب می‌شود؛ ربات، سایت و تمدید خودکار همه از آن می‌پرسند:

1. **قیمت پایه**: برای پلن، کمترین از میان قیمت خودش، قیمت خرید اول تا وقتی کاربر چیزی نخریده (<code dir="ltr">Order::boughtBy()</code>،
   [پایین‌تر](#کدام-خرید-اول-بوده))، و قیمت نماینده برای نماینده یا گروه «همکار» (`Buyer`). برای خرید اضافه، قیمتی که پیشنهاد شده
   (همراه مرحله ۲ می‌شود <code dir="ltr">Pricing::extraOffer()</code>، که دکمه‌های خرید اضافه ربات هم همان را نشان می‌دهند). برای
   سرویسی که کاربر می‌سازد، حجم و روز هر کدام یک‌جا با نرخ پله خودشان قیمت می‌خورند و با هم جمع می‌شوند
   (<code dir="ltr">custom()</code>، [پایین‌تر](#سرویسی-که-کاربر-می‌سازد)).
2. **تخفیف خودکار**: بیشترین از میان فروش ویژه در جریان، تخفیف اختصاصی کاربر و تخفیف سطحش (<code dir="ltr">AutomaticDiscounts::best()</code>).
   این‌ها با هم جمع نمی‌شوند و این تصمیم مالک پروژه است: یک تخفیف خودکار، بعد یک کد.
3. **کد تخفیف**: روی آنچه از مرحله ۲ مانده (<code dir="ltr">DiscountCodes::apply()</code>).

مبلغ تومان کامل است و هیچ‌وقت زیر صفر نمی‌رود. سفارش با مبلغ صفر «رایگان» است و هر روشی انتخاب شده باشد، ردیف کیف پول فروشگاه تسویه‌اش
می‌کند. شارژ کیف پول و حجم نماینده هیچ‌وقت تخفیف نمی‌گیرند (`OrderType::FOR_THEMSELVES` نوع‌هایی را دارد که برای تخفیف، وفاداری، کش‌بک و
قرعه‌کشی حساب می‌شوند). نتیجه، یعنی `Quote`، روی سفارش نوشته می‌شود (`pricing`، `discounts`، `discount_amount`،
`discount_code_id`)، پس سفارش قیمت زمان ساختش را نگه می‌دارد، هر چه بعدا عوض شود.

### سرویسی که کاربر می‌سازد

«سرویس دلخواه» ([سرویس‌های دلخواه](Custom-Services.md)) خرید بدون پلن است و همه قاعده‌اش در `Catalog\Services\CustomServices`:

- فقط در فروشگاه اصلی و وقتی روشن است پیشنهاد می‌شود، به شرطی که هر دو فهرست پله‌ها فروختنی باشند و یکی از سرورهایش بتواند کلاینت بگیرد
  (<code dir="ltr">ServerSelector::wholeServer()</code>) و پکیج ثابت نفروشد (چنین سروری هم در تنظیماتش رد می‌شود،
  `Catalog\Forms\BuilderServers`، و هم در پیش‌فاکتور، `CustomServices::PACKAGE`).
- هر مقدار (`Enums\CustomQuantity`: حجم و روز) حد خودش را دارد. کمترین هیچ‌وقت از پله اول پایین‌تر نیست، پس هر چه در این حد باشد قیمت
  دارد. کل مقدار با نرخ پله خودش حساب می‌شود (<code dir="ltr">DTO\PriceTiers::unitPrice()</code>؛ <code dir="ltr">quote()</code>
  یک `DTO\CustomPrice` می‌دهد).

متد <code dir="ltr">Pricing::custom()</code> همین را پایه می‌گیرد و با آن مثل خرید اضافه سرویس بدون پلن رفتار می‌کند:
<code dir="ltr">AutomaticDiscounts::best(null, Purchase, …)</code>، یعنی فقط فروش ویژه همه پلن‌ها، و کدی که برای
<code dir="ltr">CodeTarget(Purchase, null, null, server)</code> سنجیده می‌شود.
<code dir="ltr">OrderService::openCustomPurchase()</code> سفارش را با `plan_id` خالی می‌سازد و `server_id`، `traffic_bytes`، `days`
و `client_name` جزو شکل آن‌اند، تا سفارش باز همان شکل پیدا شود و سفارش هر کلید با درخواستش بخواند. `devices` تنظیم فروشگاه است نه خواسته
کاربر، پس کنار شکل می‌آید: اگر ادمین عوضش کند، نه درخواست تکراری درخواست تازه‌ای می‌شود و نه سفارش باز جا می‌ماند (سفارش تعداد فعلی را
می‌گیرد). <code dir="ltr">Order::package()</code> حجم، روز و دستگاه خود سفارش را به تحویل می‌دهد و
<code dir="ltr">ProvisioningService::provision()</code> آن را روی کل سرور می‌سازد (<code dir="ltr">ServerSelector::builtOn()</code>).

هر جا نام پلن نوشته می‌شود (گروه گزارش‌ها، پرداخت‌ها و داشبورد پنل‌ها)، متنش از <code dir="ltr">Order::packageName()</code> می‌آید: نام
پلن، یا «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز». این کار در ربات `Telegram\Handlers\CustomServiceHandler` است و در سایت
`Store\Api\CustomServicesController` روی <code dir="ltr">CustomerCheckout::customQuote()</code> و
<code dir="ltr">buildService()</code>. نام‌گذاری‌اش هم مثل خرید پلن است (<code dir="ltr">CheckoutScreen::requestedName()</code>،
<code dir="ltr">CustomerCheckout::clientName()</code>).

سرویس بدون پلن (<code dir="ltr">CustomerRenewal::picksPlan()</code>: ساخته‌شده یا اضافه‌شده با لینک) با پلنی تمدید می‌شود که کاربر انتخاب
می‌کند، یا تا وقتی <code dir="ltr">CustomerRenewal::buildable()</code> باشد، با بسته‌ای که خودش می‌سازد.

- متد <code dir="ltr">Pricing::renewal()</code> هر دو را می‌پذیرد: یک `Plan` (قیمت تمدیدش؛ قیمت نماینده می‌شود ولی قیمت خرید اول نه) یا یک
  `CustomPrice`. بسته را مثل <code dir="ltr">custom()</code> قیمت می‌گذارد ولی به‌عنوان `Renewal`:
  <code dir="ltr">best(null, Renewal, …)</code> و <code dir="ltr">CodeTarget(Renewal, null, null, the service's server)</code> (بخش
  مشترکشان <code dir="ltr">Pricing::built()</code> است).
- متد <code dir="ltr">OrderService::openCustomRenewal()</code> همزاد <code dir="ltr">openRenewal()</code> است (`plan_id` خالی؛
  `traffic_bytes`، `days` و `renewal_method` در شکل، و `devices` کنار آن) و هر دو از <code dir="ltr">openRenewalOf()</code> می‌گذرند:
  ردیف سرویس قفل می‌شود و <code dir="ltr">renewalUnderWay()</code> در همان تراکنش پرسیده می‌شود. فقط تمدیدهای صاحب فعلی حساب است؛ تمدیدی
  که از صاحب قبلی مانده هیچ‌وقت روی سرویس تحویل نمی‌شود، پس جلوی چیزی را نمی‌گیرد (<code dir="ltr">AutoRenewal::claim()</code> هم همین‌طور
  می‌شمارد).
- پیش‌فاکتور با <code dir="ltr">openPreviewed()</code> همان چیزی را سفارش می‌دهد که پیش‌نمایشش نشان داده و از روی `DTO\RenewalPreview`
  یکی از دو همزاد را انتخاب می‌کند.
- متد <code dir="ltr">ProvisioningService::renew()</code> مقدار <code dir="ltr">Order::package()</code> را اضافه می‌کند و پلنی روی
  سرویس نمی‌نویسد، پس دفعه بعد هم باید انتخاب شود. `AutoRenewal` این را پیشنهاد نمی‌دهد.

### کدام خرید اول بوده

«خرید کرده» سه معنا دارد و هر کدام یک جا روی `Order` است:

- متدهای <code dir="ltr">bought()</code> و <code dir="ltr">boughtBy()</code>: خریدی که پرداخت شده و پس داده نشده (`KEPT`). پلن رایگان
  حساب است؛ سرویس هدیه و پلن مصرفی بدون هزینه ساخت نه. قیمت و کد خرید اول را همین تعیین می‌کند. بازپرداخت خرید را برمی‌گرداند، پس
  کسی که تنها خریدش بازپرداخت شده دوباره تازه‌وارد است.
- متد <code dir="ltr">keptPurchases()</code>: همان، با قیمتی بالای صفر، به‌علاوه سفارش `usage` ماهی که مصرفش به ۱ گیگابایت رسیده
  ([پایین‌تر](#پرداخت-به-ازای-مصرف)). جایزه‌هایی که ارزش پولی دارند همین را می‌خوانند: اولین خرید زیرمجموعه برای هدیه شروع، خریدارهای
  جایزه دعوت، هشدار زیرمجموعه‌های زیادی که هیچ‌کدام خرید نکرده‌اند، و قاعده «فقط خریداران» گردونه. پلن رایگان و خرید بازپرداخت‌شده
  این‌ها را باز نمی‌کنند.
- متد <code dir="ltr">paidPurchases()</code>: همان، به‌علاوه خریدهایی که بعدا بازپرداخت شده‌اند. کسی که این را دارد برای اکانت تست رایگان
  تازه‌وارد نیست (قاعده «فقط کاربران جدید» و «خرید کرد» در فهرست تست‌ها). هر دوی این‌ها ۱ گیگابایت برداشت مصرفی را هم که هنوز در
  سفارش هیچ ماهی نیامده حساب می‌کنند (<code dir="ltr">UsageRollup::toBill()</code>).

خرید اول موقع تحویل دوباره سنجیده می‌شود: <code dir="ltr">OrderService::carryOut()</code> پیش از تحویل هر چیزی
<code dir="ltr">assertFirstPurchase()</code> را می‌پرسد. سفارشی که با قیمت خرید اول، یا با کد مخصوص خرید
اول (`DiscountLine::$firstOnly`)، ثبت شده، اگر خرید دیگری از همان کاربر پیش از آن پرداخت شده و پس داده نشده باشد، تحویل نمی‌شود. پس اگر دو
سفارش این‌طوری ثبت شوند، آن که دوم پرداخت شود بسته می‌شود و پولش به کیف پول کاربر می‌رود (`FirstPurchaseUsedException`،
[سفارشی که قاعده خود فروشگاه ردش می‌کند](#سفارشی-که-قاعده-خود-فروشگاه-ردش-می‌کند)).

ترتیب پرداخت همان لحظه پرداخت نوشته می‌شود، نه اینکه بعدا از روی ساعت حساب شود: `paid_at` فقط تا ثانیه دقت دارد و زمانی که پیش از گرفتن
قفل نوشته شود ممکن است از چیزی که در این فاصله commit شده قدیمی‌تر باشد. <code dir="ltr">OrderService::markPaid()</code>، داخل تراکنش
تسویه، نوبت بعدی کاربر را در `orders.paid_turn` می‌نویسد (<code dir="ltr">User::takePaidTurn()</code>: زمان به میکروثانیه، یا یکی بعد از
آخرین نوبت، `users.last_paid_turn`)، زیر قفل ردیف کاربر. این قفل بعد از قفل سفارش و پرداخت گرفته می‌شود، همان‌طور که خط کیف پول
بازپرداخت و پورسانت آن را می‌گیرند؛ پس هر کدام که دوم سنجیده شود نوبت دیگری را commitشده می‌بیند. ماه مصرف هم وقتی سفارشش ساخته می‌شود
نوبت می‌گیرد.

تنها پرسش از این صف <code dir="ltr">OrderService::boughtBefore()</code> است: خرید دیگری که پس داده نشده، نوبت زودتری دارد؟ قیمت و کد
خرید اول، هدیه مخصوص خرید اول (<code dir="ltr">OrderGifts::decide()</code>) و، میان خریدهای با قیمت، هدیه‌های زیرمجموعه‌گیری
(<code dir="ltr">ReferralGifts::purchased()</code>) همین را می‌پرسند. آنچه می‌ماند نوبت است نه نتیجه: بازپرداخت خرید جلوتر را از صف
بیرون می‌برد و بعدی اول می‌شود، بدون نوشتن دوباره چیزی؛ و دو حسابی که یکی می‌شوند، به ترتیب زمان پرداختشان یک صف‌اند.

### کدهای تخفیف

هر استفاده، سفارشی است که با کد ساخته شده و نه لغو شده و نه بازپرداخت. پس سفارش پرداخت‌نشده وقتی منقضی شود استفاده را پس می‌دهد (سفارش
کددار زودتر منقضی می‌شود: <code dir="ltr">DiscountSettings::holdMinutes()</code>، `ExpireOrdersTask`) و سفارش پرداخت‌شده وقتی
بازپرداخت شود.

- استعلام، سفارش‌های در انتظار خود کاربر را حساب نمی‌کند، چون شاید پیش‌فاکتورش همان‌ها را باز کند. سفارشی که استفاده را می‌گیرد دوباره
  زیر قفل ردیف کد می‌شمارد (<code dir="ltr">DiscountCodes::reserve()</code>، داخل <code dir="ltr">OrderService::open()</code>)، تا آخرین
  استفاده فقط به یک نفر برسد.
- این قفل پیش از اولین خواندن بدون قفل تراکنش گرفته می‌شود (<code dir="ltr">DiscountCodes::lock()</code>)، پس خود شمردن خواندن ساده
  است. خواندن قفل‌دار، gap کنار سفارش‌های کدی را که هنوز استفاده نشده نگه می‌داشت، همان‌جا که اولین سفارش کد دیگری می‌نشیند، و سفارش‌های
  هم‌زمان با کدهای استفاده‌نشده deadlock می‌شدند.
- اگر تنها استفاده باقی‌مانده کاربر دست سفارش پرداخت‌نشده دیگری از خودش باشد، متن خطا همان سفارش را نام می‌برد
  (`DiscountCodes::HELD_BY_YOU`): با پرداختش کد همان‌جا مصرف می‌شود و با تمام شدن مهلتش آزاد.

کد را فقط وقتی می‌شود حذف کرد که جز سفارش لغوشده سفارشی با آن ساخته نشده باشد. کدی که همه سفارش‌هایش بازپرداخت شده برای سابقه می‌ماند و
متن خطای خودش را دارد (<code dir="ltr">DiscountInUseException::refunded()</code>). تعداد کد اشتباه برای هر کاربر محدود است
(<code dir="ltr">DiscountCodes::tried()</code>).

کدها و فروش‌های ویژه در `Models\Concerns\DiscountScope` (نوع‌ها، پلن‌ها، بازه) و `Services\DiscountForm` شریک‌اند؛ فیلدهای مشترک
فرم‌هایشان آنجاست، از جمله <code dir="ltr">plans()</code> که دو فهرست خالی را نمی‌پذیرد. پلن‌هایشان `plan_ids` و `category_ids` با هم است
(<code dir="ltr">takesPlan()</code>): پلنی که نام برده شده، یا پلنی که *الان* در دسته‌بندی نام‌برده است؛ هیچ‌کدام یعنی همه. دسته‌بندی را
برای کد `DTO\CodeTarget` همراه دارد و برای فروش ویژه به <code dir="ltr">AutomaticDiscounts::best()</code> داده می‌شود. این بخش
`Models\Concerns\PlanScope` است و پیشنهادهای هدیه هم از آن استفاده می‌کنند.

**کدی که مال یک کاربر است.** هدیه یک سفارش می‌تواند کد تخفیف باشد (<code dir="ltr">DiscountCodes::gift()</code>، با `gifted` درست:
<code dir="ltr">GIFT-</code> و شش حرف، یک‌بارمصرف). یا فقط مال خود خریدار است (`discount_codes.user_id`؛ برای بقیه انگار چنین کدی نیست)
یا برای خرید اول یک دوست (`not_user_id`؛ خود خریدار متن `FOR_A_FRIEND` را می‌گیرد). <code dir="ltr">ownOf($user)</code> کدهای هنوز
معتبر یک حساب را می‌دهد، اول مال خودش و بعد مال دوست، برای دکمه‌های ربات و Store API، و <code dir="ltr">own()</code> متن هر کدام را
می‌نویسد. فهرست کدها این‌ها را نشان نمی‌دهد (<code dir="ltr">page()</code> با `gifted=1` فقط همین‌ها را می‌دهد).
<code dir="ltr">pruneGifted()</code>، که `ExpireOrdersTask` صدایش می‌زند، کدهایی را حذف می‌کند که `GIFTED_KEEP_WEEKS` (۸) هفته پیش تمام
شده‌اند و جز سفارش لغوشده سفارشی ندارند. بدون قفل پیدایشان می‌کند و یکی‌یکی حذفشان می‌کند، چون یک حذف برای همه، کدها و سفارش‌هایی را که
می‌خواند تا آخر قفل نگه می‌داشت.

## نمایش قیمت

قیمت به تومان کامل حساب و ذخیره می‌شود. اینکه کاربر آن را چطور ببیند «نمایش قیمت» فروشگاه است ([تنظیمات ربات](Bot-Settings.md#نمایش-قیمت))
و هر فروشگاه مال خودش را دارد. **کاربر نمایش فروشگاه را می‌بیند و مدیر تومان کامل را**، و هیچ چیز ذخیره‌شده‌ای به شکل نمایش نوشته
نمی‌شود.

- **قالب** `App\Support\Prices\PriceStyle` است و به چیزی وابسته نیست: واحد پول (`PriceCurrency`: تومان، یا ریال به ده برابر)، تعداد صفرهایی که از آخر
  می‌اندازد (۰ تا ۶) و نام واحد (حداکثر ۱۶ کاراکتر؛ خالی یعنی فقط عدد). <code dir="ltr">format()</code> («۸۸۰ ت») و
  <code dir="ltr">number()</code> (فقط عدد) با رشته رقم کار می‌کنند، نه float. باقی‌مانده صفرها به شکل اعشار می‌آید و گرد نمی‌شود، و واحد
  لاتین isolate می‌شود (U+2068 … U+2069). <code dir="ltr">read()</code> نوشته کاربر را به تومان کامل تبدیل می‌کند، یا null.
  <code dir="ltr">showsFullToman()</code> می‌گوید قالب همه مبلغ‌ها را مثل <code dir="ltr">Money::format()</code> نشان می‌دهد یا نه.
  <code dir="ltr">canonical()</code> همان تومان کامل است: <code dir="ltr">canonical()->format(x)</code> برای هر x برابر
  <code dir="ltr">Money::format(x)</code> است.
- **تنظیمات** `Settings\Services\PriceSettings` است (گروه `prices`): دو قالب «نمایش سفارشی» (پیش‌فرض: تومان، سه صفر، «هزار تومان») و
  «نمایش اصلی» (تومان کامل)، و اینکه هر جا کدام دیده شود (`PriceSurface`: پیام‌های ربات، دکمه‌هایش، و وب که مینی‌اپ، سایت‌ها و Store API
  یک جا حساب می‌شوند). پیش‌فرض همه جا «اصلی» است، پس تا ادمین انتخاب نکند چیزی عوض نمی‌شود. قالبی که یکی از فیلدهایش را فرم الان
  نمی‌پذیرد، یک‌جا به پیش‌فرض همان قالب برمی‌گردد (<code dir="ltr">PriceStyle::fromArray($data, $fallback)</code>)، تا تعداد صفرها زیر
  واحدی که برای عدد دیگری انتخاب شده نماند.
- **تنها راه خواندنش** `Settings\Services\PriceDisplay` است: <code dir="ltr">style(PriceSurface)</code>،
  <code dir="ltr">messages()</code> و <code dir="ltr">buttons()</code>، هر بار از `Settings` و در فروشگاهی که کد در آن اجرا
  می‌شود (`CurrentBot`). پس تغییر همان لحظه دیده می‌شود و نمایش فروشگاهی به دیگری نمی‌رسد. کدی که از طرف فروشگاه دیگری حرف می‌زند، مثل متن‌ها،
  باید در همان فروشگاه اجرا شود.

**قالب کجا انتخاب می‌شود؟** همان‌جا که صدا می‌زنید، و به پایین داده می‌شود. هندلرهای ربات <code dir="ltr">PriceDisplay::messages()</code>
را برای متن و <code dir="ltr">buttons()</code> را برای دکمه می‌گیرند. Store API برای متن‌هایش
<code dir="ltr">style(PriceSurface::Web)</code> را می‌گیرد و <code dir="ltr">GET /</code> همان را با <code dir="ltr">toArray()</code>
در `price_display` می‌دهد. تابعی که صفحه ادمین هم صدایش می‌زند قالب را اختیاری می‌گیرد و بدون آن تومان کامل است:
<code dir="ltr">Telegram\Messages::balance()</code> و <code dir="ltr">credit()</code>،
<code dir="ltr">Rewards\DTO\Reward::words()</code> و `AgencyTermLines`. اعلان (`CustomerNotifier`، برای ربات، فهرست اعلان‌ها و ایمیل
یکی) موقع فرستادن با قالب پیام فروشگاه گیرنده نوشته می‌شود.

**قالب کاربری که الان کارش را انجام می‌دهیم** در `CustomerPriceStyle` است، مثل `CurrentPrincipal`. درها آن را با
<code dir="ltr">run($style, $work)</code> می‌گذارند: dispatcher ربات برای آپدیت کاربر (قالب پیام) و `StoreMiddleware` در Store API برای
هر دو در (قالب وب). <code dir="ltr">without($work)</code> برای کار مدیریتی داخل آن برش می‌دارد: هندلر `ForAdmins` (مدیریت،
<code dir="ltr">/broadcast</code>، <code dir="ltr">/emoji</code>) و API مدیران سایت در `StaffMiddleware`. فقط متنی آن را می‌خواند که
مخصوص کاربر است و از کدی می‌آید که قالبی همراهش نیست، با <code dir="ltr">CustomerPriceStyle::orCanonical()</code> (بیرون از کار کاربر،
تومان کامل)، یا قالبی که صدازننده داده، جایی که تابع آن را می‌گیرد (<code dir="ltr">boundsInWords()</code>،
<code dir="ltr">topUpBounds()</code>). این‌ها هستند:

- کمترین مبلغ سفارش برای کد تخفیف (<code dir="ltr">DiscountCodes::judge()</code>)؛
- حد مبلغ روش پرداخت (<code dir="ltr">PaymentMethods::boundsInWords()</code>،
  <code dir="ltr">MethodUnavailableException::outOfBounds()</code>، که <code dir="ltr">kept()</code> آن برای سفارشی که لغو می‌کند
  دوباره تومان کامل می‌نویسد)؛
- حد شارژ (<code dir="ltr">OrderService::topUpBounds()</code>)، خرید اضافه‌ای که پیشنهاد نمی‌شود (`CustomerExtras`)، خطاهای انتقال موجودی
  (`WalletTransfers`) و خطاهای پیش‌فاکتور سایت (`Store\Exceptions\CheckoutRefusedException`).

قالب از میان `Pricing`، `CustomerRenewal`، `Checkout` و `PaymentService` عبور داده نمی‌شود.

**این‌ها هیچ‌وقت به نمایش کاربر نیست:**

- چیزی که مدیر می‌خواند: پنل‌ها، «⚙️ مدیریت» ربات، گروه گزارش‌ها، پیام به مدیران و API مدیران سایت؛ همه با
  <code dir="ltr">Money::format()</code>؛
- مبلغی که باید تا رقم آخر پرداخت شود: کارت به کارت، درگاه و کارمزدش، یادآوری پرداخت در انتظار (`TextCatalog::EXACT_AMOUNTS`)، صفحه
  بازگشت از درگاه (`Payments\Controllers\ReturnPage`)، و `%amount_rial%`، `%amount_digits%` و «کپی مبلغ»؛
- متنی که برای بعد نگه داشته می‌شود: خط کیف پول بازگشت وجه (`RefundQuotes`)، نتیجه قرعه‌کشی (`Lottery`) و یادداشت سفارش.

**مبلغی که کاربر در ربات می‌نویسد** (شارژ، انتقال موجودی) با قالب پیام خوانده می‌شود: <code dir="ltr">TypedAmounts::read()</code> با یک
`PriceStyle`، که <code dir="ltr">PriceStyle::read()</code> را می‌پرسد. عدد تنها یا همراه واحد قالب، به همان واحد نمایش است؛ «هزار» و
«میلیون» معنای خودشان را دارند؛ و کلمه تومان یا ریال اگر واحد قالب نباشد به پول خودش حساب می‌شود. در قالب ریال کامل، مبلغی که تومان کامل
نشود همین را می‌گوید (`TypedAmounts::NOT_WHOLE_TOMAN`). پیش از جابه‌جا شدن پول، پیام تایید (`TextCatalog::MOVED_AMOUNTS`) تومان کامل را
هم کنار مبلغ می‌نویسد، مگر قالب <code dir="ltr">showsFullToman()</code> باشد (<code dir="ltr">Messages::moved()</code>). Store API همه
مبلغ‌ها را تومان کامل می‌خواند (<code dir="ltr">Input::amountOf()</code>)؛ سایت و مینی‌اپ نوشته کاربر خودشان را خودشان می‌خوانند.

**نسخه TypeScript.** پنل‌ها و مینی‌اپ با `resources/panel/src/lib/prices.ts` می‌نویسند و می‌خوانند (<code dir="ltr">formatPrice()</code>،
<code dir="ltr">readPrice()</code>، <code dir="ltr">showsFullToman()</code>). پنل تنظیمات را با `lib/price-display.ts` می‌خواند و اگر نام
واحد با عددهایش نخواند هشدار می‌دهد (<code dir="ltr">unitProblems()</code>؛ کارت «💲 نمایش قیمت» ربات هم همین‌طور). PHP و TypeScript بایت
به بایت با یک فایل، `tests/Fixtures/prices.json`، سنجیده می‌شوند و یک تست همه مسیرهای کاربر را می‌گردد تا قیمتی بیرون از نمایش خودش
نماند ([تست](Testing.md#کنترل‌هایی-فراتر-از-تست‌ها)).

## قیمت به ارز دیگر

همه حساب‌ها تومان می‌مانند: `orders.amount`، `payments.amount`، کیف پول، کش‌بک، پورسانت، وفاداری، سقف کارت‌ها، بازپرداخت و گزارش‌ها. ارز
فقط از دو جا وارد می‌شود: قیمتی که به ارز نوشته شده با نرخ فروشگاه تومان می‌شود، و روشی که درگاهش به ارز می‌گیرد مبلغ سفارش را به همان
ارز می‌خواهد. هر دو از `Rates\Services\ExchangeRates` می‌پرسند، نه از یک منبع ([ساختار داخلی: نرخ ارز](Internals-Rates.md)). آنچه مالک
می‌بیند در [پلن‌ها](Plans.md) و [نرخ ارز](Exchange-Rates.md) است.

**قیمت‌های پلن.** `plans.price_currency` («ارز قیمت»، پیش‌فرض `IRT`) ارز را می‌گوید و `base_prices` قیمت، قیمت خرید اول و قیمت نماینده را
همان‌طور که به آن ارز نوشته شده‌اند، به شکل متن اعشاری با رقم‌های همان ارز (<code dir="ltr">Plan::basePrices()</code>؛ null برای پلن
تومانی). ستون‌های تومانی (`price`، `first_purchase_price`، `agent_price`) همچنان قیمت **واقعی**‌اند که همه می‌خوانند: `base_prices` با نرخ
قیمت‌ها، گردشده رو به بالا تا مضرب مالک، همراه نرخ و مضربی که با آن حساب شده (`priced_rate`، `priced_step`). `fixed_prices` («قیمت ثابت
ارزی»، <code dir="ltr">Plan::fixedPrices()</code>) قیمت عادی به ارزهای دیگر است که روشی به همان ارز عینا می‌گیرد.

ذخیره‌شان کار `PlanService` است: مبلغ‌ها به ارز پلن خوانده می‌شوند (<code dir="ltr">Converter::amount()</code>) و تومان حساب و مهر
می‌شود. قیمت ویژه فقط اگر بعد از گرد شدن هم کمتر از قیمت باشد به کار می‌آید. این‌ها رد می‌شوند:

- تومانی بیشتر از `PRICE_MAX`؛
- پلن به ارزی که الان به کار نمی‌آید، اگر تازه است، ارزش عوض شده یا قیمت‌هایش عوض شده؛
- ذخیره پلن ارزی بدون `price_currency` (`OUT_OF_DATE`: فرم قدیمی تومان را به جای دلار می‌فرستاد)؛
- پلنی که قیمت‌های نوشته‌شده‌اش خوانده نشده و تومانش را به جای آن‌ها پس می‌فرستد (`TOMAN_SENT_BACK`)؛
- عوض کردن ارز بدون نوشتن دوباره قیمت‌ها: همان عددها با ارز تازه پذیرفته نمی‌شوند (`Catalog\Forms\ListCurrency`)، و قیمت‌های ویژه و
  خریدهای اضافه خود پلن هم باید دوباره فرستاده شوند.

تغییر گروهی قیمت، درصد را روی مبلغ نوشته‌شده می‌زند (گرد تا رقم‌های ارز، و بعد تومان از نو)، تغییر تومانی ثابت را روی پلن ارزی
نمی‌پذیرد و به قیمت‌های ثابت ارزی دست نمی‌زند. با عوض شدن نرخ، `PlanRepricer` تومان را به‌روز می‌کند
([ساختار داخلی: نرخ ارز](Internals-Rates.md#وقتی-نرخ-قیمت‌ها-جابه‌جا-می‌شود)).

**خرید اضافه و سرویس دلخواه.** فهرست خرید اضافه فروشگاه یک ارز دارد (`extras_currency`، `ExtrasSettings`) و پله‌های سرویس دلخواه یکی
(`custom_currency`، `CustomServiceSettings`)، هر دو با `Catalog\Forms\CurrencyChoice`. رفتن به ارزی که به کار نمی‌آید، یا با همان عددهای
قبلی، رد می‌شود. خرید اضافه خود پلن به ارز همان پلن است. این‌ها فقط به **تومان کامل** گرد می‌شوند، نه تا مضرب مالک
(<code dir="ltr">SellingCurrencies::wholeToman()</code>): قیمت واحد یک خرید اضافه (که در مقدار کاربر ضرب می‌شود، همان‌طور که
`expected_amount` مینی‌اپ حساب می‌کند)، گزینه آماده با قیمت خودش، و جمع سرویس ساخته‌شده که حجم و روزش به همان ارز جمع و یک بار تومان
می‌شود (<code dir="ltr">CustomServices::quote()</code>). اگر قیمت با نرخ فعلی از `PRICE_MAX` بگذرد همان استعلام رد می‌شود
(`CustomerExtras::TOO_MUCH`، `CustomServices::TOO_MUCH`).

**چه چیزی فروخته می‌شود؟** `Catalog\Services\SellingCurrencies` از روی وضعیت ارز جواب می‌دهد، که در هر درخواست یک بار خوانده می‌شود و هیچ
علامتی روی پلن نیست: تومان همیشه، ارز دیگر تا وقتی به کار می‌آید، و پلن فقط اگر با نرخ و مضرب فعلی مهر خورده باشد
(<code dir="ltr">sells()</code>). متن‌هایش دو دسته است: برای کاربر (<code dir="ltr">refusal()</code>،
<code dir="ltr">planRefusal()</code>: `CurrencyUnavailableException`، یا `PlanUnpricedException` وقتی ارز به کار می‌آید ولی تومان پلن
حساب نمی‌شود) و برای مالک (<code dir="ltr">reason()</code>، <code dir="ltr">planReason()</code>، همان `unsellable_reason` پنل‌ها). هر جا
چیز تازه‌ای فروخته می‌شود پرسیده می‌شود:

- در `ServerSelector`: فهرست‌ها، و <code dir="ltr">resolve()</code> برای فروش با قیمت پلن؛ نه تحویل سفارش پرداخت‌شده و نه سفارش پشتیبانی
  که قیمت خودش را دارد (<code dir="ltr">priced: false</code> در `ManualOrders`)؛
- در `CustomerRenewal`: پلن‌های پیشنهادی و پلن خود سرویس؛
- در `AutoRenewal`: پولی کم نمی‌شود و به جایش پایان سرویس یادآوری می‌شود؛ کلیدش هم روشن نمی‌شود و متن همان ارز را می‌گوید؛
- در `CustomerExtras` و `CustomServices`.

<code dir="ltr">Plan::purchasable()</code> و <code dir="ltr">onSale()</code> از ارز خبر ندارند. هدیه و جایزه همچنان داده می‌شود و سفارش
پرداخت‌شده تحویل.

**قیمت دقیق و سفارش.** `Catalog\Services\ExactPrices` می‌گوید یک قیمت، پیش از هر تخفیف، دقیقا به ارزهای غیر تومان چقدر است:

- متد <code dir="ltr">plan($plan, $tier)</code>: `base_prices` ارز خودش تا وقتی به کار می‌آید، و همه قیمت‌های ثابت، هر نرخی داشته باشند.
  قیمت ثابت برای خرید اول یا نماینده به همان نسبتی کم می‌شود که تومانش از تومان عادی کمتر است، گردشده رو به بالا؛
- متد <code dir="ltr">extra($kind, $quantity, $plan)</code>: برای دستگاه هیچ، چون به نسبت حساب می‌شود و پرداخت، تومانش را تبدیل می‌کند؛
- متد <code dir="ltr">build($gb, $days)</code>.

کلاس `Pricing` این را روی `Quote` می‌گذارد (<code dir="ltr">withExact()</code>، در <code dir="ltr">offers()</code>،
<code dir="ltr">renewalOffers()</code>، <code dir="ltr">built()</code> و <code dir="ltr">extra()</code> با مقدارش).
<code dir="ltr">Quote::priced()</code> سهم تخفیف را کم می‌کند: دقیق × <code dir="ltr">amount()</code> ÷ پایه، رو به بالا تا رقم‌های ارز؛
اگر پولی نباید داده شود خالی است. <code dir="ltr">attributes()</code> آن را در `orders.priced` می‌نویسد
(<code dir="ltr">Order::pricedText()</code>، JSON مرتب یا null، که <code dir="ltr">pricedIn()</code> می‌خواند).
<code dir="ltr">OrderService::open()</code> هم سفارش باز را فقط با همین `priced` دوباره به کار می‌برد.

**ارز یک روش.** <code dir="ltr">GatewayDriver::currency($settings)</code> برای بیشتر درایورها تومان است (`Drivers\InToman`)، برای
NOWPayments، OxaPay، Crypto Pay و CoinPayments دلار، و برای ستاره تلگرام خود ستاره (`Currency::XTR`). درایور می‌تواند نرخ خودش را داشته
باشد (`Contracts\OwnRate`: `usd_rate` در NOWPayments، که ۰ یعنی نرخ فروشگاه؛ و نرخ ستاره، که از دلار فروشگاه حساب می‌شود)؛
<code dir="ltr">GatewayRegistry::currency()</code> و <code dir="ltr">ownRate()</code> این‌ها را می‌دهند
([درایورها](Drivers.md#درگاه-پرداخت)). `PaymentMethods` چنین روشی را فقط وقتی پیشنهاد می‌کند که بتواند به آن ارز بخواهد
(<code dir="ltr">asksNow()</code>: نرخ خودش، یا ارزی که به کار می‌آید؛ سفارش رایگان در هر حال) و گرنه ردش می‌کند
(<code dir="ltr">MethodUnavailableException::currency()</code>).

مبلغ را <code dir="ltr">asks($method, $order)</code> و <code dir="ltr">asksFor($method, $toman, $priced)</code> می‌گویند: اگر `priced`
قیمت دقیق به ارز روش را دارد همان، وگرنه تومان تبدیل‌شده با نرخ خود روش یا نرخ پرداخت ارز
(<code dir="ltr">ExchangeRates::paymentRate()</code>، **بدون** افزایش درصدی)، رو به بالا تا رقم‌های ارز. نتیجه یک `DTO\MethodAmount`
است (ارز، مبلغ، و نرخی که با آن تبدیل شده یا ارزش قیمت دقیق). قیمت تتری دلار نیست و روش دلاری آن را تبدیل می‌کند.
<code dir="ltr">PaymentService::newPayment()</code> آن را روی پرداخت نگه
می‌دارد (`payments.currency`، `currency_amount`، `currency_rate`، `worth`؛ <code dir="ltr">inCurrency()</code>). پرداخت آنلاینی که هیچ‌وقت باز نشده و دوباره به کار می‌رود، از نو پرسیده
می‌شود (<code dir="ltr">openOnline()</code>). `OnlineRequest` همین ستون‌ها را به درگاه می‌دهد و دوباره حسابشان نمی‌کند. `payments.amount`
تومان سفارش می‌ماند.

**ارزش پرداخت.** <code dir="ltr">Payment::worth()</code> برای تومان همان `amount` است و برای پرداخت ارزی `worth`
(<code dir="ltr">MethodAmount::worthAt()</code>: مبلغ با نرخش، رو به پایین تا تومان کامل، و هیچ‌وقت بیشتر از `amount`)؛ برای ردیفی که آن
را ندارد حساب می‌شود. هر جا پول یک پرداخت برمی‌گردد یا حساب می‌شود همین به کار می‌رود: پرداخت دیری که به کیف پول می‌رود
(<code dir="ltr">PaymentService::settleOnline()</code>)، تمدید تحویل‌نشده (<code dir="ltr">OrderService::notRenewed()</code>)، شارژ و
بازپرداخت آن، بازپرداخت (<code dir="ltr">PaymentService::givesBack()</code>: ارزش منهای کش‌بک و شارژ هدیه‌ها)، بازگشت وجه به نسبت
(<code dir="ltr">RefundQuotes::net()</code>: مبلغ سفارش یا ارزش پرداختش، هر کدام کمتر است، منهای کش‌بک)، کش‌بک (<code dir="ltr">Cashback::paid()</code>)
و پورسانت معرف (`ReferralService`).

درآمد فروشگاه هم همین را می‌شمارد (<code dir="ltr">Payment::takings()</code>، یعنی <code dir="ltr">COALESCE(worth, amount)</code>):
درآمد و نمودار داشبورد (`DashboardStats`)، جمع فهرست پرداخت‌ها (`PaymentDirectory`) و درآمد و خط هر روش در گزارش روزانه (`DailyReport`).
چیزی که با قیمت فروش کار دارد روی سفارش می‌ماند: «فروش»، وفاداری، و کف خرید ماهانه نماینده. `OrderDirectory` `priced` سفارش را می‌دهد و
`PaymentDirectory` این‌ها را از پرداخت: `currency`، `currency_amount`، `currency_rate`، `worth`، `cashback`، `refund_amount` (آنچه
بازپرداخت به کیف پول می‌دهد، همان عدد <code dir="ltr">givesBack()</code> که هیچ‌جا دوباره حساب نمی‌شود) و `commission_back` (پورسانتی که
بازپرداخت شارژ از کیف پول معرف برمی‌دارد، <code dir="ltr">ReferralService::takeBack()</code>). پرسش بازپرداخت در پنل‌ها و ربات مبلغ ارزی،
نرخش و مبلغی را که برمی‌گردد می‌گوید.

**تست‌ها**: `ExactPricesTest`، `PlanCurrencyTest`، `PlanRepricerTest`، `CurrencySellabilityTest` (در `tests/Feature/Catalog`)،
`QuotePricedTest`، `PricingExactTest`، `OrderPricedTest`، `NowPaymentsRatesTest`، `ForeignPaymentWorthTest`، `StoreCurrenciesTest`،
`BotForeignCurrencyTest` و `StarIsNeverPricedInTest`.

## سفارش‌ها و پیش‌فاکتور

### سفارش باز، پیدا یا ساخته می‌شود

متد <code dir="ltr">OrderService::open()</code>، زیر قفل ردیف کاربر، سفارش قابل پرداختی را پیدا می‌کند که همان شکل، قیمت، کد و قیمت‌های
دقیق ارزی (`priced`، [بالاتر](#قیمت-به-ارز-دیگر)) را دارد، یا یکی می‌سازد؛ پس دو بار زدن دکمه یک سفارش می‌سازد. نوع قیمت
(`pricing`) هم باید یکی باشد: سفارشی که با قیمت خرید اول ساخته شده اگر خرید دیگری جلوتر پرداخت شود تحویل نمی‌شود، پس حتی با مبلغ
برابر به پیش‌فاکتوری که قیمت عادی را نشان داده داده نمی‌شود. سفارشی که پشتیبانی ساخته (`created_by`) هم هیچ‌وقت سفارش خود کاربر حساب
نمی‌شود. سفارش پیداشده تخفیف‌هایی را می‌گیرد که همین پیش‌فاکتور نشان داده است. شکل یعنی چیزی که سفارش
می‌خرد: پلن و سرورش، یا سرویسش، یک مبلغ، بسته ساخته‌شده (حجم و روز)، نام کلاینت، و روش تمدید (`renewal_method`: تمدید با روش دیگر سفارش
دیگری است؛ تمدید خودکار پیش‌فرض ادمین را دارد، <code dir="ltr">OrderService::createRenewal()</code>). شکل خرید اضافه سرویس و چیزی است که
اضافه می‌کند؛ پلن سرویس فقط کنارش می‌آید تا نشان داده شود، پس اگر سرویس در این فاصله پلن بگیرد، درخواست تکراری همان درخواست می‌ماند.

تمدید و خرید اضافه زیر قفل ردیف سرویس باز می‌شوند، به شرطی که سرویس هنوز مال همان کاربر باشد (<code dir="ltr">OrderService::holding()</code>؛
وگرنه `ServiceTransfers::MOVED_ON`، یا اگر ردیفش رفته باشد `SERVICE_GONE`). پس انتقالی که هم‌زمان باشد سفارش را می‌بیند (سفارش باز را زیر
همان قفل می‌پرسد)، و صفحه‌ای که پیش از انتقال باز شده چیزی سفارش نمی‌دهد. وقتی پشتیبانی سرویس را منتقل کند، سفارش‌های پرداخت‌نشده صاحب
قبلی لغو می‌شوند (<code dir="ltr">ServiceTransfers::cancelLeftOrders()</code>، از راه <code dir="ltr">PaymentService::expire()</code>).
سفارشی که باز مانده، چون رسیدش در حال بررسی است، نه پرداخت می‌شود (<code dir="ltr">PaymentService::createForOrder()</code>) و نه تحویل
(<code dir="ltr">OrderService::carryOut()</code>، و برای تحویلی که وسط دست‌به‌دست شدن در جریان است یک بار دیگر زیر قفل سرویس،
<code dir="ltr">ProvisioningService::renew()</code> و <code dir="ltr">addExtra()</code>). با `ServiceChangedHandsException` بسته
می‌شود و، مثل خرید اولی که دوم پرداخت شده، پولش به کیف پول همان کسی می‌رود که پرداخته، و به او گفته می‌شود سرویس دیگر مالش نیست
(<code dir="ltr">Order::serviceChangedHands()</code>).

### درخواستی که دوباره می‌آید

سایت با هر درخواست سفارش یک `Idempotency-Key` می‌فرستد. سفارشی که کلید به آن رسیده جواب همان درخواست است، هر چه در این فاصله برایش پیش
آمده باشد (پرداخت، تحویل، لغو، قیمت تازه):

- تا وقتی هنوز قابل پرداخت است، درخواست باید عینا همان باشد، حتی روش پرداختی که کلید یادش مانده؛ پس هیچ‌وقت از راه دیگری پرداخت نمی‌شود.
- وقتی دیگر قابل پرداخت نیست، یعنی پرداخت شده، رسیدش پیش پشتیبانی است یا بسته شده (<code dir="ltr">CheckoutTurns::decided()</code>)، برای
  همان پلن، سرویس یا مبلغ جواب است، هر روش، کد، لوکیشن، نام یا روش تمدیدی که حالا گفته شود و هر چه گیت‌های مینی‌اپ بگویند. پلن یا سرویس
  دیگر با همان کلید باز هم رد می‌شود.

درخواست‌های یک کلید یکی‌یکی اجرا می‌شوند (`Store\Services\CheckoutTurns`): دومی یا منتظر اولی می‌ماند یا `429` می‌گیرد که اولی هنوز در
جریان است، پس هیچ‌وقت پیش از تمام شدن کار اولی سنجیده نمی‌شود. زیر این هم ردیف یکتای `request_keys` و compare-and-swap سفارش هست؛ اگر باز
هم رقابتی پیش بیاید، بازنده نتیجه برنده را جواب می‌دهد (<code dir="ltr">Checkout::standing()</code>). درخواست کلیددار تا وقتی کاربر
`OrderService::UNPAID_MAX` سفارش پرداخت‌نشده دارد سفارش تازه‌ای نمی‌سازد (هر کدام ممکن است تصویر رسیدی روی هاست نگه دارد).

متد <code dir="ltr">open()</code> یک تراکنش است که با deadlock دوباره امتحان می‌شود. سفارش باز را بدون قفل پیدا می‌کند، بعد با شناسه‌اش
قفل می‌کند و دوباره می‌پرسد هنوز قابل پرداخت است یا نه؛ جستجوی قفل‌دار gap کنار سفارش‌های کاربر را نگه می‌داشت که سفارش کاربر تازه دیگری
آنجا می‌نشیند. هدیه‌های پلن جزو شکل نیستند: سفارش بازی که پیدا شود هدیه‌های آخرین پیش‌فاکتورش را می‌گیرد، و درخواست کلیددار با هدیه‌هایی
سنجیده می‌شود که سفارشش نگه داشته ([پایین‌تر](#نگه-داشته-شدن-با-سفارش)).

### وضعیت‌ها، و تحویل فقط یک بار

وضعیت‌ها (`OrderStatus`) این مسیر را دارند: pending → paid → processing → fulfilled یا failed؛ یا cancelled بدون پرداخت؛ یا refunded.
فهرست‌های خواندن روی `Order` هستند: `SOLD` (فروش)، `KEPT` (پرداخت‌شده و پس داده نشده: فروش یا تحویل ناموفق)، و scopeهای
<code dir="ltr">bought()</code>، <code dir="ltr">spending()</code> (آنچه وفاداری و قرعه‌کشی می‌شمارند، هر سفارش به
<code dir="ltr">keptAmount()</code>، یعنی مبلغ منهای `refunded_amount`، که گزارش روزانه هم همان را جمع می‌زند)،
<code dir="ltr">payable()</code>، <code dir="ltr">expirable()</code>، <code dir="ltr">stale()</code> و <code dir="ltr">stuck()</code>
(صف پشتیبانی).

**هر جابه‌جایی یک compare-and-swap است** (`Core\Database\Transitions`): هر سفارش با یک پرداخت پرداخت می‌شود، و فقط پروسه‌ای که آن را
برداشته (paid → processing) تحویلش می‌دهد. پس تایید پشتیبانی هم‌زمان با تایمر تایید خودکار، یا دو تلاش دوباره، هیچ‌وقت دو بار تحویل
نمی‌دهد. سفارش در همان تراکنشی fulfilled می‌شود که چیز تحویل‌شده را می‌نویسد، و گزارش گروه هم در همان تراکنش ثبت می‌شود.

**تحویلی که پروسه‌اش از بین رفته** از روی `updated_at` سفارش پیدا می‌شود (<code dir="ltr">OrderService::isStale()</code>،
<code dir="ltr">Order::stale()</code>) و `ResumeDeliveriesTask` آن را مثل یک تلاش دوباره تمام می‌کند. تحویل ناموفق جزو این‌ها نیست و منتظر
پشتیبانی می‌ماند:

- سفارش پرداخت‌شده‌ای که `STALE_PAID_MINUTES` (۱۰) دقیقه کسی برنداشته: پروسه‌اش پیش از شروع از بین رفته؛
- سفارش processing که `STALE_PROCESSING_MINUTES` (۱۸) دقیقه تغییری نکرده: پروسه‌اش وسط راه از بین رفته. تحویل زنده با **ضربان** نشان
  می‌دهد زنده است: پیش از هر تماس با پنل، اگر ۶۰ ثانیه از آخرین نوشتن گذشته باشد، <code dir="ltr">ProvisioningService::beat()</code> سفارش
  را بی‌صدا (<code dir="ltr">ChangeFeed::quietly()</code>) جلو می‌برد، فقط اگر هنوز processing است و زمانش همانی است که خودش نوشته. بیشترین
  سکوت یک تحویل زنده همین یک دقیقه است به‌علاوه یک تماس با کندترین پنل ممکن (`ProvisioningService::LONGEST_SILENCE`، حدود ۱۷ و نیم
  دقیقه)، و `STALE_PROCESSING_MINUTES` همین است به دقیقه کامل، به‌علاوه یکی. تحویلی که بیشتر ساکت بوده و کارش را کس دیگری برداشته،
  ضربانش پذیرفته نمی‌شود: `DeliveryTakenOverException` پیش از تماس بعدی با پنل متوقفش می‌کند، <code dir="ltr">carryOut()</code> سفارش را
  به صاحب تازه‌اش می‌سپارد، و حجم نماینده‌ای که برداشته مال همان تحویل می‌ماند (<code dir="ltr">OrderService::withTraffic()</code>؛
  <code dir="ltr">TrafficPool::draw()</code> برای یک سفارش دو بار برنمی‌دارد).

**سهم معرف از هر پرداخت** همراه تحویل داده می‌شود (<code dir="ltr">OrderService::carryOutEarning()</code>): پورسانت وقتی سفارش برداشته شد،
و هدیه‌های خرید اول وقتی تحویل تمام شد، چه موفق و چه ناموفق. کسی که سفارش یک پروسه ازبین‌رفته را تمام می‌کند (کار زمان‌بندی‌شده، تلاش
دوباره پشتیبانی، یا تغییری که تمدید را روی پنل پیدا می‌کند) نمی‌داند آن پروسه تا کجا رفته بود و دوباره می‌پرسد. پس هر کدام خودش می‌گوید
داده شده یا نه: پورسانت با ردیفش، یکی برای هر پرداخت؛ هدیه شروع با ردیفش، یکی برای هر تازه‌وارد؛ و جایزه دعوت با علامتی روی پرداخت
(`invoice.milestone_counted`) که در همان تراکنش مرحله نوشته می‌شود. سفارشی که ناموفق شده همان موقع پرسیده و تلاش دوباره‌اش نمی‌پرسد.

**سفارش مال چه کسی است** هم موقع تسویه، برداشتن برای تحویل و بازپرداخت، پشت قفل ردیفش دوباره خوانده می‌شود
(<code dir="ltr">Order::belongsNow()</code>)، چون ممکن است فهرست، تایمر یا یک پنل کند آن را پیش از ادغام حساب کاربر خوانده باشد.

### سفارش پرداخت‌نشده کی منقضی می‌شود

سفارش پرداخت‌نشده بعد از دقیقه‌هایی که مالک تعیین کرده و در آن‌ها تغییری نکرده (<code dir="ltr">ScheduleSettings::orderMinutes()</code>،
«زمان‌بندی کارها»؛ پیش‌فرض `ScheduleSettings::ORDER_MINUTES`)، در اجرای بعدی `ExpireOrdersTask` منقضی می‌شود؛ ولی نه تا وقتی یکی از
پرداخت‌هایش شاید هنوز به نتیجه برسد. این یک قاعده است: <code dir="ltr">Payment::keepsOrder($lateHours, $reviewHours)</code>، با همزاد SQL آن
<code dir="ltr">Payment::whereKeepsOrder()</code> (یک تست هر دو را روی همان حالت‌ها می‌سنجد). <code dir="ltr">Order::expirable()</code>
(فهرست کار)، <code dir="ltr">PaymentService::expire()</code> (یک بار دیگر، زیر قفل) و `PayDeadline` (که آن‌وقت مهلتی ندارد) همه همین را
می‌پرسند. پرداخت سفارشش را نگه می‌دارد تا وقتی:

- **پولش شاید پیش پشتیبانی است** (<code dir="ltr">Payment::isWithSupport()</code>): رسید در حال بررسی؛ پرداخت کارتی در پیوی پشتیبانی که
  کارتی نشان نداده و تایید یا لغوش با پشتیبانی است، هر چه تنظیم الان بگوید؛ پرداخت آنلاین نگه‌داشته‌ای که هنوز منتظر است؛ یا پرداخت کارتی
  که واریز بانکی برایش نگه داشته شده چون کاربرش مسدود است (`Payment::DEPOSIT_HELD`، که <code dir="ltr">Deposits::held()</code> می‌نویسد)؛
- **درگاهش پولی از آن دارد** که هنوز تسویه نشده (<code dir="ltr">OnlinePayments::hasMoneyIn()</code>)، تا
  <code dir="ltr">reviewHours()</code> بعد از بسته شدن صفحه؛
- **هنوز درباره صفحه‌اش از درگاه می‌پرسیم** (`OnlinePaymentsTask`): صفحه باز است، یا کمتر از <code dir="ltr">ScheduleSettings::lateHours()</code>
  («پرسیدن پس از بسته شدن صفحه») از بسته شدنش گذشته، یا پرداخت هنوز pending است؛ کار هر کدام را در اولین پرسش بعد از این ساعت‌ها
  می‌بندد، پس پرداختی که هنوز pending است پرسش آخرش مانده.

برای همه این‌ها، صفحه جایی بسته حساب می‌شود که پرسش‌های کندتر کار شروع می‌شود (<code dir="ltr">OnlinePaymentsTask::askedUntil()</code>): در `ask_until` درگاه، اگر
دیرتر باشد. NextPay، PayPing، PayStar و Vandar این‌طورند، چون مهلت تاییدشان از خود صفحه طولانی‌تر است؛ و پرداخت مستقیم روی بلاکچین، که نیم
ساعت بعد از صفحه هم منتظرش می‌مانیم. حرفی که روی پرداختی نام برده شود (`named_until`، پایین‌تر) و پولی که دیر برسد سفارشی را نگه نمی‌دارند.
دو درگاه پایان خود صفحه (`link_expires_at`) را عقب می‌برند، با <code dir="ltr">Drivers\OnlinePage::openUntil()</code>: Rikhtam وقتی اعتبار آدرس رمزارز از صفحه
بیشتر باشد (<code dir="ltr">RikhtamGateway::waiting()</code>)، و AbanGateway وقتی به فاکتوری که بخشی از آن پرداخت شده برای بقیه‌اش وقت بیشتری بدهد
(<code dir="ltr">AbanGateway::awaitingRest()</code>). تمدید یا خرید اضافه سرویسی که دست‌به‌دست شده ساعت دیر ندارد (<code dir="ltr">Order::serviceChangedHands()</code>؛ `ExpireOrdersTask`
آن‌ها را با <code dir="ltr">Order::expirable(0, 0)</code> پیدا می‌کند): فقط صفحه باز و همان مهلت نگهش می‌دارد و پولی که بعدش بیاید به کیف پول می‌رود.

متد <code dir="ltr">PaymentService::expire()</code> فایل رسید ردشده را سر جایش می‌گذارد و
<code dir="ltr">ExpireOrdersTask::pruneReceipts()</code> فایل سفارش‌هایی را که پرداخت نشده رها شده‌اند بعد از `Deposit::KEEP_DAYS` پاک
می‌کند. یادآوری (<code dir="ltr">PaymentActions::remind()</code>) پرداخت و سفارش را جلو می‌برد، پس زمان بی‌تغییر از همان لحظه شمرده
می‌شود، و <code dir="ltr">PayDeadline::soon()</code> را هم همراه دارد.

تحویلی که پنل یا قاعده‌ای ردش کند، سفارش را با دو یادداشت ناموفق می‌کند: `notes` که هر کس فروشگاه را می‌بیند (نماینده، مدیران سایت)
می‌تواند بخواند، و `diagnosis` که جزئیات پنل (آدرس و جوابش) برای مالک است. <code dir="ltr">OrderDirectory::notes()</code> بر اساس خواننده
یکی را می‌دهد. تحویلی که بدون کانفیگ انجام شده (سرور `Both` که پنلش کانفیگی نداد) دلیلش را در `diagnosis` همان سفارش fulfilled دارد و
`notes` آن null است؛ فقط مالک آن را می‌بیند، زیر «تحویل شد، ولی» در پنجره سفارش و در گزارش خرید فروشگاه اصلی
(<code dir="ltr">ShopReports::purchaseText()</code>).

### تمدید و آنچه جایگزین می‌کند

سفارش تمدید، تمدیدهای جلوتری را که پیش‌فاکتورش نشان داده نگه می‌دارد (`replaces_seen`، همان <code dir="ltr">$replacesSeen</code> که در به
<code dir="ltr">OrderService::openRenewal()</code>، <code dir="ltr">openCustomRenewal()</code> یا <code dir="ltr">openPreviewed()</code>
می‌دهد). این جزو شکل نیست، پس سفارش باز مقدار آخرین پیش‌فاکتور را می‌گیرد؛ در سایت، <code dir="ltr">CustomerCheckout::asSeen()</code>
درخواست تکراری کلیدی را رد می‌کند که سفارش بازش تمدیدهای جلوتر فعلی را ندیده. تحویل فقط همان‌ها را جایگزین می‌کند
([ساختار داخلی: سرویس‌ها](Internals-Services.md#تمدید-جای-تمدیدهای-جلوتر-را-می‌گیرد)). سفارش‌های جایگزین‌شده در تراکنش همین تحویل
`taken_back_at` و `replaced_by` می‌گیرند و fulfilled می‌مانند. پولی جابه‌جا نمی‌شود و <code dir="ltr">OrderService::renewed()</code> حجم
باقی‌مانده هر کدام را به حجم نماینده برمی‌گرداند (`TrafficPool::LINE_REPLACED`).

اگر تحویل تمدید جلوتر دیگری ببیند (`RenewalAheadUnseenException`، پیش از فرستادن هر چیزی به پنل)، سفارش برای پشتیبانی ناموفق نمی‌شود.
<code dir="ltr">carryOut()</code> آن را به <code dir="ltr">OrderService::notRenewed()</code> می‌دهد که در یک تراکنش:

- سفارش را از processing به cancelled می‌برد، با دلیلش در `notes` (`RenewalAheadUnseenException::REASON`، به زبان پشتیبانی) و `sending`
  پاک‌شده؛
- پرداختش را به‌عنوان «رفته به کیف پول» علامت می‌زند: دلیل در `note`، و `to_wallet` و `not_renewed` در `invoice`
  (<code dir="ltr">Payment::wentToWallet()</code>، <code dir="ltr">Payment::notRenewed()</code>)؛
- مبلغ را به کیف پول می‌دهد (`LINE_NOT_RENEWED`؛ برای تمدید رایگان هیچ، و پرداختش `0.00` می‌ماند)؛
- پورسانتی را که آورده از کیف پول معرف برمی‌دارد (<code dir="ltr">ReferralService::takeBack()</code>؛ اگر خرج شده باشد می‌ماند و در لاگ
  نوشته می‌شود)؛
- به تاپیک کیف پول گروه گزارش می‌دهد (<code dir="ltr">ShopReports::renewalNotDelivered()</code>).

بعد به کاربر گفته می‌شود (<code dir="ltr">CustomerNotifier::renewalNotDelivered()</code>، اعلان `PaymentCredited` که متنش به راه پرداخت
بستگی دارد: <code dir="ltr">ServiceCard::notRenewedTexts()</code>). حجم نماینده پیش‌تر برگشته (<code dir="ltr">withTraffic()</code>) و
تمدید خودکار برای آن پیام شکست نمی‌فرستد.

متد <code dir="ltr">Checkout::pay()</code> به چنین تمدیدی از کیف پول <code dir="ltr">CheckoutResult::cancelled()</code> جواب می‌دهد، همان
که برای درخواست تکراری یک سفارش لغوشده. ربات آن را با <code dir="ltr">CheckoutScreen::toWallet()</code> می‌گوید (برای «پرداخت دوباره» هم،
<code dir="ltr">PurchaseHandler::reopen()</code>) و سایت با <code dir="ltr">CustomerCheckout::landed()</code>: یک `409` با متن کاربر
(<code dir="ltr">CheckoutRefusedException::notRenewedWords()</code>: برگشت به کیف پول، واریز به آن، یا هیچ)، برای درخواست تکراری هم و
برای سفارشی که در همان درخواست `closed` شده. صفحه بازگشت درگاه هم عنوان و متن خودش را دارد (`ReturnPage`، «تمدید انجام نشد؛ مبلغ به کیف
پول شما واریز شد»).

برای پشتیبانی چیزی برای تلاش دوباره نمی‌ماند: `PaymentActions` لغو، تلاش دوباره و بازپرداخت چنین پرداختی را با متن خودش رد می‌کند («این
تمدید تحویل نشد …»). پنل‌ها و صفحه‌های مدیریت ربات هم وقتی تایید، تلاش دوباره، وصل کردن Rikhtam، استعلام درگاه یا شماره تراکنش به چنین
تمدیدی برسد همین را می‌گویند («… تایید شد ولی تمدید انجام نشد: …») و پنجره باز می‌ماند. `OrderDirectory` برای هر تمدید `replaced_by`،
`replaced` (<code dir="ltr">OrderDirectory::replaced()</code>: یک کوئری برای کل صفحه با ایندکس `replaced_by`، برای ردیف‌های صفحه پرداخت‌ها
هم) و `plan_was` (پلن قبلی سرویس، <code dir="ltr">Order::planWas()</code>) را می‌دهد و `PaymentDirectory` برای پرداخت `not_renewed` را.

### سفارشی که قاعده خود فروشگاه ردش می‌کند

دو دلیل رد شدن موقع تحویل قطعی‌اند و پشتیبانی هر کاری بکند عوض نمی‌شوند: دیگر خرید اول کاربر نیست (`FirstPurchaseUsedException`)، یا سرویسش به
کس دیگری داده شده (`ServiceChangedHandsException`). <code dir="ltr">carryOut()</code> چنین سفارشی را مثل تمدیدی که تمدید دیگری از آن جلو زده، با همان
تراکنش می‌بندد (<code dir="ltr">OrderService::toWallet()</code>): سفارش با دلیلش لغو می‌شود، پرداختش `to_wallet` می‌گیرد، پول به کیف پول کاربر
می‌رود (`LINE_NOT_DELIVERED`)، پورسانتش پس گرفته می‌شود و تاپیک کیف پول خبردار می‌شود (<code dir="ltr">ShopReports::orderNotDelivered()</code>).
بعد به کاربر گفته می‌شود (<code dir="ltr">CustomerNotifier::orderNotDelivered()</code>، اعلان `PaymentCredited` با متن
<code dir="ltr">ServiceCard::notDeliveredText()</code>). سایت `409` می‌گیرد با متن
<code dir="ltr">CheckoutRefusedException::notDeliveredWords()</code>، و `note` پرداخت هم همین را می‌گوید.

اگر شاید پنل آن را از قبل انجام داده باشد (تلاش قبلی `sending` را روی سفارش گذاشته، یا روی پنل پیدا شده)، دیگر قطعی نیست: برای پشتیبانی ناموفق
می‌شود و یادداشتش <code dir="ltr">leftToSupport()</code> همان exception است. بقیه دلیل‌ها (کم بودن حجم نماینده، نبودن سرور، مدت بیش از حد، فروشی
که معلوم نیست انجام شده) شاید با تلاش دوباره تحویل شوند و منتظر آن می‌مانند.

### چرا سفارش پرداخت‌شده ناموفق شد

کاربر هیچ‌کدام از دو یادداشت را نمی‌بیند. متنش از <code dir="ltr">Orders\Enums\OrderFailure::of()</code> می‌آید که از روی سفارش
می‌خواند:

- مقدار `FirstPurchaseUsed` (`first_purchase_used`): `notes` آن متن <code dir="ltr">FirstPurchaseUsedException::leftToSupport()</code> است، یکی برای قیمت و یکی برای کد
  (<code dir="ltr">failedSo()</code>)؛
- مقدار `ServiceChangedHands` (`service_changed_hands`): `notes` آن متن
  <code dir="ltr">ServiceChangedHandsException::leftToSupport()</code> است (<code dir="ltr">failedSo()</code>)؛
- مقدار `Delivery` (`delivery`): هر شکست دیگری؛
- مقدار null: سفارشی که ناموفق نشده.

دوتای اول سفارش‌هایی‌اند که [فروشگاه خودش نتوانسته ببندد](#سفارشی-که-قاعده-خود-فروشگاه-ردش-می‌کند)، یا پیش از نسخه 0.13.0 ناموفق شده‌اند: پشتیبانی
پول را با کاربر تسویه می‌کند، و تلاش دوباره برای دسته دوم پول را به کیف پول می‌برد. `Delivery` منتظر تلاش دوباره پشتیبانی است.
متن کاربر از <code dir="ltr">Telegram\Notifications\ServiceCard::failedText()</code> می‌آید، یعنی متن شکست خود نوع سفارش (`PayProvisionFailed`، `RenewFailed`، `ExtraFailed`، `TopupFailed`،
`AgencyTrafficFailed`). همان یک متن به ربات، اعلان‌های سایت و ایمیل می‌رود (<code dir="ltr">CustomerNotifier::paymentSettled()</code>،
<code dir="ltr">renewalFailed()</code>؛ پیش‌فاکتور ربات، `CheckoutScreen`). Store API این مقدار را در `StoreOrder.failure`
می‌فرستد (`Store\Presenters\OrderPresenter`). اگر دلیل تازه‌ای پیدا شد که تحویل را برای همیشه رد می‌کند، <code dir="ltr">toWallet()</code>
سفارش را می‌بندد و یک exception با <code dir="ltr">says()</code> خودش و یک متن ربات لازم دارد.

### سفارش‌هایی که پشتیبانی ثبت می‌کند

متد <code dir="ltr">Orders\Services\ManualOrders::make()</code> همان «افزودن سفارش» است (`POST /users/{id}/orders`، در هر دو پنل، و با
مجوز `manual_orders` برای مدیران سایت). خریدی برای یک کاربر است، از یک پلن یا با عددهای خود پشتیبانی که مثل سرویس ساخته‌شده روی سفارش
نوشته می‌شوند (`traffic_bytes`، `days`، `devices`؛ ۰ یعنی بدون محدودیت: <code dir="ltr">Order::isBuilt()</code>،
<code dir="ltr">Order::package()</code>). این‌ها از اول بررسی می‌شوند:

- سرور (<code dir="ltr">ServerSelector::resolve()</code> یا <code dir="ltr">builtOn()</code>): برای عددهای پشتیبانی، نه سروری که پکیج
  ثابت می‌فروشد (`ServerSelector::PACKAGES_ONLY`)؛ پلن روی چنین سروری همان پکیج خودش است؛
- در فروشگاه نماینده، حجم او (<code dir="ltr">Bot::trafficRefusal()</code>: نه حجم نامحدود و نه بیشتر از مانده) و اینکه مالک این سرور یا
  پلن را از فروشگاه پنهان نکرده باشد (<code dir="ltr">Bot::hidesServer()</code>، `Plan::$hidden_by_owner`)؛
- نام، با <code dir="ltr">ClientNaming::chosen()</code> (قاعده‌های نامی که خریدار می‌نویسد، هر روشی که فروشگاه برای نام‌گذاری داشته باشد)؛
- این‌ها هم رد می‌شوند: سفارش برای حساب خود انجام‌دهنده (<code dir="ltr">ActorRefusedException::ownOrder()</code>)، فروشگاه نماینده‌ای که
  فروشش متوقف است (<code dir="ltr">Bot::sells()</code>، روی `status`؛ حتی برای مالک، که باید اول فروش را باز کند:
  `SellingSuspendedException::OWNER`) و کیف پولی که مبلغ را ندارد (<code dir="ltr">Checkout::shortfall()</code>).

متد <code dir="ltr">OrderService::openManual()</code> همیشه سفارش تازه می‌سازد و سراغ سفارش باز هم‌شکل نمی‌رود، با `created_by` (نام
انجام‌دهنده) و `support_note`. کلیدش مثل سایت در `request_keys` می‌ماند؛ کلیدی که به سفارشی رسیده پیش از پرسیدن هر چیزی که در این فاصله
عوض شده (توقف فروش، کیف پولی که خودش خالی کرده، نامی که خودش گرفته) با همان سفارش جواب می‌دهد. اگر سفارش هنوز pending است و پرداختی
ندارد، چون پروسه بین ساختن و پرداختش از بین رفته، پرداختش ادامه پیدا می‌کند.

بعد <code dir="ltr">PaymentService::payBySupport()</code> آن را به نام انجام‌دهنده، مثل پیش‌فاکتور کیف پول، تسویه و تحویل می‌کند؛ با یکی
از این دو ردیف: کیف پول (از کاربر کم می‌کند؛ اگر کیف پول خاموش باشد از اول رد می‌شود؛ برای سفارش رایگان چیزی کم نمی‌کند) یا ردیف داخلی
**خارج از فروشگاه** (`Drivers\Outside`، پولی که بیرون گرفته شده). کیف پولی که همان لحظه خرج شود سفارش را لغو و درخواست را رد می‌کند.
وقتی سفارش fulfilled شد به کاربر خبر می‌دهیم (<code dir="ltr">CustomerNotifier::paymentSettled()</code>) و
<code dir="ltr">ShopReports::purchaseText()</code> می‌گوید چه کسی ثبتش کرده (نام ورود مالک به شکل «پشتیبانی»،
<code dir="ltr">Reviewers::shared()</code>) و چطور پرداخت شده.

سفارش پلن، همان هدیه‌های هر خریدی از آن را دارد ([پایین‌تر](#هدیه-همراه-خرید))، مگر رایگان باشد یا `with_gifts` نادرست. فرم پیش از
ساخته شدن سفارش هدیه‌ها را از <code dir="ltr">ManualOrders::gifts()</code> (`GET /users/{id}/orders/gifts`) می‌گیرد، یعنی
<code dir="ltr">OrderService::manualGifts()</code> با مبلغ پشتیبانی و انتخاب‌های فعلی، همراه `gifts_key`. سفارش آن را
در `expected_gifts` و انتخاب‌ها را در `gift_picks` پس می‌فرستد، تا همان که نشان داده شده داده شود؛ اگر عوض شده باشد 409 است
(`GiftsChangedException`) و چیزی ساخته نمی‌شود. هر هدیه `kind` دارد: در فروشگاه نماینده، `traffic` و سرویس رایگان (`service`) هم همراه
حجم خود سفارش از حجم نماینده کم می‌شوند و فرم این را کنارشان می‌گوید.

اینکه سفارش چه حساب شود از قاعده‌های موجود، یعنی `pricing` و روش پرداخت، درمی‌آید. رایگان، `pricing` از نوع gift بدون قیمت است: نه خرید
است (<code dir="ltr">Order::bought()</code>) و نه چیزی می‌آورد. کیف پولی، `regular` با مبلغ پشتیبانی است: خرید و خرج حساب می‌شود (کش‌بک،
وفاداری، قرعه‌کشی، هدیه خرید اول زیرمجموعه) ولی پورسانت و <code dir="ltr">moneyIn()</code> ندارد، چون از کیف پول است. خارج از فروشگاه همان
خرید است، به‌علاوه <code dir="ltr">moneyIn()</code> و پورسانت معرف. <code dir="ltr">Order::manualPayment()</code> برای `manual` در
`OrderDirectory` و برای گزارش می‌گوید کدام بوده (رایگان از روی قیمت، بقیه از روی روش). ردیف خارج از فروشگاه نه در پیش‌فاکتور پیشنهاد
می‌شود (<code dir="ltr">PaymentMethods::offers()</code>) و نه در فهرست روش‌ها و درایورها می‌آید (<code dir="ltr">PaymentMethods::all()</code>،
<code dir="ltr">drivers()</code>). هر فروشگاه یکی دارد (ردیف‌های `database/schema.php`، <code dir="ltr">createBuiltins()</code> و ارتقای
0.5.0).

## پرداخت‌ها

هر روش پرداخت یک ردیف است: درایور یک درگاه (<code dir="ltr">Payments\Drivers\\\*</code>، ثبت‌شده در `payment.drivers`) با تنظیمات و یک
عنوان. این درایورها را داریم:

- کیف پول (داخلی، یک ردیف برای هر فروشگاه، همان لحظه تسویه می‌شود) و ردیف خارج از فروشگاه (آن هم داخلی، فقط برای پشتیبانی؛ بالاتر)؛
- کارت به کارت: درگاه دستی که کارت نشان می‌دهد و منتظر رسید می‌ماند؛
- درگاه‌های آنلاین CubePay، Zarinpal، AtlasPay، AbanGateway، AqayePardakht، Variza، Bluepal، Rialit، پرداخت رمزارزی Rikhtam،
  NOWPayments، Zibal، NextPay، BitPay.ir، Vandar، PayPing، PayStar، OxaPay، CoinPayments، Crypto Pay (در @CryptoBot) و ستاره تلگرام، که
  کاربر در صفحه خودشان پرداخت می‌کند و ما از درگاه می‌پرسیم چه شد. چند تا فرق دارند: Variza به پرسشی جواب نمی‌دهد و با Webhook امضاشده خبر
  می‌دهد؛ اعلان امضاشده NOWPayments می‌گوید درباره کدام پرداخت بپرسیم؛ Webhook امضاشده Crypto Pay، Webhook بدون امضای Rialit و خبر رمزارزی
  Rikhtam فقط ما را به پرسیدن وامی‌دارند؛ پرداخت PayStar با چیزی تایید می‌شود که بازگشت کاربر همراه دارد؛ ستاره تلگرام در ربات خود فروشگاه
  پرداخت می‌شود و در تراکنش‌های آن دنبالش می‌گردیم ([پایین‌تر](#پرداخت-با-ستاره-تلگرام))؛ و از BitPay.ir با چیزی می‌پرسیم که بازگشت کاربر همراه
  دارد، یا شماره تراکنشی که پشتیبانی از پنلش وارد می‌کند (`Contracts\NamingByHand`، <code dir="ltr">PaymentActions::transaction()</code>).
  جزئیات در [درایورها](Drivers.md#درگاه-آنلاین) است.
- پرداخت مستقیم روی بلاکچین (`Drivers\Chain`)، که آنلاین است ولی اصلا درگاهی ندارد: کاربر رمزارز را روی TRON، BNB Smart Chain یا TON یک‌راست
  به کیف پول مالک می‌فرستد و ما خودمان واریز را پیدا می‌کنیم ([درایورها](Drivers.md#پرداخت-مستقیم-روی-بلاکچین)).

برای درگاه تازه یک کلاس درایور، ثبتش و شکل درخواست‌هایش لازم است ([درایورها](Drivers.md#درگاه-پرداخت)). پرداخت کارتی را واریز بانکی هم
می‌تواند تایید کند («تایید خودکار واریز»: `Payments\Deposits`، با منبع‌های ForApp و Rikhtam؛
[روش‌های پرداخت](Payment-Methods.md#تایید-با-پیامک-بانک)).

### روش پرداخت کی پیشنهاد می‌شود

هر روش حد مبلغ دارد (`min_amount` و `max_amount`). <code dir="ltr">PaymentMethods::forOrder($type, $amount, $customer)</code> و
<code dir="ltr">payable()</code> فقط روشی را می‌دهند که مبلغ را بپذیرد (<code dir="ltr">takes()</code>): داخل
<code dir="ltr">within()</code> باشد، و اگر کارتی است کارتی با جای خالی داشته باشد (<code dir="ltr">PaymentCards::offers()</code>) یا
کاربر پرداخت در انتظاری از همان روش روی سفارش بازی از همان نوع و مبلغ داشته باشد، که درخواست دوباره همان را به کار می‌برد، هر وضعی
کارتش داشته باشد. مبلغ null یعنی هر مبلغی (فهرست سایت بدون `amount`، یا وقتی نوع سفارش پیش از معلوم شدن قیمت بررسی می‌شود).

متد <code dir="ltr">allow()</code> با متن خود روش رد می‌کند (`MethodUnavailableException`، 422 روی `method_id`). فقط یک جا پرسیده می‌شود:
<code dir="ltr">Checkout::pay($user, $method, $type, …)</code>، تنها پیش‌فاکتور ربات و سایت، پیش از سفارش دادن هر چیزی (کنار
<code dir="ltr">ReceiptsInReview::allowCard()</code>)، با قیمت یا مبلغ سفارش کلیددار. <code dir="ltr">PaymentService::createForOrder()</code>
برای بقیه صدازننده‌ها همین حد را دوباره بررسی می‌کند؛ سفارش رایگان در هر حدی جا می‌شود. پرداختی که آخرش کارتی پیدا نکند (آخرین جا را کسی
گرفته، یا پرداخت بازی که <code dir="ltr">offers()</code> حساب کرده بود مال سفارش دیگری با همان نوع و مبلغ بوده) چیزی برای پرداخت
نمی‌گذارد: <code dir="ltr">Checkout::withdraw()</code> سفارشی را که همین درخواست ساخته لغو می‌کند
(<code dir="ltr">OrderService::cancel()</code>، با همان متن در یادداشت) و کلیدش را فراموش می‌کند. در ربات
<code dir="ltr">CheckoutScreen::show()</code> مبلغ را از صدازننده می‌گیرد و <code dir="ltr">buy()</code> وقتی رد شود، پیش‌فاکتور را با
راه‌های باقی‌مانده دوباره نشان می‌دهد. صدازننده‌ها اول <code dir="ltr">payable()</code> را بدون مبلغ می‌پرسند (روش خاموش است یا مال این نوع
سفارش نیست)، همان‌طور که `CustomerCheckout` هم پیش از معلوم شدن قیمت نوع روش را بررسی می‌کند.

تمدید خودکار (`AutoRenewal`) فقط قیمتی را از کیف پول برمی‌دارد که داخل حد آن باشد و <code dir="ltr">AutoRenewal::renews()</code> همین را درباره قیمت
تمدید کاربر می‌پرسد (<code dir="ltr">Pricing::renewalOffers()</code>، هر کاربر یک بار برای کل صفحه): سرویسی که داخل حد نباشد کلید تمدید
خودکار ندارد و `ServiceReminders` پایانش را یادآوری می‌کند. <code dir="ltr">PaymentService::payBySupport()</code> حدی نمی‌پرسد، چون سفارش
دستی پشتیبانی عمدی است.

### چه کسی از روش استفاده کند

این فقط کار `MethodAccess` است: `payment_methods.min_account_days`، و `payment_method_users` با یک ردیف `MethodRule` (`allow` یا
`block`) برای هر روش و کاربر، که `PaymentMethodRules` می‌نویسد. <code dir="ltr">state()</code> قانون کاربر را در همان کوئری روش‌ها
می‌خواند (<code dir="ltr">withRules()</code>): مسدود هیچ‌وقت؛ مجاز همیشه، هر چه کلید روش و عمر حساب بگوید (`users.created_at`، که برای
کاربر منتقل‌شده روز عضویتش است)؛ بقیه اگر روش روشن و حساب به اندازه کافی قدیمی باشد. کیف پول و ردیف خارج از فروشگاه
<code dir="ltr">builtin()</code> هستند و فقط کلیدشان مهم است.

متدهای <code dir="ltr">PaymentMethods::forOrder()</code> و <code dir="ltr">payable()</code> فقط روشی را نگه می‌دارند که
<code dir="ltr">state()</code> پیشنهاد کند، <code dir="ltr">allow()</code> بقیه را پیش از حد مبلغ با متن کاربر رد می‌کند
(<code dir="ltr">MethodAccess::refusal()</code>) و <code dir="ltr">PaymentService::createForOrder()</code> دوباره می‌پرسد (جز سفارش رایگانی
که کیف پول تسویه می‌کند). پس همه ورودی‌ها این قاعده را دارند: پیش‌فاکتور ربات و سایت، شارژ، و حجم نمایندگی، همه از راه
<code dir="ltr">Checkout::pay()</code>. <code dir="ltr">CheckoutScreen::method()</code> در ربات مسدود بودن را جدا و در popup می‌گوید
(<code dir="ltr">blocks()</code>). سفارش رایگان در فهرست و پیدا کردن روش هم از این قاعده‌ها معاف است (<code dir="ltr">forOrder()</code> و
<code dir="ltr">payable()</code> با مبلغ ۰، <code dir="ltr">CheckoutScreen::method(free:)</code>)، مثل خود
<code dir="ltr">refusal()</code>، چون کیف پول تسویه‌اش می‌کند.

مسدود کردن جلوی هر تایید خودکاری را هم می‌گیرد:

- متدهای <code dir="ltr">allowReceipt()</code> و <code dir="ltr">submit()</code> خطای `ReceiptBlockedException` می‌دهند (422 روی
  `status`)؛
- رسیدهای در حال بررسی کاربر در آن روش، برای همیشه «فقط دستی» می‌شوند (<code dir="ltr">ReceiptsInReview::byHandFor()</code>،
  `Payment::BY_HAND`، که <code dir="ltr">Payment::whereSelfApproving()</code> کنارشان می‌گذارد)؛
- کار `AutoApproveReceiptsTask` مسدودها را کنار می‌گذارد (<code dir="ltr">whereBlocked(not: true)</code>) و تسویه هم زیر قفل رسید دوباره
  می‌پرسد (<code dir="ltr">PaymentService::approve()</code>، <code dir="ltr">ReceiptsInReview::stillSelfApproving()</code>) و کسی را که
  در این فاصله مسدود شده علامت می‌زند؛
- متد <code dir="ltr">Deposits::held()</code> واریز را بی‌پرداخت نگه می‌دارد و پرداخت را `DEPOSIT_HELD` علامت می‌زند تا سفارشش منتظر
  پشتیبانی بماند. واریزی که دستی وصل شود باز هم تایید می‌کند.

متد <code dir="ltr">Deposits::sharing()</code> هر پرداخت کارتی دیگری با همان مبلغ را که باز است، یا در `LISTENS_BACK_HOURS` گذشته تصمیمش
گرفته شده و واریزی نامش را نبرده، شریک آن مبلغ حساب می‌کند، چه `shared_sum` خورده باشد چه نه.

اینکه هر کس برای چه کسی قانون بگذارد <code dir="ltr">PaymentMethodRules::mayRule()</code> است، همان قاعده UserActions برای تغییر حساب:
هیچ‌وقت حساب خودش؛ از سایت نه مدیر و نه نماینده؛ از گروه گزارش‌ها نه نماینده؛ و حسابی که مالک به آن وصل است فقط با خود مالک. تغییری که
همراه چیزی است که صفحه نشان داده (`rule` برای برداشتن، `expected_rule` برای بقیه)، اگر دیگر درست نباشد چیزی را عوض نمی‌کند؛ مقایسه
موقع نوشتن انجام می‌شود (`RuleChangedException`، 422 روی همان فیلد). <code dir="ltr">set()</code> یادداشت و `created_by` قانونی را که عوض
نشده و بدون `note` آمده نگه می‌دارد. کاربر منتقل‌شده روز عضویتش همان روز ربات قبلی است و `created_at` کاربر شناخته‌شده اگر آن روز زودتر
باشد به آن برمی‌گردد (<code dir="ltr">CustomerWriter::earlier()</code>)؛ کسی که روزی ندارد امروز می‌پیوندد و گزارش او را می‌شمارد
(`ProblemReason::NoJoinDate`).

### کارت‌ها

کارت‌های هر روش ردیف‌های جدا دارند (`Models\PaymentCard`، جدول `payment_cards`) و فرم روش همه را یک فهرست نگه می‌دارد (`cards`):
<code dir="ltr">PaymentCards::read()</code> کل آن را بررسی و <code dir="ltr">keep()</code> در تراکنش روش ذخیره می‌کند. فرم درایور فقط
یادداشت و مهلت بررسی را دارد.

متد <code dir="ltr">PaymentService::openPayment()</code> پرداخت باز همان روش را، با همان کارت، دوباره به کار می‌برد (`payments.card_id`)،
پس هر پرداخت همیشه یک کارت نشان می‌دهد. اگر نباشد یکی می‌سازد با کارتی که <code dir="ltr">PaymentCards::pick()</code> تصادفی انتخاب
می‌کند، از میان کارت‌های روشنی که `daily_cap` آن‌ها جا دارد (در شارژ، جا برای بیشترین مبلغی که <code dir="ltr">amountFor()</code> شاید
بخواهد). کارت‌های روش قفل می‌شوند و مبلغ دریافتی‌شان با قفل خوانده می‌شود، تا از دو پرداخت هم‌زمان دومی منتظر بماند و اولی را ببیند. اگر
کارتی نباشد <code dir="ltr">MethodUnavailableException::noCard()</code>. مبلغ امروز هر کارت (<code dir="ltr">takenToday()</code>) جمع
پرداخت‌های pending، در حال بررسی، پرداخت‌شده یا بازپرداخت‌شده آن از نیمه‌شب فروشگاه است (<code dir="ltr">LocalTime::midnight()</code>)،
فقط از <code dir="ltr">payments(card_id, created_at, status, amount)</code> و بدون فیلتر `bot_id`، چون پرداخت‌های هر کارت مال فروشگاه خودش
است.

متد <code dir="ltr">PaymentMethods::update()</code> پیش از سنجیدن فرم با <code dir="ltr">read()</code>، کارت‌های روش را قفل می‌کند، تا
کارتی که همان لحظه به پرداختی نشان داده می‌شود شماره‌اش را نگه دارد و حذف نشود. خود درگاه کارت را نشان می‌دهد
(<code dir="ltr">GatewayInterface::initiate(Payment)</code>): `ManualGateway` از <code dir="ltr">$payment->card</code> و یادداشت روش
یک `CardTransfer` می‌سازد و <code dir="ltr">Checkout::awaiting()</code> (درخواست تکراری) هم همین را می‌کند. کارتی که به پرداختی نشان داده
شده شماره‌اش عوض نمی‌شود و حذف هم نمی‌شود (`payments.card_id` جلویش را می‌گیرد). روش بدون کارت به کسی پیشنهاد نمی‌شود.

کارت می‌تواند فقط برای چند گروه از کاربران باشد (<code dir="ltr">PaymentCard::groups()</code>، `payment_card_groups`؛ بدون ردیف یعنی
همه). <code dir="ltr">PaymentCards::visible()</code> کارت‌های روشن را برای هر کاربر دو دسته می‌کند: کارت‌های گروهی که عضوش است، و کارت‌های
بدون گروه؛ کارت گروه‌هایی که عضو هیچ‌کدام نیست به او نشان داده نمی‌شود، و بدون کاربر فقط دسته دوم می‌آید. کارتی که در این جدول گروهی دارد
هیچ‌وقت «برای همه» نیست. <code dir="ltr">pick()</code> اول از دسته اول انتخاب می‌کند و فقط اگر هیچ‌کدام جا نداشت از دسته دوم.
<code dir="ltr">offers()</code> هم همین را می‌پرسد، پس هر دو باید کاربر پرداخت‌کننده را بگیرند (میان‌برهای `holds` و
<code dir="ltr">toSupport()</code> فرقی نمی‌کنند). ردیف‌های `cards` فرم `group_ids` دارند (گروه‌های فروشگاه، هر کدام یک بار؛ اگر نباشد
کارت موجود گروه‌هایش را نگه می‌دارد و کارت تازه برای همه است). <code dir="ltr">keep()</code> گروه‌ها را زیر قفل دوباره می‌خواند و بعد
هماهنگ می‌کند؛ گروهی که در این فاصله حذف شده رد می‌شود، نه اینکه بی‌صدا کنار برود.

**کارت محدود به گروه، از هیچ راه فرعی برای همه باز نمی‌شود** (چون «بدون گروه یعنی همه» کنار `ON DELETE CASCADE` است):

- متد <code dir="ltr">CustomerGroups::delete()</code> گروهی را که کارتی فقط به آن نشان داده می‌شود حذف نمی‌کند (422 روی `cards`، با نام
  کارت‌ها)؛
- بازگردانی پشتیبانی که پیش از 0.11.2 گرفته شده، ردیف‌های فعلی را نگه می‌دارد و کارتی را که هیچ گروهی برایش نمی‌ماند خاموش می‌کند
  (<code dir="ltr">Restorer::keepCardGroups()</code>)؛
- انتقال از ربات دیگر کارت‌هایش را برای همه ولی خاموش اضافه می‌کند و به گروه کارت‌های دیگر دست نمی‌زند؛
- هم‌زمانی هم این را به هم نمی‌زند: <code dir="ltr">delete()</code> کارت‌های همه روش‌هایی را که کارت گروه در آن‌هاست قفل می‌کند (روش به روش،
  و کارت‌های هر روش به ترتیب sort و بعد شناسه، مثل فرم روش و <code dir="ltr">pick()</code>)، بعد خود گروه را، و «فقط به این گروه» را از
  خواندن قفل‌دار می‌فهمد. اگر دو گروه یک کارت هم‌زمان حذف شوند، دومی منتظر می‌ماند و می‌بیند کارت فقط مال خودش است. اگر باز هم deadlock
  شد دوباره امتحان می‌شود (`Ledger::ATTEMPTS`).

متد <code dir="ltr">pick()</code> کارت‌ها و ردیف‌های گروهشان را همان موقع خواندن قفل می‌کند و ممکن است با قفل یک فرم یا حذف برخورد کند؛
<code dir="ltr">PaymentService::openPayment()</code>، که فقط کار دیتابیس است، با deadlock دوباره امتحان می‌شود (`Ledger::ATTEMPTS`).
انتخاب گروه کارت در ربات هم خواندن و ذخیره‌اش را داخل قفل کارت‌ها انجام می‌دهد (<code dir="ltr">Methods::locked()</code>)، تا دو لمس
هم‌زمان گروه‌های هم را پاک نکنند.

شارژ کارت به کارت کمی بیشتر از سفارشش می‌خواهد (<code dir="ltr">PaymentCards::amountFor()</code>): ۱ تا
<code dir="ltr">WalletSettings::uniqueMax()</code> تومان بیشتر، مبلغی که هیچ پرداخت باز دیگری به همان کارت نخواسته. این مبلغ
از `max_amount` روش بیشتر نمی‌شود (<code dir="ltr">extra()</code>: اگر مبلغ خودش در بیشترین حد باشد چیزی اضافه نمی‌شود) و جای کارت هم با همین
مبلغ سنجیده می‌شود. سفارش مبلغ درخواستی را نگه می‌دارد، چون <code dir="ltr">OrderService::open()</code> با مبلغ پیدایش می‌کند. آنچه پرداخت،
واریز (<code dir="ltr">OrderService::carryOut()</code> مبلغ پرداخت را به کیف پول می‌دهد)، شمرده (<code dir="ltr">Payment::moneyIn()</code>،
پورسانت) و بازپرداخت می‌شود `amount` پرداخت است.

### تسویه، فقط یک بار

کلاس `PaymentService` پرداخت‌ها را با compare-and-swap جابه‌جا می‌کند و گزارش هر جابه‌جایی را در همان تراکنش می‌نویسد. تسویه
(<code dir="ltr">settle()</code>) سه کار در یک تراکنش است: سهم درگاه (کم کردن از کیف پول)، جابه‌جایی پرداخت و گرفتن سفارش. اگر هر کدام از
دو compare-and-swap ببازد، exception تراکنش را برمی‌گرداند و پول کم‌شده هم سر جایش می‌آید. تحویل بعد از commit است، چون با پنل حرف می‌زند.

رسیدی که در ربات فرستاده شده ممکن است با تمام شدن مهلت بررسی روشش تایید شود (`AutoApproveReceiptsTask`). رسیدی که از سایت آپلود شده همیشه
منتظر پشتیبانی می‌ماند، چون حسابش ممکن است با ایمیل موقت ساخته شده باشد. اثر تصویر (`payments.receipt_digest`:
<code dir="ltr">Receipts::ofTelegram()</code> از `file_unique_id` فایل، یا <code dir="ltr">Receipts::fingerprint()</code> از بایت‌های
آپلود) پرداخت دیگری را که همین تصویر برایش آمده پیدا می‌کند (<code dir="ltr">Payment::samePictures()</code>،
<code dir="ltr">samePicture()</code>): هیچ‌کدام خودکار تایید نمی‌شوند و `same_receipt` در ردیف، دیگری را به بررسی‌کننده نشان می‌دهد.

### بازپرداخت

مبلغی که بازپرداخت به کیف پول می‌دهد یک عدد است، <code dir="ltr">PaymentService::givesBack()</code>: ارزش پرداخت، منهای کش‌بکی که سفارش
آورده و شارژ کیف پولی که هدیه‌هایش داده‌اند، و هیچ‌وقت زیر صفر نه؛ برای شارژ هیچ. هم بازپرداخت همین را می‌دهد و هم پرسش پیش از آن همین را
نشان می‌دهد. بازپرداخت به چیزی که سفارش خریده بستگی دارد:

- **سرویس، تمدید، خرید اضافه**: اول آنچه به سرویس داده پس گرفته می‌شود و بعد مبلغ به کیف پول می‌رود. هدیه‌های دیگرش هم پس گرفته می‌شوند
  ([پایین‌تر](#بازپرداخت-چه-چیزی-را-پس-می‌گیرد)) و در فروشگاه نماینده حجمی که برداشته برمی‌گردد
  (<code dir="ltr">TrafficPool::giveBack(refunded: true)</code>)؛
- **حجم نماینده**: از حجمش کم می‌شود، و اگر فروخته شده باشد رد می‌شود؛
- **شارژ کیف پول**: از کیف پول کم می‌شود، و اگر خرج شده باشد رد می‌شود.

پول شارژ از فروشگاه بیرون می‌رود، چون پشتیبانی آن را بیرون از فروشگاه پس می‌دهد. پس بازپرداختش پورسانتی را هم که آورده پس می‌گیرد
(<code dir="ltr">ReferralService::refundTakesBack()</code>، <code dir="ltr">takeBack()</code>: یک خط جدا در کیف پول معرف، در همان
تراکنش). اگر معرف خرجش کرده باشد رد می‌شود (<code dir="ltr">RefundRefusedException::commissionSpent()</code>)، و بعد به او خبر می‌دهیم
(<code dir="ltr">CustomerNotifier::commissionTakenBack()</code>). پول بقیه بازپرداخت‌ها به شکل موجودی کیف پول در فروشگاه می‌ماند و
پورسانتشان هم سر جایش است.

پس گرفتن آنچه سفارش به سرویس داده کار سمت سرویس‌هاست: قرارداد `Contracts\RefundedOrders` مال Payments است و `RefundedDeliveries` در
Subscriptions آن را پیاده می‌کند. `takeBack` پس می‌گیرد و <code dir="ltr">refusal()</code> چیزهایی را می‌گوید که در هر حال نمی‌شود پس
گرفت؛ <code dir="ltr">PaymentActions::allowed()</code> برای نشان دادن دکمه بازپرداخت همین را می‌پرسد و
<code dir="ltr">PaymentActions::refusal()</code> اگر با این حال درخواست بیاید همان را می‌گوید: تمدید یا خرید اضافه روی سروری که پکیج ثابت
می‌فروشد (`RefundedDeliveries::PACKAGE`) و پنلش چیزی پس نمی‌گیرد. پشتیبانی باید سرویس را حذف و بعد بازپرداخت کند، یا دستی به کیف پول بدهد
([سفارش‌ها و پرداخت‌ها](Orders-And-Payments.md#بازپرداخت‌ها)).

سرویس یک خرید با همان حذف صفحه سرویس‌ها پاک می‌شود (<code dir="ltr">SubscriptionActions::delete()</code>، بدون پیام جدا). تا وقتی سفارش
دیگری از سرویس پرداخت‌نشده یا باقی مانده باشد (`Order::KEPT`: پرداخت‌شده، در حال تحویل، تحویل‌شده یا ناموفق؛
<code dir="ltr">SubscriptionActions::orderHolding()</code>) رد می‌شود، و <code dir="ltr">RefundRefusedException::serviceInUse()</code> با
توجه به وضعیت آن سفارش می‌گوید اول چه کنید: لغوش کنید، صبر کنید تحویل شود، یا بازپرداختش کنید.

آنچه تمدید یا خرید اضافه داده را <code dir="ltr">ProvisioningService::undo()</code> (<code dir="ltr">ServiceTerms::takeBack()</code>)
برمی‌گرداند: مدت و حجم تمدید همان‌طور که در تحویل ثبت شده (`given_hours` و `given_bytes`) و محدودیت دستگاهش به حالت قبل
(`given_ip_limit`، `ip_limit_was`، `ip_limit_queued`، `ip_limit_reset_was`: <code dir="ltr">ServiceTerms::limitPutBack()</code>)؛ و
`days`، `traffic_bytes` یا `devices` خرید اضافه.

- فقط تا جایی که سرویس هنوز دارد: چیزی که تمدید بعدی از نو شروع کرده، و چیزی که فقط آخرین تمدید باقی‌مانده برمی‌گرداند، به همان تمدید
  سپرده می‌شود ([پس گرفتن](Internals-Services.md#پس-گرفتن-در-بازپرداخت))؛
- یک بار: `taken_back_at` همراه ردیف نوشته و زیر قفل سرویس بررسی می‌شود؛
- کلاینت همان‌طور که روی پنل بود روشن یا خاموش می‌ماند، جز کلاینتی که پنل با تمام شدن سرویس خاموشش کرده و با آنچه برمی‌گردد دوباره روشن
  می‌شود (<code dir="ltr">ProvisioningService::onAfter()</code>)؛
- فقط از سفارش تحویل‌شده، و هیچ‌وقت از سرویسی که حالا مال کاربر دیگری است
  (<code dir="ltr">RefundRefusedException::serviceChangedHands()</code>، اول و یک بار دیگر زیر قفل). ادغام حساب سفارش‌ها را همراه سرویس‌ها
  می‌برد، پس این شامل آن نمی‌شود.

اگر رد شود یا پنل شکست بخورد، پرداخت بازپرداخت نمی‌شود. <code dir="ltr">PaymentActions::refund()</code> این را پیش از
<code dir="ltr">PaymentService::refund()</code> می‌پرسد و وضعیت سفارشی را که با آن سنجیده (<code dir="ltr">$seen</code>) به آن می‌دهد؛
سفارشی که در این فاصله تحویل شده زیر قفل سفارش رد می‌شود تا دوباره بازپرداخت شود و پس گرفته شود.

### بازگشت وجه به نسبت باقی‌مانده

همان حذف صفحه سرویس‌هاست که بخشی از پول را برمی‌گرداند (<code dir="ltr">SubscriptionActions::delete()</code>،
<code dir="ltr">$giveBack</code> همراه <code dir="ltr">$fingerprint</code> استعلام). مبلغ را `Subscriptions\Services\RefundQuotes` حساب
می‌کند:

- **کدام سفارش‌ها حساب‌اند؟** سفارش‌های برقرار سرویس در دوره فعلی: مدت از آخرین `reset_term`، حجم از آخرین `reset_traffic`؛ فقط مال صاحب
  فعلی، از آخرین باری که سرویس دست‌به‌دست شده (`subscriptions.owner_since`) و از آخرین باری که سفارشی آن را بعد از تمام شدن برگردانده
  (`counted_from`، `counted_used_bytes`)؛ نه سفارش هدیه. پرداختی هر کدام منهای کش‌بکی است که نگه داشته و شارژ کیف پولی که هدیه‌هایش
  داده‌اند یا هنوز باید بدهند (<code dir="ltr">net()</code>).
- **از هر کدام چقدر مانده؟** زمانی که گذشته و حجمی که مصرف شده روی همه سفارش‌های پرداخت‌شده دوره پخش می‌شود
  (<code dir="ltr">walk()</code>)، چه حساب باشند چه نه (<code dir="ltr">known()</code>: مال صاحب قبلی هم)، به ترتیبی که سرویس مصرفشان
  می‌کند (<code dir="ltr">running()</code>: به ترتیب تحویل، ولی تمدیدی که پشت دوره فعلی در صف است بعد از خریدهای اضافه‌ای می‌آید که در
  این مدت تحویل شده‌اند). چیزی که رایگان آمده (روزهایی که دستی اضافه شده، سفارش هدیه، روز و حجم هدیه‌های یک سفارش) آخر از همه است. حجم
  همان است که تحویل شده (`orders.delivered_bytes`)، کل شمارش سقف سرویس است به‌علاوه آنچه پیش از صفر شدن شمارنده پنل مصرف شده
  (`prior_used_bytes`)، و دستگاه اضافه با باقی‌مانده دوره خودش حساب می‌شود.
- **مبلغ**: سهم هر سفارش با <code dir="ltr">RefundSettings::basis()</code>، جمع‌شده، منهای <code dir="ltr">feePercent()</code>، و یک بار
  رو به پایین گردشده. اگر هیچ باشد `RefundReason` دلیلش را می‌گوید: سرویس تمام‌شده (<code dir="ltr">Subscription::hasEnded()</code>) چیزی
  برنمی‌گرداند؛ و شمارشی که کمتر از تحویل سفارش‌هایش دارد، یا بیشتر، وقتی حجم یکی از آن‌ها از روی پلن فعلی خوانده شده
  (<code dir="ltr">offPlan()</code>)، هیچ حجمی از آن‌ها را باقی‌مانده حساب نمی‌کند (`UnknownUsage`).
- **سفارش‌های قدیمی‌تر از این ستون‌ها** را ارتقای 0.11.1 پر کرده، که بازگردانی پشتیبان قدیمی هم اجرایش می‌کند. آنچه نمی‌تواند بداند در
  [سرویس‌ها](Services.md#بازگشت-وجه-هنگام-حذف) آمده است.

**همان که نشان داده شده داده می‌شود.** حذف `refund_fingerprint` را می‌گیرد: سفارش‌های حساب‌شده، سهم هر کدام، پرداختی، قاعده و کارمزد؛ نه
مصرف. نبودنش رد می‌شود (`QUOTE_UNSEEN`) و اگر فرق داشته باشد، پیش از پرسیدن از پنل رد می‌شود (`QUOTE_STALE`) و یک بار دیگر هم زیر قفل ردیف
با سفارش‌های قفل‌شده (`QUOTE_CHANGED`، و سرویس می‌ماند).

**پول همراه ردیف جابه‌جا می‌شود.** <code dir="ltr">RefundQuotes::give()</code> در همان تراکنشی اجرا می‌شود که سرویس را حذف می‌کند: خط کیف
پول با reviewer انجام‌دهنده؛ سهم هر سفارش (`orders.refunded_amount`، <code dir="ltr">RefundQuote::shares()</code>، تقسیم‌شده به نسبت ارزش
فعلی و دقیقا برابر کل مبلغ)؛ بستن سفارش‌های برقرار دیگر سرویس با `0.00`؛ و در فروشگاه نماینده، برگرداندن حجم باقی‌مانده هر سفارش
(<code dir="ltr">TrafficPool::giveBackLeft()</code>)، مگر کلاینت روی پنل بماند. سفارشی که `refunded_amount` دارد دیگر هیچ‌وقت حساب نمی‌شود
و <code dir="ltr">PaymentActions::refund()</code> ردش می‌کند (`PRORATED`، یا `CLOSED_WITH_SERVICE` برای ۰).

**پول به کسی می‌رسد که سرویس همان لحظه مال اوست.** مشتری سرویس زیر قفل ردیف دوباره خوانده می‌شود، هم پیش از پرسیدن از پنل و هم وقتی
ردیف حذف می‌شود (<code dir="ltr">Subscription::belongsNow()</code>)، چون شاید در این فاصله حسابش در حساب دیگری ادغام شده باشد. سفارش‌ها،
کیف پول و پیام‌ها در این صورت مال حسابی است که باقی مانده.

### تصمیم‌های پشتیبانی

تصمیم‌های پشتیبانی، هر جا گرفته شوند (هر دو پنل، API مدیران سایت، دکمه‌های گروه گزارش، تایمر)، در `PaymentActions` و `OrderActions`
هستند. هر کدام قاعده‌اش را بررسی می‌کند (<code dir="ltr">allowed()</code>) و اینکه چه کسی تصمیم می‌گیرد (یک `Auth\Actor`: هیچ‌کس پرداخت
خودش را تایید یا بازپرداخت نمی‌کند؛ مدیران سایت فقط رسید در حال بررسی را تایید می‌کنند). فقط وقتی به کاربر خبر می‌دهد که خود همین فراخوانی
تصمیم گرفته باشد؛ بازنده دو تصمیم هم‌زمان `DECIDED_MEANWHILE` می‌گیرد. تایید پرداختی که به‌عنوان رسید در حال بررسی سنجیده شده (در سایت و
با تایمر مهلت همیشه همین است) فقط تا وقتی که هنوز در حال بررسی است جابه‌جایش می‌کند
(<code dir="ltr">PaymentService::approve(receiptOnly: true)</code>)، پس رد یا لغو همان لحظه می‌ماند و تاییدی رویش نمی‌نشیند.

کلاس `ReceiptDismissals` رسیدها را گروهی رد می‌کند، با حلقه‌ای روی <code dir="ltr">PaymentActions::reject()</code>، بعد هر آپلود را پاک می‌کند
(<code dir="ltr">Receipts::discard()</code>) و برای هر درخواست یک خط گزارش می‌دهد (<code dir="ltr">ShopReports::receiptsDismissed()</code>).
با `all` (همان «رد همه رسیدهای در انتظار» پنل) هر بار ۱۰۰ رسید قدیمی‌تر فروشگاه را برمی‌دارد، آن هم فقط رسیدهایی که `receipt_at` آن‌ها تا
لحظه خواندن فهرست جلوی ادمین است (`meta.as_of` با ساعت سرور، که به شکل `until` فرستاده می‌شود، و بعد `until` هر جواب). پس رسیدی که بعد
از آن رسیده هیچ‌وقت ندیده رد نمی‌شود.

### پرداخت آنلاین

پرداخت آنلاین نه تایید می‌شود و نه رد: <code dir="ltr">check()</code> از درگاهش می‌پرسد (<code dir="ltr">OnlinePayments::check()</code>) و
فقط حرف درگاه آن را جابه‌جا می‌کند. پرداختی که بعد از بسته شدن سفارشش رسیده (<code dir="ltr">Payment::wentToWallet()</code>، پولش در کیف
پول است) نه دوباره امتحان می‌شود و نه بازپرداخت، چون پولی بابت آن سفارش نداده؛ پرداخت تمدید تحویل‌نشده‌ای که به کیف پول رفته هم
همین‌طور، با متن خودش (<code dir="ltr">Payment::notRenewed()</code>). بازپرداخت تمدیدی که تمدید تازه‌تری جایش را گرفته فقط پول را
برمی‌گرداند و به سرویس دست نمی‌زند (`RefundedDeliveries`).

متد <code dir="ltr">transaction()</code> از درگاهی که `Contracts\NamingByHand` است با شماره‌ای می‌پرسد که پشتیبانی در پنلش دیده، و آن را مثل حرف بازگشت کاربر روی
پرداخت نگه می‌دارد (<code dir="ltr">OnlinePayments::heardReturn()</code>)؛ برای پرداخت مستقیم روی بلاکچین این هش واریز است که خود کاربر هم می‌تواند بدهد
(<code dir="ltr">CoinTransfers::name()</code>)؛ هر جا <code dir="ltr">check()</code> مجاز باشد این هم هست. هر دو می‌گویند اصلا از درگاه پرسیده شد یا نه (<code dir="ltr">OnlinePayments::checkAsked()</code>: اگر
چیزی برای پرسیدن نباشد false).

متدهای <code dir="ltr">check()</code> و <code dir="ltr">checkAsked()</code> یک جور می‌پرسند و دو جور خبر می‌دهند: <code dir="ltr">checkAsked()</code> پرسش خود کسی است، کاربر یا پشتیبانی با نامش؛ و <code dir="ltr">check()</code> پرسش
فروشگاه، یا وقتی درگاه صدا زده ([چه کسی از نگه داشتن خبردار می‌شود](#پرداخت-آنلاین)، پایین‌تر).

**پولی که رسیده و هنوز تسویه نشده** (<code dir="ltr">OnlinePayments::hasMoneyIn()</code>، `money_in` در فاکتور) بخشی از مبلغ است، یا رسیدی که خود درگاه بررسی
می‌کند، تاییدی که درگاه همان لحظه جوابش را نداده، یا واریزی که شبکه‌اش هنوز نهایی‌اش نکرده. سفارش منتظرش می‌ماند و **کنار آن هیچ‌وقت صفحه
دومی از همان روش به کاربر داده نمی‌شود** (<code dir="ltr">PaymentService::withMoneyIn()</code>، زیر قفل سفارش و پیش از باز شدن هر چیزی):

- همان صفحه دوباره نشان داده می‌شود، هر چقدر از وقتش مانده باشد یا نمانده باشد، و در درگاهی که مبلغ را تکه‌تکه می‌گیرد، بقیه‌اش هم همان‌جا
  پرداخت می‌شود (<code dir="ltr">OnlinePayments::takesRest()</code>: تا وقتی باز است)؛
- پرداخت روی بلاکچین که واریزش نهایی و کمتر از مبلغ است (<code dir="ltr">OnlinePayments::cameShort()</code>، `money_short` در فاکتور)، تا صفحه‌اش باز است آدرس،
  مقدار و کامنتش را دوباره نشان می‌دهد تا کل مبلغ از نو فرستاده شود، چون هیچ صبر کردنی کاملش نمی‌کند. تنها قاعده‌اش
  <code dir="ltr">OnlinePayments::sendsWhole()</code> است، که پیش‌فاکتور ربات، سفارش وب‌سایت، صفحه خود فروشگاه و checkout تکراری از آن می‌پرسند. پرسیدنی که
  ناموفق بوده خبری از آن نیست: <code dir="ltr">markMoneyIn()</code> در آن حالت `short` را null می‌گیرد و علامت همان می‌ماند که جواب قبلی گذاشته؛
- جایی که نمی‌شود نشانش داد، `PaymentConfirmingException` است، یک 422 روی `status`، و چیزی نوشته نمی‌شود: <code dir="ltr">atGateway()</code> برای صفحه‌ای که یک بار
  باز می‌شود و کاربر به آن رفته، چه بعد از آن کنار رفته باشد چه نه؛ <code dir="ltr">onNetwork()</code> برای واریزی که روی بلاکچین پیدا شده، که آدرسش دوباره نشان
  داده نمی‌شود تا دو بار فرستاده نشود، با متن دیگری که به پشتیبانی می‌فرستد، وقتی آنچه رسیده کمتر از مبلغ است و مهلت
  صفحه هم تمام شده؛ و <code dir="ltr">moved()</code> برای پرداختی که با کلیدی باز شده که روش دیگر ندارد و هیچ صبر کردنی نتیجه‌اش را
  نمی‌آورد.

دو پرسش دیگر هم نمی‌گذارند سفارشی دو بار پرداخت شود. پیش از باز شدن صفحه تازه، درباره صفحه‌هایی از همان روش که checkout دیگر نشانشان نمی‌دهد پرسیده
می‌شود (<code dir="ltr">OnlinePayments::paidBefore()</code>)، چون شاید یکی همان لحظه پرداخت شده باشد؛ وقتی درگاهشان در دسترس نباشد از بقیه پرسیده نمی‌شود، چون
کاربر منتظر است. و صفحه‌ای که یک بار باز می‌شود، یا آدرس پرداخت روی بلاکچین، تا وقتی سفارش منتظر پرداخت دیگری از خودش است به کسی نشان داده نمی‌شود
(<code dir="ltr">OnlinePayments::awaitedBeside()</code>): پرداختی که برای پشتیبانی نگه داشته شده، یا پرداختی با همان روش که پولش رسیده و کمتر از مبلغ نیست.

پرداختی که پشتیبانی لغو کرده، یا در حالت آزمایشی باز شده و روشش حالا واقعی است، این‌طور حساب نمی‌شود. <code dir="ltr">OnlinePayments::awaitsMoney()</code>
(پرداخت‌نشده، با پول رسیده، نگه‌نداشته) تنها قاعده `money_in` در ردیف پنل‌ها و سفارش وب‌سایت است؛ در سفارش وب‌سایت، `money_short` هم کنارش
<code dir="ltr">cameShort()</code> را می‌گوید. علامت روی فاکتور پرداختی که نگه داشته شود
می‌ماند.

**سراغ پرداختی که رهایش کرده‌ایم** با دو چیز برمی‌گردیم، هر دو در [درایورها](Drivers.md#آنچه-بازگشت-مشتری-نام-می‌برد): حرفی که رویش نام برده
شود و تا وقتی درگاهش جواب بدهد دنبال می‌شود، حداکثر ۲۴ ساعت و هش خود کاربر در همه این ۲۴ ساعت (`named_until`، `named_answered`)، و پولی که شبکه‌اش دیر پیدا
کند (<code dir="ltr">OnlinePayments::moneyCame()</code>)، که پرداخت‌نشده را تسویه می‌کند و درباره تسویه‌شده و نگه‌داشته فقط به گروه گزارش‌ها گفته می‌شود.

درباره Webhook امضاشده پرداختی که از قبل تسویه شده، یا نگه داشته شده و پشتیبانی تصمیمش را گرفته، جداگانه پرسیده می‌شود (<code dir="ltr">OnlinePayments::hear()</code>،
<code dir="ltr">heardAfter()</code>): خبر تازه پولش یک بار به گروه گزارش‌ها گفته می‌شود و خود پرداخت همان می‌ماند که بود. تا وقتی نشود از درگاهش پرسید، Webhook
جواب 503 می‌گیرد تا دوباره فرستاده شود.

**پرداخت برای پشتیبانی نگه داشته می‌شود** (<code dir="ltr">OnlinePayments::isHeld()</code>) وقتی جواب درگاه با آن نخواند، پولش را تا
<code dir="ltr">ScheduleSettings::reviewHours()</code> (پیش‌فرض `ScheduleSettings::REVIEW_HOURS`، ۴۸ ساعت) بعد از بسته شدن صفحه تسویه نکند، یا بعد از گفتن اینکه
پولی رسیده آن را ببندد (این آخری همان لحظه). هر کدام یادداشت خودش را دارد (`PaymentService::HELD_NOTES`): `NOTE_HELD` برای جوابی که درگاه
تایید کرده؛ `NOTE_HELD_MONEY_BACK`، `NOTE_HELD_UNCONFIRMED`، `NOTE_HELD_UNCLAIMED` و `NOTE_HELD_CAME_LATE` برای جوابی که ما هیچ‌وقت تاییدش
نکرده‌ایم یا خودمان نمی‌توانیم تسویه‌اش کنیم (`Enums\UnverifiedHold`، همان `unverified` در exception): پول به پرداخت‌کننده برگشته، سرنوشتش را پنل درگاه نشان
می‌دهد، واریزی در کیف پول فروشگاه است که هیچ چیز نمی‌گوید مال این کاربر است، یا واریز خود اوست که [دیر](Payment-Methods.md#رمزارزی-که-دیر-برسد) فرستاده شده و
حالا کمتر می‌ارزد. یادداشتی که نگه داشته می‌شود برای همه درگاه‌ها یکی است؛ <code dir="ltr">PaymentService::noteWords()</code> آن را در پنل‌ها، ربات، گزارش‌ها و
سفارش وب‌سایت با زبان جایی می‌گوید که پول دیده می‌شود (`Enums\MoneyPlace`). درباره صفحه‌ای هم که باز نشده همین‌طور است: روش رمزارزی یا ستاره می‌گوید «این روش
پرداخت الان در دسترس نیست؛ …» و روش درگاهی «درگاه پرداخت الان در دسترس نیست؛ …». از پرداخت نگه‌داشته دیگر نمی‌پرسیم و
فقط <code dir="ltr">cancel()</code> روی آن مجاز است. تا وقتی منتظر است (pending، یا failed با صفحه‌اش) سفارشش نه منقضی می‌شود (<code dir="ltr">PaymentService::expire()</code>) و نه از
راه دیگری پرداخت (<code dir="ltr">PaymentService::refuseHeld()</code> `PaymentHeldException` می‌دهد؛ checkout آن را صدا می‌زند، و یک بار دیگر زیر قفل سفارش). بعد
از لغو جلوی چیزی را نمی‌گیرد.

این جواب ممکن است روی پرداختی برسد که از قبل لغو شده: یا همراه سفارشش، یعنی پرداخت نشده کنار رفته یا از راه دیگری پرداخت شده؛ یا با «لغو
پرداخت» پشتیبانی، که پیش از پول یا هشی زده شده که حالا به خاطرش نگه داشته شده، یا پیش از رسیدن پول خودش (`held_anew` در فاکتور، که وقتی
reviewer روی پرداخت باشد نوشته می‌شود؛ کارتش هم می‌گوید بعد از لغو پولی رسیده، `PaymentDirectory::HELD_AGAIN`). هر دو مثل پرداختی که هنوز منتظر است حرف پشتیبانی را می‌خواهند (<code dir="ltr">OnlinePayments::awaitsDecision()</code>)، و
<code dir="ltr">cancel()</code> روی چنین پرداختی همان حرف است: یعنی آن را تسویه کرده‌اند (<code dir="ltr">PaymentService::cancel()</code>: نام و یادداشتشان نوشته و `held_anew` برداشته
می‌شود و هیچ چیز دیگری جابه‌جا نمی‌شود). صفحه پرداخت‌ها نگه‌داشته‌های بلاتکلیف را، بسته‌شده‌ها را هم، در تب جدا نشان می‌دهد
(`PaymentDirectory::HELD`، <code dir="ltr">Payment::whereHeld()</code>) و داشبورد آن‌ها را جزو صف‌های ادمین می‌شمارد.

**چه کسی از نگه داشتن خبردار می‌شود.** گروه گزارش‌ها همیشه، در همان تراکنش نگه داشتن (<code dir="ltr">ShopReports::heldPayment()</code>). کاربر یک بار
(<code dir="ltr">OnlinePayments::tellHeld()</code>، <code dir="ltr">CustomerNotifier::paymentHeld()</code>، `NoticeType::PaymentHeld`):

- نه وقتی پرداخت در پرسش خودش نگه داشته شده («بررسی پرداخت»، بازگشت، هشی که داده، checkout)، چون جوابی که منتظرش است همین را می‌گوید
  (<code dir="ltr">answering()</code>). پرسش پشتیبانی، پرسش زمان‌بند و صدا زدن درگاه پرسش او نیستند؛
- تا وقتی سفارش منتظر پشتیبانی است: همیشه؛
- بعد از بسته شدن سفارش: فقط اگر پولی رسیده که شاید مال فروشگاه باشد، یا روی پرداخت چیزی نام برده شده که به کاربرش گفته‌ایم دنبالش می‌گردیم؛
- هیچ‌وقت برای پرداخت ناموفق یا لغوشده‌ای که فقط به خاطر کلید قدیمی نگه داشته شده (<code dir="ltr">holdMoved()</code>): بیشترشان هیچ‌وقت آن صفحه را پرداخت
  نکرده‌اند و گزارش از پشتیبانی می‌خواهد در پنل همان کلید قدیمی نگاه کند.

متنش همان را می‌گوید که معلوم است (<code dir="ltr">$money</code> در <code dir="ltr">hold()</code>): `BotText::PaymentHeld` وقتی پولی رسیده؛
برای پولی که درگاه پس می‌دهد (`NOTE_HELD_MONEY_BACK`) از روی `Enums\HeldMoney`، یا `PaymentMoneyBack` (به تومان خواسته شده: به حسابش برمی‌گردد) یا
`PaymentMoneyBackEmail` (به ارز دیگری خواسته شده: ایمیلی را که در صفحه درگاه داده ببیند)؛ وگرنه `PaymentUnconfirmed`، یا
`PaymentUnconfirmedCoin` برای پرداخت روی بلاکچین؛ یعنی برای واریزی که مال کسی نیست، چیزی که نام برده شده و هیچ‌وقت
جوابی نگرفته، چیزهای زیادی که نام برده شده، درایوری که دیگر نصب نیست، و کلید قدیمی.

### پرداخت با ستاره تلگرام

این هم پرداخت آنلاینی مثل بقیه است که همان کد بازش می‌کند، درباره‌اش می‌پرسد، تسویه‌اش می‌کند و نگهش می‌دارد؛ فقط درگاهش ربات خود فروشگاه
است (`Payments\Drivers\Stars`، [درایورها](Drivers.md#ستاره-تلگرام)). هر چه مخصوص خودش دارد از یک چیز می‌آید: تلگرام لینک پرداخت را هیچ‌وقت
نمی‌بندد و هر کسی هر چند بار می‌تواند آن را بپردازد. پس تنها چیزی که نمی‌گذارد یک سفارش دو بار پرداخت شود، جواب ربات به پرسش تلگرام پیش از
جابه‌جا شدن ستاره‌هاست ([چطور جواب می‌گیرد](Internals-Telegram-Bot.md#پرداختی-که-در-تلگرام-انجام-می‌شود)).

**چه کسی می‌تواند بپردازد.** متد <code dir="ltr">StarsPayments::refusal()</code> برای بله null می‌دهد، وگرنه جمله‌ای که پرداخت‌کننده می‌خواند، به این ترتیب:

| رد با | وقتی که |
| --- | --- |
| `UNKNOWN` | آن payload مال هیچ پرداخت ستاره‌ای این فروشگاه نیست، یا ارز یا مبلغش همانی نیست که خواسته شده |
| `PAID` | پرداخت تسویه شده، یا سفارشش پرداخت شده، در حال تحویل است یا تحویل شده |
| `HELD` | شاید یکی از پرداخت‌های سفارش از قبل انجام شده باشد: رسیدی در بررسی، پرداختی که برای پشتیبانی نگه داشته شده، یا پرداختی با ستاره که پولش رسیده یا تلگرام خبر فروشش را داده؛ مگر آنکه با دانستن اینکه پولی پرداخت نشده بسته شده و پولی هم رویش نیامده باشد |
| `CLOSED` | مهلت صفحه تمام شده، پرداخت با رباتی جز ربات فعلی فروشگاه باز شده، یا سفارش دیگر قابل پرداخت نیست |
| `BUSY` | در `StarsGateway::APPROVAL_SECONDS` (۶۰) ثانیه گذشته به پرداخت‌کننده دیگری اجازه داده شده |

هر کسی می‌تواند بپردازد: لینک مال سفارش است، نه مال مشتری آن. **نوبت** یک پنجره `RateLimiter` با یک بار اجازه است
(<code dir="ltr">stars-approve|&lt;payment&gt;</code>)، پس از دو پرداخت‌کننده هم‌زمان یکی می‌گذرد؛ و از خود پرداخت جداست، چون فراخوانی‌های دیگر فاکتور آن را یک‌جا
می‌نویسند. `approved_at` در فاکتور، که بعد از آن نوشته می‌شود، فقط نمی‌گذارد <code dir="ltr">check()</code> صفحه را وقتی ستاره‌ها در راه‌اند
ببندد. نوبت وقتی پس داده می‌شود که این نوشتن به خطا بخورد یا تلگرام حتما بله را نگرفته باشد؛ اگر جایی برای شمردن نباشد به کسی اجازه داده
نمی‌شود.

**خبر تلگرام از پرداخت.** متد <code dir="ltr">StarsPayments::paid()</code> آن را مثل یک حرف شنیده‌شده نگه می‌دارد
(<code dir="ltr">OnlinePayments::hear(…, each: true)</code>، با `charge_id` فروش به عنوان فیلد اول) و باعث می‌شود فروشگاه همان لحظه بپرسد، حداکثر
شش بار در دقیقه برای هر پرداخت. این خبر هیچ‌وقت باور نمی‌شود: <code dir="ltr">StarsGateway::check()</code> فقط از روی فهرست تراکنش‌های ربات تحویل
می‌دهد، و خبری که هنوز در فهرست نیست، یا وقتی می‌رسد که فهرست خوانده نمی‌شود، پول رسیده است. پرداختی را که خبرش هیچ‌وقت نیامده زمان‌بند پیدا
می‌کند. فروش دوم پرداختی که از قبل تسویه شده به گروه گزارش‌ها گفته می‌شود (<code dir="ltr">paidBesides()</code>) و هیچ‌وقت تسویه نمی‌شود؛ خبری هم
که درباره آن بیاید و نشود دنبالش کرد همین‌طور. **یک محدودیت شناخته‌شده**: درباره پرداخت تسویه‌شده دیگر نمی‌پرسیم؛ پس فروش دومی که بعد از تسویه
اولی در فهرست بیاید و خبرش هیچ‌وقت به فروشگاه نرسیده باشد به کسی گفته نمی‌شود. تراکنش‌های خود ربات در تلگرام نشانش می‌دهند.

ستاره‌های خواسته‌شده مثل هر ارز دیگری در ستون‌های پرداخت‌اند: `currency` برابر `XTR`، `currency_amount` تعداد کامل ستاره، گرد شده رو به بالا، و
`currency_rate` نرخ خود روش. پولی که برگردانده شود به کیف پول مشتری می‌رود، نه به شکل ستاره. تست‌ها: `StarsPaymentsTest` و
`Unit\Payments\StarsDriverTest`.

### پرداخت کارتی چطور گرفته می‌شود

تنظیمش `PaymentSettings` است (گروه `payments` در تنظیمات ربات). «هر بار یک رسید» را `ReceiptsInReview` نگه می‌دارد:

- <code dir="ltr">Checkout::pay()</code>، برای هر دو در، پیش از سفارش <code dir="ltr">allowCard()</code> را می‌پرسد (درخواست تکراری سایت
  که رسید خودش در حال بررسی است رد نمی‌شود)؛
- کلاس `ReceiptHandler` ربات و `CustomerReceipts` سایت پیش از دیدن تصویر <code dir="ltr">allowReceipt()</code> را می‌پرسند و رسید را با
  <code dir="ltr">submit()</code> می‌گیرند. این یکی زیر قفل ردیف کاربر، در تراکنشی که با deadlock دوباره امتحان
  می‌شود (`Ledger::ATTEMPTS`)، دوباره می‌پرسد؛ پس از دو رسید هم‌زمان برای دو پرداخت، دومی اولی را در حال بررسی می‌بیند.

هر رد یک `ReceiptInReviewException` است (422 روی `status`، همان «رسید قبلی در حال بررسی» ربات). <code dir="ltr">allowCard()</code> قفل
نمی‌گیرد: چیزی که رقابت با یک رسید باقی می‌گذارد، یعنی پرداخت کارتی منتظر واریز هم‌زمان با رسید در حال بررسی، بدون رقابت هم پیش می‌آید
(دو پرداخت کارتی پیش از اولین رسید)، و خود قاعده را <code dir="ltr">submit()</code> نگه می‌دارد.

پرداخت کارتی در پیوی پشتیبانی (<code dir="ltr">sendsToSupport()</code>: کلید روشن و راه تماس پشتیبانی تنظیم‌شده، که موتور پرداخت آن را
<code dir="ltr">PaymentCards::toSupport()</code> می‌خواند) پرداختی است که **هیچ کارتی** نشان نمی‌دهد:

- متد <code dir="ltr">PaymentService::openPayment()</code> کارتی انتخاب نمی‌کند (`payments.card_id` خالی)، پس سقف روزانه کارتی مصرف نمی‌شود
  و <code dir="ltr">PaymentCards::offers()</code> روش را، هر وضعی کارت‌هایش داشته باشند، پیشنهاد می‌کند (`to_support` در صفحه روش‌ها).
- شارژ باز هم چند تومان بیشتر می‌خواهد (<code dir="ltr">PaymentCards::amountFor()</code>)، یکتا میان پرداخت‌های باز بدون کارت همان روش.
  اول ردیف روش قفل می‌شود، همان‌طور که <code dir="ltr">pick()</code> کارت‌ها را قفل می‌کند.
- پرداخت باز چیزی را که نشان داده نگه می‌دارد: کارتی از پیش از روشن شدن کلید، یا هیچ. اگر فروشگاه دوباره کارت نشان بدهد،
  <code dir="ltr">openPayment()</code> به پرداخت بدون کارت، مثل پرداختی از پیش از کارت‌ها، کارت می‌دهد. مبلغش همان می‌ماند، مگر پرداخت باز
  دیگری به همان کارت همین مبلغ را خواسته باشد که آن‌وقت مبلغ تازه می‌گیرد (<code dir="ltr">amountFor(…, keeping:)</code>).
- نمایش از خود پرداخت پیروی می‌کند: <code dir="ltr">ManualGateway::initiate()</code> برای پرداخت بدون کارت
  <code dir="ltr">CardTransfer::toSupport()</code> می‌دهد (بدون کارت، با یادداشت روش)؛ <code dir="ltr">CheckoutScreen::transfer()</code>
  سفارش، راه رسیدن به پشتیبانی و یادداشت را نشان می‌دهد و منتظر رسید نمی‌ماند؛ <code dir="ltr">CustomerCheckout::answer()</code> به جای
  `card`، `contact` می‌دهد؛ و `PaymentDirectory` و <code dir="ltr">ShopReports::receiptSubmitted()</code> به جای کارت
  `Payment::TO_SUPPORT` را می‌نویسند.
- متد <code dir="ltr">CustomerNotifier::paymentReminder()</code> هم همین‌طور: پرداخت بدون کارت به جای «ارسال رسید» راه رسیدن به پشتیبانی را
  می‌گیرد (<code dir="ltr">Buttons::supportChat()</code>، همان که `CheckoutScreen` می‌سازد)، هر چه کلید الان بگوید.

پیام کارت محافظت‌شده است و همیشه از نو فرستاده می‌شود، نه با ویرایش (<code dir="ltr">Context::resend()</code> با `protect_content`)؛
پیش‌فاکتور حذف می‌شود یا، بعد از مهلت ۴۸ ساعته تلگرام، فقط دکمه‌هایش برداشته می‌شود.

## دفترهای تراکنش

کیف پول (`WalletService`) و حجم نماینده (`TrafficPool`) دفترهای تراکنش‌اند که فقط به آن‌ها اضافه می‌شود، از راه `Core\Database\Ledger`:
ردیف صاحب قفل و آخرین خط زیر همان قفل خوانده می‌شود، و هر خط موجودی بعد از خودش را دارد. آخرین خط *خود* موجودی است
(<code dir="ltr">User::balance()</code>، <code dir="ltr">Bot::trafficBalance()</code>) و نسخه دیگری نیست که با آن فرق کند. موجودی فقط
تا جایی زیر صفر می‌رود که صدازننده اجازه داده: اعتبار نماینده موقع خرید، و کسر دستی پشتیبانی (<code dir="ltr">UserActions::adjustWallet()</code>)
برای هر کسی، تا بدهی `UserActions::DEBT_MAX` (یک میلیارد تومان). این بدهی است، نه اعتبار برای خرج کردن
(<code dir="ltr">Checkout::shortfall()</code> آن را در مبلغ شارژ حساب می‌کند). فهرست‌ها موجودی را همراه ردیف‌هایشان می‌خوانند
(<code dir="ltr">User::balanceColumn()</code>)، نه با یک کوئری برای هر ردیف.

تغییر دستی پشتیبانی می‌تواند `Idempotency-Key` داشته باشد (پنل‌ها می‌فرستند): شارژ و کسر کیف پول (<code dir="ltr">WalletService::credit()</code>
و <code dir="ltr">debit()</code> با <code dir="ltr">$key</code>) و تغییر حجم نماینده (<code dir="ltr">TrafficPool::adjust()</code>) کلید
را روی همان خطی که می‌نویسند نگه می‌دارند (`request_key`، یکتا برای هر کاربر، و در حجم برای هر فروشگاه). همان کلید، چه تلاش دوباره باشد چه
دو درخواست هم‌زمان، با همان خط جواب می‌گیرد که زیر قفل دفتر خوانده شده و چیزی نوشته نمی‌شود (`wasRecentlyCreated` نادرست؛ API کیف پول 200
می‌دهد نه 201). همان کلید با نوع، مبلغ یا متن دیگر `KeyReusedException` است. در ادغام دو حساب، کلیدی که هر دو دفتر دارند روی خط حساب
باقی‌مانده می‌ماند (<code dir="ltr">WalletService::takeOver()</code>).

خواندن قفل‌دار آخرین خط، gap ایندکس بعد از آن را هم قفل می‌کند. پس خط‌های دو نفر در یک لحظه، مثلا شارژ دو تازه‌وارد یا انتقال دو کاربر،
روی MySQL ممکن است deadlock شوند و MySQL یکی از تراکنش‌ها را کامل لغو می‌کند. پولی دو بار جابه‌جا نمی‌شود، ولی درخواست شکست می‌خورد. برای
همین هر نوشتن پولی تا `Ledger::ATTEMPTS` بار، با قاعده [قراردادهای کد](Conventions.md#فقط-یک-بار)، دوباره امتحان می‌شود:

- **چیزی که پول جابه‌جا می‌کند**: خود <code dir="ltr">Ledger::append()</code>، انتقال موجودی، تحویل شارژ و حجم نماینده، ساختن سفارش دستی
  (<code dir="ltr">OrderService::openManual()</code>)، تسویه پرداخت (پیش‌فاکتور کیف پول، <code dir="ltr">payBySupport()</code>،
  <code dir="ltr">approve()</code>)، بازپرداخت، کش‌بک، پورسانت معرف و هدیه‌های شروع، تومان کد هدیه، چرخش گردونه و روشن شدن جایزه
  نگه‌داشته، برداشت مصرف، همه هدیه‌های یک سفارش ([پایین‌تر](#قفل‌ها-و-تلاش‌های-دوباره))، و ادغام حساب که دو دفتر را یکی می‌کند و هر بار هر
  دو حساب را از نو می‌خواند (<code dir="ltr">AccountMerger::merge()</code>)؛
- **چیزی که پول جابه‌جا نمی‌کند ولی نباید به خاطر یک قفل از دست برود**: ساختن سفارش (<code dir="ltr">OrderService::open()</code>)، برداشتن
  تحویل، نوشتن ردیفش و ناموفق شدنش (<code dir="ltr">claim()</code>، <code dir="ltr">ProvisioningService::create()</code>،
  <code dir="ltr">failed()</code>)، و ثبت کاری که پنل از قبل انجام داده (<code dir="ltr">ProvisioningService::recording()</code>: اگر ثبت
  نشود، تلاش دوباره سفارش آن را بار دوم انجام می‌دهد)؛
- **چیزی که قفلش شاید ردیفی پیدا نکند و deadlock شود**: باز شدن پرداخت کارتی، که قفل کارت‌هایش ممکن است با قفل یک فرم برخورد کند، گرفتن
  رسید، منقضی شدن سفارش پرداخت‌نشده و لغو پشتیبانی (<code dir="ltr">PaymentService::expire()</code>، <code dir="ltr">dropping()</code>،
  <code dir="ltr">OrderActions::cancel()</code>)، و تغییر گروه کاربران؛
- **اعلان کاربر** (<code dir="ltr">Notices::keep()</code>)، که درباره چیزی است که دیگر اتفاق افتاده. این یکی پیش از نوشتن ردیف کاربر را
  قفل می‌کند: کنتور اول ردیف کاربر و بعد فروشگاه را می‌گیرد، و کلیدهای خارجی اعلان به‌تنهایی ترتیبش را برعکس می‌کرد.

همه جا ردیف سفارش پیش از ردیف کاربرش قفل می‌شود. هر تغییر `orders.status` خودش ردیف کاربر را هم قفل مشترک می‌کند، چون ایندکس کلید خارجی
<code dir="ltr">(user_id, bot_id, status)</code> است؛ پس تحویل، کد هر چه بگوید، این دو را به همین ترتیب می‌گیرد. برای همین
<code dir="ltr">OrderService::open()</code> سفارش باز پیش‌فاکتور را پیش از تراکنش پیدا و اول آن را قفل می‌کند
(<code dir="ltr">openLocked()</code>)، و اگر درخواست دیگری در این فاصله سفارشی ساخته باشد دوباره می‌گردد. به همین دلیل تراکنشی هم که وضعیت سفارش را
عوض می‌کند یا ردیفی به نام کاربر می‌نویسد و بعد کیف پولش را شارژ می‌کند، اول ردیف کاربر را قفل می‌کند (<code dir="ltr">User::lockAll()</code>؛ دو
کاربر به ترتیب id): دو تراکنش که قفل مشترک یک ردیف را دارند و هر دو قفل کاملش را می‌خواهند به deadlock می‌خورند.

سهم معرفی که با همه تلاش‌ها داده نشد روی پرداخت علامت می‌خورد (<code dir="ltr">ReferralService::owe()</code>) و `GiveGiftsTask` تا دو روز آن را
می‌دهد (<code dir="ltr">settleOwed()</code>)، هر بخش فقط یک بار.

اگر deadlock از همه تلاش‌ها رد شود، جواب `409` با توضیح است، و اگر ردیفی با چیزی ذخیره شود که همان لحظه حذف شده (خطای 1452)، `422`:
`Core\Database\Refused` که `ErrorHandler` آن را می‌خواند. ربات چنین deadlockی را با متن `BotText::Crossed` می‌گوید
(<code dir="ltr">Dispatcher::reportFailure()</code>). موجودی بیش از ظرفیت ستونش (`WalletService::BALANCE_MAX`) با `WalletFullException` رد
می‌شود، و رسید چنین شارژی پیش از آنکه چیزی از آن تسویه شود.

حکم یک رسید و فرم روش پرداخت (<code dir="ltr">PaymentMethods::update()</code>) دوباره امتحان نمی‌شوند. Laravel تمام شدن مهلت انتظار قفل
را هم خطای هم‌زمانی حساب می‌کند، پس نوشتنی که `innodb_lock_wait_timeout` منتظر مانده، دوباره منتظر می‌ماند.

## انتقال موجودی

«انتقال موجودی» در `Users\Services\WalletTransfers` است، یک قاعده برای هر دو در: ربات (`Telegram\Handlers\WalletTransferHandler`،
<code dir="ltr">wsend:</code> و وضعیت <code dir="ltr">wsend[.{recipient}[.{amount}]]</code>) و
سایت (`Store\Api\WalletController`: `GET /wallet/transfer` گیرنده و `POST` خود انتقال؛ `Store\Services\CustomerWalletTransfers` آنچه `GET /wallet` درباره‌اش می‌گوید). تنظیمش
`WalletTransferSettings` است (`wallet_transfers`، پیش‌فرض خاموش).

- **گیرنده**: <code dir="ltr">recipient()</code> اول <code dir="ltr">check()</code> را می‌پرسد (در هر دو در؛ کسی که چیزی برای فرستادن
  ندارد نام کاربر دیگری را هم نمی‌فهمد)، بعد با <code dir="ltr">CustomerLookup::find()</code> پیدایش می‌کند، همان جستجوی مشترک با انتقال
  سرویس: شناسه همان‌طور که نوشته شده، کاربری از همین فروشگاه، و همه جستجوهای یک نفر با هم شمرده می‌شود (`LOOKUPS` در هر
  `LOOKUP_WINDOW`). خود فرستنده و کاربر مسدود پذیرفته نیستند. خطاها زیر `telegram_id` است.
- **مبلغ**: تومان کامل (<code dir="ltr">Input::amountOf()</code>)، در حد فروشگاه، و حداکثر موجودی خود فرستنده: برداشت با
  <code dir="ltr">WalletService::debit()</code> و بدون اعتبار است، پس اعتبار نماینده جابه‌جا نمی‌شود. همراه آنچه از نیمه‌شب فروشگاه
  فرستاده (<code dir="ltr">LocalTime::midnight()</code>) از سقف روزانه هم نباید بگذرد. <code dir="ltr">most()</code> کمترین این سه است،
  همان که ربات می‌گوید و `transfer.most` در `GET /wallet`. <code dir="ltr">check()</code> کسی را که کمتر از کمترین مبلغ می‌تواند بفرستد، در
  اولین قدم ربات و پیش از هر جستجویی رد می‌کند. خطاها زیر `amount` است؛ فروشگاهی که انتقال ندارد زیر `status`، مثل چیزهای دیگری که
  فروشگاه می‌تواند خاموش کند (`ServiceTransfers`، `CustomServices`). هر کاربر `TRANSFERS` انتقال در هر `TRANSFER_WINDOW` دارد. سقف روزانه
  ۰ (بدون سقف) یا دست‌کم کمترین انتقال است (`WalletTransferSettings`)؛ با سقف کمتر از آن هیچ انتقالی نمی‌شد.
- **جابه‌جایی**: <code dir="ltr">transfer()</code> در یک تراکنش هر دو کاربر را به ترتیب شناسه قفل می‌کند (مثل
  <code dir="ltr">Ledger::merge()</code>، تا دو نفری که هم‌زمان به هم پول می‌فرستند به نوبت منتظر بمانند)، انتقال‌های امروز را پشت این
  قفل‌ها جمع می‌زند، از یکی کم و به دیگری اضافه می‌کند (`InsufficientBalanceException` با متن `SHORT`، یا `IN_DEBT` برای کیف پول زیر صفر،
  مثل <code dir="ltr">check()</code>). هر خط نام دیگری را دارد (`LINE_SENT`، `LINE_RECEIVED`، <code dir="ltr">User::shownAs()</code>). بعد
  ردیف `wallet_transfers` نوشته می‌شود، با شناسه دو خط، که سقف روزانه از آن جمع زده می‌شود و پنل‌ها طرف مقابل خط را از آن نشان می‌دهند
  (<code dir="ltr">UserDirectory::ledger()</code>، `WalletTransactionRow.counterpart`)، و
  <code dir="ltr">ShopReports::walletTransferred()</code> («شارژ کیف پول»). بعد از commit، <code dir="ltr">CustomerNotifier::walletReceived()</code>
  به گیرنده خبر می‌دهد و <code dir="ltr">walletSent()</code> اعلان فرستنده را نگه می‌دارد، که فقط در انتقال از سایت به چتش می‌رود، چون
  ربات همان‌جا جواب داده.
- **کلید سایت**: <code dir="ltr">transferById()</code> به `Idempotency-Key` دیده‌شده (`wallet_transfers.request_key`، یکتا برای هر
  فرستنده) با همان انتقال جواب می‌دهد، که برای دو درخواست هم‌زمان زیر قفل دوباره خوانده می‌شود، و یک بار دیگر هم پیش از رد کردن: شاید همین
  درخواست در این فاصله انتقالش را انجام داده و همان کیف پول را خالی کرده باشد. همان کلید با گیرنده یا مبلغ دیگر `KEY_REUSED` است. ادغام
  دو حساب همه ردیف‌ها را می‌برد (`AccountMerger::REFERENCES`، `unkey`): انتقال‌های هر دو در یک سقف روزانه حساب می‌شود، و کلیدی که هر دو
  دارند مال حساب باقی‌مانده است؛ انتقال دیگر بدون کلید می‌ماند.

## جایزه‌ها

همه جایزه‌ها و هدیه‌ها با <code dir="ltr">Rewards::give(user, Reward, reason)</code> به کاربر می‌رسند: تومان به شکل خط کیف پول؛ حجم یا روز
روی تازه‌ترین سرویس در حال کاری که آن را بپذیرد (`takes`: روی سروری که پکیج ثابت می‌فروشد حجم نه، و روز فقط با `Capabilities::$addDays`؛
در فروشگاه نماینده از حجم او)؛ یا پلن به شکل سرویس رایگان: سفارش خریدی بدون قیمت با `pricing` از نوع gift (پس هیچ‌وقت خرید اول نیست) که
ردیف کیف پول تسویه‌اش می‌کند. `Eligibility` پیش از خرج شدن هر چیزی (خانه گردونه، کد هدیه) می‌گوید «الان به او می‌رسد؟». هر دو فروشگاه را
از نو می‌خوانند (<code dir="ltr">Bot::sellsNow()</code>): در فروشگاه نماینده‌ای که فروشش متوقف است فقط تومان داده می‌شود.

**سرویس رایگان یک پلن، با پرداخت شدن سفارشش داده‌شده حساب می‌شود**، تحویلش هر طور تمام شود. تحویلی که پنل ردش کرده یا روی یک باگ شکسته
(`OrderService::DELIVERY_BROKEN`)، مثل هر سفارش پرداخت‌شده دیگری، منتظر تلاش دوباره پشتیبانی می‌ماند («نیازمند رسیدگی»).
<code dir="ltr">Rewards::plan()</code> آن را در لاگ می‌نویسد و exception نمی‌دهد، پس هیچ صدازننده‌ای جایزه را دوباره نمی‌دهد: نه چرخشی
برمی‌گردد، نه مرحله‌ای آزاد می‌شود و نه برنده دیگری انتخاب. فقط `RewardUnavailableException` یعنی چیزی داده نشد: هیچ سرویسی حجم یا روز را
نمی‌پذیرد (روز فقط روی سرویسی که پایانش از مرز دیتابیس نگذرد: <code dir="ltr">ServiceTerms::daysLeft()</code>)، هیچ سروری پلن را تحویل
نمی‌دهد، مدت پلن از همان مرز می‌گذرد (با متن `TermTooLongException`)، یا فروش فروشگاه متوقف است.
<code dir="ltr">Rewards::failureLevel()</code> رد پنل یا قاعده را warning و بقیه را error می‌نویسد.

- **کدهای هدیه**: هر تلاش پیش از سنجیدن شمرده می‌شود و اگر کد وجود داشت پس داده می‌شود، پس فقط کد اشتباه از سهمیه کم می‌کند. کد با یک
  به‌روزرسانی شرطی گرفته می‌شود و تومانش، یا سفارش رایگان پلنش، در همان تراکنش است. تسویه و تحویل آن سفارش بعد از تراکنش است؛ اگر پروسه
  آن وسط از بین برود `GiveGiftsTask` (<code dir="ltr">GiftCodes::resume()</code>) انجامش می‌دهد، و اگر تسویه نشود سفارش لغو و کد آزاد
  می‌شود.
- **گردونه شانس**: فاصله دو چرخش، خانه‌های مجاز و هزینه در یک تراکنش زیر قفل ردیف کاربر بررسی و پرداخت می‌شود و جایزه بعد از commit داده
  می‌شود. اگر چیزی داده نشود، هزینه برمی‌گردد و چرخش دلیلش را نگه می‌دارد و در فاصله دو چرخش حساب نمی‌شود؛ هر دو در یک تراکنش.
- **جایزه‌ای که معلوم نیست رسیده باشد**: ردیف چرخش یا برنده پیش از دادن جایزه ساخته می‌شود، با `outcome` برابر `PrizeState::Unsure`.
  بدهی جایزه هم، هر چه باشد، در همان تراکنش یک ردیف `kept_gifts` می‌شود (<code dir="ltr">Rewards::owe()</code>). همان
  چیزی که جایزه را می‌دهد آن را داده‌شده می‌نویسد و این ردیف را پاک می‌کند (`GiftFor`: در تراکنش خط کیف پول، یا ثبت سرویس). پس وقتی پنل حجم یا روز را گرفته
  و جواب نداده (`GiftUnsureException`)، یا پروسه از بین رفته، همان نامشخص می‌ماند: چرخش و هزینه‌اش حساب است، برنده سر جایش است و کسی جایش
  را نمی‌گیرد، و حجم نماینده برنمی‌گردد. `HeldPrizes` (در `GiveGiftsTask`) بعدا روی پنل نگاه می‌کند
  ([هدیه‌های در راه](Internals-Services.md#هدیه‌های-در-راه)) و یک بار تکلیفش را روشن می‌کند (<code dir="ltr">SettlesOnce::settle()</code>،
  به‌روزرسانی شرطی): داده شده، یا نشده، که هزینه و حجم نماینده برمی‌گردد و برنده `not_given` می‌شود تا پشتیبانی برسد؛ و به کاربر و گروه
  گزارش می‌گوید. داده شدن تومان یا پلن را خود فروشگاه می‌داند: خط کیف پول در همان تراکنش تکلیف جایزه را روشن می‌کند، و سفارش سرویس
  رایگان همان لحظه باز شدن کنار جایزه نوشته می‌شود (<code dir="ltr">Rewards::openKept()</code>). پس جایزه‌ای که پروسه‌اش از بین رفته
  همان موقع داده می‌شود، با همان سفارش و نه با سفارش دوم. پروسه‌ای که فقط گیر کرده بوده می‌بیند دیگر بدهی‌ای نیست و چیزی نمی‌دهد. روزهایی که
  شاید یک پنل پکیجی فروخته باشد نامشخص می‌ماند تا پشتیبانی ببیند، حتی اگر سرویسشان حذف شده باشد.
- **کش‌بک**: یک بار برای هر سفارش (`cashbacks.order_id` یکتا)، بعد از commit تحویل (<code dir="ltr">OrderRewards::delivered()</code>)، تا
  قفل کیف پول تحویل را معطل نکند و شکستش تحویل را برنگرداند. جای شارژ هدیه‌های همان سفارش را خالی می‌گذارد: این دو با هم هیچ‌وقت از پرداختی
  بیشتر نمی‌شوند. بازپرداخت به همان اندازه کمتر پس می‌دهد.
- **قرعه‌کشی شبانه**: اول ردیف روز نوشته می‌شود (یکتا برای هر فروشگاه و روز)، تا دو اجرا دو بار قرعه نکشند، و برای روزی پیش از روزی که
  قرعه‌اش کشیده شده هم کشیده نمی‌شود (<code dir="ltr">Lottery::drawIfDue()</code>: وقتی ساعت قرعه را کمی بعد از نیمه‌شب به آخر شب
  می‌برند). شرکت‌کننده‌ها سفارش‌هایی‌اند که از قرعه‌کشی قبلی پرداخت شده‌اند (<code dir="ltr">Lottery::window()</code>): از یک دقیقه پیش از
  آن تا یک دقیقه پیش از این. پس پرداختی که همان لحظه تسویه می‌شود فقط در یکی شرکت می‌کند، و اجرای دیر یا جابه‌جا شدن ساعت سفارشی را نه دو
  بار حساب می‌کند و نه جا می‌اندازد. بازه حداکثر ۴۸ ساعت عقب می‌رود و اولین قرعه‌کشی فروشگاه ۲۴ ساعت پیش از خودش را می‌گیرد. سفارش‌های
  `usage` هر کاربر حداکثر یک شانس‌اند، آن هم از ۱ گیگابایت به بالا.

## هدیه همراه خرید

«هدیه همراه خرید» ([صفحه مالک فروشگاه](Purchase-Gifts.md)) کنار پلنی که خریده یا تمدید می‌شود چیزی می‌دهد: روز، حجم یا دستگاه روی همان
سرویس، شارژ کیف پول، سرویس رایگان از پلنی دیگر، یا کد تخفیف. پیشنهاد (`GiftOffer`) می‌گوید برای کدام پلن‌ها، کی، و چطور: همه هدیه‌ها، یکی
به انتخاب کاربر، یا یکی به قرعه از جعبه شانس (`Enums\GiftMode`). هدیه‌هایش `GiftItem` هستند، و `OrderGift` چیزی است که به یک سفارش قول
داده شده و سرنوشتش ([جدول‌ها](Database.md#انواع-داده)). سه قاعده همه جا برقرار است: **همان که نشان داده شده داده می‌شود**، **هدیه هیچ‌وقت
سفارشش را ناموفق نمی‌کند**، و **هر هدیه حداکثر یک بار داده می‌شود**.

```text
checkout ─── GiftPromises::purchase() / renewal() → GiftPromise     what every door shows; key() goes with the order
order ────── OrderService::open() → OrderGifts::keep()              written with the order: promised
delivery ─── OrderGifts::decide()                                   judged, a lucky box drawn: due — or void, and why
  panel ──── Order::givenPackage()                                  days, traffic and devices in the one panel call
  row ────── OrderGifts::onDelivered()                              those given; the others stay due
commit ───── OrderRewards::delivered() → GiftGiving::give()         wallet credit, then a code, then a free service
later ────── GiveGiftsTask → GiftGiving::resume()                   what is still due, tried again; given up after 3 days
refund ───── GiftRefunds::takeBack() / left()                       taken back — or it stands, and why
```

### چه چیزی به سفارش قول داده می‌شود

جواب را فقط `Services\GiftPromises` می‌دهد؛ همان که همه درها نشان می‌دهند، سفارش نگه می‌دارد و پیش‌نمایش تمدید حساب می‌کند.
<code dir="ltr">purchase()</code> و <code dir="ltr">renewal()</code> برای یک مورد است و <code dir="ltr">browse()</code>،
<code dir="ltr">renewals()</code> و <code dir="ltr">renewalsFor()</code> برای یک صفحه: پیشنهادهای در جریان، کاربر و حجم نماینده یک بار
برای همه خوانده می‌شود. تا پیشنهادی در جریان نباشد یک کوئری است و <code dir="ltr">GiftPromise::none()</code> جواب می‌دهد.

- **کدام پیشنهادها برقرارند؟** پیشنهاد روشنی که در بازه‌اش است (<code dir="ltr">GiftOffer::running()</code>)، به ترتیب فروشگاه، برای همین
  پلن (<code dir="ltr">takesPlan()</code>: نام برده شده، یا در دسته‌بندی نام‌برده است؛ هیچ‌کدام یعنی همه) و برای خرید یا تمدید. پیشنهاد
  خرید اول فقط تا وقتی کاربر چیزی نخریده (<code dir="ltr">Order::boughtBy()</code>، مثل قیمت خرید اول؛ بازدیدکننده تازه‌وارد حساب می‌شود و
  تمدید هیچ‌وقت خرید اول نیست). پیشنهاد سقف‌دار فقط تا وقتی برای او جا دارد ([پایین‌تر](#سقف‌ها)). پیشنهاد تمدید زودهنگام فقط تا وقتی از
  دوره فعلی دست‌کم `early_days` روز کامل مانده و تمدیدی جلوتر نیست (<code dir="ltr">daysLeft()</code>،
  <code dir="ltr">standing()</code>).
- **برای کدام سفارش‌ها؟** فقط خرید یا تمدید پلن؛ نه سرویس ساخته‌شده، نه خرید اضافه، نه شارژ، نه حجم نماینده، نه پلن `usage`، نه چیزی که
  رایگان داده شده؛ و نه برای کسی که امتیازهای مشتری‌ها به او نمی‌رسد (`Perks`).
- **کدام هدیه‌ها جا می‌شوند؟** `Support\GiftRoom` جایی است که سفارش دارد و هدیه‌ها یکی‌یکی پرش می‌کنند، تا همه آنچه قول داده شده با هم جا
  شود:
  - به مدت، حجم یا دستگاهی که پلن محدودش نکرده چیزی اضافه نمی‌شود، روی پنل پکیجی هم نه؛
  - دستگاه فقط جایی که پنل سرویس را به تعدادش محدود می‌کند (`Capabilities::$ipLimit`)، و روز فقط تا آخرین روزی که فروشگاه نگه می‌دارد؛
  - شارژ کیف پول روی هم هیچ‌وقت بیشتر از پرداختی نیست؛ حجم، حجم سرویس رایگان هم، نه بیشتر از آنچه بعد از خود سفارش برای نماینده می‌ماند؛
  - کد، سرویس رایگان و شارژ فقط با سفارشی که پولی دارد؛ سرویس رایگان فقط تا وقتی سروری پلنش را تحویل بدهد؛
  - «انتخاب» و «جعبه شانس» به اندازه بزرگ‌ترین هدیه‌شان جا می‌گیرند، تا بقیه قول‌ها به انتخاب یا قرعه بستگی نداشته باشد. پیشنهادی که هیچ
    هدیه‌اش جا نشود نشان داده نمی‌شود.

نتیجه یک `DTO\GiftPromise` است: برای هر پیشنهاد یک `GiftDeal` با `GiftLine`های حساب‌شده (درصد حجم پلن تا ۰٫۰۱ گیگابایت، درصد پرداختی به
تومان کامل، رو به پایین و تا سقفش) و متن آماده (<code dir="ltr">words()</code>). <code dir="ltr">certain()</code> چیزی است که حتما مال
سفارش است: همه هدیه‌های «همه»، انتخاب‌شده «انتخاب» (تا انتخاب نشده، اولی)، و هیچ‌کدام از جعبه شانس.

**کلید.** <code dir="ltr">GiftPromise::key()</code> هشت حرف hex از چیزی است که نشان داده شده: هر پیشنهاد، حالتش، اینکه برای خرید اول است
یا نه، پایانش، و اینکه هر هدیه به چه می‌رسد. اینکه کدام انتخاب شده، وزن‌ها و هزینه هدیه برای فروشگاه در آن نیست، چون پیش‌فاکتور هم
نمی‌گوید. قول خالی هم کلید دارد، تا پیشنهادی که وسط باز بودن یک پیش‌فاکتور بدون هدیه شروع شود دیده شود. هر در کلید را با سفارش در یک
`DTO\GiftAsk` پس می‌فرستد: `seen`، کلیدی که نشان داده (null از جایی که هدیه‌ای نشان نمی‌دهد، یعنی تمدید خودکار)، و `picks`، شناسه هدیه‌های
انتخاب‌شده (حداکثر ۲۰ تا).

### نگه داشته شدن با سفارش

متد <code dir="ltr">OrderGifts::keep()</code> قول را در همان تراکنشی می‌نویسد که سفارش را می‌سازد یا بازش پیدا می‌کند:

- قولی جز آنچه نشان داده شده `GiftsChangedException` است، یعنی 409 روی `expected_gifts` و هیچ سفارشی، تا پیش‌فاکتور دوباره نشان داده شود؛
- انتخابی که هیچ پیشنهاد «انتخاب»ی ندارد، یا دو انتخاب از یک پیشنهاد، 422 روی `gift_picks` است؛
- هر هدیه حتمی یک ردیف دارد و هر جعبه شانس یک ردیف (`kind` null، و آنچه می‌تواند بدهد در `options`)، با نسخه خودش از همه چیزهایی که لازم
  دارد. پس ویرایش یا حذف پیشنهاد سفارش ساخته‌شده را عوض نمی‌کند. سفارش باز، هدیه‌های آخرین پیش‌فاکتورش را می‌گیرد و ردیف‌هایش فقط اگر فرق
  کرده باشند از نو نوشته می‌شوند؛
- ستون `orders.gift_picks` انتخاب‌ها و `orders.gifts_key` کلید را نگه می‌دارد.

**درخواست دوباره با همان `Idempotency-Key`.** تا سفارشش قابل پرداخت است باید همان هدیه‌ها را بخواهد
(<code dir="ltr">OrderService::sameGifts()</code>): انتخاب دیگر 422 روی `idempotency_key` است (`RequestKeyReusedException`)، و قولی جز
آنکه سفارش نگه داشته 409 روی `expected_gifts`، چون پیش‌فاکتور دیگری همان سفارش را باز پیدا کرده و مال خودش را گرفته. سفارشی که دیگر قابل
پرداخت نیست (پرداخت‌شده، رسید پیش پشتیبانی، یا بسته) هر هدیه‌ای خواسته شود همان جواب است، تا درخواستی که جوابش گم شده دو بار پرداخت نکند.
درخواست بدون `expected_gifts` به هیچ قولی پایبند نیست.

### سقف‌ها

پیشنهاد می‌تواند سقفی در کل (`max_uses`) و سقفی برای هر کاربر (`per_user`) داشته باشد. `Support\GiftUses` آن را بر اساس سفارش می‌شمارد:
سفارشی که هدیه‌هایش را گرفته یا دارد می‌گیرد، و سفارشی که قولش را دارد و نه لغو شده نه بازپرداخت. شمارنده جدایی نیست که از واقعیت عقب
بماند، و سفارش لغوشده یا بازپرداخت‌شده جایش را خودش پس می‌دهد.

- **موقع ساختن سفارش** (<code dir="ltr">left()</code>) سفارش‌های پرداخت‌نشده خود کاربر علیه خودش شمرده نمی‌شود، چون شاید فقط یکی را
  پرداخت کند؛ مال بقیه شمرده می‌شود، تا آخرین جا به دو نفر قول داده نشود. ردیف پیشنهادها اول از همه قفل و بعد جاها بدون قفل شمرده می‌شود.
  برای پیشنهادی که فقط سقف هر کاربر دارد، فقط سفارش‌های همان کاربر خوانده می‌شود، چون هر صفحه فروشگاه این را می‌پرسد و جاهای همه همیشه
  زیاد می‌شود.
- **موقع شروع تحویل** (<code dir="ltr">taken()</code>) جا فقط ممکن است به سفارش دیگری از همان کاربر رسیده باشد، تنها چیزی که قبلا شمرده
  نشده بود. سفارش‌های کاربر به ترتیبی جا می‌گیرند که قول گرفته‌اند (کوچک‌ترین `order_gifts.id`)، هر کدام زودتر پرداخت شود. پس سقف هیچ‌وقت
  رد نمی‌شود، کسی جایش را به قول دیرتری نمی‌بازد، و کم شدن بعدی سقف از سفارشی که کاربرش سفارش دیگری ندارد چیزی نمی‌گیرد.
- **سفارش پرداخت‌نشده** جای پیشنهادی را که سقف کل دارد بیشتر از کد تخفیف نگه نمی‌دارد (<code dir="ltr">PayDeadline::holdsUse()</code>،
  <code dir="ltr">DiscountSettings::holdMinutes()</code>). سقف هر کاربر به‌تنهایی کسی را معطل نمی‌کند و مهلت را هم کوتاه نمی‌کند.

### سنجش پیش از تحویل

متد <code dir="ltr">OrderService::carryOut()</code> پیش از برداشتن حجم نماینده و تماس با پنل <code dir="ltr">OrderGifts::decide()</code>
را صدا می‌زند. در یک تراکنش، هر هدیه قول‌داده‌شده یا `due` می‌شود یا `void` با دلیلش (`Enums\GiftVoid`):

| دلیل | وقتی که |
|---|---|
| `not_first` | پیشنهاد برای خرید اول بود و خرید دیگری از کاربر زودتر پرداخت شده |
| `used` | سفارش دیگری از همان کاربر آخرین جای پیشنهاد سقف‌دار را گرفته |
| `needless` | روز، حجم یا دستگاه برای پلنی که دیگر در آن محدودیتی ندارد (بعدا ویرایش شده) |
| `failed` | روز، حجم یا دستگاهی که دیگر جا نمی‌شود، یا هدیه‌ای که چند روز تلاش هم آن را نداد |
| `gone` | چیزی که می‌داد دیگر نیست: پلن سرویس رایگان، یا جعبه شانسی که چیزی برای قرعه ندارد |
| `closed` | سفارش بدون تحویل بسته شد: لغو یا بازپرداخت |

قرعه جعبه شانس هم همین‌جا، یک بار، با وزن و میان چیزهایی که الان می‌شود داد کشیده می‌شود (`Support\WeightedDraw`) و ردیفش همان هدیه‌ای
می‌شود که درآمده. سرویس رایگانی که سرورش [متوقف](Internals-Services.md#توقف-سرویس‌های-یک-سرور) است هم در قرعه هست
(<code dir="ltr">ServerSelector::awaited()</code>)، چون وقتی سرور دوباره راه بیفتد داده می‌شود. هدیه‌های حتمی اول جایشان را می‌گیرند.

**سرویس همراه همین هدیه‌ها ساخته می‌شود.** روز، حجم و دستگاه (<code dir="ltr">GiftKind::onTerms()</code>) در همان یک تماس با پنل می‌روند که
سرویس را می‌سازد یا تمدید می‌کند: <code dir="ltr">Order::givenPackage()</code> همان <code dir="ltr">Order::package()</code> است (چیزی که
پولش داده شده و <code dir="ltr">delivered_\*</code> برای بازپرداخت نگه می‌دارد) به‌علاوه هدیه‌های `due` یا `given`، و حجم نماینده برای هر دو کم می‌شود
(<code dir="ltr">TrafficPool::bytesFor()</code>).

**تحویلی که دوباره امتحان می‌شود** فقط روز، حجم و دستگاه‌هایی را می‌سنجد که هنوز `due` هستند، پس چیزی که دیگر جا نمی‌شود (حجم تمام شده یا
مدت زیاد بلند شده) کنار می‌رود و سفارش با چیزی که پولش داده شده تحویل می‌شود. ولی نه وقتی شاید تلاش قبلی انجام شده باشد
(<code dir="ltr">mayStand()</code>): تمدیدی که به پنل فرستاده شده و رد نشده، یا خریدی که شاید کلاینتش روی پنل باشد، همان‌طور که فرستاده
شده ثبت می‌شود ([ساختار داخلی: سرویس‌ها](Internals-Services.md#نوشتن-پیش-از-فرستادن)). در فروشگاه نماینده اگر روی
پنل پیدا نشود، صبر می‌کند تا حجم او هدیه را هم پوشش بدهد. خطای این بخش در لاگ نوشته می‌شود و هر چه سنجیده نشده void می‌شود؛ هیچ‌وقت تحویل را متوقف نمی‌کند.

### همراه تحویل یا بعد از آن

متد <code dir="ltr">onDelivered()</code>، در همان تراکنشی که چیز تحویل‌شده را می‌نویسد، روز، حجم و دستگاه را given می‌کند. بقیه کار
`GiftGiving` است، بعد از commit، در آخر <code dir="ltr">OrderRewards::delivered()</code> تا کش‌بک و وفاداری منتظر پنلی نمانند؛ هر کدام در
تراکنش خودش، زیر قفل سفارش و بعد قفل هدیه:

- **شارژ کیف پول**: خط «هدیه سفارش #…»، به اندازه آنچه از پرداختی بعد از شارژهای دیگر سفارش و کش‌بکش مانده؛ اگر چیزی نماند void است؛
- **کد تخفیف**: <code dir="ltr">DiscountCodes::gift()</code>؛
- **سرویس رایگان**: سفارش جدای خودش بدون قیمت (<code dir="ltr">OrderService::openGift()</code>، `pricing` از نوع gift: نه خرید است و نه
  درآمد)، که شناسه‌اش در همان تراکنش روی هدیه نوشته می‌شود (`gift_order_id`) و بعد مثل هر جایزه‌ای پرداخت و تحویل می‌شود
  ([بالاتر](#جایزه‌ها)). هر چه وسطش پیش بیاید از همان‌جا ادامه پیدا می‌کند و هیچ‌وقت سرویس دومی ساخته نمی‌شود. هدیه با پرداخت شدن این سفارش
  given می‌شود؛ تحویل ناموفقش مثل بقیه منتظر پشتیبانی است.

چیزی که شکست بخورد `due` می‌ماند و `tried_at` می‌گیرد. `GiveGiftsTask` (هر دقیقه، در هر فروشگاه) ۲ دقیقه بعد از تحویل سراغش می‌رود، بعد با
فاصله‌هایی که دو برابر می‌شوند تا حداکثر ۳ ساعت، و `GIVE_UP_DAYS` (۳) روز بعد از تحویل دست برمی‌دارد: void با `failed`، و
<code dir="ltr">ShopReports::giftGivenUp()</code> به گروه گزارش می‌گوید. از سرویس رایگانی که فقط منتظر سرور متوقف پلنش است
(<code dir="ltr">Rewards::awaited()</code>) تا پایان توقف دست نمی‌کشد. در فروشگاه نماینده‌ای که فروشش متوقف است فقط شارژ کیف پول داده
می‌شود و بقیه منتظر می‌مانند. پیام تحویل هدیه‌ها را فهرست می‌کند (`Telegram\Notifications\GiftLines`)، سرویس‌های رایگان با کارت خودشان بعد
از آن می‌آیند (<code dir="ltr">sendServices()</code>، هر کدام یک بار)، و هدیه‌ای که دیرتر برسد را
<code dir="ltr">CustomerNotifier::purchaseGifts()</code> (`NoticeType::PurchaseGifts`) خبر می‌دهد.

**«دوباره بده» پشتیبانی** (<code dir="ltr">again()</code>، `POST /orders/{id}/gifts/{gift}/give`) هدیه‌ای را که هنوز `due` است یا از آن
دست کشیده‌ایم همین حالا می‌دهد، یا دلیلش را می‌گوید (`GiftNotGivenException`) و همان‌طور می‌گذارد. ممکن است پیشنهاد را یک جا از سقفش رد
کند.

### بازپرداخت چه چیزی را پس می‌گیرد

- **بازپرداخت کامل**: پرسش پیش از آن را <code dir="ltr">GiftRefunds::quote()</code> مورد به مورد می‌نویسد. روز، حجم و دستگاه همراه سرویس یا
  مدتش می‌روند. اول سرویس‌های رایگانی که نمی‌مانند حذف می‌شوند، هر کدام با بازپرداخت سفارش خودش
  (<code dir="ltr">RefundedDeliveries::takeGifts()</code>)؛ اگر پنل اینجا شکست بخورد هیچ چیز بازپرداخت نمی‌شود. بعد، در تراکنش بازپرداخت،
  <code dir="ltr">takeBack()</code> کدها را خاموش می‌کند، شارژ کیف پول را مثل کش‌بک از مبلغ کم می‌کند و هدیه‌های داده‌نشده را void می‌کند
  (<code dir="ltr">GiftGiving::close()</code>). کد استفاده‌شده می‌ماند، و سرویس رایگانی هم که بعدا برایش پول داده شده (تمدید، خرید اضافه)
  یا به کاربر دیگری رسیده.
- **بازگشت وجه به نسبت باقی‌مانده**، یعنی حذف سرویس با برگشت بخشی از پولش: هیچ‌کدام پس گرفته نمی‌شود و <code dir="ltr">left()</code> این
  را در استعلام می‌گوید. سرویس رایگان و کد می‌مانند. بقیه چیزهای هنوز due بسته می‌شوند، جز شارژ کیف پول که از مبلغ کم شده و باز هم داده
  می‌شود (<code dir="ltr">GiftGiving::settle()</code>).

اگر سفارش خود یک سرویس رایگان جدا بازپرداخت شود، هدیه‌اش `taken_back` می‌شود. خریدی که کامل بازپرداخت شده، خرید بعدی را دوباره خرید اول
می‌کند، با هدیه‌هایش.

### قفل‌ها و تلاش‌های دوباره

- **ترتیب قفل‌ها همه جا یکی است:** ردیف پیشنهادهای سقف‌دار، به ترتیب شناسه و پیش از خواندن هر چیز دیگر (<code dir="ltr">OrderGifts::lock()</code>)؛
  کد تخفیف، اگر سفارش دارد (<code dir="ltr">DiscountCodes::lock()</code>)؛ ردیف کاربر؛ سفارش؛ و بعد هدیه‌ها و چیزی که می‌نویسند. در
  repeatable read اولین خواندن بدون قفل تعیین می‌کند تراکنش چه می‌بیند، پس جاهایی که بعد از این قفل‌ها شمرده می‌شوند همان است که آخرین سفارش
  گذاشته.
- **همه تراکنش‌های این بخش با deadlock دوباره امتحان می‌شوند** (`Ledger::ATTEMPTS`) و چیزی را که می‌سنجند داخل خودشان می‌خوانند.
  <code dir="ltr">keep()</code> ممکن است برای یک سفارش دو بار اجرا شود، و <code dir="ltr">onDelivered()</code> ردیف‌هایش را از نو
  می‌خواند، چون آنچه تلاش اول در حافظه داشت برگشته است.
- **هیچ خواندن قفل‌دار یا حذفی که شاید چیزی پیدا نکند**: در MySQL آن gap را نگه می‌دارد که ردیف کاربر دیگری در آن می‌نشیند. برای همین
  <code dir="ltr">keep()</code> هدیه‌های سفارش را فقط وقتی حذف می‌کند که هدیه‌ای داشته باشد، و سفارش باز بدون قفل پیدا و بعد با شناسه قفل
  می‌شود.
- کلاس `Tests\Support\Deadlocks` چنین deadlockی را بازی می‌کند ([تست](Testing.md#کلاس‌های-پایه)).

### طرف مالک و گزارش

کلاس `GiftOffers` پیشنهادها را برای پنل‌ها و ربات (<code dir="ltr">/purchase-gifts</code>) فهرست، ذخیره و متن‌نویسی می‌کند: حدهایش، و خطاهای
فرم زیر <code dir="ltr">items.&lt;place&gt;.&lt;field&gt;</code>. هدیه‌ای که از قبل در پیشنهاد بوده به خاطر اتفاقی که بعدا برای پلنش
افتاده رد نمی‌شود. هدیه‌ها با ذخیره پیشنهاد شناسه‌شان را نگه می‌دارند، تا هدیه‌های سفارش‌ها و گزارش هنوز بشناسندشان. فرم `updated_at` زمان
باز شدنش را می‌فرستد و اگر کس دیگری ذخیره کرده باشد 422 روی `updated_at` می‌گیرد (`OpenedRow`،
[قراردادهای کد](Conventions.md#فقط-یک-بار)). پیشنهاد تازه `Idempotency-Key` دارد (<code dir="ltr">create()</code>، `KeyedRequests`)، چون دو
نسخه از یک پیشنهاد به هر سفارش هدیه‌ها را دو بار می‌داد.

کلاس `GiftWarnings` کنار پیشنهاد می‌گوید کدام هدیه به کسی نمی‌رسد یا از آنچه به نظر می‌آید گران‌تر است؛ فقط حرفی به مالک است و چیزی را رد
نمی‌کند. `GiftReport` هدیه‌ها را بر اساس زمان داده شدن، بدون پس‌گرفته‌ها، می‌شمارد: سفارش‌ها و آنچه آورده‌اند، هزینه به تومان جایی که معلوم
است (شارژ، قیمت سرویس رایگان، آنچه کدها واقعا کم کرده‌اند)، و اینکه هر هدیه چند بار رفته. <code dir="ltr">given()</code> یکی‌یکی
فهرستشان می‌کند و `status=failed` آن‌هایی است که پشتیبانی باید دوباره بدهد. `EarlyRenewals` برای یک صفحه از سرویس‌ها، با چند کوئری (یکی تا
وقتی پیشنهاد زودهنگامی در جریان نیست)، می‌گوید تمدید زودهنگام چه می‌آورد و تا کی؛ صفحه سرویس، یادآوری پایان و `early_renewal` در Store API
همین را می‌گویند.

## زیرمجموعه‌گیری

فقط کاربری زیرمجموعه می‌شود که فروشگاه هیچ‌وقت ندیده باشدش (<code dir="ltr">ReferralService::attribute()</code>، که
<code dir="ltr">Customers::register()</code> برای تازه‌وارد صدایش می‌زند)؛ کاربر شناخته‌شده با باز کردن لینک چیزی را عوض نمی‌کند. پورسانت
فقط روی پولی است که واقعا آمده (<code dir="ltr">Payment::moneyIn()</code>) و به اندازه ارزشش (<code dir="ltr">Payment::worth()</code>)،
یک بار برای هر پرداخت با ردیف یکتا. قاعده `first_only` زیر قفل کاربر سنجیده می‌شود و خود پرداخت زیر قفل خودش دوباره خوانده می‌شود؛ پس
بازپرداخت هم‌زمان یا زودتر می‌رسد (و پورسانتی نیست) یا پورسانت را پیدا می‌کند. بازپرداخت شارژ آن را پس می‌گیرد، چون پولش از فروشگاه بیرون
می‌رود ([بازپرداخت](#بازپرداخت))؛ بقیه بازپرداخت‌ها دست به آن نمی‌زنند. `referrer_id` همان که بوده می‌ماند، پس ادغام حساب درآمد گذشته را
جابه‌جا نمی‌کند. معرف حساب ادغام‌شده معرف حساب باقی‌مانده است، وگرنه معرف حساب دیگر، ولی نه کسی که خود حساب باقی‌مانده با هر چند واسطه
آورده، چون حلقه می‌شد (`AccountMerger`).

کلاس `ReferralGifts` هدیه شروع (موقع عضویت یا اولین خرید با قیمت) و جایزه دعوت را می‌دهد، هر دو با `Rewards`. «خرید کرده» یعنی
<code dir="ltr">keptPurchases()</code>، پس بعد از یک خرید بازپرداخت‌شده، خرید بعدی خرید اول زیرمجموعه است. جایزه دعوت مرحله‌به‌مرحله است:
اولین خرید هر زیرمجموعه مرحله بعدی‌ای را می‌گیرد که شمارش به آن رسیده، یعنی کوچک‌ترین مضرب عدد ادمین که از همه مرحله‌های گرفته‌شده بزرگ‌تر
باشد. این کار زیر قفل معرف است، با ردیفی که در همان تراکنش سفارش سرویس رایگان ساخته می‌شود. پس دو خرید اول هم‌زمان که از دو مرحله
می‌گذرند هر دو را می‌دهند، کم کردن عدد چند جایزه را یک‌جا نمی‌دهد، و پلنی که الان نمی‌شود داد مرحله‌ای نمی‌گیرد تا خرید اول بعدی. تسویه و
تحویل سفارش، مثل کد هدیه، بعد از تراکنش است (<code dir="ltr">Rewards::openPlan()</code>، <code dir="ltr">settleOpened()</code>)؛ اگر پروسه
از بین برود `GiveGiftsTask` (<code dir="ltr">ReferralGifts::resume()</code>) انجامش می‌دهد، و اگر تسویه نشود سفارش لغو و مرحله آزاد می‌شود.

تا وقتی هشدار زیرمجموعه‌گیری فیک برقرار است (`ReferralAlerts`: موجی از عضویت، یا زیرمجموعه‌های زیاد بدون هیچ خریدی) هر دو جایزه نگه داشته و
تصمیم‌گرفته ثبت می‌شوند، پس برداشتن هشدار بعدا آن‌ها را نمی‌دهد. زیرمجموعه‌ای که `bought_elsewhere_at` دارد (از انتقال) برای هشدار دوم
خریدار است، و <code dir="ltr">ReferralAlert::standing()</code>، که هدیه‌ها و همه فهرست‌ها می‌خوانندش، هشداری را که پیش از دانستن این داده
شده کنار می‌گذارد. `ReferralService` وقتی لازم شد `ReferralGifts` را از کانتینر می‌گیرد، چون
`ReferralGifts → Rewards → PaymentService → ReferralService` در constructorها حلقه می‌ساخت.

## نمایندگی

نماینده کاربری از فروشگاه اصلی است با یک سطح (`users.agency_level_id`) و ربات خودش، یعنی یک فروشگاه کامل. درخواست با compare-and-swap
تایید یا رد می‌شود. تایید، فروشگاه را باز می‌کند (ردیف ربات و کیف پول) و پایان نمایندگی، ربات را خاموش می‌کند ولی فروشگاه را برای برگشت
نگه می‌دارد. نماینده حجم را با قیمت هر گیگابایت سطحش می‌خرد. هر تحویل رباتش اول از همین حجم برمی‌دارد، یک بار برای هر سفارش و همراه حجم
هدیه‌هایش (<code dir="ltr">TrafficPool::bytesFor()</code>، [بالاتر](#سنجش-پیش-از-تحویل))، و اگر تحویل شکست بخورد پسش می‌دهد
(<code dir="ltr">withTraffic()</code> در `OrderService`). پلن مصرفی در فروش چیزی برنمی‌دارد و مصرف سرویسش همراه کنتور کم می‌شود
([پایین‌تر](#پرداخت-به-ازای-مصرف)).

اینکه حجم نماینده یک فروش را پوشش می‌دهد یا نه فقط <code dir="ltr">Bot::trafficRefusal()</code> می‌گوید (حجم نامحدود، یا مانده کم، با متن
`TrafficShortException`): تحویل با همین برمی‌دارد، پلنی که ردش کند پیشنهاد نمی‌شود (<code dir="ltr">ServerSelector::covers()</code>)، و
`ManualOrders` پیش از ساختن هر چیزی می‌پرسد. تمدیدی که جای تمدیدهای جلوتر را می‌گیرد، حجم خودش را همان موقعی برمی‌دارد که آن‌ها باقی‌مانده‌شان
را پس می‌دهند (<code dir="ltr">TakeBacks::freed()</code> موقع پیشنهاد حساب می‌شود و پس دادن‌های <code dir="ltr">dropped()</code>
با تحویل، `TrafficPool::LINE_REPLACED`)، و اگر عددهای پنل حجم او را زیر صفر ببرد پیش از تماس با پنل رد می‌شود
(<code dir="ltr">poolHolds()</code>).

**چیزی که روی پنل هست هیچ‌وقت رد نمی‌شود.** اگر پنل خرید، تمدید یا حجم اضافه‌ای را انجام داده ولی جواب نداده باشد، تحویل
ناموفق می‌شود و حجمش به نماینده برمی‌گردد. وقتی بعدا روی پنل پیدا شد، ثبت می‌شود و حجمش هر قدر هم که مانده باشد کم می‌شود،
حتی اگر زیر صفر برود. تمدید و حجم اضافه را تغییر دیگری از همان سرویس هم پیدا می‌کند (<code dir="ltr">settle()</code>)، و هر
سه را تلاش دوباره خودشان، که اگر حجم نرسد اول از پنل می‌پرسد (<code dir="ltr">hasAlready()</code>). اگر رد می‌شد، تمدید
ثبت نمی‌شد و تلاش دوباره‌اش همان را یک بار دیگر می‌داد، و کلاینت خرید هم کار می‌کرد بی‌آنکه حجمش از کسی کم شود.

هشدار «نمی‌تواند چیزی بفروشد» فقط پلن‌های خریدنی را می‌سنجد (<code dir="ltr">ServerSelector::shortage()</code>: کوچک‌ترین پلنش از
<code dir="ltr">Plan::purchasable()</code>)؛ پلنی که فقط تمدید می‌شود جلویش را نمی‌گیرد. تنظیمات این برنامه در ردیف‌های ربات اصلی است، هر
فروشگاهی که بخواندش.

### آنچه مالک از فروشگاه نماینده پنهان می‌کند

این روی مدل `Bot` است که همه ماژول‌ها اجازه دارند نامش را ببرند: `bot_hidden_servers` (<code dir="ltr">Bot::hiddenServerIds()</code>،
<code dir="ltr">hidesServer()</code>، برای هر ردیف یک بار خوانده می‌شود) و `plans.hidden_by_owner`. روی `Server` هیچ global scopeی نیست،
چون سرویس‌های موجود، همگام‌سازی، تحویل و هدیه زمان و حجم به همه سرورها نیاز دارند. فیلتر جایی است که چیز تازه‌ای فروخته می‌شود:

- متد <code dir="ltr">ServerSelector::choicesAmong()</code> ورودی روی سرور پنهان را رد می‌کند (`HIDDEN_SERVER`؛ پلنی که ورودی‌ای برایش نماند
  `NO_CHOICE`)، ولی نه برای تحویل سفارش پرداخت‌شده (<code dir="ltr">resolve(paid: true)</code>،
  <code dir="ltr">ProvisioningService::provision()</code>)؛
- متد <code dir="ltr">SubscriptionActions::move()</code> (برای همه جز مالک) به سرور پنهان همان جوابی را می‌دهد که به سروری که
  وجود ندارد، بی‌آنکه نامش را بگوید؛ `ManualOrders` و <code dir="ltr">PlanService::validateServers()</code>
  (سروری که پلن از قبل رویش نبوده) با متن `HIDDEN_SERVER` رد می‌کنند. <code dir="ltr">moveTarget()</code> رد نمی‌کند، پس `ServerMigrations`
  و انتقال‌های تکی مالک سرویس‌های نماینده را هم می‌برند؛
- فهرست‌های انتخاب <code dir="ltr">Server::shown()</code> را می‌خوانند، یعنی سرورهای فروشگاه فعلی بدون پنهان‌ها:
  <code dir="ltr">TestServers::choices()</code>، <code dir="ltr">TestAccountDirectory::servers()</code>،
  <code dir="ltr">StoreCatalog::status()</code>، <code dir="ltr">PlanService::options()</code> و سرورهای `DiscountCodes`؛
- متدهای <code dir="ltr">Plan::active()</code> و <code dir="ltr">Plan::onSale()</code> پلن پنهان را نمی‌آورند و `Rewards` از آن جایزه
  نمی‌دهد. این ستون را `PlanService` نمی‌نویسد، فقط `Catalog\Services\AgentRestrictions` (`PUT /agency/agents/{id}/hidden` مالک)، و
  <code dir="ltr">duplicate()</code> کپی‌اش می‌کند.

تمدید و خرید اضافه سرویسی که از قبل روی سرور پنهان یا از پلن پنهان است ادامه دارد، چون چیز تازه‌ای نمی‌سازد.

### شرایط فروش نماینده

شرایط در `Agency\Services\AgencyStanding` است: `bots.agency_expires_at` و `monthly_minimum`، همراه `selling_suspended_at` و
`suspension_reason` (`Bots\Enums\SellingSuspension`: expired، minimum یا manual)، و نشانه‌هایی که هر هشدار را یک بار
(`expiry_warned_at`، `minimum_warned_month`) و سنجش هر ماه را یک بار نگه می‌دارند (`minimum_checked_month`، یک `YYYY-MM` شمسی که مثل
خود ماه مقایسه می‌شود؛ `Support\JalaliMonth`، به وقت فروشگاه). متن هر دلیل یک جا نوشته شده، <code dir="ltr">SellingSuspension::words()</code>:
برای اعلان نماینده و خط حسابش در ربات اصلی، گزارش گروه اصلی (همراه <code dir="ltr">remedy()</code>، راه برگشت برای مالک) و، کلمه به کلمه،
`SELLING_SUSPENSION` پنل‌ها. کف خرید برنامه و کف خرید خود نماینده یک فیلدند (<code dir="ltr">AgencySettings::minimumOf()</code>): تومان
کامل، و ۰ یعنی ندارد (`monthly_minimum` null).

همه درها یک سوال می‌پرسند: <code dir="ltr">Bot::sells()</code>. برای ربات اصلی همیشه بله؛ پایانی که گذشته همان لحظه حساب است، حتی پیش از
اینکه `Agency\Tasks\AgencyStandingTask` (پیش‌فرض ساعتی) بنویسدش. اگر وقت این کار تمام شود، اجرای بعد از فروشگاه بعد از آخرین فروشگاه
سنجیده‌شده ادامه می‌دهد (تنظیم `agency.standing_judged`). این سوال هیچ‌وقت <code dir="ltr">Bot::status()</code> نیست، چون آن ربات، Webhook،
پنل، سایت و کارهایش را متوقف می‌کرد. جایی که جواب باید همان لحظه از دیتابیس باشد (پروسه polling ربات ردیف فروشگاهش را چند ثانیه نگه
می‌دارد، ولی توقف از لحظه نوشته شدن برقرار است) <code dir="ltr">Bot::sellsNow()</code> ردیف نماینده را دوباره می‌خواند، بدون قفل، چون
اکانت تست ردیف فروشگاه را پیش از ردیف کاربر قفل می‌کند. <code dir="ltr">OrderService::open()</code> این را یک بار دیگر داخل تراکنش و زیر
قفل کاربر می‌پرسد، و <code dir="ltr">Rewards::give()</code>، <code dir="ltr">Eligibility::givable()</code> و
<code dir="ltr">GiftCodes::redeem()</code> هم. درها:

- **سفارش**: <code dir="ltr">OrderService::open()</code> (هر خرید، تمدید، خرید اضافه و شارژ؛ نه `OrderType::Traffic` که در فروشگاه اصلی
  خریده می‌شود)، <code dir="ltr">openGift()</code>، <code dir="ltr">createRenewal()</code> و <code dir="ltr">AutoRenewal::due()</code>؛
- **آنچه پیشنهاد می‌شود**: <code dir="ltr">ServerSelector::covered()</code> و <code dir="ltr">weigh()</code> (هیچ پلنی)، `CustomerRenewal`
  (`RenewalRefusal::SellingSuspended`)، <code dir="ltr">CustomerExtras::offersFor()</code> و <code dir="ltr">quote()</code> (نه
  <code dir="ltr">refusal()</code>، که تحویل خرید اضافه پرداخت‌شده می‌پرسد)، و `TestAccounts` (`TestRefusal::Suspended`)؛
- **آنچه داده می‌شود**: <code dir="ltr">Rewards::give()</code> و پیش از آن <code dir="ltr">Eligibility::givable()</code>. تومان همچنان داده
  می‌شود (<code dir="ltr">RewardKind::isSold()</code>)، پس گردونه فقط میان تومان و «پوچ» می‌چرخد و کد هدیه‌ای که پلن می‌دهد رد می‌شود
  (`RewardUnavailableException::SUSPENDED`)؛
- **پشتیبانی**: <code dir="ltr">SubscriptionActions::extend()</code> (مالک هنوز می‌تواند). کارکنان فروشگاه همه یک متن می‌بینند،
  `SellingSuspendedException::STAFF`؛
- **سایت**: <code dir="ltr">CustomerCheckout::ordering()</code>، یک 503 با `taking_orders` نادرست؛ رسید هنوز پذیرفته می‌شود. درخواستی که
  فقط قیمت می‌پرسد 422 روی `status` می‌گیرد (<code dir="ltr">SellingSuspendedException::onStatus()</code>)؛
- **ربات**: <code dir="ltr">CheckoutScreen::buy()</code>، و `BotText::SellingPaused` به جای صفحه (<code dir="ltr">CheckoutScreen::paused()</code>)
  در پلن‌ها، تمدید، خرید اضافه، اکانت تست و همه قدم‌های شارژ. این متن پیام است نه popup، تا HTML نماینده همان‌طور که نوشته دیده شود.

تحویل چیزی نمی‌پرسد: چیزی که پرداخت شده تحویل می‌شود. چون تمدید خودکار هم منتظر می‌ماند، `ServiceReminders` پایان سرویسی را هم که «تمدید
خودکار» دارد یادآوری می‌کند.

هر توقف و هر برداشتنش یک UPDATE شرطی است، پس دو اجرا، یا یک اجرا و مالک، به نماینده (<code dir="ltr">CustomerNotifier::agencySuspended()</code>،
<code dir="ltr">agencyResumed()</code>) و گروه اصلی (<code dir="ltr">ShopReports::agencySuspended()</code>) یک بار خبر می‌دهند. توقف به خاطر
کف خرید وقتی برداشته می‌شود که ماه جاری به کف برسد: موقع تحویل سفارش حجم (<code dir="ltr">AgencyStanding::bought()</code>، بعد از commit و
بدون ناموفق کردن تحویل) یا در اجرای بعدی. ماه کمی که پیش از سنجش، ماه جاری‌اش به کف رسیده، اصلا توقف نمی‌آورد. هر لحظه فقط یک دلیل برقرار
است (manual بالاتر از expired، و آن بالاتر از minimum) و با برداشتن دلیل بالاتر همه برداشته می‌شوند، ماه کم هم. یک استثنا هست، برداشتن
پایان (<code dir="ltr">AgencyStanding::liftEnd()</code>): کف خرید ماه قبل که تا پایان فروشگاه را نگه داشته بود سنجیده نشده، آن‌وقت سنجیده
می‌شود، و اگر هم ماه قبل و هم ماه جاری کم داشته باشند، فروشگاه با یک نوشتن شرطی متوقف می‌ماند، این بار به خاطر کف خرید، و به نماینده و گروه
گفته می‌شود. پایانی که از مدت برنامه موقع تایید حساب می‌شود از مرز دیتابیس نمی‌گذرد (<code dir="ltr">AgencyActions::approve()</code>،
[دیتابیس](Database.md#زمان-و-مرز-۲۰۳۸)).

### تمدید نمایندگی

درخواست تمدید («درخواست تمدید نمایندگی») ردیفی از `agency_requests` با `kind` برابر renewal است.
<code dir="ltr">AgencyActions::requestRenewal()</code> آن را زیر قفل ردیف نماینده می‌سازد (<code dir="ltr">mayRequestRenewal()</code>:
نماینده‌ای با فروشگاه، با نمایندگی‌ای که پایان دارد و بدون درخواست منتظر)، از هر فروشگاهی که درخواست شود (پنل نماینده و «مدیریت» رباتش در
فروشگاه خودش اجرا می‌شوند)، و گزارشش به گروه اصلی می‌رود.

متد <code dir="ltr">renew()</code> آن را با یک پایان تایید می‌کند (null یعنی بدون پایان؛ و هیچ‌وقت زودتر از پایانی که هنوز نرسیده). حکم و
پایان (<code dir="ltr">AgencyStanding::moveEnd()</code>) در یک تراکنش‌اند که، مثل <code dir="ltr">revoke()</code>، اول ردیف نماینده را قفل
می‌کند. بعد از commit، اول تمدید به نماینده گفته می‌شود (<code dir="ltr">CustomerNotifier::agencyRenewed()</code>)، بعد
<code dir="ltr">AgencyStanding::settle()</code> با پایان مثل تغییر صفحه نماینده‌ها رفتار می‌کند (<code dir="ltr">liftEnd()</code> و ماه‌های
کف خرید)، پس خبر فروش دوباره ربات بعد از آن می‌رسد. <code dir="ltr">termEnd()</code> یک مدت برنامه از پایان نماینده جلو می‌رود اگر هنوز
نرسیده، یا از الان اگر گذشته (<code dir="ltr">AgencyStanding::renewalEnd()</code>)؛ اگر برنامه مدتی ندارد، پایانی نیست یا از مرز می‌گذرد،
422 روی `expires_at` است. «تایید» گروه گزارش همین را می‌دهد و پنل هم اگر پایانی نگوید.

تغییر خود صفحه نماینده‌ها (<code dir="ltr">AgencyActions::change()</code>) هم یک تراکنش است: اول سطح قفل می‌شود، همان‌طور که حذف سطح قفلش
می‌کند تا از کنار هم رد نشوند؛ بعد نماینده، که شرایطش فقط اگر همان شرایط زمان باز شدن فرم باشد نوشته می‌شود (`users.agency_saved_at`،
[قراردادهای کد](Conventions.md#فقط-یک-بار)). <code dir="ltr">settle()</code> و اعلان بعد از commit است.
<code dir="ltr">judge()</code> درباره پایان فقط وقتی می‌نویسد که ردیف هنوز همان پایانی را داشته باشد که خوانده: کار ساعتی اول همه
فروشگاه‌ها را می‌خواند، و پایانی که در این فاصله با تمدید عقب رفته نه توقف می‌آورد و نه هشدار. <code dir="ltr">approve()</code> درخواست
تمدید را نمی‌پذیرد، چون <code dir="ltr">assign()</code> آن شرایط نماینده را از نو شروع می‌کرد و توقف و ماه‌های کف خرید از بین می‌رفت.
<code dir="ltr">reject()</code> برای هر دو نوع است و <code dir="ltr">revoke()</code> درخواست تمدید منتظر را می‌بندد (`RENEWAL_CLOSED`).

## پرداخت به ازای مصرف

«پرداخت به ازای مصرف» ([صفحه مالک فروشگاه](Pay-As-You-Go.md)) ماژول `Metering` است. پلنی با `billing` برابر `usage`
(<code dir="ltr">Plan::isUsage()</code>) سرویسی با `metered` درست می‌سازد: روی پنل نه سقف حجم دارد و نه پایان، مصرفش خوانده و به خط کیف
پول تبدیل می‌شود، و تا کسی پولش را ندهد کلاینتش خاموش است. چیزهایی که بخش‌های دیگر برای چنین سرویسی رد می‌کنند، هر کدام با یک متن، در
`Metering\MeteredGates` است.

نوع پلن فقط وقتی عوض می‌شود که چیزی به آن اشاره نکند، و فقط وقتی مصرفی می‌شود که جایی هدیه داده نشود. `PlanService` از همه
`Catalog\Contracts\GivesPlans`های فهرست کانتینر می‌پرسد پلن کجا داده می‌شود، بی‌آنکه Catalog نام ماژولشان را ببرد:
`Rewards\Services\PrizePlans` (قرعه‌کشی، گردونه، کد هدیه)، `Rewards\Services\GiftPlans` (پیشنهادهای هدیه، و سرویس‌های رایگانی که هنوز به
سفارشی قول داده شده) و `ReferralSettings`. راه تازه‌ای برای دادن پلن باید این قرارداد را پیاده کند و به فهرست اضافه شود. حذف پلن هم، زیر
قفل پلن، از آن‌هایی می‌پرسد که پلنشان را نگه می‌دارند (<code dir="ltr">keepsPlan()</code>: فقط `GiftPlans`، که سفارش‌هایش قول سرویس
گرفته‌اند). جایزه‌ای که پلنش حذف شده دیگر داده نمی‌شود.

**ستون‌ها** روی `subscriptions` هستند (<code dir="ltr">meter_\*</code>)، چون هر خواندن کلاینت آن‌ها را در همان دستوری می‌نویسد که جوابش را نگه می‌دارد:

- ستون `meter_counter_bytes`: نشانگر، یعنی شمارش پنل (آپلود و دانلود) که مصرف تا آنجا حساب شده؛
- ستون `meter_unbilled_bytes`: مصرف‌شده و هنوز حساب‌نشده؛ `meter_billed_bytes` و `meter_spent`: کل آنچه حساب شده؛
- ستون `meter_gb_price`: آخرین قیمتی که با آن حساب شده، برای سرویسی که پلنش دیگر نیست؛ `meter_charged_at`: آخرین برداشت؛
- ستون‌های `meter_off_at` و `meter_off_reason` (`wallet` یا `pool`): تصمیم فروشگاه؛ `meter_panel_off`: آخرین حرف پنل درباره روشن بودنش؛
- ستون `meter_warned_at`: یادآوری موجودی کم فرستاده شده.

**هر خواندن نشانگر را جلو می‌برد**، با یک قاعده خالص (<code dir="ltr">Meter::advance()</code>)، هر جا که کلاینت خوانده شود (کنتور،
همگام‌سازی، به‌روزرسانی، یا خواندن بعد از یک تغییر):

| پنل می‌گوید | مصرف | نشانگر |
|---|---|---|
| هیچ، یا ۰ | هیچ | می‌ماند |
| برابر نشانگر یا بیشتر | همان‌قدر که بیشتر شده | به آن می‌رسد |
| برابر نشانگر یا بیشتر، ولی بیشتر از آنچه کلاینت از خواندن قبلی می‌توانسته مصرف کند (`MOST_A_SECOND`، ۱۰ گیگابیت در ثانیه) | فعلا هیچ: صبر می‌کنیم تا خواندنی، `CONFIRM_SECONDS` ثانیه یا بیشتر بعد، همین‌قدر بالا باشد و آن‌وقت همه‌اش حساب می‌شود | می‌ماند |
| کمتر از نصف نشانگر، برای بار دوم پشت سر هم و بیشتر از بار اول (نه بیشتر از آنچه کلاینت می‌توانسته مصرف کند) | همان‌قدر که از بار اول بیشتر شده | به آن می‌رسد |
| کمتر، در بقیه حالت‌ها | هیچ: پنل گرد می‌کند، یا یک افت موقت است | می‌ماند |

پس هیچ بایتی دو بار حساب نمی‌شود و چیزی پس داده نمی‌شود، و فاصله دو خواندن مهم نیست. شمارشی که به کمتر از نصف افتاده یا از نو شروع شده یا
با پشتیبان قدیمی‌تر پنل برگشته؛ این دو از هم تشخیص داده نمی‌شوند، پس آنچه در اولین خواندن گفته به حساب کسی نمی‌آید، چون شاید قبلا حساب شده
باشد. بعد از ریست معمولا همان مصرف یک دقیقه است. یک حالت تشخیص داده نمی‌شود: پنلی که با پشتیبان قدیمی‌تر برگشته و بعد از پذیرفته شدن
شمارشش دوباره با پشتیبان تازه‌تری برگردد؛ این پرش، رشد است و حساب می‌شود.

نوشتن به همان نشانگر و همان بایت‌های حساب‌نشده‌ای مشروط است که از رویشان حساب شده؛ اگر در این فاصله برداشتی انجام شده باشد نوشتن می‌بازد و
خواندن بعدی همان بایت‌ها را می‌آورد. شمارشی که نگه داشته شده نشانگر را تکان نمی‌دهد، پس شمارش اشتباه چیزی از خودش باقی نمی‌گذارد: شمارش
بعدی پنل رشد معمولی است، نه شروع از نو. سرویس تازه و سرویس منتقل‌شده نشانگرشان را از شمارش کلاینت تازه‌شان شروع می‌کنند
([ساختار داخلی: سرویس‌ها](Internals-Services.md#سرویسی-که-به-ازای-مصرف-پرداخت-می‌شود)).

**برداشت** <code dir="ltr">Meter::settle()</code> است: یک تراکنش که فقط کار دیتابیس است و با deadlock دوباره امتحان می‌شود
(`Ledger::ATTEMPTS`)، و همیشه به این ترتیب قفل می‌کند: ردیف سرویس، ردیف کاربر، و در فروشگاه نماینده ربات او.

- مبلغش <code dir="ltr">owed()</code> است: تومان کامل، رو به پایین، با قیمت <code dir="ltr">priceOf()</code>: آخرین قیمت هر گیگابایت پلن
  (<code dir="ltr">Plan::gbPrice()</code>؛ اگر نرخ قدیمی شده باشد همان آخری می‌ماند)، یا `meter_gb_price` اگر پلن دیگر نیست. بایت‌هایی که
  با این مبلغ حساب می‌شوند (<code dir="ltr">paidBytes()</code>) از حساب‌نشده‌ها کم می‌شوند و کمتر از یک تومان به شکل بایت می‌ماند.
- زمانش <code dir="ltr">due()</code> است: به کمترین برداشت رسیده، یک روز از آخرین برداشت گذشته (`CHARGE_EVERY_SECONDS`)، یا کیف پول به
  مرز خاموشی می‌رسد؛ یا <code dir="ltr">$forced</code>: حذف، خاموش شدن، انتقال، یا کاربری که سرویس‌هایش با هم چیزی باقی نگذاشته‌اند.
- برداشت از کیف پول هیچ‌وقت رد نمی‌شود (`UserActions::DEBT_MAX`)، چون حجم مصرف شده. شارژ بعدی بدهی را می‌دهد.
- یک خط کیف پول (`Meter::LINE`) می‌نویسد و یک ردیف `usage_charges` کنارش.
- در فروشگاه نماینده، <code dir="ltr">TrafficPool::meter()</code> همه بایت‌های خوانده‌شده و هنوز برنداشته را از حجم او کم می‌کند: با هر
  برداشت، وقتی به ۱ گیگابایت (`DRAW_EVERY_BYTES`) یا به مانده برسد، و وقتی forced باشد. این کار پیش از کم شدن از کیف پول است: کلید خارجی
  خط کیف پول ردیف ربات را به اشتراک قفل می‌کند، ردیفی که برداشت حجم برای خودش قفل می‌خواهد، و با ترتیب برعکس دو برداشت deadlock می‌شدند.
  برداشت حجم بدون پول یک ردیف `usage_charges` بدون مبلغ است (`bytes` صفر و `pool_bytes` بالای صفر). حجم نماینده ممکن است به اندازه آنچه
  مصرف شده زیر صفر برود.

**روشن و خاموش کردن** دو قدم است. <code dir="ltr">Meter::decide()</code> فقط کار دیتابیس است: <code dir="ltr">offFor()</code> زیر قفل سرویس
از روی آنچه **می‌ماند** تصمیم می‌گیرد، یعنی کیف پول بعد از برداشتن همه بدهی سرویس‌های مصرفی کاربر (<code dir="ltr">walletsLeft()</code>)، و
حجم نماینده بعد از برداشتن همه مصرف فروشگاه (<code dir="ltr">poolsLeft()</code>). بعد <code dir="ltr">Meter::follow()</code> کلاینت را به
آن می‌رساند: <code dir="ltr">ProvisioningService::followMeter()</code> روشن یا خاموشش می‌کند و دوباره می‌خواند (اگر همان‌طور که بود بیاید،
پنل انجامش نداده)، بایت‌های آخر حساب می‌شوند و به کاربر گفته می‌شود. اگر جواب پنل گم شود، <code dir="ltr">found()</code> وقتی خواندنی آن را
ببیند حساب می‌کند و خبر می‌دهد. اگر سرویس‌ها یکی‌یکی سنجیده می‌شدند، چند سرویس روی یک کیف پول هر کدام زیر کمترین برداشت می‌ماندند و همه
روشن.

هر چه کاربر می‌بیند هم با همین جمع است: <code dir="ltr">resumeNeed()</code>، یادآوری موجودی کم، `covered_bytes`،
<code dir="ltr">startsOff()</code> و وضعیت (<code dir="ltr">standsAt()</code> فقط وقتی می‌خواندش که ممکن است فرقی بکند، پس فهرست برای هر
ردیف کوئری نمی‌زند). سرویسی که به خاطر کیف پول خاموش است وقتی برمی‌گردد که مانده، به اندازه کمترین برداشت هم از مرز خاموشی بگذرد، تا یک
شارژ کوچک برای یک دقیقه روشنش نکند؛ سرویسی که به خاطر حجم نماینده خاموش است این فاصله را نمی‌خواهد. <code dir="ltr">Subscription::runs()</code>
(نه پشتیبانی خاموشش کرده و نه کنتور) چیزی است که هر تغییری به‌عنوان کلید کلاینت به پنل می‌فرستد. وضعیت سرویس فقط از
<code dir="ltr">stateOf()</code> خوانده می‌شود (`running`، `off_for_balance`، `paused`، `disabled`)، برای ربات، پنل‌ها، مینی‌اپ و Store API.

**کار `MeterUsageTask`** هر دقیقه، یک بار برای کل نصب، آخرین کار اجرا و با دست‌کم ۱۰ ثانیه وقت خودش (`LEAST_SECONDS`):

1. سرورهایی که سرویس مصرفی دارند، از قدیمی‌ترین خوانده‌شده، در ۷۰٪ وقتش (`READING_SHARE`): هر کدام خوانده می‌شود
   (<code dir="ltr">ProvisioningService::meterServer()</code>: یک فهرست از کلاینت‌ها، یا اگر چند تا بیشتر نیستند یکی‌یکی) و بعد سرویس‌هایش
   حساب می‌شوند. از پنلی که در backoff است نمی‌پرسیم، ولی چیزی که قبلا خوانده شده باز هم حساب می‌شود؛
2. سرویس‌هایی که در یک روز گذشته از پنلشان رفته‌اند، با بدهی‌شان؛
3. تصمیم روشن یا خاموش بودن همه، از روی مانده کیف پول‌ها و حجم نماینده‌ها که برای یک دسته سرویس با هم خوانده می‌شود: جایی که چیزی نمانده،
   بدهی همه سرویس‌های کاربر (یا فروشگاه)، هر قدر باشد، برداشته و همه خاموش می‌شوند. تا همه تصمیم‌ها گرفته نشده منتظر هیچ پنلی نمی‌مانیم؛
4. رساندن کلاینت‌ها به آن تصمیم: اول آن‌هایی که همین حالا تصمیمشان گرفته شد، بعد آن‌هایی که قبلا از پنلی خواسته شده‌اند
   (<code dir="ltr">waits()</code>). پنل‌ها نوبتی جلو می‌روند و پنلی که کاری را انجام نداده، یا در این اجرا بیشتر منتظرش مانده‌ایم، آخر
   است. پنلی که ۳ بار پشت سر هم شکست بخورد (`GIVE_UP`) یا در دسترس نباشد برای اجرای بعد می‌ماند. پس پنل خراب سرویس‌های پنل دیگری را روشن
   نگه نمی‌دارد، و لاگ برای هر پنل در هر اجرا یک هشدار دارد. درست پیش از تماس با پنل، تصمیم هر سرویس دوباره گرفته می‌شود، تا شارژی که
   هنگام انتظار برای پنل‌های دیگر انجام شده روشن نگهش دارد. بایت‌های آخر یک خاموشی ممکن است سرویس‌های دیگری را هم خاموش کند؛ آن‌وقت قدم ۳
   و ۴ تا ۳ بار (`PASSES`) تکرار می‌شود، و وقتی وقت تمام شده فقط برای سرویس‌هایی که کاری با پنل ندارند، تا دلیل تازه همیشه گفته شود؛
5. یادآوری موجودی کم (<code dir="ltr">UsageWarnings::check()</code>)، جز برای کاربری که همین اجرا خاموشش کرد.

**ساعت اشتباه سرور** نباید کنتور را متوقف کند: زمانی که بیشتر از `Meter::CLOCK_SLACK` از الان جلوتر ثبت شده
(<code dir="ltr">Meter::ahead()</code>) وقتی نوشته شده که ساعت سرور جلو بوده. خواندن تازه روی چنین `last_synced_at`ی نوشته می‌شود، برداشت
بعد از چنین `meter_charged_at`ی موعدش رسیده حساب می‌شود، و چنین موردی از فهرست روشن و خاموش‌های خواسته‌شده کنار می‌رود.

برداشت‌ها بی‌صدا نوشته می‌شوند (<code dir="ltr">ChangeFeed::quietly()</code>) و هر فروشگاه در هر اجرا یک بار صفحه‌هایش را تازه می‌کند.
روشن و خاموش‌هایی که تازه از پنل‌ها خواسته شده بین دو اجرا نگه داشته می‌شود (تنظیم `metering.switches_asked`). کلاینتی که پنلش مدام خودش
خاموش می‌کند (مثلا به خاطر سقفی که دستی گذاشته شده) کم‌کم دیرتر روشن می‌شود، حداکثر ساعتی یک بار. خاموشی‌ای که پنل انجامش نمی‌دهد بعد از ۱،
بعد ۲، و بعد هر ۳ دقیقه دوباره خواسته می‌شود، چون شاید کسی پول مصرفش را ندهد.

**کار `RollupUsageTask`** هر ۵ دقیقه: یک پرسش چندردیفی می‌گوید کدام فروشگاه‌ها کاری دارند. <code dir="ltr">UsageRollup::due()</code>
برداشت‌های هر کاربر در یک ماه شمسی تمام‌شده را در یک سفارش `usage` جمع می‌کند که fulfilled ساخته می‌شود
(<code dir="ltr">PaymentService::recordUsage()</code> پرداختش را می‌نویسد، بدون جابه‌جایی پول)، و در همان تراکنش با
`usage_charges.order_id` مال خودش می‌کند. وضعیت همان برداشت‌های بی‌سفارش است، پس ماهی که جا مانده جبران و چیزی دو بار جمع نمی‌شود. برداشت
بدون پول به‌تنهایی سفارشی نمی‌سازد و با سفارش بعدی کاربر می‌رود. <code dir="ltr">closeFor()</code> همین کار را وقتی آخرین سرویس مصرفی کاربر
حذف می‌شود همان لحظه می‌کند. بعد، سرویس‌هایی که کیف پول بیشتر از «حذف سرویس خاموش‌شده» خاموش نگهشان داشته حذف می‌شوند
(<code dir="ltr">removesAt()</code>)، ولی نه سرویسی که از پنلش رفته و هنوز ممکن است برگردد.

**ماه مصرف چه حساب می‌شود؟** <code dir="ltr">Order::spending()</code> سفارش‌های `usage` را هم دارد (`Order::SPENDING`)، پس وفاداری همه را
می‌شمارد و کش‌بک آن را مثل خریدی از کیف پول می‌بیند. از ۱ گیگابایت به بالا (`Order::USAGE_BUYS_FROM`) یکی از
<code dir="ltr">keptPurchases()</code> هم هست، برای هدیه شروع، جایزه دعوت، هشدار زیرمجموعه‌گیری فیک و قاعده «فقط خریداران» گردونه، و در
قرعه‌کشی شبانه شرکت می‌کند، حداکثر یک شانس برای هر کاربر؛ قبض چند تومانی نباید زیرمجموعه فیک یا شانس قرعه بسازد. پورسانت ندارد، بازپرداخت
نمی‌شود، و در داشبورد و گزارش روزانه فروش نیست؛ آن‌ها مصرف را بر اساس روز برداشت می‌گویند. خود خرید سرویس خرید اول حساب می‌شود، مگر پلن
اصلا هزینه ساخت نداشته باشد؛ هزینه‌ای که با قیمت خرید اول یا کد به ۰ رسیده باز هم خرید اول است.

**خرید** پلن مصرفی در <code dir="ltr">OrderService::openPurchase()</code> رد می‌شود اگر کیف پول زیر صفر باشد (`WalletInDebtException`) یا
سرویس مصرفی دیگری از کاربر به خاطر کیف پول خاموش باشد (`UsageServiceOffException`). وگرنه با هر موجودی فروخته می‌شود و اگر
<code dir="ltr">Meter::startsOff()</code> بگوید، <code dir="ltr">ProvisioningService::provision()</code> کلاینت را خاموش می‌سازد. در
فروش چیزی از حجم نماینده کم نمی‌شود و هر مانده‌ای برای فروش کافی است.

**فروشگاه این‌ها را می‌فروشد یا نه** با <code dir="ltr">MeteringSettings::sells()</code> است: `payg_enabled`، و روش «کیف پول» روشن
(<code dir="ltr">PaymentMethod::walletOn()</code>). `ServerSelector` این را برای همه درها، یک بار برای هر فروشگاه، می‌پرسد:
<code dir="ltr">judge()</code> به زبان مالک می‌گوید کدام‌یک است (`USAGE_OFF`، `USAGE_WALLET_OFF`)، <code dir="ltr">offers()</code> پلن را
نمی‌آورد و <code dir="ltr">resolve()</code> ردش می‌کند؛ ولی نه برای تحویل سفارش پرداخت‌شده و نه برای سفارش دستی پشتیبانی. کنتور
هیچ‌کدام را نمی‌پرسد.

## کاربران

کلاس `Customers` هر تازه‌واردی را، چه از ربات و چه از ورود سایت با تلگرام، ایمیل یا گوگل، یک جور و در یک تراکنش همراه معرف و گزارشش ثبت می‌کند؛
اگر دیتابیس گزارش را نپذیرد، ثبت‌نام هم برمی‌گردد. پروفایل تلگرام را <code dir="ltr">Customers::profile()</code> می‌خواند: نام یا نام
خانوادگی‌ای که چیزی نشان نمی‌دهد (<code dir="ltr">Support\Text::blank()</code>: فقط فاصله یا کاراکترهای بدون عرض و پرکننده) نام حساب
نمی‌شود. زمان آخرین بازدید حداکثر دقیقه‌ای یک بار و بی‌صدا نوشته می‌شود (<code dir="ltr">ChangeFeed::quietly()</code>)، تا حضور کاربر همه
پنل‌های باز را تازه نکند. تصمیم‌های پشتیبانی درباره یک حساب در `UserActions` است (مدیران سایت به حساب مدیر و نماینده دست نمی‌زنند).

گروه کاربران با `with_referrals` («زیرمجموعه‌ها هم عضو شوند») زنجیره زیرمجموعه‌های اعضایش را هم عضو می‌کند
(<code dir="ltr">CustomerGroups::referralsJoin()</code>): `users.referred_by` سطح به سطح و دسته‌دسته پیموده می‌شود، هر کاربر یک بار،
مسدودها هم. مدیر، نماینده و حساب خود انجام‌دهنده (<code dir="ltr">Actor::is()</code>) هیچ‌وقت عضو نمی‌شوند و زنجیره به آن‌ها که برسد
می‌ایستد؛ یکی از آن‌ها که دستی عضو شود هم آن را به کسی نمی‌رساند.

- این کار برای هر چنین گروهی که کاربر تازه عضوش می‌شود (<code dir="ltr">assign()</code>، <code dir="ltr">join()</code>) و برای همه اعضا
  وقتی کلید روشن می‌شود (<code dir="ltr">update()</code>) انجام می‌شود، در همان تراکنش نوشتن، که با deadlock دوباره امتحان می‌شود
  (`Ledger::ATTEMPTS`) و سطح‌ها را با قفل می‌خواند.
- برای تازه‌واردی که با لینک یک عضو آمده (<code dir="ltr">referred()</code>، در تراکنش <code dir="ltr">register()</code>؛ با لینک مدیر یا
  نماینده هیچ) خواندن‌ها بدون قفل است، تا ثبت‌نام‌ها منتظر هم نمانند. روی MySQL یا MariaDB این خواندن‌ها شاید دیتابیس را همان‌طور ببینند که
  اول ثبت‌نام بود. پس کسی که ثبت‌نامش هم‌زمان با پیمودن زنجیره معرفش به دست یک ادمین است (چند ثانیه، وقتی گروه بزرگی روشن می‌شود) ممکن است،
  به‌ندرت، جا بماند و باید دستی اضافه شود.
- بیرون رفتن از گروه به کسی سرایت نمی‌کند، و معرف‌هایی که از انتقال آمده‌اند کسی را عضو نمی‌کنند (`Imports\Writers\ReferralWriter`). این
  عضو کردن با همان مجوزی است که نوشتن را اجازه داده.

همه تصویرهای آپلودشده (رسید و تصویر تیکت) از `CustomerPictures` می‌گذرند: از روی بایت‌ها سنجیده و دوباره encode می‌شوند، هر کاربر یک سهمیه
دارد، و وقتی دیسک هاست تقریبا پر است با 503 رد می‌شوند.

## تست‌ها

تست‌های feature به نام چیزی هستند که می‌سنجند (`PaymentSettlementTest`، `DiscountsTest`، `CashbackTest`، `ReferralGiftsTest`، و
`Admin*ApiTest` برای هر صفحه). ردیف‌ها را با تابع‌های `Tests\Support\Fixtures` بسازید: <code dir="ltr">plan()</code>،
<code dir="ltr">sellingServer()</code>، <code dir="ltr">buy()</code> (پرداخت از کیف پول)، <code dir="ltr">paidByCard()</code>،
<code dir="ltr">wallet()</code>، <code dir="ltr">agent()</code>، <code dir="ltr">agentBot()</code>، <code dir="ltr">traffic()</code>،
<code dir="ltr">discountCode()</code>، <code dir="ltr">sale()</code>، <code dir="ltr">loyaltyTier()</code>،
<code dir="ltr">cashbackOn()</code>، <code dir="ltr">giftCode()</code>، <code dir="ltr">wheelOn()</code>،
<code dir="ltr">lotteryOn()</code>، <code dir="ltr">referralProgram()</code> و <code dir="ltr">customServicesOn()</code>. درباره پنل فیک و
تلگرام فیک [تست](Testing.md) را ببینید.

هدیه‌های همراه پلن این تست‌ها را دارند: `GiftPromisesTest` (چه چیزی قول داده می‌شود، و اینکه بدون پیشنهاد یک کوئری است)، `OrderGiftsTest`
(نگه داشتن، سقف‌ها، سنجش و قرعه، تحویل دوباره)، `GiftGivingTest`، `GiftRefundsTest`، `RenewalGiftsTest`،
`Unit\Rewards\GiftPromiseTest` (کلید)، و تست هر در: `BotPurchaseGiftsTest`، `Store\StorePurchaseGiftsTest`،
`AdminPurchaseGiftsApiTest` و `AdminPurchaseGiftsReportTest`. ردیف‌هایشان از trait `Tests\Support\GiftRows` می‌آید.

</div>
