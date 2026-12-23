rn-testlab : آزمایشگاه ایزوله برای آزمایش‌های B و C روندنما 0.6.9
================================================================

این پوشه بیرون از پروژه روندنما است و هیچ‌چیزی از پروژه را تغییر نمی‌دهد.
هیچ بخشی از آن به هاست، دامنه یا دیتابیس زنده وصل نمی‌شود.

وضعیت این بسته
- فایل‌ها فقط تولید و بررسی ایستا شده‌اند (php -l، bash -n، تجزیه YAML، جست‌وجوی متنی). هیچ آزمایشی اجرا نشده است.
- اولین اجرای روی لپ‌تاپ در واقع نخستین آزمون این اسکریپت‌هاست؛ اگر خطایی در خود ابزار دیدید، همان را گزارش کنید.

آنچه شما باید فراهم کنید (حدس نمی‌زنیم)
1) ZIP سورس:  source-zip/Ravandnama-0.6.9-review-a3-1.zip   (SHA-256 در EXPECTED_SOURCE_SHA256؛ اسکریپت خودش بررسی می‌کند)
2) schema/live-structure.sql      : خروجی phpMyAdmin، فقط ساختار (Structure only)، با گزینه Add AUTO_INCREMENT value
3) schema/migrations-data.sql     : خروجی phpMyAdmin فقط «داده» جدول migrations (فقط سه نام)

ساختار پوشه
 compose.yml            سه سرویس (db، app، runner) + پروفایل strict؛ شبکه داخلی؛ بدون پورت منتشرشده
 docker/Dockerfile      تصویر PHP 8.4 با pdo_mysql (درایور mysqlnd)
 lab/lab_inject.php     تزریق UUID با auto_prepend_file (فقط آزمایشگاه)
 lab/sql_guard.php      نگهبان پیش‌فرض‌ردکردن برای فایل‌های import-schema
 docker/build_check.php  بررسی زمان build (curl، pdo_mysql، mysqlnd، ...)
 lab/lab_common.php     توابع مشترک (HTTP، خواندن دیتابیس، مدل پیش‌بینی)
 lab/pdo_probe.php      آزمایش C: نوع id از PDO و sql_mode (فقط خواندنی، بدون چاپ مقدار)
 lab/scenario.php       آزمایش‌های probe-http، t0، trial، ctl
 scripts/lab.sh         همه دستورها (help را ببینید)
 seeds/seed_1_9.sql     کاربران مصنوعی 1 تا 9 (فقط داده مصنوعی)
 docs/                  راهنمای اجرا، سناریوها، ایمنی، گزارش بررسی ایستا
 evidence/              خروجی آزمایش‌ها (JSON lines) و هش‌های سورس
 snapshots/             snapshot دیتابیس آزمایشگاهی (ساخته می‌شود)

ترتیب کار: docs/RUNBOOK.fa.txt
