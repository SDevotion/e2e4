<?php
declare(strict_types=1);

/**
 * Воркер фоновых задач (очередь в SQLite).
 * Запуск: php bin/worker.php   (полноценный cron, каждую минуту).
 * Конкурентные запуски исключаются замком 'worker' единого фасада Lock (flock):
 * файл locks/worker.lock, его же берёт Cron::runQueue при ручном запуске группы
 * из админки. Ядро освобождает замок при падении процесса — TTL не нужен.
 * Обработчики идемпотентны; при сбое задача повторяется до Queue::MAX_ATTEMPTS.
 *
 * Перед очередью воркер публикует отложенные темы, чьё время наступило
 * (ScheduledTopic::publishDue) — точность расписания при cron раз в минуту.
 *
 * Типы задач: user.purge, topic.purge, log.compact, mail.send.
 * mail.send резолвит SMTP-настройки из settings (в очереди секретов нет).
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

use App\Core\Legacy;
use App\Core\Lock;
use App\Core\Mailer;
use App\Core\Queue;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

// Единственный воркер одновременно (try-lock, без ожидания).
$workerLock    = Lock::jobFile('worker');
$releaseWorker = Lock::guard($workerLock, 0.0, Lock::POLL_US, 'worker');
if ($releaseWorker === null) {
    // Различаем «уже запущен» и «замок недоступен»: второе — проблема прав,
    // о ней нужно сказать, а не выдавать за работающего соседа.
    if (Lock::isHeld($workerLock)) {
        echo "worker: уже запущен, пропуск\n";
    } else {
        error_log('[worker] не удалось взять замок воркера — проверьте права на storage/locks');
        echo "worker: замок недоступен, пропуск\n";
    }
    exit(0);
}

$processed = 0;
$failed = 0;

try {
    // Отложенные публикации: выпускаем всё, чьё время наступило.
    // Сбой планировщика не должен останавливать обработку очереди.
    try {
        $scheduled = ScheduledTopic::publishDue(100);
        if ($scheduled['published'] > 0 || $scheduled['failed'] > 0) {
            echo 'worker: scheduled published=' . $scheduled['published'] . ' failed=' . $scheduled['failed'] . "\n";
        }
    } catch (\Throwable $e) {
        error_log('[worker] scheduled: ' . $e->getMessage());
    }

    $maxBatches = 50;
    $attempted = [];

    for ($batch = 0; $batch < $maxBatches; $batch++) {
        // Уже обработанную в этом проходе задачу повторно не берём.
        $tasks = [];
        foreach (Queue::pending(20) as $t) {
            if (!isset($attempted[(int)$t['id']])) $tasks[] = $t;
        }
        if ($tasks === []) break;

        foreach ($tasks as $task) {
            $id = (int)$task['id'];
            $attempted[$id] = true;
            $type = (string)$task['type'];
            $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
            try {
                switch ($type) {
                    case 'user.purge':
                        User::purge($payload);
                        break;
                    case 'topic.purge':
                        Topic::purgeTrash($payload);
                        break;
                    case 'log.compact':
                        Legacy::compactLog((string)($payload['name'] ?? ''));
                        break;
                    case 'mail.send':
                        $r = Mailer::sendNow(
                            Mailer::resolveSettings($payload),
                            (string)($payload['to'] ?? ''),
                            (string)($payload['subject'] ?? ''),
                            (string)($payload['body'] ?? '')
                        );
                        if (!$r['ok']) throw new \RuntimeException($r['error']);
                        break;
                    default:
                        throw new \RuntimeException('Неизвестный тип задачи: ' . $type);
                }
                Queue::complete($id);
                $processed++;
            } catch (\Throwable $e) {
                Queue::fail($task, $e->getMessage());
                $failed++;
                error_log('[worker] task #' . $id . ' (' . $type . '): ' . $e->getMessage());
            }
        }
    }
} finally {
    $releaseWorker();
}

echo "worker: processed={$processed} failed={$failed}\n";