<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Db;
use App\Core\RateLimiter;
use App\Core\ViewCounter;

/**
 * Лёгкий бикон просмотра для гостей (GET, без сессии/CSRF/cookie).
 * Дедупликация — на клиенте (localStorage), защита от накрутки — rate-limit по IP.
 * Ответ 204 без тела и без кэширования.
 *
 * Существование темы проверяется ДО инкремента: иначе бикон плодил строки views
 * для любых id (мусор в таблице и накрутка счётчиков несуществующих тем).
 * Проверка — точечный SELECT по PK; тяжёлый boot по-прежнему не нужен.
 *
 * v6.7 (perf): лимит и инкремент — одна write-транзакция. Раньше attempt
 * (BEGIN IMMEDIATE) и ping (autocommit-UPSERT) брали единственного писателя
 * по отдельности: два захвата на каждый гостевой просмотр. Порядок проверок
 * прежний: лимит → существование темы → инкремент; 429/404 счётчик не двигают.
 */
final class ViewController extends Controller
{
    public function topic(string $id): void
    {
        header('Cache-Control: no-store');

        $topicId = (int)$id;
        if ($topicId <= 0) {
            http_response_code(404);
            return;
        }

        $status = Db::tx(static function () use ($topicId): int {
            // Не более 120 просмотров в минуту с одного IP
            $limit = RateLimiter::attempt('topic.view', 120, 60);
            if (!$limit['allowed']) return 429;

            // Темы нет — счётчик не растёт и строка в views не создаётся.
            if (Db::scalar('SELECT 1 FROM topics WHERE id = ?', [$topicId]) === null) return 404;

            ViewCounter::ping($topicId);
            return 204;
        });

        http_response_code($status);
    }
}