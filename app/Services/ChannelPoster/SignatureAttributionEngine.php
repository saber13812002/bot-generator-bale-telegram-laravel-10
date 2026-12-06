<?php

namespace App\Services\ChannelPoster;

use App\Interfaces\Services\ChannelPosterBotService;
use App\Models\ChannelPosterDestination;
use App\Models\ContentSyncAdminPrefs;
use App\Models\ContentSyncContent;
use App\Services\ContentSync\ContentSyncService;
use Illuminate\Support\Facades\Log;

/**
 * موتور مشترک امضا + ارجاع (Source Attribution) — pure و stateless.
 *
 * این موتور خروجی نهایی (text + parse_mode + button) را برای هر مقصد
 * به‌صورت یک‌جا محاسبه می‌کند. تمام مسیرهای انتشار (فوری، صف، متن،
 * رسانه) از این موتور استفاده می‌کنند تا رفتار امضا و ارجاع بین
 * سکانس‌های مختلف یکسان باشد.
 *
 * رفتار:
 *  1. امضای مقصد (signature) — از استراتژی خودِ آن مقصد (smart/legacy)
 *  2. ارجاع منبع (attribution) — برحسب حالت signed/link_only/none
 *  3. Eitaa Sajjdi-2 LINK_ONLY: امضای مقصد سرکوب می‌شود و فقط لینک منبع
 *     به‌جای امضا قرار می‌گیرد.
 *  4. Caption overflow guard: برای رسانه‌ای با caption، اگر امضا+ارجاع
 *     caption را از CAPTION_MAX عبور دهد، سافیش حذف می‌شود (بدون truncate).
 */
class SignatureAttributionEngine
{
    public function __construct(
        private ChannelPosterBotService $botService
    ) {
    }

    /**
     * رندر نهایی (text + parse_mode + button) برای یک مقصد.
     *
     * @param string $contentType  'text' | 'photo' | 'video' | 'voice' | 'audio' | 'document'
     * @param string|null $baseText  متن اصلی (text یا caption رسانه)
     * @param bool $signatureEnabled  امضای مقصد اعمال شود یا نه
     * @param array|null $frozenSelection  انتخاب فریز‌شدهٔ random (برای ثبات retry)
     * @param string $attributionMode  ATTR_SIGNED | ATTR_LINK_ONLY | ATTR_NONE
     * @param ContentSyncContent|null $content  رکورد RAG (null = بدون ارجاع منبع)
     *
     * @return array{
     *   text: string|null,
     *   parse_mode: ?string,
     *   button: ?array,
     *   signature_applied: bool,
     *   attribution_applied: bool,
     *   signature_replaced: bool
     * }
     */
    public function renderForDestination(
        int $botId,
        string $tagKey,
        ChannelPosterDestination $destination,
        string $contentType,
        ?string $baseText,
        bool $signatureEnabled,
        ?array $frozenSelection,
        string $attributionMode,
        ?ContentSyncContent $content
    ): array {
        $isMedia = $contentType !== 'text';
        $base = $baseText ?? '';

        // --- 1) Compute attribution suffix ---
        $attribution = '';
        if ($content !== null && trim((string) $content->source_url) !== '' && !$this->isSyntheticSourceUrl((string) $content->source_url)) {
            $attribution = ContentSyncService::attributionSuffixFor(
                $content,
                $attributionMode,
                (string) $destination->platform
            );
        }

        // --- 2) Eitaa Sajjdi-2 LINK_ONLY "replace" rule ---
        $linkOnlyReplaces = (
            $destination->platform === ChannelPosterDestination::PLATFORM_EITAA
            && $attributionMode === ContentSyncAdminPrefs::ATTR_LINK_ONLY
            && trim($attribution) !== ''
        );

        $finalText = $base;
        $parseMode = null;
        $button = null;
        $signatureApplied = false;
        $attributionApplied = false;
        $signatureReplaced = false;

        if ($linkOnlyReplaces) {
            // --- 3a) LINK_ONLY replace: suppress destination signature entirely ---
            $signatureReplaced = true;
            // Append ONLY the source link with the media caption-overflow guard.
            $suffix = trim($attribution);
            if ($suffix !== '') {
                if ($this->appendWithCaptionGuard($finalText, $suffix, $isMedia)) {
                    $attributionApplied = true;
                }
            }
        } else {
            // --- 3b) Normal path: signature + attribution ---
            // Compute destination signature strictly from its own strategy.
            // The signature is computed regardless of whether the body is empty
            // (empty body must NOT drop the signature — F5).
            $signatureText = '';
            $signatureParseMode = null;
            $signatureButton = null;

            if ($signatureEnabled) {
                if (SignatureSettingsService::isSmart($destination)) {
                    $sig = $this->botService->buildSignatureForDestination($destination, $frozenSelection);
                } else {
                    $sig = $this->botService->buildSignature($botId, $tagKey, $destination->platform);
                }

                $signatureText = trim((string) ($sig['text'] ?? ''));
                $signatureParseMode = $sig['parse_mode'] ?? null;
                $signatureButton = $sig['button'] ?? null;
            }

            // Append signature (with caption guard)
            if ($signatureText !== '' || (is_array($signatureButton) && $signatureButton !== [])) {
                $sigSuffix = $signatureText;
                if ($sigSuffix !== '' || (is_array($signatureButton) && $signatureButton !== [])) {
                    if ($this->appendWithCaptionGuard($finalText, $sigSuffix, $isMedia)) {
                        $signatureApplied = true;
                        $parseMode = $signatureParseMode;
                        $button = $signatureButton;
                    }
                }
            }

            // Append attribution suffix (with caption guard)
            $attrSuffix = trim($attribution);
            if ($attrSuffix !== '') {
                if ($this->appendWithCaptionGuard($finalText, $attrSuffix, $isMedia)) {
                    $attributionApplied = true;
                }
            }
        }

        // --- 4) Final string: empty → null (publisher treats null as no caption) ---
        if (trim($finalText) === '') {
            $finalText = null;
        }

        return [
            'text' => $finalText,
            'parse_mode' => $parseMode,
            'button' => $button,
            'signature_applied' => $signatureApplied,
            'attribution_applied' => $attributionApplied,
            'signature_replaced' => $signatureReplaced,
        ];
    }

    /**
     * Append a suffix to the caption with the media overflow guard.
     *
     * For media with a non-empty caption: if the combined length would exceed
     * CAPTION_MAX, the suffix is dropped (Log::warning) but the body is NEVER
     * truncated. For text there is no caption limit → always append.
     *
     * @return bool true if the suffix was appended, false if it was dropped
     */
    private function appendWithCaptionGuard(string &$text, string $suffix, bool $isMedia): bool
    {
        if ($suffix === '') {
            return false;
        }

        if ($text === '') {
            $text = $suffix;
            return true;
        }

        if ($isMedia && $text !== '') {
            if (!SignatureRenderer::fitsCaption(mb_strlen($text), mb_strlen($suffix))) {
                Log::warning('[SignatureAttributionEngine] Suffix dropped: caption would exceed limit', [
                    'caption_length' => mb_strlen($text),
                    'suffix_length' => mb_strlen($suffix),
                    'suffix_preview' => mb_substr($suffix, 0, 80),
                ]);
                return false;
            }
        }

        $text .= "\n\n" . $suffix;
        return true;
    }

    /**
     * Synthetic/placeholder source URLs (internal://) are NOT real external
     * links — they must never produce an attribution suffix.
     */
    private function isSyntheticSourceUrl(?string $sourceUrl): bool
    {
        return $sourceUrl !== null && str_starts_with($sourceUrl, 'internal://');
    }
}
