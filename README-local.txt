pansgol — نسخه‌ی اصلاح‌شده (pansgol-clean)

۱) نصب محلی (PHP 8.2+ و Composer؛ دیتابیس لازم نیست)
1. composer create-project laravel/laravel pansgol
2. محتوای این zip (پوشه‌های app، config، public، resources، routes) را روی پوشه‌ی pansgol کپی و فایل‌های هم‌نام را جایگزین کنید.
3. خطوط فایل .env.example.pansgol را در فایل .env پروژه تنظیم کنید (در لوکال APP_DEBUG=true و در هاست APP_ENV=production، APP_DEBUG=false و SESSION_SECURE_COOKIE=true).
4. خطوط فایل .gitignore.pansgol-additions را به .gitignore اضافه کنید.
5. اجرای محلی: php artisan serve
   تست زمان‌بندی عدم حضور: php artisan schedule:run

۲) مسیر ذخیره‌سازی در لاراول ۱۱ و ۱۲ (مهم برای بکاپ)
- اطلاعات اصلی: storage/app/pansgol.json
- فیش‌های شهریه (دیسک local): storage/app/private/receipts/
- حتماً از کل پوشه‌ی storage/ به‌صورت روزانه نسخه پشتیبان بگیرید.

۳) استقرار روی هاست
- ریشه‌ی دامنه (Document Root) را روی public قرار دهید و SSL را فعال کنید.
- پوشه‌های storage و bootstrap/cache باید قابل نوشتن باشند.
- پس از ویرایش .env اجرا کنید: php artisan config:cache
- کرون‌جاب هر دقیقه:
  * * * * * php /home/USER/pansgol/artisan schedule:run >> /dev/null 2>&1
- بلافاصله پس از اولین ورود با رمز پیش‌فرض (12345678)، رمز هر دو مراقب را تغییر دهید.

۴) اینماد (Enamad)
در فایل resources/app.html داخل <footer> بخش‌های زیر را تکمیل کنید:
- بین ENAMAD_CONTACT_START و ENAMAD_CONTACT_END: نشانی دقیق، تلفن ثابت یا ایمیل واقعی.
- بین ENAMAD_BADGE_START و ENAMAD_BADGE_END: کد رسمی اینماد را به‌جای کادر placeholder بگذارید.
- متن قوانین و حریم خصوصی در مودال modal=='rules' قرار دارد؛ پیش از بررسی نهایی اینماد بازبینی شود.

۵) الگوهای ملی‌پیامک (هر ۶ مورد را ثبت و bodyId را در .env قرار دهید)
SMS_IN:
ولی گرامی، {0} ساعت {1} وارد سالن مطالعاتی گلستان شد.
pansgol

SMS_OUT:
ولی گرامی، {0} ساعت {1} از سالن مطالعاتی گلستان خارج شد.
pansgol

SMS_OTP:
کد ورود شما به pansgol: {0}

SMS_ABSENT:
ولی گرامی، {0} امروز تا ساعت {1} در سالن مطالعاتی گلستان حاضر نشده است.
pansgol

SMS_LATE:
ولی گرامی، {0} امروز ساعت {1} با تأخیر وارد سالن مطالعاتی گلستان شد.
pansgol

SMS_WEEKLY:
ولی گرامی، {0} این هفته {1} روز و {2} ساعت در سالن مطالعاتی گلستان حضور داشت.
pansgol

۶) چک‌لیست تست پیامک
- ورود والدین با کد یک‌بارمصرف (SMS_OTP)
- ثبت ورود و خروج دستی (SMS_IN و SMS_OUT)
- ثبت ورود بعد از ساعت مهلت (SMS_LATE)
- اجرای schedule:run پس از ساعت absAt در روز غیرجمعه (SMS_ABSENT)
- ارسال خلاصه‌ی هفتگی از پنل مدیر (SMS_WEEKLY)
- در صورت ناموفق بودن پیامک، بررسی storage/logs/laravel.log
