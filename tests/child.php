<?php
declare(strict_types=1);

/**
 * Дочерний процесс для тестов конкурентности.
 * Не запускается напрямую человеком — только из tests/run.php через runChildren().
 *
 *   php tests/child.php --storage=/tmp/... --job=counter --id=0 --n=100 --offset=0
 *
 * Печатает одну строку RESULT {json} и завершается с кодом 0/1.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$opt = getopt('', ['storage:', 'job:', 'id::', 'n::', 'offset::']);
$storage = (string)($opt['storage'] ?? '');
$job = (string)($opt['job'] ?? '');
$worker = (int)($opt['id'] ?? 0);
$n = max(1, (int)($opt['n'] ?? 1));
$offset = (int)($opt['offset'] ?? 0);

if ($storage === '' || $job === '') { fwrite(STDERR, "child: нужны --storage и --job\n"); exit(1); }

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', rtrim($storage, '/'));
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

use App\Core\FileDB;
use App\Core\Queue;
use App\Models\Reads;

function out(array $data): never
{
    echo 'RESULT ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

try {
    switch ($job) {
        case 'counter':
            for ($i = 0; $i < $n; $i++) {
                FileDB::mutate('conc/counter', static function (array &$d): void {
                    $d['n'] = (int)($d['n'] ?? 0) + 1;
                }, false);
            }
            out(['ok' => true, 'n' => $n]);

        case 'append':
            for ($i = 1; $i <= $n; $i++) {
                FileDB::logAppend('conc/journal', ['id' => $offset + $i, 'w' => $worker]);
            }
            out(['ok' => true, 'n' => $n]);

        case 'bigappend':
            $pad = str_repeat('x', 2048);
            for ($i = 1; $i <= $n; $i++) {
                FileDB::logAppend('conc/big', ['id' => $offset + $i, 'w' => $worker, 'pad' => $pad]);
            }
            out(['ok' => true, 'n' => $n]);

        case 'queue':
            for ($i = 0; $i < $n; $i++) {
                Queue::enqueue('test.noop', ['w' => $worker, 'i' => $i]);
            }
            out(['ok' => true, 'n' => $n]);

        case 'putnew':
            try {
                FileDB::putNew('conc/race.md', 'winner-' . $worker);
                out(['ok' => true, 'created' => true]);
            } catch (RuntimeException $e) {
                out(['ok' => true, 'created' => false]);
            }

        case 'mark':
            for ($i = 1; $i <= $n; $i++) {
                Reads::mark(500, 1, $offset + $i);
            }
            out(['ok' => true, 'n' => $n]);

        default:
            fwrite(STDERR, 'child: неизвестный job ' . $job . "\n");
            exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'child: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}