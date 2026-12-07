# 🩺 Incident Report — Queue Job Outage Resolution

| فیلد | مقدار |
|---|---|
| **تاریخ حادثه** | 2026-11-19 (شروع قطعی مؤثر) |
| **تاریخ تشخیص/رفع** | 2026-12-07 |
| **مدت قطعی مؤثر** | ~۱۸ روز |
| **محیط** | Production — cPanel shared hosting (`sahand.pws-dns.net`) |
| **مسیر پروژه** | `/home/pardisa2/bots` |
| **Severity** | High — همهٔ جاب‌های زمان‌بندی‌شده متوقف |
| **Status** | ✅ Resolved (root cause fixed) — ⚠️ Follow-ups باز |

---

## ۱. خلاصه اجرایی (Executive Summary)

هشدار قلب‌تپ (pipeline heartbeat) روی `STALE` گزارش شد و حجم بالایی از جاب‌های
زمان‌بندی‌شده (scheduler) روی سرور پروDUCTION اجرا نمی‌شدند. پس از عیب‌یابی،
**ریشهٔ اصلی** حذف/مفقودیِ خط cron مربوط به `schedule:run` روی هاست شریک cPanel
تأیید شد. با بازگرداندن یک cron واحد `schedule:run` با محافظت `flock`، زمان‌بینه
(heartbeat) دوباره به‌روز شد و پایپ‌لاین ثبات گرفت.

---

## ۲. علائم (Symptoms)

- `pipeline:status` → heartbeat **STALE** (آخرین ضرب قلب بیش از آستانهٔ مجاز قدیمی)
- صف RSS: `total=123292  queue=1816  sent=114176  error=7300`
- channel-poster: `total=83  pending=12  published=53  failed=12  cancelled=6`
- جاب‌های دوره‌ای که باید هر دقیقه/ساعت اجرا می‌شدند، اجرا نشده بودند.

---

## ۳. ریشهٔ اصلی (Root Cause)

خط cron مربوط به `php artisan schedule:run` از crontab هاست حذف/مفقود شده بود.
روی هاست شریک cPanel، `schedule:run` ستون فقرات اجراکنندهٔ همهٔ taskهای
schedule/queue است (Supervisor در کار نیست). نبودِ آن یعنی هیچ task زمان‌بندی‌شده‌ای
اجرا نمی‌شد — در نتیجه heartbeat زنده نمی‌ماند و صف‌ها انباشته می‌شوند.

---

## ۴. اقدامات انجام‌شده (Actions Taken)

1. **بررسی‌های اولیه:** وضعیت heartbeat، بررسی `crontab -l`، بررسی وجود
   `php artisan schedule:run` در cron، بررسی لاگ‌ها.
2. **تست دستی scheduler:** اجرای دستی `php artisan schedule:run` برای تأیید
   سالم بودن تعریف‌های schedule.
3. **تحلیل `ai:queue-work --stop-when-empty`:** بررسی خطاهای queue AI و تمایز
   آن از scheduler.
4. **بازگرداندن cron:** یک خط `schedule:run` واحد با محافظت `flock` اضافه شد:

```cron
* * * * * /usr/bin/flock -n /tmp/laravel-scheduler.lock /usr/local/bin/php /home/pardisa2/bots/artisan schedule:run >> /dev/null 2>&1
```

   `flock -n` از اجرای هم‌زمان/باز هم از هم جلوگیری می‌کند (مهم روی هاست شریک).

---

## ۵. راستی‌آزمایی (Verification)

- `pipeline:status` → heartbeat **OK** (age < 2m)
- Scheduler پایدار؛ خطوط cron در `crontab -l` صحیح دیده می‌شود.
- انباشته (backlog) شناسایی شد و برای follow-up جداگانه ثبت شد.

---

## ۶. پیگیری‌ها (Follow-ups)

- ⚠️ **RSS queue — 401 Unauthorized** روی item `#123292`: نیازمند بررسی
  اعتبارسنجی/توکن سورس RSS.
- ⚠️ **channel-poster pending=12**: ۱۲ آیتم در صف pending؛ نیاز به بررسی
  علت عدم انتشار و retry.
- ⚠️ **AI queue**: بررسی بازمانده‌های queue AI و خطاهای 7300.
- 💡 **اختیاری:** افزودن `withoutOverlapping` به taskهای حساس برای جلوگیری
  از همپوشانی در صورت کندی.

---

## ۷. درس‌آموخته (Lessons Learned)

1. روی هاست شریک cPanel، **`schedule:run` ستون فقرات scheduler است**؛ باید به‌عنوان
   یک SLO/پایش دائمی تحت نظارت بماند.
2. **heartbeat باید به‌صورت فعال پایش شود** (alerting) تا قطعی زودتر از کشف توسط
   کاربر دیده شود.
3. استفاده از `flock` روی هاست شریک برای جلوگیری از اجرای موازی اجباری است.
4. **crontab باید versioned/مستند باشد** تا حذف تصادفی زود شناسایی و بازگردد.

---

## ۸. دستورات بازتولید (Reproduction / Diagnostics)

```bash
# وضعیت قلب‌تپ
php /home/pardisa2/bots/artisan pipeline:status

# بررسی cron فعلی
crontab -l

# اجرای دستی scheduler
/usr/local/bin/php /home/pardisa2/bots/artisan schedule:run

# بررسی صف‌ها
php /home/pardisa2/bots/artisan queue:stats
```

---

## ۹. فایل‌های مرتبط (Related Files)

- `config/queue.php` — QUEUE_CONNECTION (sync برای jobهای اصلی)
- `routes/console.php` — تعریف‌های schedule
- `plans/JOB_OUTAGE_DIAGNOSTIC_RUNBOOK.md` — runbook عیب‌یابی
- `docs/PRODUCTION_RECOVERY_07_CPANEL_CHECKLIST.md` — چک‌لیست بازیابی cPanel

---

**تهیه‌کننده:** اپراتور سرور + ایجنت
**تاریخ ثبت:** 2026-12-07 (UTC)
**وضعیت نهایی:** Root cause resolved — follow-ups در بخش ۶ باز است.
