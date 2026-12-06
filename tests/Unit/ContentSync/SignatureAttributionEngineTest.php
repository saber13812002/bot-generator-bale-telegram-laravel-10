<?php

namespace Tests\Unit\ContentSync;

use App\Interfaces\Services\ChannelPosterPublisherFactory;
use Tests\Fakes\FakeChannelPosterPublisher;
use Tests\Fakes\FakeChannelPosterPublisherFactory;
use App\Models\Bot;
use App\Models\ChannelPosterDestination;
use App\Models\ContentSyncContent;
use App\Models\ContentSyncVersion;
use App\Services\ChannelPoster\SignatureAttributionEngine;
use App\Services\ChannelPosterBotServiceImpl;
use App\Services\ChannelPosterQueuePublishService;
use App\Models\ChannelPosterQueue;
use Tests\TestCase;
use Tests\UsesChannelPosterSqlite;

/**
 * §unify — سناریوهای یکنواخت‌سازی مسیرهای انتشار:
 *
 *   1. voice/file + caption        (media + attribution)
 *   2. empty text + signature      (F5: empty body must NOT drop signature)
 *   3. Eita source link + text     (fast mode, signed attribution)
 *   4. Eita Sajjdi-2 LINK_ONLY     (replace: suppress signature, append link only)
 *   5. Negative: no source_url     (no attribution appended)
 *   6. Media caption overflow      (signature dropped, body never truncated)
 *   7. Queue media publish         (media args pass-through + RAG version row)
 *   8. Queue error containment     (one failing dest does not break others)
 */
class SignatureAttributionEngineTest extends TestCase
{
    use UsesChannelPosterSqlite;

    private SignatureAttributionEngine $engine;

    private FakeChannelPosterPublisher $publisher;

    private const SOURCE_URL = 'https://eitaa' . '.com/alirezamehran_3/2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpChannelPosterTables();

        $this->engine = $this->app->make(SignatureAttributionEngine::class);

        $this->publisher = new FakeChannelPosterPublisher();
        $this->app->instance(
            ChannelPosterPublisherFactory::class,
            new FakeChannelPosterPublisherFactory($this->publisher)
        );
    }

    // ------------------------------------------------------------------
    // Scenario 1 — voice/file + caption (media + signed attribution)
    // ------------------------------------------------------------------
    public function test_media_with_caption_gets_signature_and_attribution(): void
    {
        $bot = $this->makeBot();
        $dest = $this->makeDest($bot->id, 'bale');

        $content = ContentSyncContent::create([
            'bot_id' => $bot->id,
            'text' => 'کپشن گفتار',
            'content_type' => ContentSyncContent::CONTENT_TYPE_MEDIA,
            'source_platform' => 'eitaa',
            'source_channel_id' => 'alirezamehran_3',
            'source_message_id' => '77',
            'source_url' => self::SOURCE_URL,
            'tag' => 'tag1',
        ]);

        $rendered = $this->engine->renderForDestination(
            $bot->id,
            'tag1',
            $dest,
            'voice',
            'کپشن گفتار',
            true,
            null,
            \App\Models\ContentSyncAdminPrefs::ATTR_SIGNED,
            $content
        );

        $this->assertIsString($rendered['text']);
        $this->assertStringStartsWith('کپشن گفتار', $rendered['text']);
        $this->assertStringContainsString(self::SOURCE_URL, $rendered['text']);
        $this->assertTrue($rendered['attribution_applied']);
        // media args must be passed through by the publisher (verified via queue test below)
    }

    // ------------------------------------------------------------------
    // Scenario 2 — empty text + signature (F5: signature must survive empty body)
    // ------------------------------------------------------------------
    public function test_empty_body_keeps_signature(): void
    {
        $bot = $this->makeBot();
        $dest = $this->makeDest($bot->id, 'telegram', [
            'signature_type' => 'handle',
            'channel_username' => 'saberblog',
        ]);

        $rendered = $this->engine->renderForDestination(
            $bot->id,
            'tag1',
            $dest,
            'text',
            '',
            true,
            null,
            \App\Models\ContentSyncAdminPrefs::ATTR_NONE,
            null
        );

        // empty body must NOT drop the signature (F5)
        $this->assertNotNull($rendered['text']);
        $this->assertStringContainsString('@saberblog', $rendered['text']);
        $this->assertTrue($rendered['signature_applied']);
        $this->assertFalse($rendered['attribution_applied']);
    }

    // ------------------------------------------------------------------
    // Scenario 3 — Eita source link + text (fast mode, signed attribution)
    // ------------------------------------------------------------------
    public function test_eita_source_link_text_fast_mode_signed(): void
    {
        $bot = $this->makeBot();
        $dest = $this->makeDest($bot->id, 'bale');

        $content = ContentSyncContent::create([
            'bot_id' => $bot->id,
            'text' => 'متن خبر از ایتا',
            'content_type' => ContentSyncContent::CONTENT_TYPE_TEXT,
            'source_platform' => 'eitaa',
            'source_channel_id' => 'alirezamehran_3',
            'source_message_id' => '99',
            'source_url' => self::SOURCE_URL,
            'tag' => 'tag1',
        ]);

        $rendered = $this->engine->renderForDestination(
            $bot->id,
            'tag1',
            $dest,
            'text',
            'متن خبر از ایتا',
            true,
            null,
            \App\Models\ContentSyncAdminPrefs::ATTR_SIGNED,
            $content
        );

        $this->assertStringStartsWith('متن خبر از ایتا', $rendered['text']);
        $this->assertStringContainsString(self::SOURCE_URL, $rendered['text']);
        $this->assertTrue($rendered['attribution_applied']);
    }

    // ------------------------------------------------------------------
    // Scenario 4 — Eita Sajjdi-2 LINK_ONLY: signature suppressed, link only
    // ------------------------------------------------------------------
    public function test_eita_link_only_replaces_signature(): void
    {
        $bot = $this->makeBot();
        // destination signature enabled (handle) — must be SUPPRESSED by LINK_ONLY
        $dest = $this->makeDest($bot->id, 'eitaa', [
            'signature_type' => 'handle',
            'channel_username' => 'alirezamehran_4',
        ]);

        $content = ContentSyncContent::create([
            'bot_id' => $bot->id,
            'text' => 'متن خبر ایتا',
            'content_type' => ContentSyncContent::CONTENT_TYPE_TEXT,
            'source_platform' => 'eitaa',
            'source_channel_id' => 'alirezamehran_3',
            'source_message_id' => '55',
            'source_url' => self::SOURCE_URL,
            'tag' => 'tag1',
        ]);

        $rendered = $this->engine->renderForDestination(
            $bot->id,
            'tag1',
            $dest,
            'text',
            'متن خبر ایتا',
            true,
            null,
            \App\Models\ContentSyncAdminPrefs::ATTR_LINK_ONLY,
            $content
        );

        // LINK_ONLY on eitaa: signature replaced by source link
        $this->assertTrue($rendered['signature_replaced']);
        $this->assertFalse($rendered['signature_applied']);
        $this->assertTrue($rendered['attribution_applied']);
        $this->assertStringStartsWith('متن خبر ایتا', $rendered['text']);
        $this->assertStringContainsString(self::SOURCE_URL, $rendered['text']);
        // the destination signature must NOT be present
        $this->assertStringNotContainsString('@alirezamehran_4', $rendered['text']);
    }

    // ------------------------------------------------------------------
    // Scenario 5 — Negative: content with no source_url → no attribution
    // ------------------------------------------------------------------
    public function test_no_source_url_yields_no_attribution(): void
    {
        $bot = $this->makeBot();
        $dest = $this->makeDest($bot->id, 'bale');

        $content = ContentSyncContent::create([
            'bot_id' => $bot->id,
            'text' => 'متن بدون منبع',
            'content_type' => ContentSyncContent::CONTENT_TYPE_TEXT,
            'source_platform' => 'local',
            'source_channel_id' => 'none',
            'source_message_id' => '0',
            'source_url' => '',
            'tag' => 'tag1',
        ]);

        $rendered = $this->engine->renderForDestination(
            $bot->id,
            'tag1',
            $dest,
            'text',
            'متن بدون منبع',
            false,
            null,
            \App\Models\ContentSyncAdminPrefs::ATTR_SIGNED,
            $content
        );

        // no signature (disabled) + no attribution (empty source_url) → only body
        $this->assertSame('متن بدون منبع', $rendered['text']);
        $this->assertFalse($rendered['signature_applied']);
        $this->assertFalse($rendered['attribution_applied']);
    }

    // ------------------------------------------------------------------
    // Scenario 6 — Media caption overflow: signature dropped, body intact
    // ------------------------------------------------------------------
    public function test_media_caption_overflow_drops_signature_but_keeps_body(): void
    {
        $bot = $this->makeBot();
        $dest = $this->makeDest($bot->id, 'bale', [
            'signature_type' => 'handle',
            'channel_username' => 'saberblog',
        ]);

        // CAPTION_MAX is 1024; craft a caption that leaves < ~20 chars of room
        $body = str_repeat('ح', 1020);

        $rendered = $this->engine->renderForDestination(
            $bot->id,
            'tag1',
            $dest,
            'voice',
            $body,
            true,
            null,
            \App\Models\ContentSyncAdminPrefs::ATTR_NONE,
            null
        );

        // body is NEVER truncated
        $this->assertNotNull($rendered['text']);
        $this->assertSame(mb_strlen($body), mb_strlen($rendered['text']));
        $this->assertFalse($rendered['signature_applied'], 'signature dropped on caption overflow');
    }

    // ------------------------------------------------------------------
    // Scenario 7 — Queue media publish: media args pass-through + RAG version
    // ------------------------------------------------------------------
    public function test_queue_media_publish_records_version(): void
    {
        $bot = $this->makeBot();
        $dest = $this->makeDest($bot->id, 'bale');

        $content = ContentSyncContent::create([
            'bot_id' => $bot->id,
            'text' => 'کپشن صف رسانه',
            'content_type' => ContentSyncContent::CONTENT_TYPE_MEDIA,
            'source_platform' => 'bale',
            'source_channel_id' => 'local',
            'source_message_id' => 'tok-1',
            'source_url' => 'internal://bale/' . $bot->id . '/tok-1',
            'tag' => 'tag1',
            'media_path' => null,
            'file_id' => 'bale-file-77',
            'file_name' => 'voice.ogg',
            'mime_type' => 'audio/ogg',
        ]);

        $item = ChannelPosterQueue::create([
            'bot_id' => $bot->id,
            'tag' => 'tag1',
            'content_type' => 'voice',
            'text' => 'کپشن صف رسانه',
            'file_id' => 'bale-file-77',
            'media_path' => null,
            'file_name' => 'voice.ogg',
            'mime_type' => 'audio/ogg',
            'signature_enabled' => false,
            'scheduled_at' => now()->subHour(),
            'status' => ChannelPosterQueue::STATUS_PENDING,
            'owner_chat_id' => null,
            'owner_origin' => 'bale',
            'content_id' => $content->id,
            'source_attribution' => null,
        ]);

        $result = $this->app->make(ChannelPosterQueuePublishService::class)
            ->publishItem($item->fresh(), false);

        $this->assertSame('published', $result['status']);

        $this->assertDatabaseHas('channel_poster_publish_logs', [
            'queue_id' => $item->id,
            'platform' => 'bale',
            'success' => true,
        ]);

        $version = ContentSyncVersion::where('content_id', $content->id)
            ->where('destination_id', $dest->id)
            ->first();
        $this->assertNotNull($version);
        $this->assertSame('published', $version->publish_status);
        $this->assertNotNull($version->published_at);
    }

    // ------------------------------------------------------------------
    // Scenario 8 — Queue error containment: failing dest does not break others
    // ------------------------------------------------------------------
    public function test_queue_error_containment_isolates_failing_destination(): void
    {
        $bot = $this->makeBot();
        $this->makeDest($bot->id, 'telegram');
        $this->makeDest($bot->id, 'bale');

        $item = ChannelPosterQueue::create([
            'bot_id' => $bot->id,
            'tag' => 'tag1',
            'content_type' => 'text',
            'text' => 'متن تست تحمل خطا',
            'signature_enabled' => false,
            'scheduled_at' => now()->subHour(),
            'status' => ChannelPosterQueue::STATUS_PENDING,
            'owner_chat_id' => null,
            'owner_origin' => 'bale',
        ]);

        $innerFactory = $this->app->make(\App\Interfaces\Services\ChannelPosterPublisherFactory::class);
        $this->app->instance(
            \App\Interfaces\Services\ChannelPosterPublisherFactory::class,
            new class($innerFactory) implements \App\Interfaces\Services\ChannelPosterPublisherFactory
            {
                public function __construct(private \App\Interfaces\Services\ChannelPosterPublisherFactory $inner)
                {
                }

                public function make(string $botToken, string $origin): \App\Interfaces\Services\ChannelPosterPublisher
                {
                    $innerPublisher = $this->inner->make($botToken, $origin);

                    return new class($innerPublisher) implements \App\Interfaces\Services\ChannelPosterPublisher
                    {
                        public function __construct(private \App\Interfaces\Services\ChannelPosterPublisher $inner)
                        {
                        }

                        public function sendPrivateMessage(string $chatId, string $text, ?array $inlineKeyboardRows = null): void
                        {
                            $this->inner->sendPrivateMessage($chatId, $text, $inlineKeyboardRows);
                        }

                        public function sendTestMessage(string $channelChatId, string $text, string $platform = 'bale', ?string $botToken = null): array
                        {
                            return $this->inner->sendTestMessage($channelChatId, $text, $platform, $botToken);
                        }

                        public function publish(
                            string $channelChatId,
                            string $contentType,
                            ?string $text,
                            ?string $fileId,
                            string $platform = 'bale',
                            ?string $botToken = null,
                            ?string $localPath = null,
                            ?string $fileName = null,
                            ?string $mimeType = null,
                            ?string $parseMode = null,
                            ?array $replyMarkup = null
                        ): array {
                            if ($platform === 'bale') {
                                throw new \RuntimeException('bale exploded mid-publish');
                            }
                            return $this->inner->publish(
                                $channelChatId, $contentType, $text, $fileId,
                                $platform, $botToken, $localPath, $fileName,
                                $mimeType, $parseMode, $replyMarkup
                            );
                        }

                        public function answerCallback(?string $callbackId, string $text = ''): void
                        {
                            $this->inner->answerCallback($callbackId, $text);
                        }
                    };
                }
            }
        );

        $result = $this->app->make(ChannelPosterQueuePublishService::class)
            ->publishItem($item->fresh(), false);

        $this->assertSame('failed', $result['status']);

        $this->assertDatabaseHas('channel_poster_publish_logs', [
            'queue_id' => $item->id,
            'platform' => 'telegram',
            'success' => true,
        ]);
        $this->assertDatabaseHas('channel_poster_publish_logs', [
            'queue_id' => $item->id,
            'platform' => 'bale',
            'success' => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Scenario 9 — Media with synthetic internal:// source_url → NO attribution,
    // but destination signature applies normally
    // ------------------------------------------------------------------
    public function test_media_with_synthetic_internal_source_url_suppresses_attribution(): void
    {
        $bot = $this->makeBot();
        $dest = $this->makeDest($bot->id, 'telegram', [
            'signature_type' => 'handle',
            'channel_username' => 'saberblog',
        ]);

        $content = ContentSyncContent::create([
            'bot_id' => $bot->id,
            'text' => 'کپشن رسانه داخلی',
            'content_type' => ContentSyncContent::CONTENT_TYPE_MEDIA,
            'source_platform' => 'bale',
            'source_channel_id' => 'local',
            'source_message_id' => 'abc123def456',
            'source_url' => 'internal://bale/' . $bot->id . '/abc123def456',
            'tag' => 'tag1',
        ]);

        $rendered = $this->engine->renderForDestination(
            $bot->id,
            'tag1',
            $dest,
            'voice',
            'کپشن رسانه داخلی',
            true,
            null,
            \App\Models\ContentSyncAdminPrefs::ATTR_SIGNED,
            $content
        );

        // signature applies normally
        $this->assertTrue($rendered['signature_applied']);
        $this->assertStringContainsString('@saberblog', $rendered['text']);
        // attribution is suppressed for synthetic internal:// URLs
        $this->assertFalse($rendered['attribution_applied']);
        $this->assertStringNotContainsString('internal://', $rendered['text']);
    }

    // ------------------------------------------------------------------
    // Scenario 10 — Media with real Eita source_url → attribution IS applied
    // ------------------------------------------------------------------
    public function test_media_with_real_eita_source_url_applies_attribution(): void
    {
        $bot = $this->makeBot();
        $dest = $this->makeDest($bot->id, 'telegram', [
            'signature_type' => 'handle',
            'channel_username' => 'saberblog',
        ]);

        $content = ContentSyncContent::create([
            'bot_id' => $bot->id,
            'text' => 'کپشن رسانه ایتا',
            'content_type' => ContentSyncContent::CONTENT_TYPE_MEDIA,
            'source_platform' => 'eitaa',
            'source_channel_id' => 'somechannel',
            'source_message_id' => '123',
            'source_url' => 'https://eitaa' . '.com/somechannel/123',
            'tag' => 'tag1',
        ]);

        $rendered = $this->engine->renderForDestination(
            $bot->id,
            'tag1',
            $dest,
            'voice',
            'کپشن رسانه ایتا',
            true,
            null,
            \App\Models\ContentSyncAdminPrefs::ATTR_SIGNED,
            $content
        );

        // attribution is applied for real external source links
        $this->assertTrue($rendered['attribution_applied']);
        $this->assertStringContainsString('https://eitaa' . '.com/somechannel/123', $rendered['text']);
        // signature also applies
        $this->assertTrue($rendered['signature_applied']);
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function makeBot(): Bot
    {
        return Bot::create([
            'endpoint_id' => 'cp-test',
            'bot_mother_id' => 1,
            'language_code' => 'fa',
            'bale_bot_token' => '123:cp-engine-test',
            'bale_bot_name' => 'cp_engine_test',
            'bale_bot_status' => 'Active',
            'bale_owner_chat_id' => 111,
            'bale_webhook_is_set' => true,
        ]);
    }

    private function makeDest(int $botId, string $platform, array $extra = []): ChannelPosterDestination
    {
        return ChannelPosterDestination::create(array_merge([
            'bot_id' => $botId,
            'platform' => $platform,
            'channel_chat_id' => $platform . '-chat-' . uniqid(),
            'channel_title' => $platform . ' Channel',
            'tag' => 'tag1',
            'is_active' => true,
            'signature_enabled' => true,
        ], $extra));
    }
}
