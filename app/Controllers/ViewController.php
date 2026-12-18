<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\RateLimiter;
use App\Core\ViewCounter;

/**
 * Лёгкий бикон просмотра для гостей (GET, без сессии/CSRF/cookie).
 * Дедупликация — на клиенте (localStorage), защита от накрутки — rate-limit по IP.
 * Ответ 204 без тела и без кэширования.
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

        // Не более 120 просмотров в минуту с одного IP
        $limit = RateLimiter::attempt('topic.view', 120, 60);
        if (!$limit['allowed']) {
            http_response_code(429);
            return;
        }

        ViewCounter::ping($topicId);
        http_response_code(204);
    }
}
