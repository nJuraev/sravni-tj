<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Тонкий клиент для генерации текста постов. Провайдер выбирается конфигом
 * (services.ai.provider), теми же именами env-переменных, что у Go-парсера
 * (AI_PROVIDER/AI_API_KEY/AI_MODEL) — можно переиспользовать тот же ключ,
 * что уже настроен для парсера, вместо отдельной регистрации на OpenRouter.
 * Оба провайдера — OpenAI-совместимый chat/completions.
 *
 * AI_MODEL пуст → используется цепочка DEFAULT_MODEL_CHAINS (основная модель +
 * резервные); при 429/5xx/пустом ответе/исключении на одной модели chat()
 * молча переходит к следующей в цепочке. AI_MODEL можно задать списком через
 * запятую, чтобы переопределить всю цепочку (первая модель — основная).
 */
class LlmService
{
    private const ENDPOINTS = [
        'openrouter' => 'https://openrouter.ai/api/v1/chat/completions',
        'deepseek' => 'https://api.deepseek.com/chat/completions',
    ];

    /**
     * Цепочка моделей на провайдера: первая — основная, остальные — резерв
     * при 429/5xx/пустом ответе (см. chat()). AI_MODEL может переопределить
     * всю цепочку списком через запятую, первая указанная становится основной.
     * Для 'deepseek' (прямой API, не агрегатор) цепочка из одной модели —
     * переключать там нечего, это не OpenRouter.
     */
    private const DEFAULT_MODEL_CHAINS = [
        'openrouter' => [
            'deepseek/deepseek-chat-v3.1:free', // бесплатная — смоук-тесты/экономия, нестабильна под нагрузкой (429), см. ТЗ.md §12
            'deepseek/deepseek-v3.2', // платный резерв, рекомендован ТЗ.md §12 (~$0.5 за полный обход парсера — здесь кратно дешевле, 1 пост)
            'qwen/qwen-plus', // второй резерв, другой вендор на случай сбоя у DeepSeek
            'google/gemini-2.5-flash', // третий резерв
        ],
        'deepseek' => [
            'deepseek-v4-flash',
        ],
    ];

    private const SYSTEM_PROMPT = <<<'PROMPT'
Ты — редактор Telegram-канала sravni.tj (агрегатор банковских продуктов Таджикистана).
Пиши пост на русском языке, до 800 символов, живым и понятным языком, без канцелярита.
Не используй Markdown-разметку, не поддерживаемую Telegram (заголовки #, таблицы) —
разрешены только эмодзи и обычные абзацы. Не придумывай цифры, ставки или курсы —
используй только те, что даны в контексте пользователя. Не добавляй хэштеги.
PROMPT;

    private const TITLE_SYSTEM_PROMPT = <<<'PROMPT'
Ты придумываешь короткий заголовок для статьи блога sravni.tj по уже готовому
тексту поста. Ответь ОДНОЙ строкой — только сам заголовок, до 80 символов,
на русском языке, без кавычек, без точки в конце, без Markdown.
PROMPT;

    private const ARTICLE_SYSTEM_PROMPT = <<<'PROMPT'
Ты — автор блога sravni.tj (агрегатор банковских продуктов Таджикистана).
Напиши статью на русском языке по теме ниже — разверни её подробнее, чем короткий
пост для Telegram: 1500-3000 символов, несколько абзацев, разделяй абзацы пустой
строкой. Пиши живым, понятным языком, без канцелярита. Не используй Markdown-разметку
(заголовки #, списки, таблицы) — только обычный текст абзацами. Не придумывай цифры,
ставки или курсы — используй только то, что дано в контексте пользователя. Не добавляй
хэштеги.
PROMPT;

    /**
     * @throws RuntimeException при неподдерживаемом провайдере, отсутствии ключа или неуспешном ответе
     */
    public function generatePostText(string $context): string
    {
        return $this->chat(self::SYSTEM_PROMPT, $context);
    }

    /**
     * @throws RuntimeException при неподдерживаемом провайдере, отсутствии ключа или неуспешном ответе
     */
    public function generatePostTitle(string $postBody): string
    {
        return $this->chat(self::TITLE_SYSTEM_PROMPT, $postBody);
    }

    /**
     * Разворачивает тему в полноформатную статью для блога — отдельно от
     * generatePostText(), который пишет короткий (до 800 символов) пост
     * для Telegram. См. ТЗ.md §12.32.
     *
     * @throws RuntimeException при неподдерживаемом провайдере, отсутствии ключа или неуспешном ответе
     */
    public function generateArticleBody(string $context): string
    {
        return $this->chat(self::ARTICLE_SYSTEM_PROMPT, $context);
    }

    /**
     * @throws RuntimeException при неподдерживаемом провайдере, отсутствии ключа или неуспешном ответе
     */
    private function chat(string $systemPrompt, string $userContent): string
    {
        $provider = (string) config('services.ai.provider', 'openrouter');
        $endpoint = self::ENDPOINTS[$provider] ?? null;

        if ($endpoint === null) {
            throw new RuntimeException("Неизвестный AI_PROVIDER: {$provider} (ожидается openrouter|deepseek).");
        }

        $apiKey = config('services.ai.api_key');

        if (empty($apiKey)) {
            throw new RuntimeException('AI_API_KEY не задан.');
        }

        $models = $this->resolveModels($provider);
        $lastError = 'unknown error';

        foreach ($models as $model) {
            try {
                $response = Http::asJson()
                    ->withToken($apiKey)
                    ->timeout(30)
                    ->post($endpoint, [
                        'model' => $model,
                        'temperature' => 0.7,
                        'messages' => [
                            ['role' => 'system', 'content' => $systemPrompt],
                            ['role' => 'user', 'content' => $userContent],
                        ],
                    ]);
            } catch (\Throwable $e) {
                Log::warning('LlmService: request threw an exception, trying next model.', [
                    'provider' => $provider,
                    'model' => $model,
                    'exception' => $e->getMessage(),
                ]);

                $lastError = $e->getMessage();

                continue;
            }

            // 401/403 — ключ один на всю цепочку моделей, перебор остальных не поможет.
            if ($response->unauthorized() || $response->forbidden()) {
                Log::error('LlmService: auth failed.', [
                    'provider' => $provider,
                    'model' => $model,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                throw new RuntimeException("AI request failed: HTTP {$response->status()} (auth)");
            }

            if (! $response->successful()) {
                Log::warning('LlmService: model failed, trying next.', [
                    'provider' => $provider,
                    'model' => $model,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                $lastError = "HTTP {$response->status()}";

                continue;
            }

            $text = trim((string) data_get($response->json(), 'choices.0.message.content', ''));

            if ($text === '') {
                Log::warning('LlmService: model returned empty response, trying next.', [
                    'provider' => $provider,
                    'model' => $model,
                ]);

                $lastError = 'empty response';

                continue;
            }

            if ($model !== $models[0]) {
                Log::info('LlmService: fell back to a reserve model.', ['provider' => $provider, 'model' => $model]);
            }

            return $text;
        }

        Log::error('LlmService: all models in the chain failed.', [
            'provider' => $provider,
            'models' => $models,
            'last_error' => $lastError,
        ]);

        throw new RuntimeException("AI request failed for all models ({$provider}): {$lastError}");
    }

    /**
     * @return non-empty-list<string>
     */
    private function resolveModels(string $provider): array
    {
        $configured = (string) config('services.ai.model', '');

        if ($configured !== '') {
            $models = array_values(array_filter(array_map('trim', explode(',', $configured))));

            if ($models !== []) {
                return $models;
            }
        }

        $chain = self::DEFAULT_MODEL_CHAINS[$provider] ?? null;

        if ($chain === null) {
            throw new RuntimeException("Нет цепочки моделей по умолчанию для провайдера {$provider}.");
        }

        return $chain;
    }
}
