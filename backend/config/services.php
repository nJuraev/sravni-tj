<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'channel_invite_link' => env('TELEGRAM_CHANNEL_INVITE_LINK'),
        'channel_id' => env('TELEGRAM_CHANNEL_ID'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'rates_webhook_secret' => env('TELEGRAM_RATES_WEBHOOK_SECRET'),
        'frontend_url' => env('FRONTEND_URL', 'https://sravni.tj'),
        // Группа для репоста опубликованных статей блога (ручной триггер из админки,
        // см. SendArticleToTelegramJob) — отдельно от TELEGRAM_CHANNEL_ID (курсы/финпосты).
        'articles_group_id' => env('TELEGRAM_ARTICLES_GROUP_ID'),
    ],

    // Статичный Bearer-токен для внешней публикации статей блога в обход
    // админки (POST /api/articles/publish, см. Api\ArticlePublishController).
    'article_publish' => [
        'token' => env('ARTICLE_PUBLISH_TOKEN'),
    ],

    // Те же имена переменных, что у Go-парсера (parser/internal/config) —
    // значение ключа можно переиспользовать между сервисами.
    'ai' => [
        'provider' => env('AI_PROVIDER', 'openrouter'),
        'api_key' => env('AI_API_KEY'),
        // Пусто → цепочка моделей по умолчанию (LlmService::DEFAULT_MODEL_CHAINS,
        // основная + резервные при 429/5xx/пустом ответе). Можно задать списком
        // через запятую, чтобы переопределить всю цепочку.
        'model' => env('AI_MODEL'),
    ],

    // Генерация картинок к постам (ImageGenerationService) — отдельный ключ от
    // 'ai' выше: Images API логически не зависит от выбора текстового
    // провайдера/модели, даже когда оба сейчас openrouter.
    'image_ai' => [
        'api_key' => env('OPENROUTER_IMAGE_API_KEY'),
        'model' => env('OPENROUTER_IMAGE_MODEL', 'black-forest-labs/flux-3.1-image'),
    ],

    // Пауза перед отправкой поста дня в Telegram (RunFinancePostsScheduler) —
    // имитация "не бота", см. ТЗ.md §12.31. Тестам нужно 0/0, чтобы не спать
    // реально — отсюда конфиг, а не константы в коде.
    'finance_posts' => [
        'min_send_delay_seconds' => (int) env('FINANCE_POST_MIN_SEND_DELAY_SECONDS', 60),
        'max_send_delay_seconds' => (int) env('FINANCE_POST_MAX_SEND_DELAY_SECONDS', 1800),
    ],

];
