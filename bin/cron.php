<?php
declare(strict_types=1);

/**
 * Maintenance-джобы вне веб-запросов.
 * Запуск: php bin/cron.php (рекомендуется каждые 15 минут).
 * Фоновые задачи удаления выполняет отдельный bin/worker.php (каждую минуту).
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

use App\Core\Backup;
use App\Core\Cache;
use App\Core\FileDB;
use App\Core\Installer;
use App\Core\Profiler;
use App\Core\RateLimiter;
use App\Core\StorageGC;
use App\Models\Attachment;
use App\Models\ModerationLog;

Installer::run();          // guarantee storage/boot (дешёвый fast-path)
StorageGC::run(true);      // осиротевшие lock-сайдкары
FileDB::gcTmp(true);       // осиротевшие *.tmp
Attachment::gc(true);      // устаревшие черновики и осиротевшие вложения

// Старые/осиротевшие trash-каталоги: считаем, что реально исчезло, и пишем в лог
$trashDir  = STORAGE_PATH . '/trash';
$trashBefore = is_dir($trashDir) ? (glob($trashDir . '/*', GLOB_ONLYDIR) ?: []) : [];
FileDB::gcTrash(true);
$trashAfter  = is_dir($trashDir) ? (glob($trashDir . '/*', GLOB_ONLYDIR) ?: []) : [];
$purged = array_values(array_diff($trashBefore, $trashAfter));
if ($purged !== []) {
    $names = array_map(static fn (string $path): string => basename($path), $purged);
    ModerationLog::record(
        'storage.gc',
        'Плановая уборка: окончательно удалено каталогов корзины — ' . count($names)
            . ' (' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ', …' : '') . ')',
        0,
        ['dirs' => $names]
    );
}

Cache::gc(true);           // протухший кэш (+ opcache_invalidate)
Profiler::gc(true);        // старые cpu/slow логи
RateLimiter::gc(true);     // старые счётчики лимитов
Backup::maybeRun(true);    // ежедневный снапшот (не чаще раза в сутки)

echo "cron: done (запусти bin/worker.php для фоновых задач удаления)\n";