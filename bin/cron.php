<?php
declare(strict_types=1);

/**
 * Maintenance-джобы вне веб-запросов (полноценный cron).
 * Запуск: php bin/cron.php (рекомендуется каждые 15 минут).
 * Фоновые задачи удаления выполняет отдельный bin/worker.php (каждую минуту).
 *
 * Обслуживание идёт через Cron::forceRun('maintenance') — проход фиксируется
 * в cron_jobs и виден в диспетчере задач админки.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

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

use App\Core\Cron;
use App\Core\Installer;

Installer::run(); // guarantee storage/boot (дешёвый fast-path)

$r = Cron::forceRun('maintenance');
if (empty($r['ok'])) {
    fwrite(STDERR, 'cron: ' . (string)($r['error'] ?? 'не удалось выполнить обслуживание') . "\n");
    exit(1);
}

$purged = (int)($r['result']['purged'] ?? 0);
echo "cron: maintenance done, purged={$purged} (запусти bin/worker.php для фоновых задач удаления)\n";
