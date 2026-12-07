#!/bin/bash
# READ-ONLY follow-up diagnostic for the RSS domain.
# Corrects table names: rss_post_item_translation_queue (NOT rss_queue),
# rss_items (NOT rss_feeds), rss_channels.
# Run on production:  bash /tmp/rss_diag_followup.sh
set +e
cd /home/pardisa2/bots || { echo "FATAL: cannot cd /home/pardisa2/bots"; exit 1; }
OUT="/tmp/rss_diag_followup_$(date +%Y%m%d_%H%M).log"
echo "run started: $(date -u '+%F %T') UTC | host: $(hostname) | user: $(whoami) | cwd: $(pwd)" | tee "$OUT"

section() {
  echo "" >> "$OUT"
  echo "====================================================" >> "$OUT"
  echo "=== $1 ===" >> "$OUT"
  echo "=== $1 ==="
  echo "(command: $2)" >> "$OUT"
}

PHP=/usr/local/bin/php

# ---------------- A: real table schemas ----------------
section "A: real table schemas (rss_post_item_translation_queue, rss_items, rss_channels, rss_post_items, rss_post_item_translations)" "tinker getColumnListing"
$PHP artisan tinker --execute="
foreach (['rss_post_item_translation_queue','rss_items','rss_channels','rss_post_items','rss_post_item_translations'] as \$t) {
    echo '--- ' . \$t . ' ---' . PHP_EOL;
    try { print_r(Illuminate\Support\Facades\Schema::getColumnListing(\$t)); }
    catch (\Throwable \$e) { echo 'ERROR: ' . \$e->getMessage() . PHP_EOL; }
    echo PHP_EOL;
}
" 2>&1 | tee -a "$OUT"

# ---------------- B: status breakdown ----------------
section "B: rss_post_item_translation_queue status breakdown" "tinker"
$PHP artisan tinker --execute="
use Illuminate\Support\Facades\DB;
echo '=== status breakdown ===' . PHP_EOL;
\$s = DB::table('rss_post_item_translation_queue')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n','status');
foreach (\$s as \$k=>\$v) echo \$k.': '.\$v.PHP_EOL;
echo PHP_EOL . '=== oldest/newest queued (status=queue) ===' . PHP_EOL;
echo 'oldest: '.(DB::table('rss_post_item_translation_queue')->where('status','queue')->min('created_at') ?? 'none').PHP_EOL;
echo 'newest: '.(DB::table('rss_post_item_translation_queue')->where('status','queue')->max('created_at') ?? 'none').PHP_EOL;
echo 'newest updated_at overall: '.(DB::table('rss_post_item_translation_queue')->max('updated_at') ?? 'none').PHP_EOL;
" 2>&1 | tee -a "$OUT"

# ---------------- C: last 30 min movement ----------------
section "C: did anything leave the queue in the last 30 min?" "tinker"
$PHP artisan tinker --execute="
use Illuminate\Support\Facades\DB;
\$cutoff = now()->subMinutes(30)->toDateTimeString();
echo '=== items updated in last 30 min by status ===' . PHP_EOL;
foreach (['sent','error','queue'] as \$st) {
    echo \$st.': '.DB::table('rss_post_item_translation_queue')->where('status',\$st)->where('updated_at','>=',\$cutoff)->count().PHP_EOL;
}
echo PHP_EOL . '=== newest sent_at in last 30 min ===' . PHP_EOL;
echo (DB::table('rss_post_item_translation_queue')->where('status','sent')->where('sent_at','>=',\$cutoff)->max('sent_at') ?? 'none').PHP_EOL;
echo PHP_EOL . '=== 20 most recent error rows (id, updated_at, rss_channel_id, last_error) ===' . PHP_EOL;
\$rows = DB::table('rss_post_item_translation_queue')->where('status','error')->orderByDesc('updated_at')->limit(20)->get();
foreach (\$rows as \$r) {
    \$ch = isset(\$r->rss_channel_id) ? \$r->rss_channel_id : (isset(\$r->channel_id) ? \$r->channel_id : '?');
    echo \$r->id.' | '.\$r->updated_at.' | ch='.\$ch.' | '.substr((string)(\$r->last_error ?? \$r->error ?? ''),0,180).PHP_EOL;
}
" 2>&1 | tee -a "$OUT"

# ---------------- D: errors bucketed by HTTP code ----------------
section "D: errors bucketed by HTTP code" "tinker"
$PHP artisan tinker --execute="
use Illuminate\Support\Facades\DB;
\$rows = DB::table('rss_post_item_translation_queue')->where('status','error')->get(['last_error','error']);
\$buckets = [];
foreach (\$rows as \$r) {
    \$e = (string)(\$r->last_error ?? \$r->error ?? 'unknown');
    if (preg_match('/code=(\d+)|HTTP status: (\d+)|status code: (\d+)|(\d{3})\s+(Unauthorized|Forbidden|Not Found)/i', \$e, \$m)) {
        \$code = \$m[1] ?: (\$m[2] ?: (\$m[3] ?: (\$m[4] ?? 'unknown')));
    } elseif (stripos(\$e,'unauthorized')!==false) { \$code='401-ish'; }
    elseif (stripos(\$e,'forbidden')!==false) { \$code='403-ish'; }
    elseif (stripos(\$e,'not found')!==false) { \$code='404-ish'; }
    elseif (stripos(\$e,'connection')!==false || stripos(\$e,'timeout')!==false) { \$code='conn'; }
    else { \$code='other'; }
    \$buckets[\$code] = (\$buckets[\$code] ?? 0) + 1;
}
arsort(\$buckets);
echo '=== error buckets by HTTP code ===' . PHP_EOL;
foreach (\$buckets as \$k=>\$v) echo \$k.': '.\$v.PHP_EOL;
" 2>&1 | tee -a "$OUT"

# ---------------- E: errors by channel ----------------
section "E: errors by channel (rss_channel_id)" "tinker"
$PHP artisan tinker --execute="
use Illuminate\Support\Facades\DB;
\$cols = Illuminate\Support\Facades\Schema::getColumnListing('rss_post_item_translation_queue');
echo 'has rss_channel_id: ' . (in_array('rss_channel_id',\$cols) ? 'yes' : 'NO') . PHP_EOL;
if (in_array('rss_channel_id',\$cols)) {
    echo '=== error by rss_channel_id (top 20) ===' . PHP_EOL;
    \$rows = DB::table('rss_post_item_translation_queue')->where('status','error')->selectRaw('rss_channel_id as ch, count(*) as n')->groupBy('rss_channel_id')->orderByDesc('n')->limit(20)->get();
    foreach (\$rows as \$r) echo (\$r->ch ?? 'null').': '.\$r->n.PHP_EOL;
}
" 2>&1 | tee -a "$OUT"

# ---------------- F: feed status (rss_items) ----------------
section "F: feed status (rss_items active vs stale)" "tinker"
$PHP artisan tinker --execute="
use Illuminate\Support\Facades\DB;
echo '=== rss_items summary ===' . PHP_EOL;
echo 'total: '.DB::table('rss_items')->count().PHP_EOL;
echo 'active: '.DB::table('rss_items')->where('is_active',1)->count().PHP_EOL;
echo 'inactive: '.DB::table('rss_items')->where('is_active',0)->count().PHP_EOL;
echo PHP_EOL . '=== 10 active feeds whose last_synced_at is > 24h old ===' . PHP_EOL;
\$rows = DB::table('rss_items')->where('is_active',1)->where('last_synced_at','<',now()->subDay())->orderBy('last_synced_at')->limit(10)->get(['id','title','last_synced_at','last_error','consecutive_failures']);
foreach (\$rows as \$r) echo \$r->id.' | '.(\$r->title ?? '?').' | '.(\$r->last_synced_at ?? 'never').' | fails='.(\$r->consecutive_failures ?? 0).' | '.substr((string)(\$r->last_error ?? ''),0,120).PHP_EOL;
" 2>&1 | tee -a "$OUT"

# ---------------- G: full pipeline:status (no head truncation) ----------------
section "G: full pipeline:status (incl. per-channel table that head -10 cut off)" "php artisan pipeline:status"
$PHP artisan pipeline:status 2>&1 | tee -a "$OUT"

# ---------------- H: targeted grep of laravel.log for 401/unauthorized ----------------
section "H: laravel.log lines mentioning 401/unauthorized/token/forbidden (last 2000 lines)" "grep"
tail -2000 storage/logs/laravel.log 2>&1 | grep -iE '401|unauthorized|forbidden|token|bot.*id|channel' | tail -40 | tee -a "$OUT"

echo "" >> "$OUT"
echo "run finished: $(date -u '+%F %T') UTC" | tee -a "$OUT"
echo ""
echo "================== DONE =================="
echo "Full log saved to: $OUT"
echo "Now run:  cat $OUT"
