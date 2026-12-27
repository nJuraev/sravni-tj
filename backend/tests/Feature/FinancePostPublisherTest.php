<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Bank;
use App\Models\FinancePost;
use App\Models\Product;
use App\Services\FinancePostPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * FinancePostPublisher — зеркалирование автопостов в блог + картинка
 * (см. app/Services/FinancePostPublisher.php). LLM и image-генерация идут
 * через HTTP — Http::fake() вместо реальных вызовов.
 */
class FinancePostPublisherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.ai.provider', 'openrouter');
        Config::set('services.ai.api_key', 'test-ai-key');
        Config::set('services.image_ai.api_key', 'test-image-key');

        Storage::fake('public');
    }

    private function fakeSuccess(): void
    {
        Http::fake([
            // Порядок ответов — порядок вызовов в publish(): сначала заголовок
            // (resolveTitle), потом развёрнутый текст статьи (resolveArticleBody).
            '*openrouter.ai/api/v1/chat/completions*' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => 'Сгенерированный заголовок']]]])
                ->push(['choices' => [['message' => ['content' => "Развёрнутый абзац один.\n\nРазвёрнутый абзац два."]]]]),
            '*openrouter.ai/api/v1/images*' => Http::response([
                'data' => [['b64_json' => base64_encode('fake-image-bytes'), 'media_type' => 'image/png']],
            ]),
        ]);
    }

    private function makePost(array $overrides = []): FinancePost
    {
        return FinancePost::create(array_merge([
            'kind' => 'generic',
            'body' => "Первый абзац поста.\n\nВторой абзац с деталями.",
            'status' => 'pending',
            'generated_at' => now(),
            'send_at' => now()->addMinutes(5),
        ], $overrides));
    }

    public function test_publishes_article_with_generated_title_and_image(): void
    {
        $this->fakeSuccess();

        $post = $this->makePost();

        app(FinancePostPublisher::class)->publish($post, 'контекст темы поста');

        $article = Article::query()->where('finance_post_id', $post->id)->first();

        $this->assertNotNull($article);
        $this->assertSame('Сгенерированный заголовок', $article->title_ru);
        $this->assertStringEndsWith("-{$post->id}", $article->slug);
        $this->assertSame('published', $article->status);
        $this->assertNotNull($article->published_at);
        $this->assertSame('novosti', $article->category->slug);
        $this->assertStringContainsString('<p>Развёрнутый абзац один.</p>', $article->body_ru);
        $this->assertStringNotContainsString('Первый абзац поста', $article->body_ru);
        $this->assertNotNull($article->cover_image);
        $this->assertSame($article->cover_image, $post->fresh()->image_url);

        $stored = Storage::disk('public')->allFiles('articles/auto');
        $this->assertCount(1, $stored);
        $this->assertSame('fake-image-bytes', Storage::disk('public')->get($stored[0]));
    }

    public function test_currency_kind_is_never_mirrored(): void
    {
        $this->fakeSuccess();

        $post = $this->makePost(['kind' => 'currency']);

        app(FinancePostPublisher::class)->publish($post, 'курсы валют');

        $this->assertDatabaseCount('articles', 0);
        $this->assertNull($post->fresh()->image_url);
    }

    public function test_image_failure_falls_back_to_stock_url(): void
    {
        Http::fake([
            '*openrouter.ai/api/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => 'Заголовок']]],
            ]),
            '*openrouter.ai/api/v1/images*' => Http::response(['error' => 'boom'], 500),
        ]);

        $post = $this->makePost();

        app(FinancePostPublisher::class)->publish($post, 'контекст');

        $article = Article::query()->where('finance_post_id', $post->id)->firstOrFail();

        $this->assertStringEndsWith('/images/stock/generic.svg', $article->cover_image);
        $this->assertStringEndsWith('/images/stock/generic.svg', $post->fresh()->image_url);
    }

    public function test_title_failure_falls_back_to_first_line_excerpt(): void
    {
        Http::fake([
            '*openrouter.ai/api/v1/chat/completions*' => Http::response(['error' => 'boom'], 500),
            '*openrouter.ai/api/v1/images*' => Http::response([
                'data' => [['b64_json' => base64_encode('fake-image-bytes'), 'media_type' => 'image/png']],
            ]),
        ]);

        $post = $this->makePost(['body' => "Первая строка как заголовок\n\nДетали ниже."]);

        app(FinancePostPublisher::class)->publish($post, 'контекст');

        $article = Article::query()->where('finance_post_id', $post->id)->firstOrFail();

        $this->assertSame('Первая строка как заголовок', $article->title_ru);
    }

    public function test_article_body_failure_falls_back_to_telegram_body(): void
    {
        Http::fake([
            // Заголовок — успех (1-я модель). Текст статьи — вся цепочка
            // резервных моделей LlmService проваливается (4 модели — см.
            // LlmService::DEFAULT_MODEL_CHAINS), поэтому 4 ответа 500 подряд.
            '*openrouter.ai/api/v1/chat/completions*' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => 'Заголовок']]]])
                ->push(['error' => 'boom'], 500)
                ->push(['error' => 'boom'], 500)
                ->push(['error' => 'boom'], 500)
                ->push(['error' => 'boom'], 500),
            '*openrouter.ai/api/v1/images*' => Http::response([
                'data' => [['b64_json' => base64_encode('fake-image-bytes'), 'media_type' => 'image/png']],
            ]),
        ]);

        $post = $this->makePost();

        app(FinancePostPublisher::class)->publish($post, 'контекст');

        $article = Article::query()->where('finance_post_id', $post->id)->firstOrFail();

        $this->assertStringContainsString('<p>Первый абзац поста.</p>', $article->body_ru);
    }

    public function test_does_not_duplicate_article_on_second_call(): void
    {
        $this->fakeSuccess();

        $post = $this->makePost();
        $publisher = app(FinancePostPublisher::class);

        $publisher->publish($post, 'контекст');
        $publisher->publish($post, 'контекст');

        $this->assertDatabaseCount('articles', 1);
    }

    public function test_product_kind_links_related_bank_and_product(): void
    {
        $this->fakeSuccess();

        $bank = Bank::factory()->create();
        $product = Product::factory()->create(['bank_id' => $bank->id]);

        $post = $this->makePost([
            'kind' => 'product',
            'subject_type' => 'product',
            'subject_id' => $product->id,
        ]);

        app(FinancePostPublisher::class)->publish($post, 'контекст продукта');

        $article = Article::query()->where('finance_post_id', $post->id)->firstOrFail();

        $this->assertSame($product->id, $article->related_product_id);
        $this->assertSame($bank->id, $article->related_bank_id);
    }
}
