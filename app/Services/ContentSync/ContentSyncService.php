<?php

namespace App\Services\ContentSync;

use App\Interfaces\Services\ChannelPosterBotService;
use App\Interfaces\Services\ChannelPosterPublisher;
use App\Services\ChannelPoster\SignatureAttributionEngine;
use App\Models\Bot;
use App\Models\ChannelPosterDestination;
use App\Models\ChannelPosterQueue;
use App\Models\ContentSyncAdminPrefs;
use App\Models\ContentSyncContent;
use App\Models\ContentSyncOperation;
use App\Models\ContentSyncVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ù…ÙˆØªÙˆØ± Ù‡Ù…Ú¯Ø§Ù…â€ŒØ³Ø§Ø²ÛŒ Ú†Ù†Ø¯Ú©Ø§Ù†Ø§Ù„Ù‡ (Content Sync).
 *
 * Ø¬Ø±ÛŒØ§Ù† Ø§ØµÙ„ÛŒ (fast mode):
 *  1. Ø§Ø¯Ù…ÛŒÙ† Ù„ÛŒÙ†Ú© ÛŒÚ© Ù¾ÛŒØ§Ù… Ù…Ù†ØªØ´Ø±Ø´Ø¯Ù‡ Ù…ÛŒâ€ŒÙØ±Ø³ØªØ¯ â†’ registerSource() â†’ content_id Ø³Ø§Ø®ØªÙ‡ Ù…ÛŒâ€ŒØ´ÙˆØ¯
 *  2. Ø§Ø¯Ù…ÛŒÙ† Ù…ØªÙ† Ø±Ø§ Ù…ÛŒâ€ŒÙØ±Ø³ØªØ¯ â†’ attachText()
 *  3. ØªÚ¯ Ø¨Ø± Ø§Ø³Ø§Ø³ Ù‚ÙˆØ§Ù†ÛŒÙ† Ø¨Ø¯ÙˆÙ† Ø³Ø¤Ø§Ù„Ù Ø§Ø¶Ø§ÙÛŒ ØªØ¹ÛŒÛŒÙ† Ù…ÛŒâ€ŒØ´ÙˆØ¯ â†’ resolveTag()
 *  4. Ø§Ù†ØªØ´Ø§Ø± ÙÙˆØ±ÛŒ (publishImmediate) ÛŒØ§ ØµÙ (enqueueForTag) â€” ÙÙ‚Ø· Ø¨Ù‡ Ú©Ø§Ù†Ø§Ù„â€ŒÙ‡Ø§ÛŒ Ø¯ÛŒÚ¯Ø±
 *     Ù‡Ù…Ø§Ù† ØªÚ¯ØŒ Ú©Ø§Ù†Ø§Ù„ Ù…Ø¨Ø¯Ø£ Ù…Ø³ØªØ«Ù†ÛŒ Ø§Ø³Øª.
 *
 * dedup: unique constraint Ø±ÙˆÛŒ (bot, source_platform, source_channel, source_message)
 * Ùˆ (content, destination) â€” Ø§Ø¯Ù…ÛŒÙ†â€ŒÙ‡Ø§ÛŒ Ù‡Ù…â€ŒØ²Ù…Ø§Ù† Ù‡Ù… ØªÚ©Ø±Ø§Ø±ÛŒ Ù…Ù†ØªØ´Ø± Ù†Ù…ÛŒâ€ŒÚ©Ù†Ù†Ø¯.
 */
class ContentSyncService
{
    public function __construct(
        private ChannelPosterBotService $service,
        private SignatureAttributionEngine $engine
    ) {
    }

    /**
     * Static facade: compute the attribution suffix without instantiating
     * the full service. Used by SignatureAttributionEngine to keep a single
     * code path for attribution rendering (dedup + Eitaaâ†’Eitaa label).
     */
    public static function attributionSuffixFor(
        ContentSyncContent $content,
        string $mode,
        string $destinationPlatform = ''
    ): string {
        $svc = app(self::class);
        return $svc->buildAttributionSuffix($content, $mode, $destinationPlatform);
    }

    /* ------------------------------------------------------------------
     * 1) Ø«Ø¨Øª Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£ (fast mode â€” step 1)
     * ------------------------------------------------------------------ */

    /**
     * @return array{status: string, content: ContentSyncContent, parsed: array, duplicate: bool, source_destination_id: int|null}
     *   status âˆˆ registered | duplicate
     */
    public function registerSource(
        Bot $bot,
        string $rawUrl,
        ?string $adminChatId,
        string $origin,
        ?string $contentType = null,
        ?array $media = null
    ): array {
        $parsed = PostUrlParser::parse($rawUrl);
        if (!$parsed) {
            throw new \InvalidArgumentException('invalid_post_url');
        }

        $channelId = $parsed['channel_identifier'];
        $messageId = $parsed['message_identifier'];

        $existing = ContentSyncContent::findBySource(
            $bot->id,
            $parsed['platform'],
            $channelId,
            $messageId
        );

        // Ù…Ù‚ØµØ¯ÛŒ Ú©Ù‡ Ø§ÛŒÙ† Ù„ÛŒÙ†Ú© Ø¨Ù‡ Ø¢Ù† Ù…Ø±Ø¨ÙˆØ· Ù…ÛŒâ€ŒØ´ÙˆØ¯ (Ø¨Ø±Ø§ÛŒ Ø§Ø³ØªØ«Ù†ÛŒâ€ŒØ³Ø§Ø²ÛŒ Ùˆ Ù¾ÛŒØ´Ù†Ù‡Ø§Ø¯ ØªÚ¯)
        $sourceDestinationId = $this->matchDestination($bot->id, $parsed);

        // Â§1: Ø§Ú¯Ø± Ù…Ù‚ØµØ¯ Ø¨Ø§ Ø´Ù†Ø§Ø³Ù‡ Ø¹Ø¯Ø¯ÛŒ Ø°Ø®ÛŒØ±Ù‡ Ø´Ø¯Ù‡ ÙˆÙ„ÛŒ Ù„ÛŒÙ†Ú© username Ø¹Ù…ÙˆÙ…ÛŒ Ø¯Ø§Ø±Ø¯
        // (ÛŒØ§ Ø¨Ø§Ù„Ø¹Ú©Ø³)ØŒ Ø§ÛŒÙ† Ø§Ø±ØªØ¨Ø§Ø· Ù…Ø¹ØªØ¨Ø± Ù‡Ø± Ø¯Ùˆ Ø´Ù†Ø§Ø³Ù‡ Ø±Ø§ Ø«Ø¨Øª Ù…ÛŒâ€ŒÚ©Ù†ÛŒÙ… â€” Ø¨Ø±Ø§ÛŒ Ø¨Ø§Ø±Ù‡Ø§ÛŒ Ø¨Ø¹Ø¯ÛŒ
        // ØªÚ¯ Ø¨Ù‡â€ŒØµÙˆØ±Øª Ø®ÙˆØ¯Ú©Ø§Ø± ØªØ´Ø®ÛŒØµ Ø¯Ø§Ø¯Ù‡ Ù…ÛŒâ€ŒØ´ÙˆØ¯ Ùˆ Ù‡ÛŒÚ† Ø³Ø¤Ø§Ù„ÛŒ ØªÚ©Ø±Ø§Ø± Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯.
        if ($sourceDestinationId) {
            $this->recordSourceAssociation($sourceDestinationId, $parsed);
        }

        if ($existing) {
            ContentSyncOperation::log(
                $bot->id,
                $adminChatId,
                $origin,
                $existing->id,
                ContentSyncOperation::OP_REGISTER,
                ContentSyncOperation::RESULT_DUPLICATE,
                'source url already registered'
            );

            return [
                'status' => 'duplicate',
                'content' => $existing->load('versions'),
                'parsed' => $parsed,
                'duplicate' => true,
                'source_destination_id' => $sourceDestinationId,
            ];
        }

        $createData = [
            'bot_id' => $bot->id,
            'content_type' => $contentType ?? ContentSyncContent::CONTENT_TYPE_TEXT,
            'created_by_chat_id' => $adminChatId,
            'created_by_origin' => $origin,
            'source_platform' => $parsed['platform'],
            'source_channel_id' => $channelId,
            'source_message_id' => $messageId,
            'source_url' => $parsed['canonical_url'],
            'source_url_raw' => mb_substr(trim($rawUrl), 0, 500),
        ];

        if ($media !== null) {
            $createData['media_path'] = $media['media_path'] ?? null;
            $createData['file_id'] = $media['file_id'] ?? null;
            $createData['file_name'] = $media['file_name'] ?? null;
            $createData['mime_type'] = $media['mime_type'] ?? null;
        }

        $content = ContentSyncContent::create($createData);

        // Ù†Ø³Ø®Ù‡ Ø®ÙˆØ¯ Ù¾ÛŒØ§Ù… Ù…Ø¨Ø¯Ø£ (Ù„ÛŒÙ†Ú©ÛŒ Ú©Ù‡ Ø§Ø¯Ù…ÛŒÙ† ÙØ±Ø³ØªØ§Ø¯Ù‡ â€” Ø§Ø² Ù‚Ø¨Ù„ Ø¯Ø± Ú©Ø§Ù†Ø§Ù„ Ù…Ø¨Ø¯Ø£ Ù…Ù†ØªØ´Ø±Ø´Ø¯Ù‡)
        // ÙˆØ¶Ø¹ÛŒØª existing_source: Ù‡Ø±Ú¯Ø² Ø¯ÙˆØ¨Ø§Ø±Ù‡ Ø§Ø±Ø³Ø§Ù„ Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯ Ùˆ Â«failedÂ» Ù‡Ù… Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯Ø›
        // ÙÙ‚Ø· Ù…Ø±Ø¬Ø¹ Ø§Ø±Ø¬Ø§Ø¹ Ø¨Ø§ post_url + message_id Ø§ØµÙ„Ù Ù¾ÛŒØ§Ù….
        ContentSyncVersion::create([
            'content_id' => $content->id,
            'bot_id' => $bot->id,
            'destination_id' => $sourceDestinationId,
            'platform' => $parsed['platform'],
            'channel_id' => $channelId,
            // Ø¨Ø±Ø§ÛŒ Ù†Ù…Ø§ÛŒØ´ Ø¯Ø± Ú¯Ø²Ø§Ø±Ø´: Ø§Ú¯Ø± Ù„ÛŒÙ†Ú© username Ø¬Ø¯Ø§ Ù†Ø¯Ø§Ø´ØªÙ‡ Ø¨Ø§Ø´Ø¯ (Ø§ÛŒØªØ§/ØªÙ„Ú¯Ø±Ø§Ù…)ØŒ
            // Ø®ÙˆØ¯ Ø´Ù†Ø§Ø³Ù‡â€ŒÛŒ Ú©Ø§Ù†Ø§Ù„ Ù†Ù…Ø§ÛŒØ´ Ø¯Ø§Ø¯Ù‡ Ù…ÛŒâ€ŒØ´ÙˆØ¯.
            'channel_username' => $parsed['channel_username'] ?? ($parsed['channel_identifier'] ?? null),
            'message_id' => $messageId,
            'post_url' => $parsed['canonical_url'],
            'link_status' => ContentSyncVersion::LINK_CONFIRMED,
            'publish_status' => ContentSyncVersion::STATUS_EXISTING_SOURCE,
            'chunks_count' => 1,
        ]);

        ContentSyncOperation::log(
            $bot->id,
            $adminChatId,
            $origin,
            $content->id,
            ContentSyncOperation::OP_REGISTER,
            ContentSyncOperation::RESULT_OK
        );

        return [
            'status' => 'registered',
            'content' => $content->load('versions'),
            'parsed' => $parsed,
            'duplicate' => false,
            'source_destination_id' => $sourceDestinationId,
        ];
    }

    /* ------------------------------------------------------------------
     * 2) Ø¯Ø±ÛŒØ§ÙØª Ù…ØªÙ† (fast mode â€” step 2)
     * ------------------------------------------------------------------ */

    public function attachText(
        ContentSyncContent $content,
        string $text,
        ?string $contentType = null,
        ?array $media = null
    ): ContentSyncContent {
        $text = $text === null ? '' : (string) $text;

        $fill = [
            'text' => $text,
            'text_hash' => hash('sha256', $text),
        ];

        if ($contentType !== null) {
            $fill['content_type'] = $contentType;
        }
        if ($media !== null) {
            $fill['media_path'] = $media['media_path'] ?? null;
            $fill['file_id'] = $media['file_id'] ?? null;
            $fill['file_name'] = $media['file_name'] ?? null;
            $fill['mime_type'] = $media['mime_type'] ?? null;
        }

        $content->forceFill($fill)->save();

        ContentSyncOperation::log(
            (int) $content->bot_id,
            $content->created_by_chat_id,
            (string) $content->created_by_origin,
            $content->id,
            ContentSyncOperation::OP_ATTACH_TEXT,
            ContentSyncOperation::RESULT_OK
        );

        return $content->fresh();
    }

    /* ------------------------------------------------------------------
     * 3) ØªØ¹ÛŒÛŒÙ† ØªÚ¯ â€” Ø¨Ø¯ÙˆÙ† Ø³Ø¤Ø§Ù„ ÙˆÙ‚ØªÛŒ Ø§Ø¨Ù‡Ø§Ù… Ù†ÛŒØ³Øª
     * ------------------------------------------------------------------ */

    /**
     * Ù‚ÙˆØ§Ù†ÛŒÙ†:
     *  - ØªÚ¯ Ú©Ø§Ù†Ø§Ù„ Ù…Ø¨Ø¯Ø£ (Ø§Ú¯Ø± Ø«Ø¨Øª Ø´Ø¯Ù‡) > ØªÚ¯ Ù¾ÛŒØ´Ù†Ù‡Ø§Ø¯ÛŒ Ø§Ø¯Ù…ÛŒÙ† > Ø¢Ø®Ø±ÛŒÙ† ØªÚ¯ Ø§Ø¯Ù…ÛŒÙ† > ÙÙ‚Ø· ÛŒÚ© ØªÚ¯
     *  - ÙÙ‚Ø· ÙˆÙ‚ØªÛŒ Ú†Ù†Ø¯ ØªÚ¯ Ù‡Ø³Øª Ùˆ Ù‡ÛŒÚ†â€ŒÚ©Ø¯Ø§Ù… Ø¨Ø§Ù„Ø§ Ø±Ø§ Ù†Ø¯Ø§Ø±Ø¯ Ø³Ø¤Ø§Ù„ Ù…ÛŒâ€ŒØ´ÙˆØ¯.
     *
     * @return array{status: string, tag: string|null, groups: array}
     *   status âˆˆ ok | ask
     */
    public function resolveTag(
        int $botId,
        ?string $sourceDestinationId,
        ?string $adminHintTag = null,
        ?string $adminChatId = null,
        string $origin = 'bale',
        bool $useFast = true
    ): array {
        $groups = $this->service->listTagGroups($botId);

        if ($groups === []) {
            return ['status' => 'ask', 'tag' => null, 'groups' => []];
        }

        $keys = array_map(fn (array $g) => $g['key'], $groups);

        // 1) ØªÚ¯ Ú©Ø§Ù†Ø§Ù„ Ù…Ø¨Ø¯Ø£
        if ($sourceDestinationId) {
            $sourceDest = ChannelPosterDestination::find($sourceDestinationId);
            if ($sourceDest && trim((string) $sourceDest->tag) !== '' && in_array(trim((string) $sourceDest->tag), $keys, true)) {
                return $this->tagOk($botId, $adminChatId, $origin, trim((string) $sourceDest->tag), $groups);
            }
        }

        // 2) ÙÙ‚Ø· ÛŒÚ© ØªÚ¯
        if (count($groups) === 1) {
            return $this->tagOk($botId, $adminChatId, $origin, $keys[0], $groups);
        }

        // 3) ØªÚ¯ Ù¾ÛŒØ´Ù†Ù‡Ø§Ø¯ÛŒ Ø§Ø¯Ù…ÛŒÙ† (Ø¨Ø±Ø§ÛŒ /sync Ø¯Ø³ØªÛŒ ÛŒØ§ Ø§Ù†ØªØ®Ø§Ø¨ Ø¨Ø¹Ø¯ÛŒ)
        if ($adminHintTag !== null && $adminHintTag !== '' && in_array($adminHintTag, $keys, true)) {
            return $this->tagOk($botId, $adminChatId, $origin, $adminHintTag, $groups);
        }

        // 4) Ø¢Ø®Ø±ÛŒÙ† ØªÚ¯ Ø§ÛŒÙ† Ø§Ø¯Ù…ÛŒÙ† â€” ÙÙ‚Ø· ÙˆÙ‚ØªÛŒ Ú©Ø§Ù†Ø§Ù„ Ù…Ø¨Ø¯Ø£ Ø¨Ù‡â€ŒØ·ÙˆØ± Ø¯Ù‚ÛŒÙ‚ Ø´Ù†Ø§Ø³Ø§ÛŒÛŒ Ø´Ø¯Ù‡
        // (Â§1: Ø§Ø³ØªÙØ§Ø¯Ù‡ Ø§Ø² last_tag Ø¨Ø±Ø§ÛŒ Ú©Ø§Ù†Ø§Ù„ Ù†Ø§Ø´Ù†Ø§Ø®ØªÙ‡ Ø¨Ø§Ø¹Ø« Ø§Ù†ØªØ´Ø§Ø± Ø¯Ø± ØªÚ¯ Ø§Ø´ØªØ¨Ø§Ù‡ Ù…ÛŒâ€ŒØ´Ø¯)
        if ($useFast && $adminChatId !== null && $sourceDestinationId !== null) {
            $last = ContentSyncAdminPrefs::where('bot_id', $botId)
                ->where('admin_chat_id', $adminChatId)
                ->where('origin', $origin)
                ->value('last_tag');
            if ($last !== null && trim((string) $last) !== '' && in_array(trim((string) $last), $keys, true)) {
                return $this->tagOk($botId, $adminChatId, $origin, trim((string) $last), $groups);
            }
        }

        return ['status' => 'ask', 'tag' => null, 'groups' => $groups];
    }

    private function tagOk(int $botId, ?string $adminChatId, string $origin, string $tag, array $groups): array
    {
        if ($adminChatId !== null) {
            ContentSyncAdminPrefs::rememberTag($botId, $adminChatId, $origin, $tag);
        }

        return ['status' => 'ok', 'tag' => $tag, 'groups' => $groups];
    }

    /* ------------------------------------------------------------------
     * 4) Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒ Ù‚Ø§Ø¨Ù„ Ø§Ù†ØªØ´Ø§Ø± (Ù‚Ø§Ù†ÙˆÙ† Ø­Ø°Ù ØªÚ©Ø±Ø§Ø±ÛŒ + Ø´Ù†Ø§Ø³Ø§ÛŒÛŒ Ø¯Ù‚ÛŒÙ‚ Ú©Ø§Ù†Ø§Ù„ Ù…Ø¨Ø¯Ø£)
     * ------------------------------------------------------------------ */

    /**
     * Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒ Ù‚Ø§Ø¨Ù„ Ø§Ù†ØªØ´Ø§Ø± (Ù¾Ø´ØªÛŒØ¨Ø§Ù†ÛŒ Ø§Ø² resolveTargetsDetailed).
     */
    public function resolveTargets(ContentSyncContent $content, string $tag): Collection
    {
        return $this->resolveTargetsDetailed($content, $tag)['targets'];
    }

    /**
     * Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒ Ù‚Ø§Ø¨Ù„ Ø§Ù†ØªØ´Ø§Ø± + Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒ Ø­Ø°Ùâ€ŒØ´Ø¯Ù‡ Ø¨Ø§ Ø¯Ù„ÛŒÙ„ (Ø¨Ø±Ø§ÛŒ Ú¯Ø²Ø§Ø±Ø´ Ùˆ Ø¨Ø±Ø±Ø³ÛŒ Ø§Ø¯Ù…ÛŒÙ†).
     *
     * ÙÛŒÙ„ØªØ± Ù‚Ø¨Ù„ Ø§Ø² Ù‡Ø± ÙØ±Ø§Ø®ÙˆØ§Ù†ÛŒ API Ø§Ø¹Ù…Ø§Ù„ Ù…ÛŒâ€ŒØ´ÙˆØ¯ (Ù†Ù‡ ÙÙ‚Ø· Ø¯Ø± Ù†Ù…Ø§ÛŒØ´).
     *
     * Ù‚Ø§Ù†ÙˆÙ† Ù¾ÛŒØ´â€ŒÙØ±Ø¶ (exclude_source_channel): ÙÙ‚Ø· Ú©Ø§Ù†Ø§Ù„ÛŒ Ú©Ù‡ Ù„ÛŒÙ†Ú© Ø§ØµÙ„ÛŒ Ø§Ø² Ø¢Ù†
     * Ø¢Ù…Ø¯Ù‡ Ø­Ø°Ù Ù…ÛŒâ€ŒØ´ÙˆØ¯Ø› Ú©Ø§Ù†Ø§Ù„â€ŒÙ‡Ø§ÛŒ Ø¯ÛŒÚ¯Ø± Ø­ØªÛŒ Ø¯Ø± Ù‡Ù…Ø§Ù† Ù¾ÛŒØ§Ù…â€ŒØ±Ø³Ø§Ù† Ù…Ù†ØªØ´Ø± Ù…ÛŒâ€ŒØ´ÙˆÙ†Ø¯.
     * Ø­Ø§Ù„Øª exclude_source_platform: Ù‡Ù…Ù‡â€ŒÛŒ Ú©Ø§Ù†Ø§Ù„â€ŒÙ‡Ø§ÛŒ Ù‡Ù…Ø§Ù† Ù¾ÛŒØ§Ù…â€ŒØ±Ø³Ø§Ù† Ø­Ø°Ù Ù…ÛŒâ€ŒØ´ÙˆÙ†Ø¯.
     * Ø§Ú¯Ø± ØªØ·Ø¨ÛŒÙ‚ Ø´Ù†Ø§Ø³Ù‡ Ù…Ø¨Ù‡Ù… Ø¨Ø§Ø´Ø¯ (suspicious) Ø¢Ù† Ù…Ù‚ØµØ¯ Ù…ØªÙˆÙ‚Ù Ùˆ Ø¨Ø±Ø§ÛŒ Ø¨Ø±Ø±Ø³ÛŒ
     * Ø§Ø¯Ù…ÛŒÙ† Ø¨Ù‡ Ú¯Ø²Ø§Ø±Ø´ Ø§Ø¶Ø§ÙÙ‡ Ù…ÛŒâ€ŒØ´ÙˆØ¯.
     *
     * @return array{targets: Collection, excluded: array<int, array{0: ChannelPosterDestination, 1: string}>}
     */
    public function resolveTargetsDetailed(
        ContentSyncContent $content,
        string $tag,
        ?string $adminChatId = null,
        string $origin = 'bale'
    ): array {
        // Â§2: ÙÙ‚Ø· Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒ ÙØ¹Ø§Ù„Ù ØªÚ¯ Ø§Ù†ØªØ®Ø§Ø¨â€ŒØ´Ø¯Ù‡. Ù‡ÛŒÚ† fallback Ø¨Ù‡ Ù‡Ù…Ù‡â€ŒÛŒ Ú©Ø§Ù†Ø§Ù„â€ŒÙ‡Ø§ Ù†Ø¯Ø§Ø±ÛŒÙ… â€”
        // Ø§Ú¯Ø± ØªÚ¯ Ø®Ø§Ù„ÛŒ ÛŒØ§ Ø¨Ø¯ÙˆÙ† Ù…Ù‚ØµØ¯ Ø¨Ø§Ø´Ø¯ØŒ Ø§Ù†ØªØ´Ø§Ø±ÛŒ Ø§Ù†Ø¬Ø§Ù… Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯ (Ù…Ø¨Ù„Øº Â«no targetsÂ»).
        $destinations = $tag === 'all'
            ? collect()
            : $this->service->resolveByTag($content->bot_id, $tag);

        $dedupMode = ContentSyncAdminPrefs::getDedupMode(
            $content->bot_id,
            (string) ($adminChatId ?? ''),
            $origin
        );
        $versioned = $content->versions()->pluck('destination_id')->filter()->all();

        $targets = [];
        $excluded = [];

        foreach ($destinations as $destination) {
            // Ù‚Ø¨Ù„Ø§Ù‹ Ù†Ø³Ø®Ù‡â€ŒØ§ÛŒ Ø¨Ø±Ø§ÛŒ Ø§ÛŒÙ† Ù…Ù‚ØµØ¯ Ø«Ø¨Øª Ø´Ø¯Ù‡ â†’ Ù‡Ø±Ú¯Ø² Ø¯ÙˆØ¨Ø§Ø±Ù‡ Ø§Ø±Ø³Ø§Ù„ Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯
            if (in_array($destination->id, $versioned, true)) {
                $excluded[] = [$destination, 'already_published'];
                continue;
            }

            if ($destination->platform === $content->source_platform) {
                if ($dedupMode === ContentSyncAdminPrefs::DEDUP_SOURCE_PLATFORM) {
                    $excluded[] = [$destination, $this->sourceChannelVerdict($content, $destination) === true
                        ? 'source_channel'
                        : 'source_platform'];
                    continue;
                }

                $verdict = $this->sourceChannelVerdict($content, $destination);
                if ($verdict === true) {
                    $excluded[] = [$destination, 'source_channel'];
                    continue;
                }
                if ($verdict === null) {
                    // SAJEDI2 Phase 2 â€” Fix 3: fail-open Ø¨Ø±Ø§ÛŒ Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒ Ù‡Ù…â€ŒÙ¾Ù„ØªÙØ±Ù…Ù Ù…Ø¨Ù‡Ù….
                    // ØªØ·Ø¨ÛŒÙ‚ Ù…Ø¨Ù‡Ù… (Ù…Ø«Ù„Ø§Ù‹ username Ù…Ø¨Ø¯Ø£ Ø¯Ø± Ù…Ù‚Ø§Ø¨Ù„ chat id Ø¹Ø¯Ø¯ÛŒ Ù…Ù‚ØµØ¯)
                    // Ø¯ÛŒÚ¯Ø± Ù…Ø§Ù†Ø¹ Ø§Ù†ØªØ´Ø§Ø± Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯Ø› Ù‡Ø´Ø¯Ø§Ø± Ø«Ø¨Øª Ù…ÛŒâ€ŒØ´ÙˆØ¯ ØªØ§ Ø§Ø¯Ù…ÛŒÙ† Ø¨ØªÙˆØ§Ù†Ø¯
                    // Ø¨Ø±Ø±Ø³ÛŒ Ú©Ù†Ø¯ØŒ ÙˆÙ„ÛŒ Ø§Ù†ØªØ´Ø§Ø± Ø§Ù†Ø¬Ø§Ù… Ù…ÛŒâ€ŒÚ¯ÛŒØ±Ø¯ (fail-open).
                    Log::warning('ContentSync: same-platform verdict ambiguous, failing open', [
                        'destination' => $destination->id,
                        'platform' => $destination->platform,
                        'source_channel' => $content->source_channel_id,
                    ]);
                    // fall through to include in targets
                }
                // verdict === false: Ú©Ø§Ù†Ø§Ù„Ù Ø¯ÛŒÚ¯Ø±Ù Ù‡Ù…Ø§Ù† Ù¾ÛŒØ§Ù…â€ŒØ±Ø³Ø§Ù† â†’ Ù‚Ø§Ø¨Ù„ Ø§Ù†ØªØ´Ø§Ø±
            }

            $targets[] = $destination;
        }

        return [
            'targets' => collect($targets)->values(),
            'excluded' => $excluded,
        ];
    }

    /**
     * Ø¢ÛŒØ§ Ù…Ù‚ØµØ¯ Ù‡Ù…Ø§Ù† Ú©Ø§Ù†Ø§Ù„Ù Ù…Ø¨Ø¯Ø£Ù Ù„ÛŒÙ†Ú© Ø§Ø³ØªØŸ (ØªØ·Ø¨ÛŒÙ‚ Ø¨Ø± Ù¾Ø§ÛŒÙ‡â€ŒÛŒ Ø´Ù†Ø§Ø³Ù‡â€ŒÛŒ Ù†Ø±Ù…Ø§Ù„â€ŒØ´Ø¯Ù‡)
     *
     * true  â€” Ù…Ø·Ù…Ø¦Ù†: Ù‡Ù…Ø§Ù† Ú©Ø§Ù†Ø§Ù„ Ø§Ø³Øª (Ø­Ø°Ù Ù…ÛŒâ€ŒØ´ÙˆØ¯)
     * false â€” Ù…Ø·Ù…Ø¦Ù†: Ú©Ø§Ù†Ø§Ù„ Ø¯ÛŒÚ¯Ø± Ø§Ø³Øª (Ù‚Ø§Ø¨Ù„ Ø§Ù†ØªØ´Ø§Ø±)
     * null  â€” Ù…Ø¨Ù‡Ù…: Ù†Ù…ÛŒâ€ŒØªÙˆØ§Ù† Ø§Ø«Ø¨Ø§Øª Ú©Ø±Ø¯ Ú©Ù‡ ÛŒÚ©ÛŒ Ù†ÛŒØ³ØªÙ†Ø¯ (Ù…ØªÙˆÙ‚Ù + Ú¯Ø²Ø§Ø±Ø´)
     */
    public function sourceChannelVerdict(ContentSyncContent $content, ChannelPosterDestination $destination): ?bool
    {
        if ($destination->platform !== $content->source_platform) {
            return false;
        }

        $sourceChannel = trim((string) $content->source_channel_id);
        $destChatId = trim((string) $destination->channel_chat_id);
        $destUsername = ltrim(trim((string) ($destination->channel_username ?? '')), '@');

        if ($sourceChannel === '') {
            return null;
        }

        // ØªÙ„Ú¯Ø±Ø§Ù… â€” Ú©Ø§Ù†Ø§Ù„ Ø®ØµÙˆØµÛŒ (Ù„ÛŒÙ†Ú© t.me/c/{shortId}/...)
        if (str_starts_with($sourceChannel, 'c/')) {
            $short = ltrim(substr($sourceChannel, 2), '0') ?: '0';
            $isNumericDest = ctype_digit($destChatId)
                || (str_starts_with($destChatId, '-') && ctype_digit(substr($destChatId, 1)));
            if ($isNumericDest) {
                $normalizedDest = ltrim($destChatId, '-');
                // chat id ÙˆØ§Ù‚Ø¹ÛŒ ØªÙ„Ú¯Ø±Ø§Ù… = -(1000000000000 + shortId)
                $expected = (string) (1000000000000 + (int) $short);
                if ($normalizedDest === $expected || $normalizedDest === $short) {
                    return true;
                }
                return false; // Ù…Ù‚ØµØ¯ Ø¹Ø¯Ø¯ÛŒ Ùˆ Ù…Ø´Ø®Øµ Ø§Ø³Øª â†’ Ù…Ø·Ù…Ø¦Ù†Ø§ Ú©Ø§Ù†Ø§Ù„ Ø¯ÛŒÚ¯Ø±
            }
            // Ù…Ù‚ØµØ¯ Ø¨Ø§ username Ø°Ø®ÛŒØ±Ù‡ Ø´Ø¯Ù‡Ø› short id Ù‚Ø§Ø¨Ù„ ØªØ·Ø¨ÛŒÙ‚ Ù…Ø·Ù…Ø¦Ù† Ø¨Ø§ username Ù†ÛŒØ³Øª
            return null;
        }

        // Ù…Ù‚Ø§ÛŒØ³Ù‡ Ø¹Ø¯Ø¯ÛŒ (Ø¨Ù„Ù‡: chat id Ø¹Ø¯Ø¯ÛŒ)
        $isNumericSource = ctype_digit($sourceChannel);
        $isNumericDest = ctype_digit($destChatId)
            || (str_starts_with($destChatId, '-') && ctype_digit(substr($destChatId, 1)));
        if ($isNumericSource && $isNumericDest) {
            return ltrim($sourceChannel, '0') === ltrim(ltrim($destChatId, '-'), '0');
        }

        // SAJEDI2 Phase 2 â€” Fix 3: ÙˆÙ‚ØªÛŒ Ù…Ø¨Ø¯Ø£ username Ø§Ø³ØªØŒ Ù…Ù‚ØµØ¯ Ø±Ø§ Ù‡Ù… Ø¨Ø§
        // channel_username Ùˆ Ù‡Ù… Ø¨Ø§ channel_chat_id Ù…Ù‚Ø§ÛŒØ³Ù‡ Ù…ÛŒâ€ŒÚ©Ù†ÛŒÙ…. Ø§Ú¯Ø± Ù‡Ø± Ø¯Ùˆ
        // Ù…ÙˆØ¬ÙˆØ¯ Ø¨Ø§Ø´Ù†Ø¯ ÙˆÙ„ÛŒ Ù‡ÛŒÚ†â€ŒÚ©Ø¯Ø§Ù… Ø¨Ø§ Ù…Ø¨Ø¯Ø£ Ø¬ÙˆØ± Ø¯Ø± Ù†ÛŒÙØªØ¯ â†’ Ù…Ø·Ù…Ø¦Ù†Ø§ Ú©Ø§Ù†Ø§Ù„ Ø¯ÛŒÚ¯Ø±.
        // ÙÙ‚Ø· ÙˆÙ‚ØªÛŒ Ù‡ÛŒÚ† Ø´Ù†Ø§Ø³Ù‡â€ŒÛŒ Ù‚Ø§Ø¨Ù„â€ŒÙ…Ù‚Ø§ÛŒØ³Ù‡â€ŒØ§ÛŒ Ø¯Ø± Ù…Ù‚ØµØ¯ Ù†ÛŒØ³Øª â†’ null (Ù…Ø¨Ù‡Ù…).
        $sourceUser = ltrim($sourceChannel, '@');
        $sourceIsUsername = preg_match('/^[A-Za-z][A-Za-z0-9_\-]{2,}$/', $sourceUser) === 1;

        if ($sourceIsUsername) {
            // Ù…Ù‚Ø§ÛŒØ³Ù‡ Ø¨Ø§ channel_username
            if ($destUsername !== ''
                && preg_match('/^[A-Za-z][A-Za-z0-9_\-]{2,}$/', $destUsername) === 1
            ) {
                return strcasecmp($sourceUser, $destUsername) === 0;
            }

            // Ù…Ù‚Ø§ÛŒØ³Ù‡ Ø¨Ø§ channel_chat_id (ÙˆÙ‚ØªÛŒ Ù…Ù‚ØµØ¯ Ø¨Ø§ username Ø°Ø®ÛŒØ±Ù‡ Ø´Ø¯Ù‡)
            $destChatIdAsUser = ltrim($destChatId, '@');
            if ($destChatId !== ''
                && !ctype_digit($destChatIdAsUser)
                && preg_match('/^[A-Za-z][A-Za-z0-9_\-]{2,}$/', $destChatIdAsUser) === 1
            ) {
                return strcasecmp($sourceUser, $destChatIdAsUser) === 0;
            }

            // Ù‡Ø± Ø¯Ùˆ Ø´Ù†Ø§Ø³Ù‡â€ŒÛŒ Ù…Ù‚ØµØ¯ Ù…ÙˆØ¬ÙˆØ¯ Ø¨ÙˆØ¯Ù†Ø¯ ÙˆÙ„ÛŒ Ù‡ÛŒÚ†â€ŒÚ©Ø¯Ø§Ù… Ø¨Ø§ username Ù…Ø¨Ø¯Ø£
            // Ø¬ÙˆØ± Ø¯Ø± Ù†ÛŒÙØªØ¯ â†’ Ù…Ø·Ù…Ø¦Ù†Ø§ Ú©Ø§Ù†Ø§Ù„ Ø¯ÛŒÚ¯Ø± (Ù†Ù‡ Ù…Ø¨Ù‡Ù…).
            if ($destUsername !== '' || ($destChatId !== '' && !ctype_digit($destChatIdAsUser))) {
                return false;
            }

            // Ù…Ù‚ØµØ¯ Ù‡ÛŒÚ† Ø´Ù†Ø§Ø³Ù‡â€ŒÛŒ username Ù‚Ø§Ø¨Ù„â€ŒÙ…Ù‚Ø§ÛŒØ³Ù‡â€ŒØ§ÛŒ Ù†Ø¯Ø§Ø±Ø¯ (ÙÙ‚Ø· Ø¹Ø¯Ø¯ÛŒ ÛŒØ§ Ø®Ø§Ù„ÛŒ)
            return null;
        }

        // Ù…Ø¨Ø¯Ø£ username Ù†ÛŒØ³Øª (Ù…Ø«Ù„Ø§Ù‹ Ø¹Ø¯Ø¯ÛŒ) ÙˆÙ„ÛŒ Ù…Ù‚ØµØ¯ username Ø§Ø³Øª â€” ÙØ±Ù…Øªâ€ŒÙ‡Ø§
        // Ø¬ÙˆØ± Ø¯Ø± Ù†Ù…ÛŒâ€ŒØ¢ÛŒÙ†Ø¯Ø› ÙÙ‚Ø· ÙˆÙ‚ØªÛŒ Ù…Ù‚ØµØ¯ Ø§ØµÙ„Ø§Ù‹ Ø´Ù†Ø§Ø³Ù‡â€ŒÛŒ Ù‚Ø§Ø¨Ù„â€ŒÙ…Ù‚Ø§ÛŒØ³Ù‡â€ŒØ§ÛŒ Ù†Ø¯Ø§Ø±Ø¯
        // Ù…Ø¨Ù‡Ù… Ø§Ø³Øª.
        if ($destUsername !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_\-]{2,}$/', $destUsername) === 1) {
            return false; // Ù…Ù‚ØµØ¯ username Ø¯Ø§Ø±Ø¯ØŒ Ù…Ø¨Ø¯Ø£ Ù†Ø¯Ø§Ø±Ø¯ â†’ Ú©Ø§Ù†Ø§Ù„ Ø¯ÛŒÚ¯Ø±
        }

        // ÙØ±Ù…Øªâ€ŒÙ‡Ø§ Ø¨Ø§ Ù‡Ù… Ø¬ÙˆØ± Ø¯Ø± Ù†Ù…ÛŒâ€ŒØ¢ÛŒÙ†Ø¯ (Ù…Ø«Ù„Ø§Ù‹ username Ø¯Ø± Ù…Ù‚Ø§Ø¨Ù„ chat id Ø¹Ø¯Ø¯ÛŒ)
        return null;
    }

    /**
     * Ù…Ù‚ØµØ¯ÛŒ Ú©Ù‡ ÛŒÚ© Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£ Ø¨Ù‡ Ø¢Ù† Ù…Ø±Ø¨ÙˆØ· Ø§Ø³Øª (Ø§Ú¯Ø± Ø«Ø¨Øª Ø´Ø¯Ù‡ Ø¨Ø§Ø´Ø¯).
     */
    public function matchDestination(int $botId, array $parsed): ?int
    {
        $destinations = ChannelPosterDestination::where('bot_id', $botId)
            ->where('is_active', true)
            ->where('platform', $parsed['platform'])
            ->get();

        foreach ($destinations as $dest) {
            if (PostUrlParser::matchesDestination($parsed, $dest)) {
                return $dest->id;
            }
        }

        return null;
    }

    /**
     * Â§1: Ø«Ø¨Øª Ø§Ø±ØªØ¨Ø§Ø· Ù…Ø¹ØªØ¨Ø± Ø´Ù†Ø§Ø³Ù‡â€ŒÙ‡Ø§ÛŒ ÛŒÚ© Ú©Ø§Ù†Ø§Ù„ (username Ø¹Ù…ÙˆÙ…ÛŒ â†” chat id Ø¹Ø¯Ø¯ÛŒ).
     *
     * Ø§Ú¯Ø± Ù…Ù‚ØµØ¯ Ø¨Ø§ ÛŒÚ© ÙØ±Ù…Øª Ø´Ù†Ø§Ø³Ù‡ Ø°Ø®ÛŒØ±Ù‡ Ø´Ø¯Ù‡ Ùˆ Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£ ÙØ±Ù…Øª Ø¯ÛŒÚ¯Ø±ÛŒ Ø§Ø² Ù‡Ù…Ø§Ù†
     * Ú©Ø§Ù†Ø§Ù„ Ø±Ø§ Ù†Ø´Ø§Ù† Ù…ÛŒâ€ŒØ¯Ù‡Ø¯ØŒ Ù‡Ø± Ø¯Ùˆ Ø´Ù†Ø§Ø³Ù‡ Ø¯Ø± Ù…Ù‚ØµØ¯ Ù†Ú¯Ù‡ Ø¯Ø§Ø´ØªÙ‡ Ù…ÛŒâ€ŒØ´ÙˆÙ†Ø¯ ØªØ§ Ø¯Ø±
     * ÙØ±Ø§Ø®ÙˆØ§Ù†ÛŒâ€ŒÙ‡Ø§ÛŒ Ø¨Ø¹Ø¯ÛŒ ØªØ·Ø¨ÛŒÙ‚ Ø¯Ù‚ÛŒÙ‚ Ùˆ Ø®ÙˆØ¯Ú©Ø§Ø± Ø§Ù†Ø¬Ø§Ù… Ø´ÙˆØ¯.
     */
    public function recordSourceAssociation(int $destinationId, array $parsed): void
    {
        $destination = ChannelPosterDestination::find($destinationId);
        if (!$destination) {
            return;
        }

        $linkUsername = trim((string) ($parsed['channel_username'] ?? ''));
        $linkIdentifier = trim((string) ($parsed['channel_identifier'] ?? ''));

        $update = [];

        // username Ù…Ø¹ØªØ¨Ø± Ù„ÛŒÙ†Ú© â€” Ø§Ú¯Ø± Ø¯Ø± Ù…Ù‚ØµØ¯ Ø°Ø®ÛŒØ±Ù‡ Ù†ÛŒØ³ØªØŒ Ø«Ø¨Øª Ù…ÛŒâ€ŒØ´ÙˆØ¯
        if ($linkUsername !== ''
            && preg_match('/^[A-Za-z0-9_\-]+$/', $linkUsername) === 1
            && trim((string) ($destination->channel_username ?? '')) === ''
        ) {
            $update['channel_username'] = $linkUsername;
        }

        // Ù„ÛŒÙ†Ú© Ø§ØµÙ„ÛŒ (Ø¨Ù‡ØªØ±ÛŒÙ† Ù…Ø±Ø¬Ø¹ ØªØ·Ø¨ÛŒÙ‚ Ø¨Ø¹Ø¯ÛŒ) â€” Ø§Ú¯Ø± Ø®Ø§Ù„ÛŒ Ø§Ø³ØªØŒ Ø«Ø¨Øª Ù…ÛŒâ€ŒØ´ÙˆØ¯
        if (trim((string) ($destination->channel_link ?? '')) === '' && !empty($parsed['canonical_url'])) {
            $update['channel_link'] = $parsed['canonical_url'];
        }

        // Ø¯Ø± Ø¨Ù„Ù‡: Ø§Ú¯Ø± Ù…Ù‚ØµØ¯ Ø¨Ø§ username Ø°Ø®ÛŒØ±Ù‡ Ø´Ø¯Ù‡ ÙˆÙ„ÛŒ Ù„ÛŒÙ†Ú© chat id Ø¹Ø¯Ø¯ÛŒ Ø¯Ø§Ø±Ø¯
        // (ÛŒØ§ Ø¨Ø§Ù„Ø¹Ú©Ø³)ØŒ chat id Ø¹Ø¯Ø¯ÛŒ Ø¯Ø± Ù…Ù‚ØµØ¯ ØªÚ©Ù…ÛŒÙ„ Ù…ÛŒâ€ŒØ´ÙˆØ¯
        if ($parsed['platform'] === ChannelPosterDestination::PLATFORM_BALE && ctype_digit($linkIdentifier)) {
            $destChatId = trim((string) $destination->channel_chat_id);
            if (!ctype_digit($destChatId)) {
                $update['channel_chat_id'] = $linkIdentifier;
            }
        }

        if ($update !== []) {
            $destination->forceFill($update)->save();
        }
    }

    /* ------------------------------------------------------------------
     * 5) Ø§Ù†ØªØ´Ø§Ø± ÙÙˆØ±ÛŒ (fast mode â€” step 4)
     * ------------------------------------------------------------------ */

    /**
     * @param bool $signatureEnabled SAJEDI2 Phase 2 â€” Fix 1: Ø§Ù…Ø¶Ø§ÛŒ Ù…Ù‚ØµØ¯ Ø§Ø¹Ù…Ø§Ù„
     *   Ø´ÙˆØ¯ ÛŒØ§ Ù†Ù‡ (Ø§Ø² Ø³Ø¤Ø§Ù„ ÙˆÛŒØ²Ø§Ø±Ø¯Ù Ø§Ù…Ø¶Ø§ Ù…ÛŒâ€ŒØ¢ÛŒØ¯Ø› Ù¾ÛŒØ´â€ŒÙØ±Ø¶ false Ø¨Ø±Ø§ÛŒ Ø³Ø§Ø²Ú¯Ø§Ø±ÛŒ Ù…Ø¹Ú©ÙˆØ³).
     * @return array{results: array, any_published: bool, destinations: Collection}
     */
    public function publishImmediate(
        ContentSyncContent $content,
        string $tag,
        ChannelPosterPublisher $publisher,
        ?string $adminChatId = null,
        string $origin = 'bale',
        bool $signatureEnabled = false
    ): array {
        $targets = $this->resolveTargetsDetailed($content, $tag, $adminChatId, $origin)['targets'];
        $results = [];

        // Â§4: Ø§Ù…Ø¶Ø§ÛŒ Ù…Ù†Ø¨Ø¹ â€” Ø§Ø² ØªÙ†Ø¸ÛŒÙ…Ø§Øª Ø²Ù†Ø¯Ù‡ØŒ ÙÙ‚Ø· Ù‡Ù†Ú¯Ø§Ù… Ø§Ø±Ø³Ø§Ù„ Ø¨Ù‡ Ø§Ù†ØªÙ‡Ø§ Ø§Ø¶Ø§ÙÙ‡ Ù…ÛŒâ€ŒØ´ÙˆØ¯
        // (Ø³ØªÙˆÙ† text Ø¯Ø³Øªâ€ŒÙ†Ø®ÙˆØ±Ø¯Ù‡ Ù…ÛŒâ€ŒÙ…Ø§Ù†Ø¯ Ùˆ Ø¯Ø± retry ØªÚ©Ø±Ø§Ø± Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯).
        $attributionMode = ContentSyncAdminPrefs::getAttributionMode(
            $content->bot_id,
            (string) ($adminChatId ?? ''),
            $origin
        );

        $isMedia = $content->content_type !== ContentSyncContent::CONTENT_TYPE_TEXT;
        $chunks = $isMedia ? [] : TextChunker::split((string) $content->text);

        // CP-SMART-SIGNATURE-SETTINGS: Ø§Ù†ØªØ®Ø§Ø¨ ÙØ±ÛŒØ²â€ŒØ´Ø¯Ù‡Ù” random (Ø«Ø¨Ø§Øª retry)
        $frozenSelection = $signatureEnabled
            ? $this->service->freezeSignatureSelections($content->bot_id, $tag)
            : null;

        foreach ($targets as $destination) {
            // Engine: one shared path for signature + attribution across all scenarios
            $rendered = $this->engine->renderForDestination(
                $content->bot_id,
                $tag,
                $destination,
                (string) $content->content_type,
                (string) $content->text,
                $signatureEnabled,
                $frozenSelection,
                $attributionMode,
                $content
            );

            try {
                if ($isMedia) {
                    // Media path: publish with real content_type + file args
                    $result = $publisher->publish(
                        $destination->channel_chat_id,
                        (string) $content->content_type,
                        $rendered['text'],
                        $content->file_id ?? null,
                        $destination->platform,
                        $destination->bot_token,
                        $content->media_path ?? null,
                        $content->file_name ?? null,
                        $content->mime_type ?? null,
                        $rendered['parse_mode'],
                        $rendered['button']
                    );
                    $ok = $result['success'] ?? false;
                    $lastMessageId = $result['message_id'] ?? null;
                    $error = $result['error'] ?? null;
                } else {
                    // Text path: the engine already produced the final text
                    // (base + signature + attribution). Send it as a single
                    // chunk with an empty suffix so publishChunks does not
                    // double-append the attribution.
                    $finalText = (string) ($rendered['text'] ?? '');
                    [$ok, $lastMessageId, $error] = $this->publishChunks(
                        $publisher,
                        $destination,
                        [$finalText],
                        ''
                    );
                }
            } catch (Throwable $e) {
                $ok = false;
                $lastMessageId = null;
                $error = $e->getMessage();
            }

            $urlInfo = $ok
                ? PostUrlBuilder::build($destination, $lastMessageId, (string) ($destination->channel_username ?? ''))
                : ['url' => null, 'status' => ContentSyncVersion::LINK_NONE];

            $version = $this->upsertVersion($content, $destination, [
                'publish_status' => $ok ? ContentSyncVersion::STATUS_PUBLISHED : ContentSyncVersion::STATUS_FAILED,
                'message_id' => $lastMessageId,
                'post_url' => $ok ? $urlInfo['url'] : null,
                'link_status' => $ok ? $urlInfo['status'] : ContentSyncVersion::LINK_NONE,
                'published_at' => $ok ? now() : null,
                'last_error' => $ok ? null : $error,
                'chunks_count' => $isMedia ? 1 : count($chunks),
            ]);

            $this->service->logPublish(
                $content->bot_id,
                $destination->id,
                $destination->platform,
                $ok,
                $lastMessageId,
                $ok ? null : $error,
                null,
                $ok ? $urlInfo['url'] : null,
                $ok ? $urlInfo['status'] : null,
                $content->id
            );

            $results[] = [
                'destination_id' => $destination->id,
                'platform' => $destination->platform,
                'success' => $ok,
                'skipped' => false,
                'message_id' => $lastMessageId,
                'version_id' => $version->id,
            ];
        }

        ContentSyncOperation::log(
            $content->bot_id,
            $adminChatId,
            $origin,
            $content->id,
            ContentSyncOperation::OP_PUBLISH,
            $results !== [] && collect($results)->every(fn ($r) => $r['success'] || $r['skipped'])
                ? ContentSyncOperation::RESULT_OK
                : ContentSyncOperation::RESULT_FAILED
        );

        return [
            'results' => $results,
            'any_published' => collect($results)->contains(fn ($r) => $r['success']),
            'destinations' => $targets,
        ];
    }

    /* ------------------------------------------------------------------
     * 6) ØµÙ (Ù†Ø³Ø®Ù‡â€ŒÙ‡Ø§ÛŒ queued Ø¨Ø±Ø§ÛŒ Ù‡Ø± Ù…Ù‚ØµØ¯)
     * ------------------------------------------------------------------ */

    /**
     * @return array{queue: ChannelPosterQueue, version_count: int}
     */
    public function enqueueForTag(
        ContentSyncContent $content,
        string $tag,
        string $adminChatId,
        string $origin,
        ?Carbon $scheduledAt = null
    ): array {
        $targets = $this->resolveTargetsDetailed($content, $tag, $adminChatId, $origin)['targets'];
        $slot = $scheduledAt ?? $this->service->getNextSlot($content->bot_id, $tag);

        $isMedia = $content->content_type !== ContentSyncContent::CONTENT_TYPE_TEXT;
        $queue = $this->service->enqueue(
            $content->bot_id,
            $tag,
            $isMedia ? (string) $content->content_type : ContentSyncContent::CONTENT_TYPE_TEXT,
            $content->text,
            $isMedia ? ($content->file_id ?? null) : null,
            false,
            $slot,
            $adminChatId,
            $origin,
            $content->id,
            $isMedia ? ($content->media_path ?? null) : null,
            $isMedia ? ($content->file_name ?? null) : null,
            $isMedia ? ($content->mime_type ?? null) : null
        );

        // Â§4: Ø­Ø§Ù„Øª Ø§Ù…Ø¶Ø§ÛŒ Ù…Ù†Ø¨Ø¹ Ø¯Ø± Ù„Ø­Ø¸Ù‡ ØµÙâ€ŒØ¨Ù†Ø¯ÛŒ Â«ÙØ±ÛŒØ²Â» Ù…ÛŒâ€ŒØ´ÙˆØ¯ ØªØ§ Ø§Ù†ØªØ´Ø§Ø± Ø¨Ø¹Ø¯ÛŒ Ø§Ø²
        // ØµÙ Ø¯Ù‚ÛŒÙ‚Ø§Ù‹ Ù‡Ù…Ø§Ù† Ø±ÙØªØ§Ø±ÛŒ Ø¯Ø§Ø´ØªÙ‡ Ø¨Ø§Ø´Ø¯ Ú©Ù‡ Ù‡Ù†Ú¯Ø§Ù… Ø«Ø¨Øª Ø§Ù†ØªØ®Ø§Ø¨ Ø´Ø¯Ù‡ Ø¨ÙˆØ¯.
        $queue->forceFill([
            'source_attribution' => ContentSyncAdminPrefs::getAttributionMode(
                $content->bot_id,
                $adminChatId,
                $origin
            ),
        ])->save();

        $count = 0;
        foreach ($targets as $destination) {
            $this->upsertVersion($content, $destination, [
                'publish_status' => ContentSyncVersion::STATUS_QUEUED,
                'queue_id' => $queue->id,
                'chunks_count' => count(TextChunker::split((string) $content->text)),
            ]);
            $count++;
        }

        ContentSyncOperation::log(
            $content->bot_id,
            $adminChatId,
            $origin,
            $content->id,
            ContentSyncOperation::OP_ENQUEUE,
            $count > 0 ? ContentSyncOperation::RESULT_OK : ContentSyncOperation::RESULT_SKIPPED,
            $count > 0 ? null : 'no targets'
        );

        return ['queue' => $queue, 'version_count' => $count];
    }

    /* ------------------------------------------------------------------
     * 7) Ù†ØªÛŒØ¬Ù‡ ØµÙ â†’ Ø¨Ù‡â€ŒØ±ÙˆØ²Ø±Ø³Ø§Ù†ÛŒ Ù†Ø³Ø®Ù‡â€ŒÙ‡Ø§ (Ø§Ø² ChannelPosterQueuePublishService ØµØ¯Ø§ Ù…ÛŒâ€ŒØ´ÙˆØ¯)
     * ------------------------------------------------------------------ */

    /**
     * @param array $results Ù„ÛŒØ³Øª Ù†ØªØ§ÛŒØ¬ publishItem (destination_id, platform, success, message_id)
     */
    public function recordQueueResults(ChannelPosterQueue $item, array $results): void
    {
        $content = $item->content_id ? ContentSyncContent::find($item->content_id) : null;
        if (!$content) {
            return;
        }

        foreach ($results as $result) {
            $destinationId = $result['destination_id'] ?? null;
            if (!$destinationId) {
                continue;
            }

            $destination = ChannelPosterDestination::find($destinationId);
            if (!$destination) {
                continue;
            }

            $ok = (bool) ($result['success'] ?? false);
            $messageId = $result['message_id'] ?? null;
            $urlInfo = $ok
                ? PostUrlBuilder::build($destination, $messageId, (string) ($destination->channel_username ?? ''))
                : ['url' => null, 'status' => ContentSyncVersion::LINK_NONE];

            $this->upsertVersion($content, $destination, [
                'publish_status' => $ok ? ContentSyncVersion::STATUS_PUBLISHED : ContentSyncVersion::STATUS_FAILED,
                'message_id' => $messageId,
                'post_url' => $ok ? $urlInfo['url'] : null,
                'link_status' => $ok ? $urlInfo['status'] : ContentSyncVersion::LINK_NONE,
                'published_at' => $ok ? now() : null,
                'last_error' => $ok ? null : ($result['error'] ?? trans('bot.channel_sync_publish_failed')),
            ]);
        }
    }

    /* ------------------------------------------------------------------
     * 8) ØªÚ©Ø±Ø§Ø± Ù…ÙˆØ§Ø±Ø¯ Ù†Ø§Ù…ÙˆÙÙ‚
     * ------------------------------------------------------------------ */

    /**
     * @return array{results: array, any_published: bool}
     */
    public function retryFailed(
        ContentSyncContent $content,
        ChannelPosterPublisher $publisher,
        ?string $adminChatId = null,
        string $origin = 'bale'
    ): array {
        $failed = $content->versions()
            ->where('publish_status', ContentSyncVersion::STATUS_FAILED)
            ->whereNotNull('destination_id')
            ->get();

        if ($failed->isEmpty()) {
            return ['results' => [], 'any_published' => false];
        }

        $dedupMode = ContentSyncAdminPrefs::getDedupMode(
            $content->bot_id,
            (string) ($adminChatId ?? ''),
            $origin
        );
        $results = [];
        $isMedia = $content->content_type !== ContentSyncContent::CONTENT_TYPE_TEXT;
        $chunks = $isMedia ? [] : TextChunker::split((string) $content->text);

        foreach ($failed as $version) {
            $destination = ChannelPosterDestination::find($version->destination_id);
            if (!$destination || !$destination->is_active) {
                $results[] = ['destination_id' => $version->destination_id, 'platform' => $version->platform, 'success' => false, 'skipped' => false, 'message_id' => null];
                continue;
            }

            // Ù‡Ù…Ø§Ù† Ù‚Ø§Ù†ÙˆÙ† dedup â€” Ù‡ÛŒÚ† retry Ù†Ø¨Ø§ÛŒØ¯ Ø¯ÙˆØ¨Ø§Ø±Ù‡ Ø¨Ù‡ Ú©Ø§Ù†Ø§Ù„ Ù…Ø¨Ø¯Ø£ Ù…Ù†ØªØ´Ø± Ú©Ù†Ø¯
            if ($destination->platform === $content->source_platform) {
                $verdict = $this->sourceChannelVerdict($content, $destination);
                if ($dedupMode === ContentSyncAdminPrefs::DEDUP_SOURCE_PLATFORM || $verdict === true) {
                    $version->update([
                        'publish_status' => ContentSyncVersion::STATUS_SKIPPED,
                        'last_error' => trans($dedupMode === ContentSyncAdminPrefs::DEDUP_SOURCE_PLATFORM
                            ? 'bot.channel_sync_report_reason_source_platform'
                            : 'bot.channel_sync_report_reason_source_channel'),
                    ]);
                    $results[] = ['destination_id' => $destination->id, 'platform' => $destination->platform, 'success' => false, 'skipped' => true, 'message_id' => null];
                    continue;
                }
            }

            // Â§4: retry Ø¯Ù‚ÛŒÙ‚Ø§â€ŒÙ‹ Ù…Ø«Ù„ Ø§Ù†ØªØ´Ø§Ø± Ø§ÙˆÙ„ÛŒÙ‡ Ø±ÙØªØ§Ø± Ù…ÛŒâ€ŒÚ©Ù†Ø¯ â€” Ø§Ù…Ø¶Ø§ÛŒ Ù…Ù†Ø¨Ø¹ (Ø§Ø² Ø­Ø§Ù„Øª
            // ÙØ±ÛŒØ²â€ŒØ´Ø¯Ù‡â€ŒÛŒ ØµÙ Ø§Ú¯Ø± ØµÙ Ø¯Ø§Ø´ØªÙ‡ Ø¨Ø§Ø´Ø¯ØŒ ÙˆÚ¯Ø±Ù†Ù‡ Ø§Ø² ØªÙ†Ø¸ÛŒÙ…Ø§Øª ÙØ¹Ù„ÛŒ) ÙÙ‚Ø· ÛŒÚ©â€ŒØ¨Ø§Ø± Ùˆ Ø¯Ø± Ø§Ù†ØªÙ‡Ø§.
            $frozenMode = null;
            if ($version->queue_id) {
                $frozenMode = ChannelPosterQueue::find($version->queue_id)?->source_attribution;
            }
            $attributionMode = $frozenMode ?: ContentSyncAdminPrefs::getAttributionMode(
                $content->bot_id,
                (string) ($adminChatId ?? ''),
                $origin
            );

            // Route through the shared engine for consistent signature + attribution.
            $rendered = $this->engine->renderForDestination(
                $content->bot_id,
                (string) ($version->tag ?? $content->tag ?? ''),
                $destination,
                (string) $content->content_type,
                (string) $content->text,
                true,
                null,
                $attributionMode,
                $content
            );

            try {
                if ($isMedia) {
                    $result = $publisher->publish(
                        $destination->channel_chat_id,
                        (string) $content->content_type,
                        $rendered['text'],
                        $content->file_id ?? null,
                        $destination->platform,
                        $destination->bot_token,
                        $content->media_path ?? null,
                        $content->file_name ?? null,
                        $content->mime_type ?? null,
                        $rendered['parse_mode'],
                        $rendered['button']
                    );
                    $ok = $result['success'] ?? false;
                    $lastMessageId = $result['message_id'] ?? null;
                    $error = $result['error'] ?? null;
                } else {
                    [$ok, $lastMessageId, $error] = $this->publishChunks(
                        $publisher,
                        $destination,
                        $chunks,
                        (string) ($rendered['text'] ?? '')
                    );
                }
                if (!$ok && $error === null) {
                    $error = trans('bot.channel_sync_publish_failed');
                }
            } catch (Throwable $e) {
                $ok = false;
                $lastMessageId = null;
                $error = $e->getMessage();
            }

            $urlInfo = $ok
                ? PostUrlBuilder::build($destination, $lastMessageId, (string) ($destination->channel_username ?? ''))
                : ['url' => null, 'status' => ContentSyncVersion::LINK_NONE];

            $this->upsertVersion($content, $destination, [
                'publish_status' => $ok ? ContentSyncVersion::STATUS_PUBLISHED : ContentSyncVersion::STATUS_FAILED,
                'message_id' => $lastMessageId,
                'post_url' => $ok ? $urlInfo['url'] : null,
                'link_status' => $ok ? $urlInfo['status'] : ContentSyncVersion::LINK_NONE,
                'published_at' => $ok ? now() : null,
                'last_error' => $ok ? null : $error,
                'chunks_count' => $isMedia ? 1 : count($chunks),
            ]);

            $this->service->logPublish(
                $content->bot_id,
                $destination->id,
                $destination->platform,
                $ok,
                $lastMessageId,
                $ok ? null : $error,
                null,
                $ok ? $urlInfo['url'] : null,
                $ok ? $urlInfo['status'] : null,
                $content->id
            );

            $results[] = ['destination_id' => $destination->id, 'platform' => $destination->platform, 'success' => $ok, 'skipped' => false, 'message_id' => $lastMessageId];
        }

        ContentSyncOperation::log(
            $content->bot_id,
            $adminChatId,
            $origin,
            $content->id,
            ContentSyncOperation::OP_RETRY,
            collect($results)->contains(fn ($r) => $r['success']) ? ContentSyncOperation::RESULT_OK : ContentSyncOperation::RESULT_FAILED
        );

        return [
            'results' => $results,
            'any_published' => collect($results)->contains(fn ($r) => $r['success']),
        ];
    }

    /* ------------------------------------------------------------------
     * 9) Ú¯Ø²Ø§Ø±Ø´ Ùˆ ÛŒØ§ÙØªÙ† Ù…Ø­ØªÙˆØ§
     * ------------------------------------------------------------------ */

    /**
     * ÛŒØ§ÙØªÙ† Ù…Ø­ØªÙˆØ§ Ø¨Ø§ id Ø¹Ø¯Ø¯ÛŒ ÛŒØ§ Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£.
     */
    public function findContent(Bot $bot, string $query): ?ContentSyncContent
    {
        $query = trim($query);
        if ($query === '') {
            return null;
        }

        if (preg_match('/^\d+$/', $query) === 1) {
            return ContentSyncContent::where('bot_id', $bot->id)->find((int) $query);
        }

        $parsed = PostUrlParser::parse($query);
        if ($parsed) {
            $found = ContentSyncContent::findBySource(
                $bot->id,
                $parsed['platform'],
                $parsed['channel_identifier'],
                $parsed['message_identifier']
            );
            if ($found) {
                return $found;
            }
        }

        // ØªØ·Ø¨ÛŒÙ‚ Ø±ÙˆÛŒ Ù„ÛŒÙ†Ú© Ø®Ø§Ù… Ø°Ø®ÛŒØ±Ù‡â€ŒØ´Ø¯Ù‡
        return ContentSyncContent::where('bot_id', $bot->id)
            ->where(function ($q) use ($query) {
                $q->where('source_url_raw', $query)->orWhere('source_url', $query);
            })
            ->first();
    }

    public function lastContent(Bot $bot): ?ContentSyncContent
    {
        return ContentSyncContent::where('bot_id', $bot->id)
            ->latest('id')
            ->first();
    }

    /**
     * Ú¯Ø²Ø§Ø±Ø´ Ú©Ø§Ù…Ù„ /sync â€” Ù†Ø³Ø®Ù‡â€ŒÙ‡Ø§ + ÙˆØ¶Ø¹ÛŒØª Ù„ÛŒÙ†Ú© + Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒ Ø­Ø°Ùâ€ŒØ´Ø¯Ù‡ (Ø¬Ø²Ø¦ÛŒ).
     */
    public function buildReport(ContentSyncContent $content): string
    {
        return implode("\n", array_merge($this->reportLines($content, true), [
            $this->helpFooter(),
        ]));
    }

    /**
     * Ù¾Ø§Ø³Ø® fast mode: Ú¯Ø²Ø§Ø±Ø´ Ú©ÙˆØªØ§Ù‡ (Ø®Ù„Ø§ØµÙ‡) + Â«Ø¢Ù…Ø§Ø¯Ù‡ Ù„ÛŒÙ†Ú© Ø¨Ø¹Ø¯ÛŒÂ» + ÙÙˆØªØ± Ø±Ø§Ù‡Ù†Ù…Ø§.
     *
     * Â§3: Ø¯Ø± Ø¬ÙˆØ§Ø¨ Ù„ÛŒÙ†Ú©ØŒ Ø®Ù„Ø§ØµÙ‡â€ŒÛŒ Ú©ÙˆØªØ§Ù‡ Ù†Ù…Ø§ÛŒØ´ Ø¯Ø§Ø¯Ù‡ Ù…ÛŒâ€ŒØ´ÙˆØ¯Ø› Ø¬Ø²Ø¦ÛŒØ§Øª Ú©Ø§Ù…Ù„ ÙÙ‚Ø·
     * Ø¨Ø§ /sync {id} Ù‚Ø§Ø¨Ù„ Ù…Ø´Ø§Ù‡Ø¯Ù‡ Ø§Ø³Øª.
     */
    public function buildFastConfirmation(ContentSyncContent $content): string
    {
        return implode("\n", array_merge($this->reportLines($content, false), [
            trans('bot.channel_sync_ready'),
            $this->helpFooter(),
        ]));
    }

    /**
     * Ø®Ø·ÙˆØ· Ú¯Ø²Ø§Ø±Ø´ (Ø¨Ø¯ÙˆÙ† ÙÙˆØªØ± Ø±Ø§Ù‡Ù†Ù…Ø§):
     * Ù‡Ø¯Ø±ØŒ Ø®Ø· Ù…Ø¨Ø¯Ø£ØŒ Ø´Ù†Ø§Ø³Ù‡ Ù…Ø´ØªØ±Ú© Ù…Ø·Ù„Ø¨ØŒ Ù‡Ø± Ù†Ø³Ø®Ù‡ Ø¨Ø§ Ø¢ÛŒÚ©ÙˆÙ† ÙˆØ¶Ø¹ÛŒØª + Ø¬Ø²Ø¦ÛŒØ§ØªØŒ
     * Ùˆ Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒÛŒ Ú©Ù‡ Ù‚Ø¨Ù„ Ø§Ø² Ù‡Ø± ÙØ±Ø§Ø®ÙˆØ§Ù†ÛŒ API ÙÛŒÙ„ØªØ± Ø´Ø¯Ù‡â€ŒØ§Ù†Ø¯.
     *
     * Â§3: Ø­Ø§Ù„Øª Ú©ÙˆØªØ§Ù‡ (fast) â€” Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒ Ø­Ø°Ùâ€ŒØ´Ø¯Ù‡ Ø¨Ù‡â€ŒØµÙˆØ±Øª Ø¬Ù…Ø¹â€ŒØ¨Ù†Ø¯ÛŒâ€ŒØ´Ø¯Ù‡ Ù‡Ø±Ú¯Ø² Ø¨Ø±Ø§ÛŒ
     * Ù‡Ø± Ù…Ù‚ØµØ¯ ÛŒÚ© Ø®Ø· ØªÚ©Ø±Ø§Ø±ÛŒ Ù†Ù…ÛŒâ€ŒØ¢ÛŒØ¯Ø› Ø­Ø§Ù„Øª Ø¬Ø²Ø¦ÛŒ (/sync) â€” Ù‡Ø± Ù…Ù‚ØµØ¯ Ø¨Ø§ Ø¯Ù„ÛŒÙ„ Ø¬Ø¯Ø§.
     *
     * @param bool $detailed Ú¯Ø²Ø§Ø±Ø´ Ø¬Ø²Ø¦ÛŒ (true: /sync) ÛŒØ§ Ø®Ù„Ø§ØµÙ‡ (false: fast)
     */
    private function reportLines(ContentSyncContent $content, bool $detailed): array
    {
        $content->load('versions');
        $platforms = $this->platformLabels();

        $lines = [
            trans('bot.channel_sync_report_header', ['id' => $content->id]),
            trans('bot.channel_sync_source', [
                'platform' => $platforms[$content->source_platform] ?? $content->source_platform,
                'url' => $content->source_url,
            ]),
            trans('bot.channel_sync_report_content_id', ['id' => $content->id]),
        ];

        $versionedDestinationIds = [];

        foreach ($content->versions as $version) {
            $versionedDestinationIds[] = $version->destination_id;

            $platform = $platforms[$version->platform] ?? $version->platform;
            $channel = trim((string) ($version->channel_username ?? ''));
            $channelPart = $channel !== '' ? " ({$channel})" : '';

            [$icon, $statusLabel, $details] = match ($version->publish_status) {
                ContentSyncVersion::STATUS_EXISTING_SOURCE => [
                    'â­',
                    trans('bot.channel_sync_report_status_existing_source'),
                    [trans('bot.channel_sync_report_reason_source')],
                ],
                ContentSyncVersion::STATUS_PUBLISHED => [
                    'âœ…',
                    trans('bot.channel_sync_report_status_published'),
                    $version->post_url
                        ? [trans('bot.channel_sync_link_detail', [
                            'url' => $version->post_url,
                            'status' => $this->linkStatusLabel($version->link_status),
                        ])]
                        : [],
                ],
                ContentSyncVersion::STATUS_QUEUED => [
                    'â³',
                    trans('bot.channel_sync_report_status_queued'),
                    [],
                ],
                ContentSyncVersion::STATUS_FAILED => [
                    'âŒ',
                    trans('bot.channel_sync_report_status_failed'),
                    $version->last_error
                        ? [trans('bot.channel_sync_error_detail', ['error' => $version->last_error])]
                        : [],
                ],
                default => [
                    'âš ï¸',
                    trans('bot.channel_sync_report_status_skipped'),
                    $version->last_error
                        ? [trans('bot.channel_sync_error_detail', ['error' => $version->last_error])]
                        : [],
                ],
            };

            $lines[] = "{$icon} {$platform}{$channelPart} â€” {$statusLabel}";
            foreach ($details as $detail) {
                $lines[] = "  {$detail}";
            }
        }

        // Ù…Ù‚ØµØ¯Ù‡Ø§ÛŒÛŒ Ú©Ù‡ ÙÛŒÙ„ØªØ± Ø´Ø¯Ù†Ø¯ ÙˆÙ„ÛŒ Ù‡Ù†ÙˆØ² Ù†Ø³Ø®Ù‡â€ŒØ§ÛŒ Ø¨Ø±Ø§ÛŒ Ø¢Ù†â€ŒÙ‡Ø§ Ø³Ø§Ø®ØªÙ‡ Ù†Ø´Ø¯Ù‡.
        // Â§2: ÙÙ‚Ø· Ø±ÙˆÛŒ ØªÚ¯ Ø«Ø¨Øªâ€ŒØ´Ø¯Ù‡â€ŒÛŒ Ø®ÙˆØ¯ Ù…Ø­ØªÙˆØ§ Ø¨Ø±Ø±Ø³ÛŒ Ù…ÛŒâ€ŒØ´ÙˆØ¯ (Ù‡ÛŒÚ† fallback Ø¨Ù‡
        // 'all' Ù†ÛŒØ³Øª â€” ØªÚ¯ Ø®Ø§Ù„ÛŒ ÛŒØ¹Ù†ÛŒ Ù‡ÛŒÚ† Ø·Ø±Ø­ Ø§Ù†ØªØ´Ø§Ø±ÛŒ Ø¯Ø± Ú©Ø§Ø± Ù†ÛŒØ³Øª).
        if (trim((string) $content->tag) !== '') {
            $plan = $this->resolveTargetsDetailed(
                $content,
                (string) $content->tag,
                $content->created_by_chat_id,
                (string) $content->created_by_origin
            );

            // Â§3: Ù‡Ø± Ù…Ù‚ØµØ¯ Ø­Ø¯Ø§Ú©Ø«Ø± ÛŒÚ©â€ŒØ¨Ø§Ø±Ø› Ø¯Ø± Ø­Ø§Ù„Øª fast Ú¯Ø±ÙˆÙ‡â€ŒØ¨Ù†Ø¯ÛŒ Ùˆ Ø®Ù„Ø§ØµÙ‡.
            $reasonMeta = [
                'source_channel' => ['â­', trans('bot.channel_sync_report_reason_source_channel')],
                'source_platform' => ['â­', trans('bot.channel_sync_report_reason_source_platform')],
                'suspicious' => ['â›”', trans('bot.channel_sync_report_reason_suspicious')],
                'already_published' => ['â­', trans('bot.channel_sync_report_reason_already_published')],
            ];

            $newExcluded = [];
            foreach ($plan['excluded'] as [$destination, $reason]) {
                if (in_array($destination->id, $versionedDestinationIds, true)) {
                    continue;
                }
                $newExcluded[] = [$destination, $reason];
            }

            if ($newExcluded === []) {
                return $lines;
            }

            if (!$detailed) {
                // Ø®Ù„Ø§ØµÙ‡: ÛŒÚ© Ø®Ø· Ø¨Ø±Ø§ÛŒ Ù‡Ø± (Ù¾Ù„ØªÙØ±Ù…ØŒ Ø¯Ù„ÛŒÙ„)
                $buckets = [];
                $names = [];
                foreach ($newExcluded as [$destination, $reason]) {
                    $platform = $platforms[$destination->platform] ?? $destination->platform;
                    $key = $destination->platform . '|' . $reason;
                    if (!isset($buckets[$key])) {
                        $buckets[$key] = ['platform' => $platform, 'reason' => $reason, 'count' => 0];
                    }
                    $buckets[$key]['count']++;
                    $title = trim((string) $destination->channel_title);
                    if ($title !== '' && count($names[$key] ?? []) < 4) {
                        $names[$key][] = $title;
                    }
                }

                foreach ($buckets as $key => $bucket) {
                    [$icon, $detail] = $reasonMeta[$bucket['reason']]
                        ?? ['â­', trans('bot.channel_sync_report_reason_already_published')];
                    if ($bucket['count'] > 1) {
                        $lines[] = trans('bot.channel_sync_report_aggregate', [
                            'icon' => $icon,
                            'count' => $bucket['count'],
                            'platform' => $bucket['platform'],
                            'reason' => $detail,
                        ]);
                    } else {
                        $namesStr = isset($names[$key]) ? ' (' . implode('ØŒ ', $names[$key]) . ')' : '';
                        $lines[] = "{$icon} {$bucket['platform']}{$namesStr} â€” {$detail}";
                    }
                }

                Log::info('ContentSync: excluded destinations summary', [
                    'content_id' => $content->id,
                    'excluded' => array_map(
                        fn (array $pair) => ['id' => $pair[0]->id, 'reason' => $pair[1]],
                        $newExcluded
                    ),
                ]);

                return $lines;
            }

            // Ø¬Ø²Ø¦ÛŒ: Ù‡Ø± Ù…Ù‚ØµØ¯ Ø¬Ø¯Ø§ + Ø¯Ù„ÛŒÙ„ (Ùˆ Ø«Ø¨Øª Ø¯Ø± Ù„Ø§Ú¯ Ø¨Ø±Ø§ÛŒ Ø¹ÛŒØ¨â€ŒÛŒØ§Ø¨ÛŒ)
            foreach ($newExcluded as [$destination, $reason]) {
                $platform = $platforms[$destination->platform] ?? $destination->platform;
                $title = trim((string) $destination->channel_title);
                $titlePart = $title !== '' ? " ({$title})" : '';

                [$icon, $detail] = $reasonMeta[$reason]
                    ?? ['â­', trans('bot.channel_sync_report_reason_already_published')];

                $lines[] = "{$icon} {$platform}{$titlePart} â€” {$detail}";
            }

            Log::info('ContentSync: excluded destinations detail', [
                'content_id' => $content->id,
                'excluded' => array_map(
                    fn (array $pair) => [
                        'id' => $pair[0]->id,
                        'platform' => $pair[0]->platform,
                        'title' => (string) $pair[0]->channel_title,
                        'chat_id' => (string) $pair[0]->channel_chat_id,
                        'reason' => $pair[1],
                    ],
                    $newExcluded
                ),
            ]);
        }

        if (mb_strlen(implode("\n", $lines)) > 3500) {
            $lines[] = trans('bot.channel_sync_report_truncated', ['id' => $content->id]);
        }

        return $lines;
    }

    /**
     * ÙÙˆØªØ± Ø±Ø§Ù‡Ù†Ù…Ø§ Ø¨Ø±Ø§ÛŒ Ú¯Ø²Ø§Ø±Ø´â€ŒÙ‡Ø§ Ùˆ Ù¾ÛŒØ§Ù…â€ŒÙ‡Ø§ÛŒ Ø§ØµÙ„ÛŒ (Ù†Ù‡ Ø®Ø·Ø§Ù‡Ø§ÛŒ Ú©ÙˆØªØ§Ù‡ ØªÚ©Ø±Ø§Ø±ÛŒ).
     */
    public function helpFooter(): string
    {
        return trans('bot.channel_sync_help_footer');
    }

    private function linkStatusLabel(string $status): string
    {
        return match ($status) {
            ContentSyncVersion::LINK_CONFIRMED => trans('bot.channel_sync_link_confirmed'),
            ContentSyncVersion::LINK_CONSTRUCTED => trans('bot.channel_sync_link_constructed'),
            ContentSyncVersion::LINK_UNVERIFIED => trans('bot.channel_sync_link_unverified'),
            default => trans('bot.channel_sync_link_none'),
        };
    }

    public function platformLabels(): array
    {
        return [
            'bale' => trans('bot.channel_poster_sig_bale'),
            'telegram' => trans('bot.channel_poster_sig_telegram'),
            'eitaa' => trans('bot.channel_poster_sig_eitaa'),
            'soroush' => trans('bot.channel_poster_sig_soroush'),
            'rubika' => trans('bot.channel_poster_sig_rubika'),
        ];
    }

    /* ------------------------------------------------------------------
     * Â§4) Ø§Ù…Ø¶Ø§ÛŒ Ù…Ù†Ø¨Ø¹ (Source Attribution)
     * ------------------------------------------------------------------ */

    /**
     * Ù…ØªÙ† Ø§Ù…Ø¶Ø§ÛŒ Ù…Ù†Ø¨Ø¹ Ø¨Ø± Ø§Ø³Ø§Ø³ Ø­Ø§Ù„Øª Ø§Ù†ØªØ®Ø§Ø¨â€ŒØ´Ø¯Ù‡:
     *  - signed: Â«ðŸ“Œ Ù…Ù†Ø¨Ø¹: Ú©Ø§Ù†Ø§Ù„ ... Ø¯Ø± ...Â» + Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£
     *    (Ø§Ø³ØªØ«Ù†Ø§: Ù…Ù‚ØµØ¯ Ø«Ø§Ù†ÙˆÛŒÙ eitaa Ø§Ø² Ù…Ø¨Ø¯Ø£ eitaa: Â«Ù„ÛŒÙ†Ú© Ø§ÛŒÙ† Ù¾Ø³Øª Ø¯Ø± Ú©Ø§Ù†Ø§Ù„ Ø§ØµÙ„ÛŒ:Â» + Ù„ÛŒÙ†Ú©)
     *  - link_only: ÙÙ‚Ø· Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£ (Ø¨Ø¯ÙˆÙ† Ù„ÛŒÙ†Ú©ØŒ Ø¨Ø±Ú†Ø³Ø¨)
     *  - none: Ø®Ø§Ù„ÛŒ
     *
     * Ø§Ú¯Ø± Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£ Ù‚Ø¨Ù„Ø§Ù‹ Ø¯Ø± Ø®ÙˆØ¯ Ù…ØªÙ† Ù‡Ø³ØªØŒ ØªÚ©Ø±Ø§Ø± Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯.
     *
     * @param string $destinationPlatform Ù¾Ù„ØªÙØ±Ù…Ù Ø®ÙˆØ¯Ù Ù…Ù‚ØµØ¯ (Ø¨Ø±Ø§ÛŒ ÙØ±Ù…Øª ÙˆÛŒÚ˜Ù‡Ù”
     *   Ø§Ù…Ø¶Ø§ÛŒ Ù…Ù†Ø¨Ø¹ â€” Ù…Ø«Ù„Ø§â€ŒÙ‹ Ø¹Ù†ÙˆØ§Ù† Â«Ù„ÛŒÙ†Ú© Ø§ÛŒÙ† Ù¾Ø³Øª Ø¯Ø± Ú©Ø§Ù†Ø§Ù„ Ø§ØµÙ„ÛŒÂ» Ø¨Ø±Ø§ÛŒ Ù…Ù‚Ø§ØµØ¯ eitaa
     *   ÙˆÙ‚ØªÛŒ Ù…Ø¨Ø¯Ø£ Ù‡Ù… eitaa Ø§Ø³Øª).
     */
    public function buildAttributionSuffix(ContentSyncContent $content, string $mode, string $destinationPlatform = ''): string
    {
        if ($mode === ContentSyncAdminPrefs::ATTR_NONE) {
            return '';
        }

        [$label, $url] = $this->attributionParts($content);

        // CP-CHANNEL-HANDLE-SIGNATURE Â§3: Ù…Ù‚ØµØ¯ Ø«Ø§Ù†ÙˆÛŒÙ eitaa Ø§Ø² Ù…Ø¨Ø¯Ø£ eitaa â€”
        // Ø¹Ù†ÙˆØ§Ù† Ø¯Ù‚ÛŒÙ‚ Â«Ù„ÛŒÙ†Ú© Ø§ÛŒÙ† Ù¾Ø³Øª Ø¯Ø± Ú©Ø§Ù†Ø§Ù„ Ø§ØµÙ„ÛŒ:Â» + Ù„ÛŒÙ†Ú© Ù¾Ø³Øª Ø§ØµÙ„ÛŒØŒ ÛŒÚ©â€ŒØ¨Ø§Ø±.
        // Ø§Ú¯Ø± Ù„ÛŒÙ†Ú© Ø¯Ø± Ù…ØªÙ† Ù‡Ø³Øª (dedup)ØŒ Ù‡ÛŒÚ† Ú†ÛŒØ²ÛŒ Ú†Ø§Ù¾ Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯ (Ø¹Ù†ÙˆØ§Ù† ÛŒØªÛŒÙ… Ù†Ù‡).
        if (
            $mode !== ContentSyncAdminPrefs::ATTR_LINK_ONLY
            && $content->source_platform === 'eitaa'
            && $destinationPlatform === 'eitaa'
        ) {
            $title = trans('bot.channel_sync_eitaa_original_post_label');

            return $url !== '' ? "{$title}\n{$url}" : '';
        }

        if ($mode === ContentSyncAdminPrefs::ATTR_LINK_ONLY) {
            return $url !== '' ? $url : $label;
        }

        return $url !== '' ? "{$label}\n{$url}" : $label;
    }

    /**
     * Ø¨Ø±Ú†Ø³Ø¨ Ùˆ Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£ Ø§Ø² Ø¯Ø§Ø¯Ù‡â€ŒÙ‡Ø§ÛŒ ÙˆØ§Ù‚Ø¹ÛŒ Ø«Ø¨Øªâ€ŒØ´Ø¯Ù‡ (Ù‡Ø±Ú¯Ø² Ø³Ø§Ø®ØªÚ¯ÛŒ).
     *
     * @return array{0: string, 1: string} [label, url]
     */
    private function attributionParts(ContentSyncContent $content): array
    {
        $sourceName = '';
        $sourceUrl = (string) $content->source_url;

        $sourceVersion = null;
        foreach ($content->versions as $version) {
            if ($version->publish_status === ContentSyncVersion::STATUS_EXISTING_SOURCE) {
                $sourceVersion = $version;
                break;
            }
        }

        if ($sourceVersion && $sourceVersion->destination_id) {
            $dest = ChannelPosterDestination::find($sourceVersion->destination_id);
            if ($dest) {
                $sourceName = trim((string) ($dest->channel_title ?? ''));
            }
        }
        if ($sourceName === '') {
            $sourceName = trim((string) ($sourceVersion?->channel_username ?? ''));
        }
        if ($sourceName === '') {
            $sourceName = trim((string) $content->source_channel_id);
        }

        $platform = $this->platformLabels()[$content->source_platform] ?? $content->source_platform;
        $label = trans('bot.channel_sync_source_label', [
            'channel' => $sourceName !== '' ? $sourceName : '?',
            'platform' => $platform,
        ]);

        // Ø§Ú¯Ø± Ù„ÛŒÙ†Ú© Ù…Ø¨Ø¯Ø£ Ø¯Ø± Ù…ØªÙ† Ù‡Ø³ØªØŒ Ø¯ÛŒÚ¯Ø± Ø¯Ø± Ø§Ù…Ø¶Ø§ ØªÚ©Ø±Ø§Ø± Ù†Ù…ÛŒâ€ŒØ´ÙˆØ¯
        if ($sourceUrl !== '' && (string) $content->text !== '' && str_contains((string) $content->text, $sourceUrl)) {
            $sourceUrl = '';
        }

        return [$label, $sourceUrl];
    }

    /**
     * Ø§Ø±Ø³Ø§Ù„ Ù‚Ø·Ø¹Ù‡â€ŒÙ‡Ø§ + Ø§ÙØ²ÙˆØ¯Ù† Ø§Ù…Ø¶Ø§ÛŒ Ù…Ù†Ø¨Ø¹ Ø¨Ù‡ Ø¢Ø®Ø±ÛŒÙ† Ù‚Ø·Ø¹Ù‡ (ÛŒØ§ Ù¾ÛŒØ§Ù… Ø¬Ø¯Ø§ Ø§Ú¯Ø± Ø¬Ø§ Ù†Ø´ÙˆØ¯).
     *
     * @param string[] $chunks
     * @return array{0: bool, 1: string|null, 2: string|null} success, lastMessageId, error
     */
    private function publishChunks(
        ChannelPosterPublisher $publisher,
        ChannelPosterDestination $destination,
        array $chunks,
        string $attributionSuffix
    ): array {
        $lastMessageId = null;
        $suffix = trim($attributionSuffix);

        $toSend = $chunks === [] ? [''] : $chunks;
        $separateSuffix = false;

        if ($suffix !== '') {
            $last = (string) end($toSend);
            $candidate = $last === '' ? $suffix : $last . "\n\n" . $suffix;
            if (mb_strlen($candidate) <= TextChunker::MAX_LENGTH) {
                $toSend = array_slice($toSend, 0, -1);
                $toSend[] = $candidate;
            } else {
                $separateSuffix = true;
            }
        }

        foreach ($toSend as $chunk) {
            $result = $publisher->publish(
                $destination->channel_chat_id,
                ContentSyncContent::CONTENT_TYPE_TEXT,
                $chunk,
                null,
                $destination->platform,
                $destination->bot_token
            );
            if (!($result['success'] ?? false)) {
                return [false, $lastMessageId, $result['error'] ?? trans('bot.channel_sync_publish_failed')];
            }
            $lastMessageId = $result['message_id'] ?? $lastMessageId;
        }

        if ($separateSuffix) {
            $result = $publisher->publish(
                $destination->channel_chat_id,
                ContentSyncContent::CONTENT_TYPE_TEXT,
                $suffix,
                null,
                $destination->platform,
                $destination->bot_token
            );
            if (!($result['success'] ?? false)) {
                return [false, $lastMessageId, $result['error'] ?? trans('bot.channel_sync_publish_failed')];
            }
            $lastMessageId = $result['message_id'] ?? $lastMessageId;
        }

        return [true, $lastMessageId, null];
    }

    /* ------------------------------------------------------------------
     * helpers
     * ------------------------------------------------------------------ */

    public function upsertVersion(
        ContentSyncContent $content,
        ChannelPosterDestination $destination,
        array $attributes
    ): ContentSyncVersion {
        $version = ContentSyncVersion::where('content_id', $content->id)
            ->where('destination_id', $destination->id)
            ->first();

        $base = [
            'bot_id' => $content->bot_id,
            'platform' => $destination->platform,
            'channel_id' => (string) $destination->channel_chat_id,
            // Â§6: Ù†Ø§Ù… Ù…Ø¹ØªØ¨Ø± (username ÙˆØ§Ù‚Ø¹ÛŒ) Ø¯Ø± Ø§ÙˆÙ„ÙˆÛŒØªØ› Ø§Ú¯Ø± Ù†Ø¨ÙˆØ¯ Ù†Ø§Ù… Ù†Ù…Ø§ÛŒØ´ÛŒ Ø¨Ø±Ø§ÛŒ Ø®ÙˆØ§Ù†Ø§ÛŒÛŒ
            'channel_username' => $destination->channel_username ?: $destination->channel_title,
            'destination_id' => $destination->id,
        ];

        if ($version) {
            $version->forceFill(array_merge($base, $attributes))->save();

            return $version;
        }

        return ContentSyncVersion::create(array_merge($base, $attributes, [
            'content_id' => $content->id,
        ]));
    }
}
