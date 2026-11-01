# Cheft RSVP

ماژول دعوت‌نامه، رزرو ظرفیت و پذیرش مهمان برای چفت.

نسخهٔ فعلی پکیج: **1.0.0**

نام Composer: `hafezalkotob/cheft-rsvp`

Namespace: `Hafezalkotob\CheftRsvp`

## امکانات

- ایجاد رویداد و بازه‌های زمانی با ظرفیت مشخص
- دعوت میهمانان و ارسال پیامک دعوت‌نامه
- مشاهده و پاسخ به دعوت‌نامه با حساب چفت
- رزرو همراهان، تغییر رزرو و انصراف با کنترل ظرفیت و مهلت
- کارت ورود، کد پذیرش و QR
- پذیرش با OTP بدون تغییر حساب اپراتور
- پذیرش استثنایی با مجوز سرپرست و ثبت دلیل
- گزارش پاسخ‌ها و حضور، فیلتر و خروجی CSV
- ثبت رویدادهای عملیاتی و وضعیت ارسال پیامک

## پیش‌نیازها و سازگاری

- هستهٔ [چفت](https://github.com/hafezalkotob/cheft) با قرارداد ماژول نسخهٔ 1
- PHP 8.4 یا بالاتر و Laravel 13.17 یا بالاتر؛ پیش‌نیازهای کامل را از هسته بررسی کنید.
- افزونهٔ PHP `SimpleXML`
- زیرساخت کاربر، نقش‌ها، تنظیمات، پیامک و رابط مشترک چفت
- صف و worker برای ارسال پیامک‌های دعوت و تأیید
- HTTPS و اجازهٔ مرورگر برای استفاده از دوربین در محیط عملیاتی

QR با وابستگی Composer یعنی `endroid/qr-code` تولید و با کتابخانهٔ همراه `jsQR` خوانده می‌شود.

## نصب

منبع پکیج را کنار هسته قرار دهید:

```text
dashboard/
    cheft/
    cheft-rsvp/
```

اگر پکیج از قبل در `composer.json` هسته تعریف شده است، در پوشهٔ `cheft` اجرا کنید:

```bash
composer install
```

برای افزودن به هسته‌ای که هنوز این وابستگی را ندارد، تعریف زیر را به آرایهٔ `repositories` اضافه کنید؛ سایر repositoryها را حفظ کنید:

```json
{
    "type": "path",
    "url": "../cheft-rsvp",
    "options": {
        "symlink": false
    }
}
```

سپس:

```bash
composer require hafezalkotob/cheft-rsvp:1.0.0
```

پس از نصب پکیج، از پوشهٔ هسته:

```bash
php artisan optimize:clear
php artisan migrate
php artisan cheft-rsvp:install
```

فرمان نصب مجوزها را ثبت و فایل‌های عمومی را منتشر می‌کند. مایگریشن اجرا نمی‌کند و مجوزها را خودکار به نقش‌ها اختصاص نمی‌دهد.

## اتصال به حساب کاربری هسته

دعوت‌نامه‌های شخصی از طریق رجیستری `UserProfileTabRegistry` به تب `rsvp` در پروفایل فعلی هسته اضافه می‌شوند. این نسخه به هسته دارای قرارداد `UserProfileTab` نیاز دارد و دیگر از قالب و مسیرهای قدیمی `account.*` استفاده نمی‌کند. هسته به RSVP وابستگی ندارد؛ ثبت تب از سرویس‌دهنده خود ماژول انجام می‌شود.

این تب فقط برای صاحب حساب دارای `profile.access` قابل مشاهده است. مشاهده یا پاسخ به دعوت‌نامه دیگران از آن مجاز نیست. اپراتور پذیرش از همان منوی RSVP پنل به پذیرش دسترسی دارد؛ دسترسی به پذیرش به‌تنهایی مجوز مشاهده پروفایل نمی‌دهد. اطلاعات مدیریتی دعوت‌ها همچنان از گزارش رویداد و مجوز `rsvp.report` خوانده می‌شوند.

آدرس قدیمی `/my-account/rsvp` برای لینک‌های ذخیره‌شده به تب جدید هدایت می‌شود؛ POSTهای قدیمی نیز همان کنترل مالکیت و مجوز را دارند. صفحه موازی حساب کاربری ایجاد نشده است. نمایش نام و موبایل از ابزارهای مشترک هسته استفاده می‌کند؛ شماره ذخیره‌شده و قرارداد پیامک تغییر نکرده‌اند.

## مجوزها

| مجوز | کاربرد |
| --- | --- |
| `rsvp.manage` | مدیریت رویدادها و بازه‌ها |
| `rsvp.invite` | دعوت میهمانان و ارسال مجدد دعوت |
| `rsvp.report` | مشاهده و خروجی گزارش |
| `rsvp.checkin` | پذیرش و تأیید مهمان |
| `rsvp.override` | دورزدن مجاز OTP و پذیرش استثنایی همراه با دلیل |
| `settings.rsvp.view` | مشاهدهٔ تب تنظیمات |
| `settings.rsvp.update` | مجوز به‌روزرسانی تنظیمات RSVP |

دعوت از فهرست میهمانان علاوه بر `rsvp.invite` به `users.view` نیاز دارد. برای استفاده از پنل مدیریت هسته، نقش مناسب را با `panel.access` تنظیم کنید.

تب `/panel/settings?tab=rsvp` برای تعیین نقش‌های پذیرش است. ذخیرهٔ این تب علاوه بر `settings.rsvp.update` به `access.manage` نیاز دارد؛ در هستهٔ فعلی این اختیار متعلق به مدیر کل است.

## پیامک و منطقهٔ زمانی

کلیدهای درگاه پیامک از هسته خوانده می‌شوند. نمونهٔ تنظیم `.env` برای sms.ir:

```dotenv
RSVP_SMS_PROVIDER=smsir
SMSIR_RSVP_INVITATION_TEMPLATE_ID=
SMSIR_RSVP_CONFIRMATION_TEMPLATE_ID=
RSVP_OTP_MESSAGE=otp
RSVP_QUEUE=default
```

برای IranPayamak، مقدار provider را `iranpayamak` و شناسه‌های زیر را تنظیم کنید:

```dotenv
IRANPAYAMAK_RSVP_INVITATION_PATTERN_CODE=
IRANPAYAMAK_RSVP_CONFIRMATION_PATTERN_CODE=
```

| پیام | متغیرهای منطقی | نام‌های پیش‌فرض sms.ir | نام‌های پیش‌فرض IranPayamak |
| --- | --- | --- | --- |
| دعوت | `event`, `link` | `EVENT`, `LINK` | `event`, `link` |
| تأیید رزرو | `event`, `link`, `code` | `EVENT`, `LINK`, `CODE` | `event`, `link`, `code` |

نام متغیرها باید با پترن درگاه مطابقت داشته باشد. برای تغییر نگاشت یا تنظیمات پیشرفته:

```bash
php artisan vendor:publish --tag=cheft-rsvp-config
```

OTP پذیرش به‌صورت فوری از پیام تعیین‌شده در `RSVP_OTP_MESSAGE` استفاده می‌کند؛ پیش‌فرض آن پترن ورود هسته یعنی `otp` است.

تاریخ ورودی و نمایش در مسیرهای فعلی مدیریت از `config('app.display_timezone')` هسته استفاده می‌کند. برای مثال:

```dotenv
APP_DISPLAY_TIMEZONE=Asia/Tehran
```

پس از تغییر تنظیمات، کش را مطابق روش استقرار هسته تازه کنید.

## صف و زمان‌بند

برای پردازش پس‌زمینه، از اتصال صفی مانند `database` استفاده کنید:

```dotenv
QUEUE_CONNECTION=database
RSVP_QUEUE=default
```

از پوشهٔ هسته، worker صف متناظر را اجرا کنید:

```bash
php artisan queue:work --queue=default
```

اگر نام صف را تغییر داده‌اید، همان نام را به worker بدهید. اتصال `sync` پیام‌ها را داخل همان درخواست اجرا می‌کند.

برای بازیابی پیام‌های ثبت‌شده‌ای که dispatch آن‌ها قطع شده و پاک‌سازی OTPهای قدیمی، در `routes/console.php` هسته اضافه کنید:

```php
\Illuminate\Support\Facades\Schedule::command('cheft-rsvp:dispatch-pending')
    ->everyMinute()
    ->withoutOverlapping();

\Illuminate\Support\Facades\Schedule::command('cheft-rsvp:prune')
    ->daily();
```

زمان‌بند هسته باید فعال باشد. اجرای دستی:

```bash
php artisan cheft-rsvp:dispatch-pending
php artisan cheft-rsvp:prune
```

فرمان بازیابی فقط پیام‌های `queued` قدیمی را دوباره به صف می‌فرستد؛ پیام‌های `sending` و `failed` را خودکار تکرار نمی‌کند. worker پس از به‌روزرسانی کد باید مجدداً راه‌اندازی شود.

## فایل‌های عمومی و استایل

منبع دارایی‌ها در `resources/assets` این مخزن است؛ خروجی منتشرشده در هسته:

```text
public/vendor/cheft-rsvp/
```

این خروجی را مستقیم ویرایش یا در گیت هسته ثبت نکنید. فرم‌ها، تایپوگرافی و اجزای عمومی از هسته استفاده می‌کنند؛ ظاهر اختصاصی دعوت‌نامه، کارت ورود و پذیرش در این ماژول است.

انتشار مجدد:

```bash
php artisan vendor:publish --tag=cheft-rsvp-assets --force
```

## مسیرهای اصلی

| مسیر | کاربرد |
| --- | --- |
| `/panel/rsvp` | رویدادها |
| `/panel/rsvp/events/{event}/guests` | دعوت میهمانان |
| `/panel/rsvp/reports` | انتخاب رویداد برای گزارش |
| `/reception/rsvp` | پذیرش مهمان |
| `/panel/profile?tab=rsvp` | تب دعوت‌نامه‌های من در حساب کاربری |
| `/panel/rsvp/invitations` | هدایت به تب دعوت‌نامه‌های من |
| `/i/{token}` | صفحهٔ دعوت‌نامه |
| `/panel/settings?tab=rsvp` | تنظیم نقش‌های پذیرش |

مهمان می‌تواند معرفی رویداد را ببیند؛ اطلاعات خصوصی، رزرو و QR فقط برای صاحب دعوت‌نامهٔ واردشده به چفت قابل دسترسی هستند.

## به‌روزرسانی

پس از پشتیبان‌گیری و دریافت نسخهٔ موردنظر پکیج، اگر نسخه یا reference تغییر کرده است، در هسته:

```bash
composer update hafezalkotob/cheft-rsvp --with-dependencies
```

برای تازه‌کردن کپی پکیج محلی پس از تغییر منبع با نسخهٔ ثابت و `symlink=false`:

```bash
composer reinstall hafezalkotob/cheft-rsvp
```

سپس:

```bash
php artisan optimize:clear
php artisan migrate
php artisan cheft-rsvp:install
php artisan queue:restart
```

نسخهٔ موردنیاز و `composer.lock` هسته را هماهنگ ثبت کنید. نقش‌ها، پترن‌ها و تنظیمات منتشرشدهٔ قبلی را در صورت اضافه‌شدن امکانات جدید بررسی کنید.

## حذف ماژول

پس از پشتیبان‌گیری، زمان‌بندی‌های RSVP را بردارید و worker مربوط را هنگام حذف متوقف کنید؛ jobهای باقی‌ماندهٔ RSVP نباید پس از حذف کلاس‌های پکیج اجرا شوند. اگر صف مشترک است، jobهای سایر بخش‌ها را حفظ کنید.

در پوشهٔ هسته:

```bash
php artisan optimize:clear
composer remove hafezalkotob/cheft-rsvp
php artisan optimize:clear
```

در صورت نیاز، repository اختصاصی، فایل تنظیمات منتشرشده و پوشهٔ `public/vendor/cheft-rsvp` را جداگانه پاک کنید. سپس workerهای باقی‌ماندهٔ برنامه را راه‌اندازی کنید.

حذف پکیج جدول‌های `rsvp_*`، دعوت‌نامه‌ها، گزارش‌های حضور و رکوردهای مجوز را حذف نمی‌کند. فرمان حذف کامل داده‌ها وجود ندارد؛ حذف داده باید مستقل و با رعایت وابستگی جدول‌ها انجام شود. rollback کلی هسته روش حذف ماژول نیست.

## آزمون‌ها

از پوشهٔ هسته، با محیط تست و دیتابیس موقت:

```bash
php vendor/bin/phpunit vendor/hafezalkotob/cheft-rsvp/tests/Feature/RsvpTest.php
```

در مرورگر نیز ورود صاحب دعوت‌نامه، ظرفیت همراهان، مهلت رزرو، چاپ کارت، اسکن دوربین، OTP پذیرش و جلوگیری از پذیرش تکراری را بررسی کنید.

## مجوز

MIT. مجوز کتابخانهٔ همراه jsQR در `resources/assets/jsQR-LICENSE.txt` قرار دارد.


## نام‌گذاری میهمانان

مدیریت میهمانان از `/panel/rsvp/events/{event}/guests` و نام مسیر `rsvp.admin.event.guests` انجام می‌شود. فرم انتخاب، شناسه حساب‌های هسته را در `guest_ids[]` ارسال می‌کند. دعوت‌نامه با ستون `guest_id` و رابطه `guest()` به همان جدول `users` هسته متصل است؛ حساب تکراری ساخته نمی‌شود. ستون‌ها و مجوزهای خود هسته مثل `users.view` و `UserClubMembership.user_id` تغییر نکرده‌اند.

Migration جدید ارتباط قبلی را بدون حذف دعوت، همراه، پیامک یا سابقه به `guest_id` منتقل می‌کند. نام‌ها و مسیرهای قدیمی مدیریت میهمانان نگه داشته نشده‌اند. بعد از اعمال پچ، migrate، پاک‌سازی کش مسیر/نما و انتشار assets را اجرا کنید. اسکریپت قدیمی انتخاب میهمانان با `guest-picker.js` جایگزین شده است.
