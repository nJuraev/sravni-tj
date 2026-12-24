<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendFinancePostJob;
use App\Models\FinancePost;
use App\Services\CurrencyRateSnapshotService;
use App\Services\FinancePostPublisher;
use App\Services\LlmService;
use App\Services\PostTopicSelector;
use App\Services\ProductSpotlightSelector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Единственный cron-триггер ежедневного поста в Telegram-канал (Railway
 * cronSchedule "0 4 * * *" = 04:00 UTC = 09:00 Душанбе, один раз в сутки,
 * см. backend/railway.telegram-posts.json).
 *
 * Один прогон = весь жизненный цикл поста дня, без второго тика и без
 * отдельной delayed-очереди/воркера:
 *  1. Если сегодня уже сгенерировали пост (защита от повторного запуска —
 *     ручной перезапуск, retry Railway) — выходим.
 *  2. Выбираем тип дня (PostTopicSelector::WEEKLY_PATTERN), генерируем текст
 *     через LLM, сохраняем FinancePost, зеркалим в блог (FinancePostPublisher).
 *  3. `sleep()` на random(1..30 мин) ПРЯМО В ЭТОМ ПРОЦЕССЕ — имитация
 *     "не бота", чтобы пост не улетал в канал секунда-в-секунду после
 *     генерации. Раньше это делалось через send_at + повторные тики того же
 *     крона каждые 10 минут; теперь крон сам срабатывает раз в сутки, так что
 *     ждать нечего — ждём тут же.
 *  4. Отправляем (SendFinancePostJob::dispatch() — под глобальным
 *     QUEUE_CONNECTION=sync выполняется синхронно тут же, тот же приём, что и
 *     DispatchRateAlerts).
 *
 * Компромисс: если LLM/генерация упадёт — повтора в тот же день больше нет
 * (раньше был на следующем тике, через 10 минут) — пост дня просто пропускается
 * до завтра. Осознанно принято ради однократного крона (см. ТЗ.md §12.31).
 *
 * News-посты (kind='news', FinancePostController::storeFromSource) сюда не
 * относятся — у них свой триггер (ручная вставка админом) и с этого же §12.31
 * собственная отправка сразу, без sleep (см. тот контроллер).
 */
class RunFinancePostsScheduler extends Command
{
    // Защитный гейт на случай, если крон вдруг сработает раньше расписания
    // (ручной запуск, сбой Railway) — сама отправка больше не завязана на это
    // время, крон уже настроен на 04:00 UTC напрямую.
    private const GENERATE_AFTER_HOUR_UTC = 4; // 09:00 Душанбе (UTC+5)

    private const EXCERPT_MAX_CHARS = 200;

    protected $signature = 'posts:run-scheduler';

    protected $description = 'Генерирует пост дня и отправляет его в Telegram (с паузой 1-30 мин внутри этого же прогона)';

    public function handle(
        PostTopicSelector $topicSelector,
        ProductSpotlightSelector $productSelector,
        CurrencyRateSnapshotService $rateSnapshot,
        LlmService $llm,
        FinancePostPublisher $publisher,
    ): int {
        $this->maybeGenerateTodaysPost($topicSelector, $productSelector, $rateSnapshot, $llm, $publisher);

        return self::SUCCESS;
    }

    private function maybeGenerateTodaysPost(
        PostTopicSelector $topicSelector,
        ProductSpotlightSelector $productSelector,
        CurrencyRateSnapshotService $rateSnapshot,
        LlmService $llm,
        FinancePostPublisher $publisher,
    ): void {
        if (now()->hour < self::GENERATE_AFTER_HOUR_UTC) {
            return;
        }

        // whereIn(kind): внеплановые news-посты (Admin\FinancePostController::storeFromSource)
        // не должны блокировать обычный пост дня по расписанию.
        if (FinancePost::query()
            ->whereIn('kind', ['generic', 'product', 'currency'])
            ->whereDate('generated_at', now()->toDateString())
            ->exists()) {
            return;
        }

        $kind = PostTopicSelector::kindForDate(now());

        try {
            [$context, $postTopicId, $subjectType, $subjectId] = match ($kind) {
                'generic' => $this->buildGenericContext($topicSelector),
                'product' => $this->buildProductContext($productSelector),
                'currency' => $this->buildCurrencyContext($rateSnapshot),
            };
        } catch (RuntimeException $e) {
            Log::warning('RunFinancePostsScheduler: no content available for today.', [
                'kind' => $kind,
                'reason' => $e->getMessage(),
            ]);
            $this->warn("Пропуск генерации: {$e->getMessage()}");

            return;
        }

        try {
            $body = $llm->generatePostText($context);
        } catch (\Throwable $e) {
            Log::error('RunFinancePostsScheduler: LLM generation failed.', [
                'kind' => $kind,
                'exception' => $e->getMessage(),
            ]);
            $this->error("Генерация текста не удалась: {$e->getMessage()}");

            return;
        }

        // currency: LLM пишет только вступление без цифр (проверено промптом
        // в buildCurrencyContext) — сами цифры подставляет код (digestHtml),
        // чтобы модель не путала и не приукрашивала курсы валют.
        if ($kind === 'currency') {
            $body = htmlspecialchars($body)."\n\n".$rateSnapshot->digestHtml();
        }

        $generatedAt = now();
        $delaySeconds = random_int(
            (int) config('services.finance_posts.min_send_delay_seconds', 60),
            (int) config('services.finance_posts.max_send_delay_seconds', 1800),
        );
        $sendAt = $generatedAt->clone()->addSeconds($delaySeconds);

        $post = FinancePost::create([
            'kind' => $kind,
            'post_topic_id' => $postTopicId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'body' => $body,
            'status' => 'pending',
            'generated_at' => $generatedAt,
            'send_at' => $sendAt,
        ]);

        // Зеркалирование в блог + картинка (для currency — no-op, см. publish()).
        $publisher->publish($post, $context);

        $this->info("Пост #{$post->id} ({$kind}) сгенерирован, отправка через {$delaySeconds} сек.");

        // Пауза прямо в этом же прогоне крона (см. докблок класса) — second
        // тик для "дождаться send_at" больше не предусмотрен.
        sleep($delaySeconds);

        SendFinancePostJob::dispatch($post->id);

        $this->info("Пост #{$post->id} отправлен.");
    }

    /**
     * @return array{0: string, 1: int, 2: null, 3: null}
     */
    private function buildGenericContext(PostTopicSelector $selector): array
    {
        $topic = $selector->selectNextGeneric();

        if ($topic === null) {
            throw new RuntimeException('Нет активных generic-тем в post_topics.');
        }

        $topic->forceFill(['last_used_at' => now()])->save();

        $context = "Тема поста: {$topic->title}\n\n{$topic->prompt}";
        $context .= $this->previousPostNote(
            FinancePost::query()->where('post_topic_id', $topic->id)->latest('generated_at')->first(),
        );

        return [$context, $topic->id, null, null];
    }

    /**
     * @return array{0: string, 1: null, 2: string, 3: int}
     */
    private function buildProductContext(ProductSpotlightSelector $selector): array
    {
        $product = $selector->selectNext();

        if ($product === null) {
            throw new RuntimeException('Нет активных продуктов для «дня продукта».');
        }

        $bankName = $product->bank->name_ru ?? '—';
        $productName = $product->name_ru ?? $product->name_tg ?? 'продукт';
        $features = array_keys(array_filter($product->features ?? []));

        $lines = [
            'Расскажи о конкретном банковском продукте (сделай его героем поста):',
            "Банк: {$bankName}",
            "Продукт: {$productName}",
            "Категория: {$product->category}".($product->subcategory ? " / {$product->subcategory}" : ''),
            "Валюта: {$product->currency}",
            "Ставка: {$product->rate_min}–{$product->rate_max}% годовых",
        ];

        if ($product->amount_min !== null || $product->amount_max !== null) {
            $lines[] = 'Сумма: '.($product->amount_min ?? '—').' – '.($product->amount_max ?? '—').' '.$product->currency;
        }

        if ($product->term_min !== null || $product->term_max !== null) {
            $lines[] = 'Срок: '.($product->term_min ?? '—').' – '.($product->term_max ?? '—').' мес.';
        }

        if ($features !== []) {
            $lines[] = 'Особенности: '.implode(', ', $features);
        }

        $lines[] = 'В конце мягко предложи сравнить с другими предложениями на sravni.tj.';

        $context = implode("\n", $lines);
        $context .= $this->previousPostNote(
            FinancePost::query()->where('subject_type', 'product')->where('subject_id', $product->id)->latest('generated_at')->first(),
        );

        return [$context, null, 'product', $product->id];
    }

    /**
     * @return array{0: string, 1: null, 2: null, 3: null}
     */
    private function buildCurrencyContext(CurrencyRateSnapshotService $service): array
    {
        $snapshot = $service->latestSnapshot();

        if (! $service->hasData($snapshot)) {
            throw new RuntimeException('Нет данных по курсам валют в bank_currency_rates.');
        }

        // Никаких цифр в контексте: сами курсы подставляет код после генерации
        // (digestHtml, см. maybeGenerateTodaysPost) — LLM только на вступление,
        // без права трогать цифры/валюты/банки.
        $context = 'Напиши короткое живое вступление (1-2 предложения) к посту о курсах валют '
            .'в Таджикистане на сегодня — приглашение сравнить курсы. '
            .'Не упоминай конкретные цифры, валюты или банки — таблица с курсами будет добавлена '
            .'отдельно сразу после твоего текста.';

        return [$context, null, null, null];
    }

    /**
     * Кусок предыдущего поста на ту же тему/продукт — не весь текст (лишние
     * токены), только начало (первый абзац, максимум EXCERPT_MAX_CHARS),
     * чтобы LLM не повторялся дословно, но не копировал прошлый пост целиком.
     */
    private function previousPostNote(?FinancePost $previous): string
    {
        if ($previous === null) {
            return '';
        }

        $excerpt = $this->excerpt($previous->body);

        return "\n\nРанее уже был пост на эту тему, он начинался так: «{$excerpt}…». ".
            'Напиши новый — с другим примером или углом, не повторяй дословно.';
    }

    private function excerpt(string $body): string
    {
        $body = trim($body);
        $paragraphEnd = mb_strpos($body, "\n\n");
        $excerpt = $paragraphEnd !== false ? mb_substr($body, 0, $paragraphEnd) : $body;

        if (mb_strlen($excerpt) > self::EXCERPT_MAX_CHARS) {
            $excerpt = mb_substr($excerpt, 0, self::EXCERPT_MAX_CHARS);
        }

        return trim($excerpt);
    }
}
