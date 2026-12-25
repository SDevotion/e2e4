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

use App\Core\Files;
use App\Core\Legacy;
use App\Core\Lock;
use App\Core\Queue;
use App\Core\RateLimiter;
use App\Core\Session;
use App\Core\View;
use App\Controllers\ActivationController;
use App\Controllers\AuthController;
use App\Controllers\PasswordResetController;
use App\Controllers\ReportController;
use App\Controllers\Admin\RegistrationController;
use App\Controllers\Admin\PostController as AdminPostController;
use App\Models\Reads;
use App\Models\Post;

function out(array $data): never
{
    echo 'RESULT ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

try {
    switch ($job) {
        case 'counter':
            for ($i = 0; $i < $n; $i++) {
                Legacy::mutate('conc/counter', static function (array &$d): void {
                    $d['n'] = (int)($d['n'] ?? 0) + 1;
                }, false);
            }
            out(['ok' => true, 'n' => $n]);

        case 'append':
            for ($i = 1; $i <= $n; $i++) {
                Legacy::logAppend('conc/journal', ['id' => $offset + $i, 'w' => $worker]);
            }
            out(['ok' => true, 'n' => $n]);

        case 'bigappend':
            $pad = str_repeat('x', 2048);
            for ($i = 1; $i <= $n; $i++) {
                Legacy::logAppend('conc/big', ['id' => $offset + $i, 'w' => $worker, 'pad' => $pad]);
            }
            out(['ok' => true, 'n' => $n]);

        case 'queue':
            for ($i = 0; $i < $n; $i++) {
                Queue::enqueue('test.noop', ['w' => $worker, 'i' => $i]);
            }
            out(['ok' => true, 'n' => $n]);

        case 'putnew':
            try {
                Files::putNew('conc/race.md', 'winner-' . $worker);
                out(['ok' => true, 'created' => true]);
            } catch (RuntimeException $e) {
                out(['ok' => true, 'created' => false]);
            }

        case 'mark':
            for ($i = 1; $i <= $n; $i++) {
                Reads::mark(500, 1, $offset + $i);
            }
            out(['ok' => true, 'n' => $n]);

        case 'lockhold':
            // Захватываем замок фоновой задачи и завершаемся БЕЗ освобождения.
            // Ядро обязано снять flock при закрытии дескриптора — это и есть
            // преимущество flock перед advisory-строкой с TTL: «протухшего
            // занято» не бывает, родитель берёт замок сразу.
            $release = Lock::guard(Lock::jobFile('crash_probe'), 0.0, Lock::POLL_US, 'crash_probe');
            out(['ok' => true, 'held' => $release !== null]);

        case 'authrequest':
            // Контроллеры завершают запрос через exit (redirect/json), поэтому
            // результат снимаем в shutdown-обработчике: статус, тело, flash/old
            // и user_id из сессии. Спецификация запроса — в test/authreq.
            $req = Legacy::jsonRead('test/authreq');
            $_SERVER['REQUEST_METHOD'] = (string)($req['method'] ?? 'POST');
            $_SERVER['REQUEST_URI'] = (string)($req['uri'] ?? '/');
            $_SERVER['SCRIPT_NAME'] = '/index.php';
            $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
            $_POST = (array)($req['post'] ?? []);
            $_GET = (array)($req['get'] ?? []);
            if (!empty($req['ajax'])) $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
            if (!empty($req['session'])) {
                Session::start();
                foreach ((array)$req['session'] as $key => $value) $_SESSION[$key] = $value;
                $_COOKIE[session_name()] = session_id();
            }
            // Прогрев лимитера: n попыток до вызова контроллера (id — для лимитов на пользователя)
            foreach ((array)($req['throttle'] ?? []) as $t) {
                for ($i = 0; $i < (int)$t['n']; $i++) {
                    RateLimiter::attempt((string)$t['action'], (int)$t['limit'], (int)$t['window'], (string)($t['id'] ?? ''));
                }
            }
            register_shutdown_function(static function (): void {
                $body = '';
                while (ob_get_level() > 0) {
                    $body = ob_get_clean() . $body;
                }
                echo 'RESULT ' . json_encode([
                    'status' => http_response_code(),
                    'body'   => $body,
                    'flash'  => $_SESSION['_flash'] ?? [],
                    'old'    => $_SESSION['_old'] ?? [],
                    'userId' => (int)($_SESSION['user_id'] ?? 0),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            });
            ob_start();
            if (!empty($req['view'])) {
                echo View::render((string)$req['view'], (array)($req['viewData'] ?? []));
            } else {
                switch ((string)($req['controller'] ?? 'auth')) {
                    case 'reset':
                        $controller = new PasswordResetController();
                        break;
                    case 'activation':
                        $controller = new ActivationController();
                        break;
                    case 'report':
                        $controller = new ReportController();
                        break;
                    case 'registration':
                        $controller = new RegistrationController();
                        break;
                    case 'posts':
                        $controller = new AdminPostController();
                        break;
                    default:
                        $controller = new AuthController();
                }
                $action = (string)($req['action'] ?? '');
                $controller->$action(...array_values((array)($req['args'] ?? [])));
            }
            break;

        case 'postcreate':
            // Конкурентное создание сообщений в одну тему (таблица posts, счётчик topics.post_seq).
            $spec = Legacy::jsonRead('test/postcreate');
            $tid  = (int)$spec['topic_id'];
            $uid  = (int)$spec['author_id'];
            for ($i = 1; $i <= $n; $i++) {
                Post::create($tid, $uid, 'тело w' . $worker . ' #' . $i);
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