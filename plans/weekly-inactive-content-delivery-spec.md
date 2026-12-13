# Weekly Inactive Content Delivery — Implementation Spec

> **For agentic workers:** This is an **IMPLEMENTATION SPEC** (design + exact diffs). It is
> NOT code to be written here — the executor applies the precise before/after changes below.
> Each file change is self-contained and ordered so a single engineer can apply them top to bottom.

**Goal:** Change the existing hourly book-library content-delivery job (`content:deliver-hourly` /
`ScheduleContentDelivery`) so it runs **once per week** and targets **only inactive users
(7+ days)**, while **keeping** the `📭` "no content" message on that same weekly cadence.

**Scope:** Focused change to the existing command only. **Do NOT** create a new command.
**Do NOT** touch `ScheduleBookPublishing`, `audio:test-report`, `BroadcastWeeklyReport`, or
`ContentBroadcastJob`.

---

## 1. Summary of intended behavior change (before → after)

| Aspect | Before | After |
|---|---|---|
| **Cadence** | Hourly (`->hourly()`) | Weekly — Sunday 05:30 UTC (= 09:00 Asia/Tehran) via `->weeklyOn(0, '05:30')` |
| **Audience** | ALL book-library users with `last_position > 0` | Only users whose `content_user_progress.updated_at` is **> 7 days** in the past (per category) |
| **Hourly "cooldown" gate** | Skip if `updated_at > now()->subHour()` | **Removed** — replaced by the weekly inactivity filter (single source of truth) |
| **Real audio delivery** | Hourly, to anyone with a next item | Weekly, to inactive users who still have a next item in queue |
| **`📭` no-content message** | Hourly, to users with no next item | Weekly, to inactive users with no next item (queue exhausted) — **behavior otherwise unchanged** |
| **Admin notification** | Sent on every `📭` | **Unchanged** (still sent on every `📭`) |
| **Bot scoping** | `endpoint_id in content_endpoint_ids` (book-library) | **Unchanged** |
| **CLI options** | `--dry-run`, `--bot-id`, `--category-id` | **Unchanged** (all still work; inactivity filter still applies) |

**Net user-facing effect:** a book-library user who has not received a delivered file for
7+ days gets **at most one** outreach per week — either the next queued audio (if their queue
still has items) or the `📭` "no content" nudge (if their queue is exhausted).

---

## 2. The inactivity definition

**Source of truth (single):** `content_user_progress.updated_at`.

- `updated_at` is the Eloquent timestamp last written by
  [`ContentQueueServiceImpl::advanceProgress()`](app/Services/ContentQueueServiceImpl.php:91) — i.e.
  **the last time the bot delivered a file to that user in that category**.
- **It is a *bot-initiated* timestamp, NOT a user-activity timestamp.** This is the single most
  important caveat for the whole change (see §5 Risks).

**"Inactive" definition (per category):**
`content_user_progress.updated_at < now()->subDays(7)` — i.e. **strictly more than 7 days** since
the last bot delivery in that category.

- The 7-day window is **configurable**: `config('book_library.inactive_days', 7)`.
- **`updated_at` NULL** is treated as **active / skip** (not "inactive"). Rationale:
  `updated_at` is nullable in the schema; NULL can mean "row exists but never delivered / reset."
  Treating NULL as inactive would blast the `📭` message to users who were never actually
  delivered anything (a spurious "no content" for a brand-new row). Skipping NULL is the safe,
  non-spammy default. (The audience filter already requires `last_position > 0`, so a truly
  brand-new user is excluded anyway.)

---

## 3. Feedback-loop analysis (the critical nuance)

There are **two** delivery paths, and they differ in whether they refresh `updated_at`:

| Path | Code | Refreshes `updated_at`? |
|---|---|---|
| **Real delivery** | [`advanceProgress()`](app/Services/ContentQueueServiceImpl.php:91) → `updateOrCreate` | **YES** — the row is written, so `updated_at` refreshes |
| **`📭` no-content** | [`notifyNoContent()`](app/Console/Commands/ScheduleContentDelivery.php:125) → only `BotHelper::sendMessageByChatId` | **NO** — it never writes `content_user_progress` |

**Consequences (confirmed safe):**

1. **Real delivery self-silences for 7 days (correct & desired).** Once a real file is delivered,
   `updated_at` refreshes → the user looks "active" for the next 7 days → not re-messaged.
   A user with a **full, un-exhausted queue** therefore gets one audio per week, in order —
   exactly the intended weekly cadence. They are **not starved**: as long as `getNextItemForUser()`
   returns an item, they receive it on the weekly run.

2. **`📭` does NOT self-silence (re-notify weekly, also correct).** Because
   `notifyNoContent()` never touches the row, an **inactive, queue-exhausted** user keeps
   `updated_at` stale → they remain "inactive" → they get the `📭` nudge **every week** until
   either (a) new content is published into their queue, or (b) a real delivery occurs. This is the
   desired "keep reminding" behavior, not an accidental loop that starves anyone.

3. **No accidental starvation of users who DO need content.** The filter is based only on
   `updated_at` (last delivery). A user with a long full queue who simply hasn't been delivered to
   in 7 days **will** be selected (inactive) and **will** receive the next queued item, because
   `getNextItemForUser()` is still called and returns the item. Inactivity + "queue has content"
   ⇒ real content is sent. Inactivity + "queue empty" ⇒ `📭` is sent. The two branches are
   cleanly distinguished by the existing `if (!$nextItem)` check at
   [`ScheduleContentDelivery.php:87`](app/Console/Commands/ScheduleContentDelivery.php:87).

**Bottom line:** the feedback loop is **safe**. It cannot starve a user with pending content, and
it cannot over-spam an actively-served user.

---

## 4. Exact file-by-file changes

### 4.1 `config/book_library.php` — add the configurable window

Add a single key (place at the top of the returned array). **Before** (top of file):

```php
return [
    // ... existing plans etc.
];
```

**After** (add one line, do not disturb existing keys):

```php
return [
    // How many days without a bot delivery before a user counts as "inactive"
    // for the weekly content:deliver-hourly job (targeting + 📭 nudge).
    'inactive_days' => 7,

    // ... existing keys (plans, etc.) ...
];
```

> This file already exists (plans etc. at
> [`config/book_library.php`](config/book_library.php:1)). The executor only **adds** the
> `inactive_days` key.

### 4.2 `app/Console/Kernel.php` — weekly schedule

**Before** ([`app/Console/Kernel.php:174`](app/Console/Kernel.php:174)):

```php
// ارسال ساعتی محتوای کتابخانه (پادکست) به کاربرانی که در صف هستند
$schedule->command(ScheduleContentDelivery::class)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();
```

**After:**

```php
// ارسال هفتگی محتوای کتابخانه (پادکست) فقط به کاربران غیرفعال (۷+ روز بدون دریافت)
// شنبه/یکشنبه ۰۵:۳۰ UTC = ۰۹:۰۰ تهران
$schedule->command(ScheduleContentDelivery::class)
    ->weeklyOn(0, '05:30')
    ->withoutOverlapping()
    ->onOneServer();
```

**Why `weeklyOn(0, '05:30')`:**
- `0` = Sunday. 05:30 UTC = **09:00 Asia/Tehran** (UTC+3:30), matching the user's stated intent
  ("Sunday 05:30 UTC = 09:00 Tehran"). A mid-morning slot avoids peak-traffic API windows and
  keeps admin `📭` alerts in a reviewable window.
- **Keep** `->withoutOverlapping()` (prevents a second concurrent run) and `->onOneServer()`
  (prevents multi-server double execution). Both remain correct for a weekly job.

### 4.3 `app/Console/Commands/ScheduleContentDelivery.php` — audience filter + gate

Three edits in this one file. Apply in order.

#### Edit A — add the config read (near the top of `handle()`)

**Before** ([`app/Console/Commands/ScheduleContentDelivery.php:43`](app/Console/Commands/ScheduleContentDelivery.php:43)):

```php
        $specificCategoryId = $this->option('category-id');
        $totalDelivered = 0;
```

**After:**

```php
        $specificCategoryId = $this->option('category-id');
        $inactiveDays = (int) config('book_library.inactive_days', 7);
        $totalDelivered = 0;
```

#### Edit B — replace the hourly gate with the inactivity filter

**Before** ([`app/Console/Commands/ScheduleContentDelivery.php:79`](app/Console/Commands/ScheduleContentDelivery.php:79)):

```php
                    // چک کردن اینکه آخرین ارسال حداقل ۱ ساعت گذشته
                    if ($progress->updated_at && $progress->updated_at->gt(now()->subHour())) {
                        continue;
                    }
```

**After:**

```php
                    // دروازه هفتگی: فقط کاربرانی که ۷+ روز (پیکربنده) محتوایی دریافت نکرده‌اند.
                    // تنها منبع‌حقیقتِ «غیرفعال بودن» همین فیلتر روی updated_at است؛
                    // دروازه‌ی ساعتی قدیمی (subHour) حذف شد تا منطق تکراری نداشته باشیم.
                    if (!$progress->updated_at) {
                        // NULL = هنوز ارسال نشده؛ به‌عنوان فعال در نظر گرفته و رد می‌شود
                        continue;
                    }
                    if ($progress->updated_at->gt(now()->subDays($inactiveDays))) {
                        continue; // هنوز فعال (کمتر از N روز از آخرین ارسال)
                    }
```

**Why this is the single source of truth:** the audience query (Edit C) is intentionally **not**
changed to a SQL `where('updated_at', '<', ...)`. Eloquent's `updated_at` is a **Carbon** object on
the model, and the existing code already compares it in PHP (the old `subHour` gate did exactly
that). Keeping the inactivity decision in one PHP block (Edit B) avoids duplicating the threshold
logic across SQL and PHP and guarantees the two can't drift. `now()->subDays($inactiveDays)` is
the cleanest equivalent of `updated_at < now()->subDays(7)`.

> **NULL handling note:** the `!$progress->updated_at` continue makes NULL → skip, consistent
> with §2. If the team later wants NULL rows to be treated as inactive, it is a one-line flip —
> but the safe default is to skip them.

#### Edit C — (optional) tighten the audience query to reduce PHP work

The audience query at
[`app/Console/Commands/ScheduleContentDelivery.php:67`](app/Console/Commands/ScheduleContentDelivery.php:67)
**may be left unchanged** (the PHP gate in Edit B does all the filtering). For efficiency on large
tables, you may additionally add the SQL predicate so fewer rows are hydrated:

**After (optional perf only — behavior is identical because Edit B is the gate):**

```php
                $progressRecords = ContentUserProgress::where('category_id', $category->id)
                    ->where('bot_id', $botId)
                    ->where('last_position', '>', 0)
                    ->where('updated_at', '<', now()->subDays($inactiveDays))
                    ->whereNotNull('updated_at')
                    ->with('botUser')
                    ->get();
```

> **Decision (binding for this spec):** Keep Edit C **optional**. The **required** change is Edit B
> (single source of truth). If Edit C is applied, it must use the **same** `now()->subDays($inactiveDays)`
> expression so it can't diverge from Edit B. If there is any doubt, **skip Edit C** and rely on Edit B.

#### Edit D — update the log string (cosmetic, optional but recommended)

**Before** ([`app/Console/Commands/ScheduleContentDelivery.php:28`](app/Console/Commands/ScheduleContentDelivery.php:28)):

```php
        $this->info('📦 [ContentDelivery] Starting hourly delivery...');
```

**After:**

```php
        $this->info('📦 [ContentDelivery] Starting weekly delivery to inactive users...');
```

---

## 5. What we are NOT changing

- **No new command.** Only `ScheduleContentDelivery` (`content:deliver-hourly`) is modified.
- **`endpoint_id` scoping** (`content_endpoint_ids`, default `['book-library']`) at
  [`app/Console/Commands/ScheduleContentDelivery.php:30`](app/Console/Commands/ScheduleContentDelivery.php:30)
  is **unchanged** → other bots' users are never touched.
- **CLI options** `--dry-run`, `--bot-id`, `--category-id` are **unchanged**. `--dry-run` still
  prints the "Would deliver" line and sends nothing; the inactivity filter still applies under
  dry-run (it's read before delivery), so dry-run accurately previews the weekly audience.
- **`getNextItemForUser()`** and **`advanceProgress()`** are **unchanged**.
- **`notifyNoContent()`** and **`notifyAdmins()`** are **unchanged** — same `📭` copy, same
  per-user admin alert. (See §6 for the recommended-but-optional admin-throttle.)
- **`ScheduleBookPublishing`, `audio:test-report`, `BroadcastWeeklyReport`, `ContentBroadcastJob`,**
  and all other `Kernel` schedules are **untouched**.
- **No schema migration.** We deliberately do NOT add a `last_active_at` column in this change
  (see §8 for the recommended future work).

---

## 6. The `📭` weekly message + admin notification

- **`📭` stays on the weekly cadence.** `notifyNoContent()` still fires whenever an **inactive**
  user has **no next item** (queue exhausted). Because the job now runs weekly, the `📭` is sent
  at most once per week per such user.
- **Admin notification behavior: unchanged by default.** `notifyAdmins()` is still called on every
  `📭`, exactly as today.

**Recommended (NOT required) follow-up — admin-throttle:** today each `📭` sends an admin alert.
On a weekly run this is low-volume (only inactive, queue-exhausted users), so leaving it as-is is
acceptable. If the team later finds it noisy, the **optional** change is to aggregate: collect the
`📭`-affected `(bot, user, category)` tuples during the run and send **one** summary admin message
at the end instead of one per user. This is explicitly **out of scope** for the required change and
must not be done unless requested.

---

## 7. Edge cases (each must be covered by a test)

| # | Scenario | Expected behavior | Where it's handled |
|---|---|---|---|
| E1 | **User active in category A, inactive in category B** | Because the loop is **per-category**, the user is messaged for **B** (inactive) but **not** for **A** (active). Per-category inactivity is the intended semantics. | Edit B (per-row, per-category `updated_at`) |
| E2 | **User with a long, full queue** who hasn't been delivered in 7+ days | Selected as inactive → `getNextItemForUser()` returns the next item → **real content delivered** (not `📭`). Not starved. | Edit B + existing `if (!$nextItem)` branch |
| E3 | **Brand-new user** (`updated_at` recent, e.g. created today) | `updated_at` recent → **active** → skipped. | Edit B |
| E4 | **`updated_at` NULL** | Skipped (treated as active / never-delivered). No spurious `📭`. | Edit B (`!$progress->updated_at` continue) |
| E5 | **`updated_at` exactly 7 days ago** | `gt(now()->subDays(7))` is false at exactly the boundary → **treated as inactive** (inclusive at the boundary). Acceptable; the window is "≥ 7 days". | Edit B |
| E6 | **`--dry-run`** | Inactivity filter still applied; nothing sent; "Would deliver" printed only for inactive users with a next item. | Edit A + Edit B |
| E7 | **`--bot-id` / `--category-id`** | Scoping still applied; inactivity filter still applied within that scope. | unchanged options + Edit B |

---

## 8. Test plan

### 8.1 Existing tests — impact check

- There is **no existing test** that directly executes the `content:deliver-hourly` command
  (searched `tests/` for `ScheduleContentDelivery` / `deliver-hourly` / `content:deliver` —
  the only matches were unrelated `ContentDeliveryService` interface mocks in
  [`tests/Feature/BookLibrary/`](tests/Feature/BookLibrary/)). **No existing test to update.**
- `tests/Unit/ContentBroadcastJobScopingTest.php` covers the **manual** broadcast job, which is
  out of scope — leave untouched.

### 8.2 New tests to add (create `tests/Feature/BookLibrary/ScheduleContentDeliveryWeeklyTest.php`)

Use the existing BookLibrary feature-test harness (see
[`tests/Feature/BookLibrary/PlanApprovalNotificationTest.php`](tests/Feature/BookLibrary/PlanApprovalNotificationTest.php)
for the pattern of binding `ContentQueueService` / `ContentDeliveryService` mocks).
Mock `Bot`, `ContentCategory`, `ContentUserProgress`, `BotUsers` fixtures.

**Test 1 — Weekly cadence in Kernel:**
- Assert the schedule entry for `ScheduleContentDelivery` is `weeklyOn(0, '05:30')` (not `hourly`).
  (e.g. inspect `app(Schedule::class)` events, or assert the event's cron is `30 5 * * 0`.)

**Test 2 — Inactive user with a next item → real delivery:**
- Seed a progress row with `updated_at = now()->subDays(8)`, `last_position > 0`; queue has a next item.
- Run `php artisan content:deliver-hourly`.
- Assert `ContentDeliveryService::deliverNextInCategory` **was called** and `advanceProgress` **was called**.

**Test 3 — Active user (recent `updated_at`) → skipped:**
- Seed `updated_at = now()->subDay()`, `last_position > 0`, next item exists.
- Run the command.
- Assert **no** delivery and **no** `📭` (both `deliverNextInCategory` and `sendMessageByChatId` not called).

**Test 4 — Inactive user with exhausted queue → `📭` sent:**
- Seed `updated_at = now()->subDays(8)`, `last_position` at max (no next item).
- Run the command.
- Assert `📭` message **was sent** (spy on `BotHelper::sendMessageByChatId`) and admin notify path executed.

**Test 5 — NULL `updated_at` → skipped:**
- Seed a row with `updated_at = null`, `last_position > 0`.
- Run the command.
- Assert **no** delivery and **no** `📭`.

**Test 6 — Per-category inactivity (E1):**
- Same user, two categories: A `updated_at` recent, B `updated_at` 8 days.
- Run the command.
- Assert delivery/`📭` happens **only** for category B.

**Test 7 — Configurable window:**
- Set `config(['book_library.inactive_days' => 3])`.
- Seed `updated_at = now()->subDays(4)` (inactive at 3-day window) and another at `now()->subDays(2)` (active).
- Run the command.
- Assert only the 4-day-old row is targeted.

**Test 8 — Dry-run respects inactivity:**
- Seed inactive + next item; run with `--dry-run`.
- Assert "Would deliver" printed, but `deliverNextInCategory` **not** called and no message sent.

**Test 9 — Option scoping still works (E7):**
- Run with `--bot-id` for a non-matching bot → assert nothing sent.
- Run with `--category-id` for a matching category → assert only that category processed.

> Each test asserts the **single source of truth** is `updated_at` (no residual `subHour()` logic).

---

## 9. Risks & assumptions

1. **Bot-initiated timestamp (main limitation).** `content_user_progress.updated_at` reflects the
   **last bot delivery**, not real user activity.
   - (a) A user who is actively opening the bot but for whom the bot hasn't delivered a new file
     still looks "inactive" and will be messaged. **Acceptable for this fix** — the outreach is at
     most once per week, and if they have content it's genuinely useful; if not, it's a `📭` nudge.
   - (b) **Recommended future work (NOT required now):** add a true `last_active_at` column on
     `content_user_progress` (or `bot_users`), updated by user-initiated actions (e.g. tapping
     "next", opening the reader at
     [`BookLibraryReaderController`](app/Http/Controllers/BookLibraryReaderController.php:1310)).
     The inactivity gate in Edit B would then key off `last_active_at` instead of `updated_at`.
     This is a separate, later change and must **not** be bundled here.

2. **`📭` re-notifies weekly for permanently-exhausted users.** Because `notifyNoContent()` doesn't
   refresh `updated_at`, an exhausted user gets `📭` every week until new content lands. This is the
   **intended** "keep reminding" behavior. If it becomes noisy, apply the optional admin-throttle
   (§6) — out of scope now.

3. **NULL `updated_at` semantics.** Treated as skip. If the product owner prefers NULL = inactive,
   that's a one-line flip in Edit B — but the safe default (skip) is specified here.

4. **Timezone.** `weeklyOn(0, '05:30')` is interpreted in the app's `APP_TIMEZONE`. The codebase is
   operated in Asia/Tehran; **confirm** `APP_TIMEZONE` in `.env`/`config/app.php`. If the app runs in
   UTC, 05:30 UTC = 09:00 Tehran as intended; if the app runs in Tehran time, use `->weeklyOn(0, '09:00')`
   (local) instead. **Verify at implementation time** and pick the value that lands at 09:00 Tehran.

5. **No data migration.** The change is behavior-only. Existing `updated_at` values already encode
   "last delivery time," so no backfill is needed.

6. **Perf (optional Edit C).** On very large `content_user_progress` tables, hydrating all
   `last_position > 0` rows just to filter in PHP can be heavy. Edit C (optional) pushes the
   predicate to SQL. Required change is Edit B only; Edit C is a perf nicety with identical behavior.

---

## 10. Implementation order (checklist)

1. Add `inactive_days` to [`config/book_library.php`](config/book_library.php:1).
2. Edit [`app/Console/Kernel.php:175`](app/Console/Kernel.php:175): `->hourly()` → `->weeklyOn(0, '05:30')` (+ comment).
3. Edit [`app/Console/Commands/ScheduleContentDelivery.php`](app/Console/Commands/ScheduleContentDelivery.php:19):
   - A: read `$inactiveDays` (line ~43).
   - B: replace the `subHour()` gate (line ~80) with the inactivity gate (single source of truth).
   - C: (optional) add SQL predicate to the audience query (line ~67) using the same expression.
   - D: (optional) update the start log string (line ~28).
4. Add `tests/Feature/BookLibrary/ScheduleContentDeliveryWeeklyTest.php` with Tests 1–9.
5. Run the full BookLibrary test suite + the new tests; confirm no regression in other commands.
6. Verify `APP_TIMEZONE` (§9.4) and finalize the `weeklyOn` time.
