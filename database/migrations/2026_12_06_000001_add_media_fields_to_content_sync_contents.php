<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * افزودن ستون‌های رسانه به content_sync_contents
 *
 * برای یکپارچه‌سازی مسیر انتشار رسانه (voice/file + caption) با مسیر متن،
 * هر آی آرشیو (متن یا رسانه) یک سطر ContentSyncContent با شناسه مبدأ
 * مجزا (synthetic source identity) دارد. ستون‌های زیر برای ذخیره‌سازی
 * مشخصات رسانه‌ای که ادمین ارسال کرده اضافه می‌شوند.
 *
 * - media_path:  مسیر محلی فایل (برای انتشار از طریق localPath)
 * - file_id:     شناسه فایل در پلتفرم مبدأ (برای فوروارد)
 * - file_name:   نام اصلی فایل
 * - mime_type:   نوع MIME فایل
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('content_sync_contents')) {
            $columns = [
                'media_path' => fn (Blueprint $t) => $t->string('media_path', 1024)->nullable(),
                'file_id'    => fn (Blueprint $t) => $t->string('file_id', 256)->nullable(),
                'file_name'  => fn (Blueprint $t) => $t->string('file_name', 255)->nullable(),
                'mime_type'  => fn (Blueprint $t) => $t->string('mime_type', 128)->nullable(),
            ];

            foreach ($columns as $col => $definition) {
                if (!Schema::hasColumn('content_sync_contents', $col)) {
                    Schema::table('content_sync_contents', $definition);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('content_sync_contents')) {
            $toDrop = [];
            foreach (['media_path', 'file_id', 'file_name', 'mime_type'] as $col) {
                if (Schema::hasColumn('content_sync_contents', $col)) {
                    $toDrop[] = $col;
                }
            }
            if (!empty($toDrop)) {
                Schema::table('content_sync_contents', function (Blueprint $table) use ($toDrop) {
                    $table->dropColumn($toDrop);
                });
            }
        }
    }
};
