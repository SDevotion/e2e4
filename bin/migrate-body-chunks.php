<?php
declare(strict_types=1);

/**
 * Пакетная миграция журналов тел до чанкования:
 *   posts/bodies_{topic}.jsonl  →  posts/bodies_{topic}_{chunk}.jsonl
 *
 *   php bin/migrate-body-chunks.php
 *
 * В рантайме миграция и так происходит прозрачно при первом обращении к теме
 * (Post::ensureChunked). Этот скрипт — чтобы разбить все legacy-журналы разом,
 * до наплыва трафика (например, сразу после переноса большого форума).
 * Идемпотентен: повторный запуск ничего не делает.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', BASE_PATH . '/storage');
define('APP_DEBUG', false);
define('APP_BASE_URL', '');
date_default_timezone_set('Europe/Moscow');
mb_internal_encoding('UTF-8');

require APP_PATH . '/helpers.php';
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = APP_PATH . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) require $file;
    }
});

use App\Models\Post;

$legacy = glob(STORAGE_PATH . '/posts/bodies_*.jsonl') ?: [];
$migrated = 0;
foreach ($legacy as $path) {
    $base = basename($path, '.jsonl');           // bodies_{topic} или bodies_{topic}_{chunk}
    if (!preg_match('/^bodies_(\d+)$/', $base, $m)) continue; // только legacy без чанка
    $topicId = (int)$m[1];
    Post::bodyGet($topicId, 1);                  // триггер ensureChunked (разбивает весь журнал)
    if (!is_file($path)) {
        $migrated++;
        echo "topic {$topicId}: разбит на чанки\n";
    }
}
echo "готово: мигрировано тем — {$migrated}\n";