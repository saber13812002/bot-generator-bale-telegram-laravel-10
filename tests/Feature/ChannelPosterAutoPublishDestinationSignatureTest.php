<?php

namespace Tests\Feature;

use App\Http\Controllers\ChannelPosterBotController;
use App\Interfaces\Services\ChannelPosterPublisherFactory;
use App\Models\Bot;
use App\Models\ChannelPosterDestination;
use App\Models\ContentSyncContent;
use App\Models\ContentSyncVersion;
use Tests\Fakes\FakeChannelPosterPublisher;
use Tests\Fakes\FakeChannelPosterPublisherFactory;
use Tests\TestCase;
use Tests\UsesChannelPosterSqlite;

/**
 * SAJEDI2 — Channel-Poster auto-publish: destination signature_enabled honored.
 *
 * Bug (content 434, versions 1110/1111): when the text is published through the
 * fast/auto path (the source link was already in the incoming message, so the bot
 * registers + attaches + publishes without asking), the controller computed the
 * global signature flag ONLY from the effective policy:
 *
 *     $signatureEnabled = $policy === SignatureSettingsService::APPLY_ALWAYS;
 *
 * In the incident the effective policy resolved to something other than
 * always_apply (a legacy tag whose destinations carry a channel_link), so
 * $signatureEnabled = false was passed all the way down to
 * ContentSyncService::publishImmediate() → SignatureAttributionEngine, where the
 * `if ($signatureEnabled)` gate skipped the destination's own signature. Result:
 * destinations 30/31 (signature_enabled = 1, handle type) published WITHOUT their
 * signature.
 *
 * Fix: ChannelPosterBotController::autoPublishSignatureEnabled() now also consults
 * each destination's stored intent via SignatureSettingsService::isSignatureActive().
 * If ANY destination in the tag wants a signature, the global flag becomes true and
 * the engine appends it per-destination (the engine still suppresses it for a
 * destination with signature_enabled = false). The interactive path
 * (publishPendingToTag) is untouched — the user's explicit per-post choice still
 * wins there.
 *
 * This test drives the real auto-publish webhook flow (post Eita source link →
 * post text → immediate publish) and asserts the per-destination outcome on the
 * actually-published text: the signature_enabled = 1 destination gets its
 * signature, the signature_enabled = 0 destination does not.
 */
class ChannelPosterAutoPublishDestinationSignatureTest extends TestCase
{
    use UsesChannelPosterSqlite;

    private FakeChannelPosterPublisher $publisher;

    private string $token = '123:cp-auto-sig-test';

    private string $ownerChatId = '111';

    /** The exact source link from the incident (Eita). */
    private const SOURCE_URL = 'https://eitaa' . '.com/alirezamehran_3/1182';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpChannelPosterTables();

        $this->publisher = new FakeChannelPosterPublisher();
        $this->app->instance(
            ChannelPosterPublisherFactory::class,
            new FakeChannelPosterPublisherFactory($this->publisher)
        );
    }

    /**
     * The core regression: a destination that explicitly wants a signature
     * (signature_enabled = 1, handle type) MUST get its signature in the
     * auto-publish path — even though the effective policy is not always_apply,
     * which previously forced the global flag to false.
     */
    public function test_auto_publish_applies_signature_to_enabled_destination_even_when_policy_is_not_always(): void
    {
        $bot = $this->createBot();

        // Source channel (Eita) — the link we post as step 1. No signature.
        $this->createDestination($bot->id, 'eitaa', 'alirezamehran_3', 'Alireza', [
            'is_active' => true,
        ]);

        // Destination 30/31 from the incident: signature_enabled = 1, handle type.
        $this->createDestination($bot->id, 'telegram', '@saberblog', 'Saber Blog', [
            'signature_type' => 'handle',
            'signature_enabled' => true,
            'channel_username' => 'saberblog',
            'channel_link' => 'https://t.me/saberblog',
            'is_active' => true,
        ]);

        $this->postText($this->ownerChatId, self::SOURCE_URL);
        $this->postText($this->ownerChatId, 'متن کامل مطلب برای انتشار');

        // Only the Eita source is skipped; the Telegram destination is published.
        $this->assertCount(1, $this->publisher->publishes, 'only the non-source destination is published');

        $pub = $this->publisher->publishes[0];
        $this->assertSame('telegram', $pub['platform']);
        $this->assertNotNull($pub['text']);
        $this->assertStringContainsString(
            '@saberblog',
            (string) $pub['text'],
            'signature_enabled = 1 destination must carry its handle signature in the auto-publish path'
        );
        // The base body is still present, followed by the signature.
        $this->assertStringContainsString('متن کامل مطلب برای انتشار', (string) $pub['text']);

        // Version recorded as published.
        $version = ContentSyncVersion::where('content_id', 1)->where('platform', 'telegram')->first();
        $this->assertNotNull($version);
        $this->assertSame('published', $version->publish_status);
    }

    /**
     * The other half of the incident: a destination with signature_enabled = 0
     * (Eita, like destination 32) must NEVER get a signature, even though a
     * sibling destination enabled the global signature flag.
     */
    public function test_auto_publish_honors_explicit_disable_for_destination_32_like_eitaa(): void
    {
        $bot = $this->createBot();

        // A signature-enabled telegram destination flips the global flag to true.
        $this->createDestination($bot->id, 'telegram', '@saberblog', 'Saber Blog', [
            'signature_type' => 'handle',
            'signature_enabled' => true,
            'channel_username' => 'saberblog',
            'channel_link' => 'https://t.me/saberblog',
            'is_active' => true,
        ]);

        // Destination 32 from the incident: eitaa, signature_enabled = 0.
        $this->createDestination($bot->id, 'eitaa', 'someotherchannel', 'Some Other', [
            'signature_type' => 'inline',
            'signature_enabled' => false,
            'channel_link' => 'https://eitaa.com/someotherchannel',
            'is_active' => true,
        ]);

        $this->postText($this->ownerChatId, self::SOURCE_URL);
        $this->postText($this->ownerChatId, 'متن کامل مطلب برای انتشار');

        // Both non-source destinations publish (telegram + the extra eitaa).
        $this->assertCount(2, $this->publisher->publishes);

        $byPlatform = [];
        foreach ($this->publisher->publishes as $pub) {
            $byPlatform[$pub['platform']][] = $pub;
        }

        // The signature-enabled telegram destination DOES carry its signature…
        $this->assertCount(1, $byPlatform['telegram']);
        $this->assertStringContainsString('@saberblog', (string) $byPlatform['telegram'][0]['text']);

        // …while the explicitly-disabled eitaa destination does NOT.
        $this->assertCount(1, $byPlatform['eitaa']);
        $this->assertStringNotContainsString(
            'eitaa.com/someotherchannel',
            (string) $byPlatform['eitaa'][0]['text'],
            'signature_enabled = false destination must never carry a signature'
        );
        // The plain body is still there, just without any signature line.
        $this->assertStringContainsString('متن کامل مطلب برای انتشار', (string) $byPlatform['eitaa'][0]['text']);
    }

    /**
     * Guard: when NO destination in the tag wants a signature, the auto-publish
     * path behaves exactly as before (no signature on any destination) — the fix
     * must not start adding signatures where none were requested.
     */
    public function test_auto_publish_stays_plain_when_no_destination_wants_signature(): void
    {
        $bot = $this->createBot();

        $this->createDestination($bot->id, 'eitaa', 'alirezamehran_3', 'Alireza', [
            'is_active' => true,
        ]);
        // Bale destination with no signature configured at all (legacy null).
        $this->createDestination($bot->id, 'bale', '8995754940207167599', 'stackoverflow_com', [
            'channel_username' => 'stackoverflow_com',
            'is_active' => true,
        ]);

        $this->postText($this->ownerChatId, self::SOURCE_URL);
        $this->postText($this->ownerChatId, 'متن کامل مطلب برای انتشار');

        $this->assertCount(1, $this->publisher->publishes);
        $pub = $this->publisher->publishes[0];
        $this->assertSame('bale', $pub['platform']);
        // No signature link for the unconfigured destination.
        $this->assertStringNotContainsString('ble.ir', (string) $pub['text']);
        $this->assertStringContainsString('متن کامل مطلب برای انتشار', (string) $pub['text']);
    }

    /* ------------------------------------------------------------------ */

    private function createBot(): Bot
    {
        return Bot::create([
            'endpoint_id' => ChannelPosterBotController::ENDPOINT_ID,
            'bot_mother_id' => 1,
            'language_code' => 'fa',
            'bale_bot_token' => $this->token,
            'bale_bot_name' => 'cp_auto_sig_test',
            'bale_bot_status' => 'Active',
            'bale_owner_chat_id' => (int) $this->ownerChatId,
            'bale_webhook_is_set' => true,
        ]);
    }

    private function createDestination(
        int $botId,
        string $platform,
        string $channelChatId,
        string $title,
        array $extra = []
    ): ChannelPosterDestination {
        return ChannelPosterDestination::create(array_merge([
            'bot_id' => $botId,
            'platform' => $platform,
            'channel_chat_id' => $channelChatId,
            'channel_title' => $title,
            'tag' => 'tag1',
        ], $extra));
    }

    private function postText(string $chatId, string $text): void
    {
        $this->postJson(
            '/api/webhook-channel-poster?origin=bale&token=' . $this->token,
            [
                'update_id' => rand(1, 999999),
                'message' => [
                    'message_id' => rand(1, 999999),
                    'from' => ['id' => (int) $chatId, 'is_bot' => false],
                    'chat' => ['id' => (int) $chatId, 'type' => 'private'],
                    'date' => time(),
                    'text' => $text,
                ],
            ]
        )->assertOk();
    }
}
