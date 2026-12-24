<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\FinancePost;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * posts:run-scheduler — один прогон крона теперь и генерирует, и (после паузы)
 * сам отправляет пост дня в Telegram (см. ТЗ.md §12.31) — задержка через
 * services.finance_posts.*_send_delay_seconds обнулена в тестах, чтобы не
 * спать по-настоящему.
 */
class RunFinancePostsSchedulerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.ai.provider', 'openrouter');
        Config::set('services.ai.api_key', 'test-ai-key');
        Config::set('services.image_ai.api_key', 'test-image-key');
        Config::set('services.finance_posts.min_send_delay_seconds', 0);
        Config::set('services.finance_posts.max_send_delay_seconds', 0);
        Config::set('services.telegram.bot_token', 'test-bot-token');
        Config::set('services.telegram.channel_id', '12345');

        Http::fake([
            '*openrouter.ai/api/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'Сгенерированный текст поста.']]],
            ]),
            '*openrouter.ai/api/v1/images*' => Http::response([
                'data' => [['b64_json' => base64_encode('fake-image-bytes'), 'media_type' => 'image/png']],
            ]),
            '*api.telegram.org*' => Http::response(['ok' => true]),
        ]);

        // Вторник — PostTopicSelector::WEEKLY_PATTERN даёт kind='product',
        // не нужна фикстура post_topics (как у generic). 05:00 UTC >= гейта 04:00.
        Carbon::setTestNow(Carbon::parse('2027-01-05 05:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_generates_and_sends_todays_post_in_one_run(): void
    {
        $bank = Bank::factory()->create();
        Product::factory()->for($bank, 'bank')->create();

        $this->artisan('posts:run-scheduler')->assertSuccessful();

        $post = FinancePost::query()->sole();

        $this->assertSame('product', $post->kind);
        $this->assertSame('sent', $post->status);
        $this->assertNotNull($post->sent_at);
        $this->assertNotNull($post->image_url);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org') && ($request['photo'] ?? null) !== null);
    }

    public function test_does_not_regenerate_when_todays_post_already_exists(): void
    {
        $bank = Bank::factory()->create();
        Product::factory()->for($bank, 'bank')->create();

        $this->artisan('posts:run-scheduler')->assertSuccessful();
        $this->artisan('posts:run-scheduler')->assertSuccessful();

        $this->assertSame(1, FinancePost::query()->count());
    }

    public function test_skips_generation_before_the_gate_hour(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-05 03:00:00', 'UTC'));

        $bank = Bank::factory()->create();
        Product::factory()->for($bank, 'bank')->create();

        $this->artisan('posts:run-scheduler')->assertSuccessful();

        $this->assertDatabaseCount('finance_posts', 0);
    }
}
