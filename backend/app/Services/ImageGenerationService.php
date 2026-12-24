<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Генерация картинки к посту через OpenRouter Images API (POST /api/v1/images,
 * отдельный от chat/completions эндпоинт — см. LlmService для текста).
 * Единственный поддерживаемый провайдер: конфиг (services.image_ai.model)
 * не привязан к services.ai.provider — текст и картинка могут идти через
 * разных провайдеров (сейчас: DeepSeek для текста, OpenRouter для картинок).
 */
class ImageGenerationService
{
    private const ENDPOINT = 'https://openrouter.ai/api/v1/images';

    /**
     * @return array{bytes: string, media_type: string}
     *
     * @throws RuntimeException при отсутствии ключа или неуспешном ответе
     */
    public function generate(string $prompt): array
    {
        $apiKey = config('services.image_ai.api_key');

        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_IMAGE_API_KEY не задан.');
        }

        $model = (string) config('services.image_ai.model');

        try {
            $response = Http::asJson()
                ->withToken($apiKey)
                ->timeout(60)
                ->post(self::ENDPOINT, [
                    'model' => $model,
                    'prompt' => $prompt,
                    'response_format' => 'b64_json',
                    'aspect_ratio' => '16:9',
                    'resolution' => '1K',
                ]);
        } catch (\Throwable $e) {
            Log::error('ImageGenerationService: request threw an exception.', ['exception' => $e->getMessage()]);

            throw new RuntimeException('Image generation request failed.', previous: $e);
        }

        if (! $response->successful()) {
            Log::error('ImageGenerationService: request failed.', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw new RuntimeException("Image generation failed: HTTP {$response->status()}");
        }

        $b64 = data_get($response->json(), 'data.0.b64_json');

        if (! is_string($b64) || $b64 === '') {
            throw new RuntimeException('Image generation returned no image data.');
        }

        $bytes = base64_decode($b64, true);

        if ($bytes === false) {
            throw new RuntimeException('Image generation returned invalid base64 data.');
        }

        $mediaType = (string) (data_get($response->json(), 'data.0.media_type') ?: 'image/png');

        return ['bytes' => $bytes, 'media_type' => $mediaType];
    }
}
