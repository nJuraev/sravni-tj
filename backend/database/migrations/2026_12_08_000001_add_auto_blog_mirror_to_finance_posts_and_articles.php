<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Зеркалирование автопостов (finance_posts, kind != 'currency') в блог:
 * - finance_posts.image_url — AI-сгенерированная (или стоковый fallback по kind)
 *   картинка поста, общая для Telegram (sendPhoto) и cover_image статьи.
 * - articles.finance_post_id — связь с постом-источником, идемпотентность
 *   (FinancePostPublisher не создаёт вторую статью на один и тот же пост)
 *   и трассируемость в админке. nullOnDelete — пост можно удалить, статья
 *   остаётся как есть (это уже опубликованный контент сайта).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_posts', function (Blueprint $table) {
            $table->string('image_url', 500)->nullable()->after('body');
        });

        Schema::table('articles', function (Blueprint $table) {
            $table->foreignId('finance_post_id')
                ->nullable()
                ->unique('uq_articles_finance_post_id')
                ->constrained('finance_posts')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('finance_post_id');
        });

        Schema::table('finance_posts', function (Blueprint $table) {
            $table->dropColumn('image_url');
        });
    }
};
