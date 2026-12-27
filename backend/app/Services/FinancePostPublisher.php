<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\FinancePost;
use App\Support\ArticleHtmlSanitizer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Зеркалирует автопост (generic/product/news) в блог и генерирует к нему
 * картинку — общую для cover_image статьи и Telegram sendPhoto (см.
 * SendFinancePostJob). kind='currency' сюда не попадает — курсы публикуются
 * только в Telegram (см. RunFinancePostsScheduler/FinancePostController).
 *
 * Отказоустойчиво: любая часть (заголовок через LLM, генерация картинки)
 * может не сработать — тогда берётся дешёвый fallback, но пост всё равно
 * публикуется в блог. Исключение — сам $post, его создание не входит сюда
 * и ничем не блокируется этим сервисом (ошибки здесь только логируются).
 */
class FinancePostPublisher
{
    private const STOCK_IMAGE_EXTENSION = 'svg';

    private const IMAGE_PROMPT_SUFFIX = <<<'PROMPT'

Нарисуй иллюстрацию к этому посту: плоский/векторный стиль, синяя
(#0050C8) и белая палитра, без текста, без цифр, без узнаваемых логотипов
конкретных банков, широкий формат (16:9).
PROMPT;

    public function __construct(
        private readonly LlmService $llm,
        private readonly ImageGenerationService $imageGenerator,
    ) {}

    public function publish(FinancePost $post, string $context): void
    {
        if ($post->kind === 'currency') {
            return;
        }

        if (Article::query()->where('finance_post_id', $post->id)->exists()) {
            return;
        }

        try {
            $imageUrl = $this->resolveImageUrl($post, $context);
            $post->forceFill(['image_url' => $imageUrl])->save();

            $title = $this->resolveTitle($post);
            $bodyHtml = $this->bodyToHtml($this->resolveArticleBody($post, $context));

            [$relatedBankId, $relatedProductId] = $this->resolveRelated($post);

            Article::create([
                'title_ru' => $title,
                // Суффикс по id поста — не для читаемости, а чтобы гарантировать
                // уникальность slug без лишнего запроса: у двух разных постов
                // заголовки (и их slug) вполне могут совпасть дословно.
                'slug' => (Str::slug($title) ?: 'post').'-'.$post->id,
                'excerpt_ru' => Str::limit(trim(strip_tags($bodyHtml)), 200),
                'body_ru' => $bodyHtml,
                'cover_image' => $imageUrl,
                'category_id' => $this->newsCategory()->id,
                'status' => 'published',
                'published_at' => now(),
                'related_bank_id' => $relatedBankId,
                'related_product_id' => $relatedProductId,
                'finance_post_id' => $post->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('FinancePostPublisher: failed to mirror post into blog.', [
                'finance_post_id' => $post->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function resolveTitle(FinancePost $post): string
    {
        try {
            return Str::limit($this->llm->generatePostTitle($post->body), 80, '');
        } catch (\Throwable $e) {
            Log::warning('FinancePostPublisher: title generation failed, using excerpt fallback.', [
                'finance_post_id' => $post->id,
                'exception' => $e->getMessage(),
            ]);

            $firstLine = trim(explode("\n", trim($post->body))[0]);

            return Str::limit($firstLine, 80);
        }
    }

    /**
     * Текст статьи для блога генерируется отдельно от $post->body (короткий
     * Telegram-пост, до 800 символов) — развёрнутым, через свой системный
     * промпт (см. LlmService::generateArticleBody). Фоллбэк при ошибке —
     * тот же Telegram-текст, лучше короткая статья, чем совсем без неё.
     */
    private function resolveArticleBody(FinancePost $post, string $context): string
    {
        try {
            return $this->llm->generateArticleBody($context);
        } catch (\Throwable $e) {
            Log::warning('FinancePostPublisher: article body generation failed, using telegram body fallback.', [
                'finance_post_id' => $post->id,
                'exception' => $e->getMessage(),
            ]);

            return $post->body;
        }
    }

    private function resolveImageUrl(FinancePost $post, string $context): string
    {
        try {
            $image = $this->imageGenerator->generate($context.self::IMAGE_PROMPT_SUFFIX);
            $extension = match ($image['media_type']) {
                'image/jpeg' => 'jpg',
                'image/webp' => 'webp',
                default => 'png',
            };

            $path = 'articles/auto/'.now()->format('Y/m').'/'.Str::uuid().'.'.$extension;
            Storage::disk('public')->put($path, $image['bytes']);

            return Storage::disk('public')->url($path);
        } catch (\Throwable $e) {
            Log::warning('FinancePostPublisher: image generation failed, using stock fallback.', [
                'finance_post_id' => $post->id,
                'exception' => $e->getMessage(),
            ]);

            return url('/images/stock/'.$post->kind.'.'.self::STOCK_IMAGE_EXTENSION);
        }
    }

    private function bodyToHtml(string $body): ?string
    {
        $paragraphs = array_filter(array_map('trim', explode("\n\n", trim($body))));
        $html = implode('', array_map(static fn (string $p): string => '<p>'.e($p).'</p>', $paragraphs));

        return ArticleHtmlSanitizer::clean($html);
    }

    /**
     * @return array{0: int|null, 1: int|null} [related_bank_id, related_product_id]
     */
    private function resolveRelated(FinancePost $post): array
    {
        if ($post->kind !== 'product') {
            return [null, null];
        }

        $product = $post->subjectProduct();

        return $product === null ? [null, null] : [$product->bank_id, $product->id];
    }

    private function newsCategory(): ArticleCategory
    {
        return ArticleCategory::query()->firstOrCreate(
            ['slug' => 'novosti'],
            ['name_ru' => 'Новости', 'is_active' => true],
        );
    }
}
