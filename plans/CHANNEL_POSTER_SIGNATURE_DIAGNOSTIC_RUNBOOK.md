# 🩺 Runbook عیب‌یابی باگ امضا (Signature) — ربات Post to Channel

> این سند برای **ایجنت هوش مصنوعی که روی سرور پروداکشن اجرا می‌شود** نوشته شده است. هدف: عیب‌یابیِ فقط‌خواندنیِ باگ‌های امضا/ارجاع (attribution) ربات Post to Channel. هیچ فایلی تغییر نمی‌کند، هیچ migration اجرا نمی‌شود، و هیچ fix بدون تأییدِ صریحِ کاربر اجرا نمی‌شود.

---

## ۱. خلاصهٔ هدف

این runbook فقط برای **امضا و attribution** ربات Post to Channel (کانال‌پستر) است. شامل:
- امزای هر مقصد (Bale، Telegram، Eita، Soroush، Rubika)
- لینکِ منبع (source link) در انتهای پست
- رفتارِ خاصِ Eita Sajjdi-2 به‌عنوان مقصد (حالت `ATTR_LINK_ONLY`)
- رفتارِ `internal://` synthetic URL (رابطهٔ suppression)

**دامنهٔ خارج از این runbook:** booklibrary، RSS، media-queue، channel-poster-queue-send، و هر سیستمِ دیگر. به آن‌ها دست نزنید.

---

## ۲. محیط

| فیلد | مقدار |
|---|---|
| مسیر پروژه | `/home/pardisa2/bots` |
| PHP | `/usr/local/bin/php` |
| Timezone اپ | UTC (کاربر: Asia/Tehran، UTC+3:30) |
| فایل‌های کلیدی | `app/Services/ChannelPoster/SignatureAttributionEngine.php`, `app/Http/Controllers/ChannelPosterBotController.php`, `app/Services/ContentSync/ContentSyncService.php`, `app/Services/ChannelPosterQueuePublishService.php`, `app/Services/ChannelPosterBotServiceImpl.php` |
| جداول کلیدی | `channel_poster_destinations`, `channel_poster_tag_settings`, `content_sync_contents`, `content_sync_versions`, `channel_poster_queue` |

---

## ۳. سناریوهای امزایی که باید درست کار کنند

| # | سناریو | مقصد | رفتارِ مورد انتظار |
|---|---|---|---|
| 1 | **Voice + caption** (متن غیرخالی) | همه | امضا + لینکِ منبع در انتها |
| 2 | **Empty text** (بدون caption) | همه | امضا **باید** هنوز اعمال شود (باگِ رایج: حذفِ امضا روی متنِ خالی) |
| 3 | **Eita reference link + text** | همه | لینکِ منبع در انتها + امزا |
| 4 | **Eita Sajjdi-2 as DESTINATION, `ATTR_LINK_ONLY`** | Eita Sajjdi-2 | امزای **مقصد** suppress و **با لینکِ منبع جایگزین** شود. id کانالِ Sajjdi-2 **نباید** اضافه شود. |
| 5 | **Synthetic `internal://` source URL** | همه | Attribution (لینکِ منبع) **suppress** شود. امزا **باید** اعمال شود. |

---

## ۴. دستورات تشخیصی (کپی-پیست‌ریدِی)

> ⚠️ همهٔ دستورات فقط‌خواندنی هستند. هیچ‌کدام state را تغییر نمی‌دهند. اگر دستوری `⚠️ MUTATES` دارد، آن را اجرا نکنید.

### بخش ۱ — وضعیت scheduler و heartbeat (sanity)

```bash
cd /home/pardisa2/bots
/usr/local/bin/php artisan pipeline:status | head -10
```
**انتظار:** `Scheduler heartbeat: OK` با age < 5 دقیقه.
**اگر STALE بود:** همین‌جا توقف کنید و گزارش دهید که cron دوباره مرده است. ادامه ندهید.

### بخش ۲ — پیدا کردن commandهای channel-poster

```bash
/usr/local/bin/php artisan list | grep -iE 'channel|poster|sync'
/usr/local/bin/php artisan schedule:list | grep -iE 'channel|poster|sync'
```
**تفسیر:** ببینید کدام commandها زمان‌بندی شده‌اند و interval هرکدام چقدر است.

### بخش ۳ — بررسی جدول `content_sync_contents`

```bash
/usr/local/bin/php artisan tinker --execute="
use Illuminate\Support\Facades\DB;
echo '=== schema ===' . PHP_EOL;
print_r(\Illuminate\Support\Facades\Schema::getColumnListing('content_sync_contents'));
echo PHP_EOL . '=== last 20 rows (id, content_type, source_url, created_at) ===' . PHP_EOL;
\$rows = DB::table('content_sync_contents')->orderByDesc('updated_at')->limit(20)->get(['id','content_type','source_url','created_at','updated_at']);
foreach (\$rows as \$r) {
    \$src = \$r->source_url ?? 'NULL';
    if (strlen(\$src) > 60) \$src = substr(\$src, 0, 60) . '…';
    echo \$r->id . ' | ' . \$r->content_type . ' | ' . \$src . ' | ' . \$r->created_at . PHP_EOL;
}
echo PHP_EOL . '=== content_type distribution ===' . PHP_EOL;
\$s = DB::table('content_sync_contents')->selectRaw('content_type, count(*) as n')->groupBy('content_type')->pluck('n','content_type');
foreach (\$s as \$k => \$v) echo \$k . ': ' . \$v . PHP_EOL;
echo PHP_EOL . '=== source_url NULL vs set ===' . PHP_EOL;
echo 'NULL: ' . DB::table('content_sync_contents')->whereNull('source_url')->count() . PHP_EOL;
echo 'set:  ' . DB::table('content_sync_contents')->whereNotNull('source_url')->count() . PHP_EOL;
echo 'internal:// (synthetic): ' . DB::table('content_sync_contents')->where('source_url','like','internal://%')->count() . PHP_EOL;
"
```
**تفسیر:**
- اگر تعداد زیادی `source_url = NULL` دارید، یعنی بعضی از پست‌ها بدون لینکِ منبع ثبت شده‌اند.
- اگر تعداد `internal://` زیاد است، یعنی media بدون لینکِ خارجیِ واقعی هستند (synthetic). این‌ها باید attributionشان suppress شود.

### بخش ۴ — بررسی `content_sync_versions` (per-destination)

```bash
/usr/local/bin/php artisan tinker --execute="
use Illuminate\Support\Facades\DB;
echo '=== last 20 versions (content_id, destination_id, publish_status, link_status, post_url) ===' . PHP_EOL;
\$rows = DB::table('content_sync_versions')->orderByDesc('updated_at')->limit(20)->get(['id','content_id','destination_id','publish_status','link_status','post_url','updated_at']);
foreach (\$rows as \$r) {
    \$pu = \$r->post_url ?? 'NULL';
    if (strlen(\$pu) > 50) \$pu = substr(\$pu, 0, 50) . '…';
    echo \$r->id . ' | content=' . \$r->content_id . ' | dest=' . \$r->destination_id . ' | ' . \$r->publish_status . ' | ' . \$r->link_status . ' | ' . \$pu . PHP_EOL;
}
echo PHP_EOL . '=== publish_status distribution ===' . PHP_EOL;
\$s = DB::table('content_sync_versions')->selectRaw('publish_status, count(*) as n')->groupBy('publish_status')->pluck('n','publish_status');
foreach (\$s as \$k => \$v) echo \$k . ': ' . \$v . PHP_EOL;
echo PHP_EOL . '=== ⚠️ rows where publish_status=failed OR post_url IS NULL (last 20) ===' . PHP_EOL;
\$rows = DB::table('content_sync_versions')->where(fn(\$q) => \$q->where('publish_status','failed')->orWhereNull('post_url'))->orderByDesc('updated_at')->limit(20)->get(['id','content_id','destination_id','publish_status','post_url','updated_at']);
foreach (\$rows as \$r) {
    \$pu = \$r->post_url ?? 'NULL';
    echo \$r->id . ' | content=' . \$r->content_id . ' | dest=' . \$r->destination_id . ' | ' . \$r->publish_status . ' | ' . \$pu . ' | ' . \$r->updated_at . PHP_EOL;
}
"
```
**تفسیر:**
- اگر `publish_status=failed` دارید، ببینید کدام مقصد (destination_id) مشکل دارد.
- اگر `post_url IS NULL` برای `publish_status=published` دارید، یعنی پست ارسال شده ولی لینکش ثبت نشده — مشکلِ RAG/attribution.

### بخش ۵ — بررسی `channel_poster_destinations` + `channel_poster_tag_settings`

```bash
/usr/local/bin/php artisan tinker --execute="
use Illuminate\Support\Facades\DB;
echo '=== channel_poster_destinations (id, platform, signature_type, signature_enabled, last 20) ===' . PHP_EOL;
\$cols = \Illuminate\Support\Facades\Schema::getColumnListing('channel_poster_destinations');
print_r(\$cols);
echo PHP_EOL;
\$rows = DB::table('channel_poster_destinations')->orderByDesc('id')->limit(20)->get();
foreach (\$rows as \$r) {
    \$sig = method_exists(\$r, 'signature_type') ? \$r->signature_type : '?';
    \$en  = method_exists(\$r, 'signature_enabled') ? \$r->signature_enabled : '?';
    echo \$r->id . ' | ' . \$r->platform . ' | sig_type=' . \$sig . ' | sig_enabled=' . \$en . PHP_EOL;
}
echo PHP_EOL . '=== channel_poster_tag_settings (last 20) ===' . PHP_EOL;
\$cols2 = \Illuminate\Support\Facades\Schema::getColumnListing('channel_poster_tag_settings');
print_r(\$cols2);
echo PHP_EOL;
\$rows2 = DB::table('channel_poster_tag_settings')->orderByDesc('id')->limit(20)->get();
foreach (\$rows2 as \$r) {
    \$arr = \$r->toArray();
    \$line = \$r->id;
    foreach (['bot_id','tag','signature_enabled','signature_type'] as \$k) {
        if (isset(\$arr[\$k])) \$line .= ' | ' . \$k . '=' . \$arr[\$k];
    }
    echo \$line . PHP_EOL;
}
"
```
**تفسیر:**
- `signature_type` که `link_only` یا مشابه دارد → مقصدِ Sajjdi-2-style.
- `signature_enabled=0` → امزا برای آن مقصد غیرفعال است (ممکن است علتِ «امزای گم‌شده» باشد).

### بخش ۶ — تریس یک پستِ معیوب (webhook → publish)

یک `content_sync_contents.id` که مشکوک است انتخاب کنید (از بخش ۴). سپس:

```bash
# با جایگذاری <CONTENT_ID> با idِ واقعی:
CONTENT_ID=<CONTENT_ID>
/usr/local/bin/php artisan tinker --execute="
\$cid = (int) \$argv[1] ?? 0;
if (!\$cid) { echo 'pass content id via --' . PHP_EOL; exit; }
\$content = \App\Models\ContentSyncContent::find(\$cid);
if (!\$content) { echo 'not found' . PHP_EOL; exit; }
echo 'content_id=' . \$content->id . PHP_EOL;
echo 'content_type=' . \$content->content_type . PHP_EOL;
echo 'source_url=' . (\$content->source_url ?? 'NULL') . PHP_EOL;
echo 'media_path=' . (\$content->media_path ?? 'NULL') . PHP_EOL;
echo 'caption=' . substr((string)(\$content->caption ?? ''), 0, 200) . PHP_EOL;
echo PHP_EOL . '=== versions for this content ===' . PHP_EOL;
foreach (\$content->versions as \$v) {
    \$dest = \$v->destination;
    echo 'dest_id=' . \$v->destination_id . ' | platform=' . (\$dest?->platform ?? '?') . ' | publish_status=' . \$v->publish_status . ' | link_status=' . \$v->link_status . ' | post_url=' . (\$v->post_url ?? 'NULL') . PHP_EOL;
}
" \$CONTENT_ID
```
> ⚠️ اگر بخواهید داخل `SignatureAttributionEngine::renderForDestination()` یک `Log::info()` موقت برای دیدنِ خروجیِ engine اضافه کنید، **اجرا نکنید** — فقط پیشنهاد بدهید.

### بخش ۷ — لاگ‌های مرتبط

```bash
tail -1000 storage/logs/laravel.log | grep -iE 'signature|attribution|renderForDestination|ContentSync|channel.?poster' | tail -60
```
**تفسیر:**
- `signature_applied=false` → engine امزا اعمال نکرده (ممکن است `signature_enabled=0` یا bug در engine).
- `attribution_applied=true` روی `internal://` → **باگ** (باید suppress شود).
- `parse_error` / `parse_mode` error → مشکل در ساختارِ متن.

### بخش ۸ — تست دستی read-only (اختیاری)

```bash
/usr/local/bin/php artisan tinker --execute="
// با جایگذاری مقادیر واقعی:
\$botId = 1; // مثال
\$tagKey = 'default';
\$contentType = 'text'; // یا 'media'
\$baseText = 'نمونه متن';
\$signatureEnabled = true;
\$frozenSelection = null;
\$attributionMode = 'signed'; // یا 'link_only' یا 'none'
\$content = \App\Models\ContentSyncContent::find(1); // مثال
\$destination = \App\Models\ChannelPosterDestination::find(1); // مثال

\$engine = app(\App\Services\ChannelPoster\SignatureAttributionEngine::class);
\$out = \$engine->renderForDestination(\$botId, \$tagKey, \$destination, \$contentType, \$baseText, \$signatureEnabled, \$frozenSelection, \$attributionMode, \$content);
print_r(\$out);
"
```
**تفسیر:** خروجی باید شامل `text`, `parse_mode`, `button`, `signature_applied`, `attribution_applied`, `signature_replaced` باشد. هر فیلد را با سناریوی بخش ۳ مقایسه کنید.

---

## ۵. درخت تصمیم (Decision tree)

| Symptom | محتمل‌ترین code path | اول ببینید |
|---|---|---|
| امزا روی **empty text** گم می‌شود | `SignatureAttributionEngine::renderForDestination()` — شاخهٔ empty base | §۸: engine با `baseText=''` خروجی می‌دهد؟ `signature_applied` چقدر است؟ |
| **Sajjdi-2** id کانالِ خودش را نشان می‌دهد | `renderForDestination()` — منطقِ `ATTR_LINK_ONLY` / `signature_replaced` | §۵: `signature_type` مقصد Sajjdi-2 چقدر است؟ §۸: `signature_replaced=true` است؟ |
| `internal://` به‌صورت لینکِ قابل‌دیدن leak می‌شود | `isSyntheticSourceUrl()` — guard فعال نیست؟ | §۳: تعداد `internal://` چقدر است؟ §۷: لاگِ `attribution_applied=true` روی `internal://`؟ |
| **Double attribution** روی Eita (لینکِ منبع دو بار) | `ContentSyncService::publishImmediate()` — `$rendered['text']` که attribution دارد به‌عنوان suffix دوباره پاس داده می‌شود | §۶: تریس یک پستِ Eita؛ §۷: لاگِ `publishChunks` |
| امزا روی **voice caption** گم می‌شود | `renderForDestination()` — شاخهٔ media | §۸: engine با `contentType='media'` و `baseText=<caption>` خروجی می‌دهد؟ |
| `post_url IS NULL` برای `publish_status=published` | `ContentSyncService::upsertVersion()` — writeback انجام نشده | §۴: کدام destination_id؟ §۶: تریس آن content |

---

## ۶. پیشنهاد fix (بدون اجرا — فقط پیشنهاد)

> ⚠️ هیچ‌کدام از این‌ها را اجرا نکنید. فقط پیشنهاد بدهید.

| Symptom | فایل + خط | تغییر پیشنهادی |
|---|---|---|
| امزا روی empty text گم | `app/Services/ChannelPoster/SignatureAttributionEngine.php` (خط ~54) | در شاخهٔ empty base، امزا را **حتماً** append کنید (حذفِ شرطیِ `if ($baseText)` دورِ امزا) |
| Sajjdi-2 id خودش را نشان می‌دهد | `app/Services/ChannelPoster/SignatureAttributionEngine.php` (منطقِ `signature_replaced`) | وقتی `attributionMode='link_only'` و مقصد Eita است، امزای مقصد را **کاملاً** suppress و فقط source link را append کنید |
| `internal://` leak | `app/Services/ChannelPoster/SignatureAttributionEngine.php` (`isSyntheticSourceUrl()`) | اطمینان حاصل کنید که `isSyntheticSourceUrl()` قبل از attribution check صدا زده می‌شود و `attribution_applied=false` برمی‌گردد |
| Double attribution روی Eita | `app/Services/ContentSync/ContentSyncService.php` (`publishImmediate()`) | به‌جای `$rendered['text']`، `[$finalText]` را به‌عنوان chunk array و `''` را به‌عنوان suffix به `publishChunks()` بدهید |
| امزا روی voice caption گم | `app/Services/ChannelPoster/SignatureAttributionEngine.php` (شاخهٔ media) | مطمئن شوید که `baseText` (caption) در شاخهٔ media به‌درستی به engine پاس داده می‌شود و امزا روی آن append می‌شود |
| `post_url IS NULL` برای published | `app/Services/ContentSync/ContentSyncService.php` (`upsertVersion()`) | بررسی کنید که `upsertVersion()` بعد از publish موفق، `post_url` را از response استخراج و ذخیره می‌کند |

---

## ۷. خلاصهٔ اجرایی (قالبِ گزارش‌دهی)

بعد از اجرای بخش‌های ۱–۸، این قالب را پر کنید و به کاربر بفرستید:

```
## خلاصهٔ عیب‌یابی امزای channel-poster

- Heartbeat: OK / STALE
- سناریوی باگ: [کدام از ۵ سناریوی بخش ۳]
- مقصدِ مشکوک: [platform + destination_id]
- content_id نمونه: [id]
- root cause (از درخت تصمیم): [کدام code path]
- پیشنهاد fix: [فایل + خط + تغییر]
- آیا نیاز به retry انبوه هست؟ [بله/خیر + دلیل]
```

---

## ۸. محدودیت‌ها + چک‌لیست خروجی

**محدودیت‌ها (read-only):**
- ❌ نه migration، نه `php artisan migrate`
- ❌ نه `cache:clear` / `config:clear` / `route:clear` بدون تأییدِ صریحِ کاربر
- ❌ نه دست زدن به booklibrary، RSS، media-queue، یا سیستم‌های دیگر
- ❌ نه `Log::info()` موقت در کد (فقط پیشنهاد بدهید)
- ⚠️ `tinker --execute` که فقط `SELECT`/`find`/`print_r` است → OK. هر `UPDATE`/`INSERT`/`DELETE` → **اجرا نکنید**

**چک‌لیست خروجی (پر کنید قبل از گزارش‌دهی):**

- [ ] Heartbeat OK / STALE
- [ ] تعداد `content_sync_contents` با `source_url=NULL`
- [ ] تعداد `content_sync_contents` با `source_url=internal://`
- [ ] تعداد `content_sync_versions` با `publish_status=failed`
- [ ] تعداد `content_sync_versions` با `post_url=NULL` و `publish_status=published`
- [ ] سناریوی باگ (کدام از ۵)
- [ ] مقصدِ مشکوک (platform + destination_id)
- [ ] content_id نمونه برای تریس
- [ ] root cause (code path)
- [ ] پیشنهاد fix (فایل + خط + تغییر)
- [ ] آیا retry انبوه لازم است؟

---

**تهیه‌کننده:** ایجنت (این runbook)
**تاریخ:** 2026-12-13 (UTC)
**نسخه:** 1.0
**دامنه:** فقط امزا/attribution channel-poster — نه booklibrary، نه RSS، نه media-queue
