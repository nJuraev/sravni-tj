<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\LlmService;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Цепочка резервных моделей LlmService::chat() (см. DEFAULT_MODEL_CHAINS) —
 * переход к следующей модели при 429/5xx/пустом ответе, немедленный throw
 * на 401/403 (один ключ на всю цепочку), переопределение через AI_MODEL.
 */
class LlmServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.ai.provider', 'openrouter');
        Config::set('services.ai.api_key', 'test-ai-key');
        Config::set('services.ai.model', null);
    }

    private function fakeByModel(array $responsesByModel): void
    {
        Http::fake(function ($request) use ($responsesByModel) {
            $model = $request->data()['model'] ?? null;

            return $responsesByModel[$model] ?? Http::response(['error' => 'unexpected model: '.$model], 500);
        });
    }

    public function test_falls_back_to_next_model_on_rate_limit(): void
    {
        $this->fakeByModel([
            'deepseek/deepseek-chat-v3.1:free' => Http::response(['error' => 'rate limited'], 429),
            'deepseek/deepseek-v3.2' => Http::response([
                'choices' => [['message' => ['content' => 'Текст от резервной модели']]],
            ]),
        ]);

        $text = app(LlmService::class)->generatePostText('контекст');

        $this->assertSame('Текст от резервной модели', $text);
    }

    public function test_falls_back_on_empty_response(): void
    {
        $this->fakeByModel([
            'deepseek/deepseek-chat-v3.1:free' => Http::response(['choices' => [['message' => ['content' => '']]]]),
            'deepseek/deepseek-v3.2' => Http::response(['choices' => [['message' => ['content' => 'ok']]]]),
        ]);

        $this->assertSame('ok', app(LlmService::class)->generatePostText('контекст'));
    }

    public function test_stops_immediately_on_auth_failure_without_trying_other_models(): void
    {
        Http::fake(['*openrouter.ai/api/v1/chat/completions*' => Http::response(['error' => 'invalid key'], 401)]);

        try {
            app(LlmService::class)->generatePostText('контекст');
            $this->fail('Ожидалось RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
        }

        // Ключ один на всю цепочку моделей — на 401 перебор остальных бессмыслен.
        Http::assertSentCount(1);
    }

    public function test_throws_after_exhausting_whole_chain(): void
    {
        Http::fake(['*openrouter.ai/api/v1/chat/completions*' => Http::response(['error' => 'down'], 500)]);

        $this->expectException(RuntimeException::class);

        app(LlmService::class)->generatePostText('контекст');
    }

    public function test_ai_model_env_overrides_chain_with_comma_separated_list(): void
    {
        Config::set('services.ai.model', 'custom/model-a,custom/model-b');

        $this->fakeByModel([
            'custom/model-a' => Http::response(['error' => 'down'], 500),
            'custom/model-b' => Http::response(['choices' => [['message' => ['content' => 'от custom/model-b']]]]),
        ]);

        $this->assertSame('от custom/model-b', app(LlmService::class)->generatePostText('контекст'));
    }
}
