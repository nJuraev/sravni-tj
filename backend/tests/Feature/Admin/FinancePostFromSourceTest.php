<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminUser;
use App\Models\FinancePost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * POST /api/admin/finance-posts/from-source — news-пост уходит в Telegram
 * сразу, без паузы (в отличие от posts:run-scheduler, см. ТЗ.md §12.31).
 */
class FinancePostFromSourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.ai.provider', 'openrouter');
        Config::set('services.ai.api_key', 'test-ai-key');
        Config::set('services.image_ai.api_key', 'test-image-key');
        Config::set('services.telegram.bot_token', 'test-bot-token');
        Config::set('services.telegram.channel_id', '12345');

        Http::fake([
            '*openrouter.ai/api/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'Пересказанная новость.']]],
            ]),
            '*openrouter.ai/api/v1/images*' => Http::response([
                'data' => [['b64_json' => base64_encode('fake-image-bytes'), 'media_type' => 'image/png']],
            ]),
            '*api.telegram.org*' => Http::response(['ok' => true]),
        ]);
    }

    private function asAdmin(): self
    {
        $admin = new AdminUser;
        $admin->forceFill([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'secret-pass-123',
            'role' => 'admin',
            'is_active' => true,
            'api_token' => 'test-admin-token',
        ])->save();

        return $this->withToken('test-admin-token');
    }

    public function test_news_post_is_sent_immediately_without_delay(): void
    {
        $response = $this->asAdmin()
            ->postJson('/api/admin/finance-posts/from-source', [
                'source_title' => 'Нацбанк снизил ставку',
                'source_text' => str_repeat('Текст новости достаточной длины. ', 3),
            ])
            ->assertCreated();

        $post = FinancePost::query()->sole();

        $this->assertSame('news', $post->kind);
        // send_at = generated_at, без случайной задержки на 1..90 минут.
        $this->assertSame($post->generated_at->timestamp, $post->send_at->timestamp);
        $this->assertSame('sent', $post->status);
        $this->assertNotNull($post->sent_at);

        $response->assertJsonPath('data.status', 'sent');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org') && ($request['photo'] ?? null) !== null);
    }
}
