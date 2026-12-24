<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\FinancePost;
use App\Services\TelegramService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Отправка сгенерированного поста в Telegram-канал. Диспатчится обычным
 * `::dispatch()` из RunFinancePostsScheduler — под глобальным
 * QUEUE_CONNECTION=sync выполняется синхронно в том же процессе (тот же
 * приём, что и DispatchRateAlerts), без отдельной очереди/воркера.
 */
class SendFinancePostJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $financePostId) {}

    public function handle(TelegramService $telegram): void
    {
        $post = FinancePost::find($this->financePostId);

        if ($post === null || $post->status !== 'pending') {
            return;
        }

        $channelId = config('services.telegram.channel_id');

        if (empty($channelId)) {
            Log::error('SendFinancePostJob: telegram channel_id is not configured.', ['post_id' => $post->id]);

            $post->forceFill(['status' => 'failed', 'error' => 'TELEGRAM_CHANNEL_ID is not configured.'])->save();

            return;
        }

        try {
            // image_url есть только у generic/product/news (FinancePostPublisher
            // не трогает currency) — для них фото с подписью, иначе как раньше.
            $sent = $post->image_url !== null
                ? $telegram->sendPhoto((int) $channelId, $post->image_url, Str::limit($post->body, 1020))
                : $telegram->sendMessage(
                    (int) $channelId,
                    $post->body,
                    parseMode: $post->kind === 'currency' ? 'HTML' : null,
                );
        } catch (\Throwable $e) {
            $post->forceFill(['status' => 'failed', 'error' => $e->getMessage()])->save();

            throw $e;
        }

        if (! $sent) {
            $method = $post->image_url !== null ? 'sendPhoto' : 'sendMessage';
            $post->forceFill(['status' => 'failed', 'error' => "TelegramService::{$method} returned false."])->save();

            return;
        }

        $post->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
    }
}
