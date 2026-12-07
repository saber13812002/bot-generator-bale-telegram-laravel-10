# 🩺 SERVER JOB OUTAGE — Runbook تشخیص و رفع قطعی جاب‌های صف (Queue)

> **مخاطب:** ادمین/اپراتور سرور (cPanel یا VPS با SSH)
> **حالت:** قطعی جاب‌های صف — «بسیاری از جاب‌ها کار نمی‌کنند»
> **هدف:** اجرای مرحله‌به‌مرحلهٔ دستورات از بالا به پایین، پر کردن قالب گزارش (بخش ۹)، شناسایی ریشهٔ مشکل و رفع آن.
> **مهم:** همهٔ دستورات **روی سرور production** و **داخل دایرکتوری پروژه** اجرا می‌شوند.
> هر بخش روی یافتهٔ بخش قبلی سوار می‌شود؛ از بالا شروع کن و پایین برو.

---

## ⚙️ تصویر محیط (برای درک بهتر — قبل از شروع بخوان)

| مورد | مقدار | منبع |
|---|---|---|
| مسیر ریشهٔ پروژه | `/home/pardisa2/bots` (اگر متفاوت است، خودت تنظیم کن) | `deploy_commands.sh` |
| PHP | 8.2.34 — مسیر دقیق: `/usr/local/bin/php` | `deploy_commands.sh` |
| دیتابیس | MySQL / MariaDB (cPanel) | `config/database.php` |
| Queue اصلی | `QUEUE_CONNECTION=sync` — جاب‌ها **inline** اجرا می‌شوند و **worker مستقل برای `default` وجود ندارد** | `.env` / `config/queue.php` |
| Queueٔ AI | connection = `database`، queue = `ai` — worker = `ai:queue-work` (cron دقیقه‌ای، `--stop-when-empty`) | `config/ai.php` §queue |
| Scheduler | **فقط** یک خط cron: `* * * * * … schedule:run` — همهٔ جاب‌های زمان‌بندی‌شده از این می‌آیند | `app/Console/Kernel.php` |
| Timezone اپ | UTC (اسلات‌های ساعت‌محور همه UTC هستند) | `config/app.php` |
| Supervisor | در هاستینگ اشتراکی cPanel **نیست** — اگر روی VPS هست، دستورات بخش ۲ به کار می‌آید | `docs/QUEUE_AI_WORKER.md` |

> ⚠️ **نکتهٔ کلیدی:** چون `QUEUE_CONNECTION=sync` است، «صف اصلی» (`default`) در واقع صف نیست — جاب‌ها همان لحظهٔ `dispatchSync` اجرا می‌شوند. اگر «جاب‌ها کار نمی‌کنند»، معمولاً مشکل در **scheduler/cron** یا **workerٔ صف AI** یا **منابع سرور (RAM/دیسک)** است، نه در یک broker صف. بخش ۱–۳ همین را مشخص می‌کند.

---

## 📍 قدم ۰ — آماده‌سازی (۲۰ ثانیه)

```bash
# وارد دایرکتوری پروژه شو (مسیر را با محیط خودت تطبیق بده)
cd /home/pardisa2/bots

# مسیر دقیق php را ببین (در cPanel معمولاً /usr/local/bin/php است)
command -v php && php -v | head -1

# تاریخ دقیق فعلی (برای گزارش و تطبیق با لاگ‌ها — اپ UTC است)
date -u
```

> 💡 خروجی `date -u` را یادداشت کن؛ بعداً برای تطبیق با timestamp لاگ‌ها لازم می‌شود.

---

## 🧪 بخش ۱ — Quick Health Check (سریع‌ترین چک‌زنده؛ ۵ دستور، اول این‌ها)

> **چه چیزی چک می‌کند:** آیا اصلاً worker می‌تواند با صف صحبت کند، چند جاب pending/failed هست، و scheduler ثبت است یا نه.

### 1.1 — یک جاب را خشک (dry-run) اجرا کن تا worker زنده باشد

```bash
php artisan queue:work --once --verbose
```

> **خروجی‌محور:** اگر `No jobs available` آمد → worker سالم است و صف `default` خالی است. اگر **خطا/Exception** آمد → متن خطا را دقیقاً کپی کن (احتمالاً اتصال DB/Redis).

### 1.2 — جاب‌های failed (تعداد + ۲۰ مورد اخیر + exception)

```bash
php artisan queue:failed
```

> **خروجی‌محور:** تعداد جاب‌های شکست‌خورده. اگر زیاد است، ۳–۴ خطای **مکرر** را یادداشت کن (ریشهٔ مشترک).

### 1.3 — شمارش صف در دیتابیس (مخصوص queue‌های `database` — یعنی `ai` و هر queue دیگری که روی db باشد)

```bash
php artisan tinker --execute="echo 'Pending: '.Illuminate\Support\Facades\DB::table('jobs')->count().PHP_EOL; echo 'Failed: '.Illuminate\Support\Facades\DB::table('failed_jobs')->count().PHP_EOL; echo 'Reserved: '.Illuminate\Support\Facades\DB::table('jobs')->whereNotNull('reserved_at')->count().PHP_EOL;"
```

> **اگر Redis استفاده می‌شود** (برای هر queue ای که `redis` باشد) جایگزین:
>
> ```bash
> redis-cli llen queues:default
> redis-cli llen queues:ai
> redis-cli llen queues:channel-poster
> # همهٔ queueها را یکجا ببین:
> redis-cli --scan --pattern 'queues:*'
> ```

### 1.4 — ثبت‌شدن scheduler (آیا entryهای مورد انتظار هست؟)

```bash
php artisan schedule:list
```

> **خروجی‌محور:** باید entryهای کلیدی را ببینی — `channel-poster:process` (هر ۵ دقیقه)، `ai:queue-work` (هر دقیقه)، `ai:queue-flush-deferred`، `pipeline:heartbeat` (هر دقیقه)، `weather:check-alerts` (ساعتی). اگر entryها **نباشند** → مشکل در code/deploy یا `schedule:run` است.

### 1.5 — اتصال queue فعال (redis/db/sync)

```bash
php artisan config:show queue 2>/dev/null || php artisan config:show queue.default 2>/dev/null
# اگر command config:show در Laravel 10 شما نیست:
php artisan tinker --execute="echo 'default: '.config('queue.default').PHP_EOL; echo 'ai conn: '.config('ai.queue.connection').PHP_EOL; echo 'ai queue: '.config('ai.queue.queue').PHP_EOL;"
```

> **خروجی‌محور:** `default` = `sync` / `database` / `redis`؟ و connection صف AI = `database`، queue = `ai`. این را در گزارش یادداشت کن.

### 1.6 — (مخصوص این پروژه) وضعیت صف AI

```bash
php artisan ai:queue-status
```

> **خروجی‌محور:** stateهای `PENDING / QUEUED / PROCESSING / DEFERRED / RETRYING / FAILED`. هشدارهای داخلی: `QUEUED > 100` → worker فعال نیست؟ `PROCESSING کهنه > 0` → `ai:queue-recover-stale` لازم است.

---

## ⚙️ بخش ۲ — Process / Supervisor Check

> **چه چیزی چک می‌کند:** آیا فرایند worker/cron/php-fpm/mysql/redis اصلاً زنده‌اند؟ آیا OOM رخ داده؟

### 2.1 — فرایندهای queue در حال اجرا

```bash
ps aux | grep -E 'queue:work|queue:listen|ai:queue-work|schedule:run' | grep -v grep
```

> **خروجی‌محور:** چند فرایند؟ در cPanel با `QUEUE_CONNECTION=sync`، انتظار **فرایند `queue:work` دائمی برای `default`** نمی‌رود؛ ولی ممکن است لحظه‌ای `ai:queue-work` (cron دقیقه‌ای) را ببینی. اگر **هیچ‌چیز** نمی‌بینی و cron هم کار نمی‌کند → بخش ۶.

### 2.2 — وضعیت Supervisor (فقط اگر روی VPS از supervisor استفاده می‌کنی)

```bash
supervisorctl status 2>/dev/null || echo "Supervisor installed nist (cPanel shared — expected)"
```

> **خروجی‌محور:** اگر supervisor هست، همهٔ process‌ها باید `RUNNING` باشند. `STOPPED`/`FATAL` → `supervisorctl restart <name>`.

### 2.3 — زنده‌بودن PHP-FPM

```bash
systemctl status php8.2-fpm 2>/dev/null || systemctl status php-fpm 2>/dev/null || ps aux | grep -E 'php-fpm|php8.2-fpm' | grep -v grep
```

> **خروجی‌محور:** `active (running)`؟ اگر `failed`/`inactive` → `systemctl restart php8.2-fpm`.

### 2.4 — زنده‌بودن MySQL / MariaDB

```bash
systemctl status mysql 2>/dev/null || systemctl status mariadb 2>/dev/null || mysqladmin ping 2>/dev/null
```

> **خروجی‌محور:** `alive` / `active (running)`؟ اگر مرده → همهٔ جاب‌ها می‌شکنند؛ `systemctl restart mysql`.

### 2.5 — زنده‌بودن Redis (فقط اگر `QUEUE_CONNECTION=redis` یا cache در redis است)

```bash
systemctl status redis 2>/dev/null || systemctl status redis-server 2>/dev/null
redis-cli ping 2>/dev/null || echo "Redis not installed (expected on cPanel shared)"
```

> **خروجی‌محور:** `PONG` = زنده. اگر `Connection refused` → `systemctl restart redis`.

### 2.6 — فرایندهای OOM-killed (حافظه‌ای که kernel قتل داده)

```bash
dmesg 2>/dev/null | grep -iE 'oom|killed process' | tail -20
# روی cPanel بدون sudo:
dmesg 2>/dev/null | tail -30 | grep -iE 'oom|kill' || echo "dmesg not accessible (need sudo) — check /var/log/messages or cPanel"
```

> **خروجی‌محور:** اگر `Out of memory: Killed process ... php` می‌بینی → ریشه **OOM** است (بخش ۵ و ۷).

---

## 📜 بخش ۳ — Log Analysis

> **چه چیزی چک می‌کند:** آخرین خطاها/Exceptionها در لاگ اپلیکیشن، مخصوصاً خطاهای حافظه، queue و timeout.

### 3.1 — ۲۰۰ خط آخر + فیلتر خطا

```bash
tail -200 storage/logs/laravel.log | grep -iE 'error|exception|fatal|out of memory|queue|worker|stalled|timeout'
```

### 3.2 — تعداد کل Exception در لاگ جاری

```bash
grep -c 'Exception' storage/logs/laravel.log
```

### 3.3 — خطاهای حافظه (OOM / memory limit)

```bash
grep -iE 'OutOfMemory|memory limit|Allowed memory|Killed' storage/logs/laravel.log | tail -10
```

### 3.4 — خطاهای مخصوص queue/worker

```bash
grep -iE 'queue:work|worker|job failed|stalled|timeout|reserved' storage/logs/laravel.log | tail -30
```

### 3.5 — اگر لاگ حجیم است: چک rotation + لاگ دیروز

```bash
ls -lh storage/logs/
# خطاهای دیروز:
grep -i 'error' storage/logs/laravel-$(date -u -d 'yesterday' +%Y-%m-%d).log 2>/dev/null | tail -20
# چک لاگ scheduler (اگر جداست):
tail -50 storage/logs/schedule.log 2>/dev/null || echo "no separate schedule.log (normal — goes to laravel.log)"
```

> **خروجی‌محور:** ۳ Exception **مکرر** برتر را با تعداد تکرار یادداشت کن (برای بخش ۹).

---

## 🗄️ بخش ۴ — DB / Queue Table Inspection

> **چه چیزی چک می‌کند:** صف فنی `jobs` (برای queueهای `database` مثل `ai`) — backlog، جاب‌های reserved/stuck، و جزئیات `failed_jobs`.

### 4.1 — تحلیل جدول `jobs` (backlog + stuck)

```bash
php artisan tinker --execute="
\$jobs = Illuminate\Support\Facades\DB::table('jobs')->get();
echo 'Total jobs: '.\$jobs->count().PHP_EOL;
echo 'Oldest pending: '.(\$jobs->min('created_at') ?? 'none').PHP_EOL;
echo 'Newest pending: '.(\$jobs->max('created_at') ?? 'none').PHP_EOL;
echo 'Reserved (stuck): '.\$jobs->whereNotNull('reserved_at')->count().PHP_EOL;
\$stuck = \$jobs->whereNotNull('reserved_at')->where('reserved_at','<',Carbon\Carbon::now()->subMinutes(10))->count();
echo 'Stuck >10min: '.\$stuck.PHP_EOL;
"
```

> **خروجی‌محور:** اگر `Stuck >10min` > 0 → جاب‌های reserved که workerشان مرده (بخش ۷ مورد ۲). اگر `Total jobs` بسیار زیاد → backlog.

### 4.2 — ۲۰ جاب failed اخیر با exception

```bash
php artisan tinker --execute="
\$failed = Illuminate\Support\Facades\DB::table('failed_jobs')->orderByDesc('id')->limit(20)->get();
foreach (\$failed as \$f) {
    \$exc = substr(\$f->exception, 0, 200);
    echo \$f->id.' | '.\$f->failed_at.' | '.\$exc.PHP_EOL;
}"
```

### 4.3 — backlog `jobs` به‌صورت خلاصه

```bash
php artisan tinker --execute="echo 'jobs table count: '.Illuminate\Support\Facades\DB::table('jobs')->count().PHP_EOL;"
```

### 4.4 — (اگر Redis) عمق queueهای redis

```bash
redis-cli llen queues:default
redis-cli llen queues:ai
redis-cli llen queues:channel-poster
```

### 4.5 — (مخصوص این پروژه) stateهای جدول `ai_jobs`

```bash
php artisan tinker --execute="
\$c = Illuminate\Support\Facades\DB::table('ai_jobs')->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n','state');
foreach (\$c as \$s=>\$n) echo \$s.': '.\$n.PHP_EOL;
"
```

> **خروجی‌محور:** `QUEUED` بالا = worker AI فعال نیست. `PROCESSING` بالا + قدیمی = `ai:queue-recover-stale` لازم. `FAILED` بالا = dead-letter (بخش ۷ مورد ۸).

---

## 📦 بخش ۵ — Resource Check

> **چه چیزی چک می‌کند:** حافظه (OOM)، دیسک (full = لاگ/queue نمی‌نویسد)، CPU، و memory_limit PHP.

### 5.1 — حافظه

```bash
free -h
```

> **خروجی‌محور:** `available` حافظه. اگر خیلی کم (مثلاً < ۲۰۰MB) → OOM (بخش ۷ مورد ۳).

### 5.2 — دیسک

```bash
df -h /
# و دیسک دایرکتوری home (cPanel quota):
df -h /home
```

> **خروجی‌محور:** اگر `Use%` = 100% یا نزدیک → **دیسک full** (بخش ۷ مورد ۴). در cPanel quota هم چک کن.

### 5.3 — فرایندهای پرمصرف CPU/حافظه

```bash
top -bn1 | head -20
```

### 5.4 — limitهای PHP worker

```bash
ulimit -a
php -r "echo 'memory_limit: '.ini_get('memory_limit').PHP_EOL; echo 'max_execution_time: '.ini_get('max_execution_time').PHP_EOL;"
```

> **خروجی‌محور:** `memory_limit` (مثلاً 256M/512M/unlimited). جاب‌های سنگین (OCR/LLM) با memory کم → `Allowed memory size exhausted`.

---

## ⏰ بخش ۶ — Scheduler / Cron Check

> **چه چیزی چک می‌کند:** آیا `schedule:run` در crontab هست و هر دقیقه اجرا می‌شود؟ چون **کل pipeline این پروژه روی همین یک خط cron سوار است**.

### 6.1 — محتوای crontab کاربر

```bash
crontab -l
```

> **انتظار (رسمی):** **دقیقاً یک خط** مثل:
> `* * * * * cd /home/pardisa2/bots && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1`
> - اگر **نباشد** → scheduler اصلاً اجرا نمی‌شود (ریشهٔ اصلی).
> - اگر **چند خط** `schedule:run` باشد → تداخل (بخش ۷ مورد ۷).
> - cron مستقیم روی command (مثلاً `app:rss_read_translate`) = **نادرست** — حذف شود.

### 6.2 — تأیید presence خط schedule:run

```bash
grep 'schedule:run' /etc/crontab /etc/cron.d/* 2>/dev/null; crontab -l | grep 'schedule:run'
```

### 6.3 — آیا scheduler واقعاً fire می‌کند (heartbeat)

```bash
# heartbeat هر دقیقه ثبت می‌شود؛ اگر stale باشد = cron/schedule:run مرده
php artisan pipeline:status 2>/dev/null || echo "pipeline:status not available"
# یا از laگ:
tail -50 storage/logs/laravel.log | grep -iE 'schedule|heartbeat'
```

> **خروجی‌محور:** اگر heartbeat **بیش از ۱۰ دقیقه** قدیمی است → cron/schedule:run کار نمی‌کند (ریشهٔ اصلی).

### 6.4 — (اختیاری) اجرای دستی یک‌باری برای تست (امن)

```bash
php artisan schedule:run
```

> این خطایابی می‌کند که آیا entryها بدون خطا اجرا می‌شوند یا نه. خروجی را یادداشت کن.

---

## 🔍 بخش ۷ — Common Root Causes + Fixes (درخت تصمیم)

> بر اساس یافته‌های بخش‌های ۱–۶، ریشهٔ اصلی را پیدا کن و fix را اجرا کن.
> ⚠️ = دستورات خطرناک — فقط وقتی مطمئن شدی.

| # | علامت (از بخش‌های قبل) | ریشه | Fix |
|---|---|---|---|
| ۱ | بخش ۶: `schedule:run` در crontab **نیست** یا heartbeat stale | **Scheduler/cron مرده** — رایج‌ترین | خط cron را اضافه کن (cPanel → Cron Jobs) + `php artisan schedule:run` تست |
| ۲ | بخش ۴: `Stuck >10min` > 0 (جاب‌های reserved) | **Worker در وسط job مرده** → جاب‌ها reserved مانده‌اند | `php artisan queue:restart` (workerها را soft-restart می‌کند) |
| ۳ | بخش ۵/2.6: `free` کم + `dmesg` OOM + لاگ `Allowed memory` | **OOM** — PHP worker قتل شده | افزایش `memory_limit`، کاهش `--memory`، یا add swap |
| ۴ | بخش 5.2: `df` = 100% | **دیسک full** — لاگ/queue نمی‌نویسد | `rm storage/logs/laravel-*.log` (فایل‌های قدیمی) یا افزایش دیسک |
| ۵ | بخش 4.1: `jobs` count بسیار بالا + DB errors در لاگ | **DB connection pool exhausted** | کاهش تعداد worker، چک `DB_*` config |
| ۶ | بخش 2.5: `redis-cli ping` = Connection refused (اگر queue=redis) | **Redis down** | `systemctl restart redis` |
| ۷ | بخش 6.1: چند خط `schedule:run` یا cron مستقیم روی command | **تداخل cron** | فقط یک خط `schedule:run` بماند؛ cron‌های مستقیم را حذف کن |
| ۸ | بخش 1.2/4.2: یک job **مکرراً** fail می‌کند و صف را مسدود کرده (poison job) | **Poison job** | `php artisan queue:failed` → شناسایی → `php artisan queue:retry <id>` یا `php artisan queue:forget <id>` |
| ۹ | بخش 0/5.4: `php -v` نسخهٔ غلط یا opcache خراب | **PHP version/opcache** | `php -v` چک؛ `php artisan config:clear` + restart php-fpm |
| ۱۰ | بعد از deploy جدید، جاب‌ها شکست خوردند | **Deploy خراب** (کلاس job حذف/تغییر migration) | `git log --oneline -10`؛ `php artisan migrate --force`؛ rollback اگر لازم |

### دستورات fix (copy-paste)

```bash
# مورد ۱ — اضافه کردن cron schedule:run (cPanel → Cron Jobs یا SSH):
#   * * * * * cd /home/pardisa2/bots && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
# سپس تست:
php artisan schedule:run

# مورد ۲ — soft-restart workerها (جاب‌های reserved آزاد می‌شوند):
php artisan queue:restart

# مورد ۴ — پاک‌سازی لاگ‌های قدیمی (فقط فایل‌های با تاریخ، نه laravel.log جاری):
ls -lh storage/logs/laravel-*.log
# ⚠️ فقط فایل‌های قدیمی (تاریخ قدیمی) را حذف کن:
rm storage/logs/laravel-2025-*.log 2>/dev/null && echo "old logs removed"

# مورد ۸ — retry/forget جاب‌های failed:
php artisan queue:failed
# retry:
php artisan queue:retry <job-id>
# forget (حذف):
php artisan queue:forget <job-id>

# مورد ۱۰ — چک deploy + migration:
git log --oneline -10
php artisan migrate --force

# (مخصوص این پروژه) مورد AI: recover PROCESSING کهنه
php artisan ai:queue-recover-stale
# (مخصوص این پروژه) ⚠️ فقط اگر backlog جدی و مکرر است — جاب‌های pending را پاک می‌کند:
# php artisan queue:clear
```

---

## ✅ بخش ۸ — Fix + Verify

> بعد از اعمال fix (از بخش ۷)، این دستورات را بزن تا تأیید کنی.

```bash
# 1. یک جاب خشک — باید موفق/خالی باشد (نه خطا)
php artisan queue:work --once --verbose

# 2. تعداد failed کاهش یافته باشد
php artisan queue:failed

# 3. workerها در حال اجرا
ps aux | grep -E 'queue:work|ai:queue-work|schedule:run' | grep -v grep

# 4. صف AI سالم
php artisan ai:queue-status

# 5. heartbeat scheduler زنده (بعد از ۱–۲ دقیقه)
php artisan pipeline:status 2>/dev/null || tail -5 storage/logs/laravel.log | grep -i heartbeat

# 6. مانیتور ۵ دقیقه‌ای عمق صف (برای queueهای database):
watch -n 5 'php artisan tinker --execute="echo \"jobs: \".Illuminate\Support\Facades\DB::table(\"jobs\")->count().PHP_EOL;"'
```

> **معیار موفقیت:** `queue:work --once` بدون خطا + `failed` کاهش + heartbeat تازه + `ai:queue-status` بدون warning.

---

## 📋 بخش ۹ — Report Template (بعد از اجرا پر کن)

```
## Server Job Outage Report — [DATE (UTC)]

### 1. Queue Status
- Queue connection (default): [sync / database / redis]
- AI queue connection / name: [database / ai]
- Pending jobs (jobs table): [N]
- Failed jobs (failed_jobs): [N]
- Stuck/reserved >10min: [N]
- ai_jobs state summary: PENDING:[N] QUEUED:[N] PROCESSING:[N] DEFERRED:[N] RETRYING:[N] FAILED:[N]
- Worker processes running: [N] (expected: [N])

### 2. Process State
- Supervisor status: [all running / X down / not installed (cPanel)]
- PHP-FPM: [alive / dead]
- MySQL/MariaDB: [alive / dead]
- Redis (if used): [alive / dead / not used]
- OOM kills detected: [yes (count) / no]

### 3. Log Findings
- Top exception(s): [1] … (count) / [2] … (count) / [3] … (count)
- Memory errors: [yes / no]
- Queue/worker errors: [yes — sample / no]

### 4. Resources
- Memory (free/total/available): [value]
- Disk (free/total / Use%): [value]
- PHP memory_limit: [value]

### 5. Scheduler
- Cron `schedule:run` present: [yes / no / duplicate]
- Exact cron line: [paste]
- Heartbeat fresh (<10min): [yes / no]
- Last scheduled run: [timestamp]

### 6. Root Cause
[یک جمله: دلیل اصلی توقف جاب‌ها]

### 7. Fix Applied
[دستور/دستورهایی که اجرا شد]

### 8. Post-Fix Verification
- Workers running: [N]
- Pending jobs after fix: [N]
- New failed jobs (delta): [N]
- Sample job processed successfully: [yes / no]
- Heartbeat fresh after fix: [yes / no]

### 9. Notes / Follow-ups
[هر نکتهٔ دیگر، کار باز، یا اقدام بعدی]
```

---

## ⚠️ نکات ایمنی (قبل از هر fix)

1. **بکاپ قبل از `queue:clear` یا هر عمل تخریبی** — `queue:clear` جاب‌های pending را **برمی‌گرداند نه**؛ داده از دست می‌رود.
2. **فقط یک خط `schedule:run`** در crontab بماند.
3. در cPanel shared، **Supervisor/daemon دائمی ندار** — workerها cron-driven (`--stop-when-empty`) هستند؛ فرایند دائمی `queue:work` انتظار نرو.
4. بعد از هر تغییر env: `php artisan config:clear` (یا `config:cache` دوباره).
5. اگر مطمئن نیستی، **stop and report** — عملیات تخریبی بدون تأیید مالک انجام نده.
