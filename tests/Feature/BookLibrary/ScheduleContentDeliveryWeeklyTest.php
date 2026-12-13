<?php

namespace Tests\Feature\BookLibrary;

use App\Interfaces\Services\BookLibraryPlanService;
use App\Interfaces\Services\BookLibraryService;
use App\Interfaces\Services\ContentDeliveryService;
use App\Interfaces\Services\ContentQueueService;
use App\Interfaces\Services\LibraryMilestoneService;
use App\Models\Bot;
use App\Models\BotUsers;
use App\Models\ContentAsset;
use App\Models\ContentCategory;
use App\Models\ContentItem;
use App\Models\ContentUserProgress;
use App\Services\BookLibraryServiceImpl;
use App\Services\ContentDeliveryServiceImpl;
use App\Services\ContentQueueServiceImpl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;
use Telegram;

/**
 * Weekly (inactive-only) book-library content delivery.
 *
 * Covers the inactivity gate of `content:deliver-hourly` after the change
 * to weekly cadence:
 *
 *  1. Active user (last delivery within `inactive_days`) → skipped.
 *  2. Inactive user with a next queued item → real delivery + progress advanced.
 *  3. Inactive user with an exhausted queue → 📭 no-content path taken
 *     (no delivery, progress NOT advanced).
 *  4. NULL updated_at → skipped (safe default).
 *  5. `book_library.inactive_days` is configurable (window = 3,
 *     last delivery 4 days ago ⇒ now "inactive").
 *  6. `--dry-run` respects the inactivity gate (no real sends,
 *     no progress changes).
 *
 * The command resolves `ContentQueueServiceImpl` and `ContentDeliveryServiceImpl`
 * by CONCRETE class, so both the interface AND the concrete class must be
 * bound for the container to intercept the calls.
 *
 * Note: The command does `new Telegram($token, 'bale')` directly, bypassing
 * the container. The 📭 no-content message is sent via
 * `BotHelper::sendMessageByChatId($bot, ...)` on that real instance.
 * We verify the no-content path by asserting that the delivery service was
 * NOT called and progress was NOT advanced (proving the command reached
 * the `!$nextItem` branch).
 */
class ScheduleContentDeliveryWeeklyTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var int Number of times deliverNextInCategory was called. */
    private int $deliveryCallCount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('fa');
        Carbon::setTestNow(Carbon::parse('2026-12-07 09:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Bind the delivery pipeline:
     *  - real queue service (bound on BOTH interface and concrete class)
     *  - fake delivery service (bound on BOTH interface and concrete class)
     */
    private function bindDeliveryPipeline(Bot $bot): void
    {
        // Real queue service — the command does `app(ContentQueueServiceImpl::class)`,
        // so we must bind the concrete class (and the interface for good measure).
        $queueService = new ContentQueueServiceImpl();
        $this->app->bind(ContentQueueService::class, fn () => $queueService);
        $this->app->bind(ContentQueueServiceImpl::class, fn () => $queueService);

        // Fake delivery service — records the delivery marker and returns true.
        $delivery = Mockery::mock(ContentDeliveryService::class);
        $delivery->shouldReceive('deliverNextInCategory')->zeroOrMoreTimes()->andReturnUsing(
            function (Telegram $tg, BotUsers $user, ContentItem $item, int $botId, string $origin) {
                $this->sent[] = ['chat_id' => $user->chat_id, 'text' => '🎧 DELIVERED: ' . $item->title];
                $this->deliveryCallCount++;
                return true;
            }
        );
        // The command does `app(ContentDeliveryServiceImpl::class)`,
        // so bind BOTH the interface and the concrete class.
        $this->app->bind(ContentDeliveryService::class, fn () => $delivery);
        $this->app->bind(ContentDeliveryServiceImpl::class, fn () => $delivery);

        // ContentDeliveryServiceImpl deps (bound so the container never
        // resolves the real implementation if it ever gets there).
        $this->app->singleton(BookLibraryService::class, fn ($app) => new BookLibraryServiceImpl());
        $this->app->singleton(BookLibraryPlanService::class, fn () => Mockery::mock(BookLibraryPlanService::class));
        $this->app->singleton(LibraryMilestoneService::class, fn () => Mockery::mock(LibraryMilestoneService::class));
    }

    private function makeBot(): Bot
    {
        return Bot::create([
            'endpoint_id' => 'book-library',
            'bale_bot_token' => '1:test-token',
            'bale_bot_name' => 'library_bot',
        ]);
    }

    private function makeUser(Bot $bot, string $chatId): BotUsers
    {
        return BotUsers::create([
            'chat_id' => $chatId,
            'bot_id' => $bot->id,
            'origin' => 'bale',
            'status' => 'active',
        ]);
    }

    private function makeCategory(Bot $bot, string $title = 'تست'): ContentCategory
    {
        return ContentCategory::create([
            'bot_id' => $bot->id,
            'title' => $title,
            'is_active' => true,
        ]);
    }

    /**
     * Create a progress row with an explicit (possibly NULL) updated_at.
     */
    private function makeProgress(
        BotUsers $user,
        ContentCategory $category,
        int $lastPosition,
        ?Carbon $updatedAt,
        ?int $lastContentItemId = null
    ): ContentUserProgress {
        $progress = ContentUserProgress::create([
            'bot_user_id' => $user->id,
            'category_id' => $category->id,
            'bot_id' => $user->bot_id,
            'last_position' => $lastPosition,
            'last_content_item_id' => $lastContentItemId,
        ]);

        // Eloquent manages updated_at on create; set it explicitly.
        $progress->updated_at = $updatedAt;
        $progress->timestamps = false;
        $progress->save();

        return $progress->fresh();
    }

    private function makeItem(
        Bot $bot,
        ContentCategory $category,
        int $queueOrder,
        string $title,
        bool $withAsset = true
    ): ContentItem {
        $item = ContentItem::create([
            'bot_id' => $bot->id,
            'category_id' => $category->id,
            'title' => $title,
            'queue_order' => $queueOrder,
            'is_active' => true,
        ]);

        if ($withAsset) {
            ContentAsset::create([
                'content_item_id' => $item->id,
                'type' => 'audio',
                'bale_file_id' => 'bale-file-id-' . $queueOrder,
            ]);
        }

        return $item;
    }

    private function textsFor($chatId): array
    {
        return array_values(array_filter(
            $this->sent,
            fn ($m) => (string) ($m['chat_id'] ?? '') === (string) $chatId
        ));
    }

    // -----------------------------------------------------------------

    public function test_active_user_is_skipped_no_message_no_delivery(): void
    {
        $bot = $this->makeBot();
        $this->bindDeliveryPipeline($bot);

        $category = $this->makeCategory($bot);
        $user = $this->makeUser($bot, '100001');
        $prev = $this->makeItem($bot, $category, 1, 'اپیزود ۱');
        $this->makeItem($bot, $category, 2, 'اپیزود ۲');

        // Last delivery 2 days ago — well inside the 7-day window.
        $progress = $this->makeProgress($user, $category, 1, now()->subDays(2), $prev->id);

        $this->artisan('content:deliver-hourly')->assertSuccessful();

        $this->assertCount(0, $this->sent);
        $this->assertSame(0, $this->deliveryCallCount);
        $this->assertSame(1, (int) $progress->fresh()->last_position);
    }

    public function test_inactive_user_with_next_item_gets_real_delivery_and_progress_advances(): void
    {
        $bot = $this->makeBot();
        $this->bindDeliveryPipeline($bot);

        $category = $this->makeCategory($bot);
        $user = $this->makeUser($bot, '100002');

        $prev = $this->makeItem($bot, $category, 1, 'اپیزود ۱');
        $next = $this->makeItem($bot, $category, 2, 'اپیزود ۲');

        // Last delivery 8 days ago — inactive.
        $progress = $this->makeProgress($user, $category, 1, now()->subDays(8), $prev->id);

        $this->artisan('content:deliver-hourly')->assertSuccessful();

        $this->assertSame(1, $this->deliveryCallCount);

        $userMessages = $this->textsFor($user->chat_id);
        $this->assertNotEmpty($userMessages);
        $this->assertStringContainsString('🎧 DELIVERED: اپیزود ۲', $userMessages[0]['text']);

        $fresh = $progress->fresh();
        $this->assertSame(2, (int) $fresh->last_position);
        $this->assertSame($next->id, (int) $fresh->last_content_item_id);
    }

    public function test_inactive_user_with_exhausted_queue_takes_no_content_path_without_progress_change(): void
    {
        $bot = $this->makeBot();
        $this->bindDeliveryPipeline($bot);

        $category = $this->makeCategory($bot, 'دسته خالی');
        $user = $this->makeUser($bot, '100003');

        $last = $this->makeItem($bot, $category, 1, 'اپیزود ۱');
        // No item with queue_order = 2 → queue exhausted.

        $progress = $this->makeProgress($user, $category, 1, now()->subDays(10), $last->id);

        $this->artisan('content:deliver-hourly')->assertSuccessful();

        // The command reached the !$nextItem branch: delivery was NOT called,
        // no "🎧 DELIVERED" message was recorded, and progress was NOT advanced.
        $this->assertSame(0, $this->deliveryCallCount, 'delivery service must not be called for exhausted queue');
        $this->assertCount(0, $this->sent, 'no delivery message should be recorded');

        // Progress must NOT be advanced by the no-content nudge.
        $fresh = $progress->fresh();
        $this->assertSame(1, (int) $fresh->last_position);
        $this->assertSame($last->id, (int) $fresh->last_content_item_id);
    }

    public function test_null_updated_at_is_skipped(): void
    {
        $bot = $this->makeBot();
        $this->bindDeliveryPipeline($bot);

        $category = $this->makeCategory($bot);
        $user = $this->makeUser($bot, '100004');
        $this->makeItem($bot, $category, 2, 'اپیزود ۲');

        // last_position > 0 (in audience) but updated_at NULL → safe skip.
        $progress = $this->makeProgress($user, $category, 1, null);

        $this->artisan('content:deliver-hourly')->assertSuccessful();

        $this->assertCount(0, $this->sent);
        $this->assertSame(0, $this->deliveryCallCount);
        $this->assertSame(1, (int) $progress->fresh()->last_position);
    }

    public function test_inactive_days_window_is_configurable(): void
    {
        $bot = $this->makeBot();
        $this->bindDeliveryPipeline($bot);

        config()->set('book_library.inactive_days', 3);

        $category = $this->makeCategory($bot);
        $user = $this->makeUser($bot, '100005');

        $prev = $this->makeItem($bot, $category, 1, 'اپیزود ۱');
        $next = $this->makeItem($bot, $category, 2, 'اپیزود ۲');

        // 4 days ago: with window=3 the user is now "inactive".
        $progress = $this->makeProgress($user, $category, 1, now()->subDays(4), $prev->id);

        $this->artisan('content:deliver-hourly')->assertSuccessful();

        $this->assertSame(1, $this->deliveryCallCount);

        $userMessages = $this->textsFor($user->chat_id);
        $this->assertNotEmpty($userMessages);
        $this->assertStringContainsString('🎧 DELIVERED: اپیزود ۲', $userMessages[0]['text']);
        $this->assertSame(2, (int) $progress->fresh()->last_position);
    }

    public function test_dry_run_respects_inactivity_gate_and_sends_nothing(): void
    {
        $bot = $this->makeBot();
        $this->bindDeliveryPipeline($bot);

        $category = $this->makeCategory($bot);

        // Active user — even in dry-run it must stay untouched.
        $activeUser = $this->makeUser($bot, '100006');
        $this->makeItem($bot, $category, 2, 'اپیزود ۲');
        $activeProgress = $this->makeProgress($activeUser, $category, 1, now()->subDays(1));

        // Inactive user with a next item — dry-run prints, sends nothing.
        $inactiveUser = $this->makeUser($bot, '100007');
        $this->makeItem($bot, $category, 2, 'اپیزود ۲');
        $inactiveProgress = $this->makeProgress($inactiveUser, $category, 1, now()->subDays(9), null);

        $this->artisan('content:deliver-hourly', ['--dry-run' => true])->assertSuccessful();

        // No outbound messages of any kind (user or admin).
        $this->assertCount(0, $this->sent);
        $this->assertSame(0, $this->deliveryCallCount);

        // No progress changes at all.
        $this->assertSame(1, (int) $activeProgress->fresh()->last_position);
        $this->assertSame(1, (int) $inactiveProgress->fresh()->last_position);
    }
}
