<?php
declare(strict_types=1);

/**
 * Дочерний процесс для тестов конкурентности.
 * Не запускается напрямую человеком — только из tests/run.php через runChildren().
 *
 *   php tests/child.php --storage=/tmp/... --job=queue --id=0 --n=100 --offset=0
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
use App\Core\Lock;
use App\Core\Queue;
use App\Core\RateLimiter;
use App\Core\Session;
use App\Core\View;
use App\Controllers\ActivationController;
use App\Controllers\AttachmentController;
use App\Controllers\AuthController;
use App\Controllers\PasswordResetController;
use App\Controllers\ReactionController;
use App\Controllers\ReportController;
use App\Controllers\TopicController;
use App\Controllers\PostController;
use App\Controllers\Admin\AttachmentController as AdminAttachmentController;
use App\Controllers\Admin\ReactionController as AdminReactionController;
use App\Controllers\Admin\RegistrationController;
use App\Controllers\Admin\PostController as AdminPostController;
use App\Controllers\Admin\UserController as AdminUserController;
use App\Controllers\Admin\PollController as AdminPollController;
use App\Models\Reads;
use App\Models\Post;

function out(array $data): never
{
    echo 'RESULT ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

try {
    switch ($job) {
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
        case 'adminusers':
        case 'filerequest':
            // Контроллеры завершают запрос через exit (redirect/json), поэтому
            // результат снимаем в shutdown-обработчике: статус, тело, flash/old,
            // user_id из сессии и заголовки ответа. Спецификация запроса — в
            // test/authreq.json, для job filerequest — в test/filereq.json.
            // job adminusers — тот же протокол, но контроллер Admin\UserController
            // (тесты иерархии админ-прав); job filerequest — раздача файлов
            // (Attachment/Reaction) с константами делегирования из спецификации.
            $reqFile = $job === 'filerequest' ? 'test/filereq.json' : 'test/authreq.json';
            $req = json_decode((string)Files::get($reqFile), true) ?: [];
            $_SERVER['REQUEST_METHOD'] = (string)($req['method'] ?? 'POST');
            $_SERVER['REQUEST_URI'] = (string)($req['uri'] ?? '/');
            $_SERVER['SCRIPT_NAME'] = '/index.php';
            $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
            $_POST = (array)($req['post'] ?? []);
            $_GET = (array)($req['get'] ?? []);
            if (!empty($req['ajax'])) $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
            // Раздача файлов: заголовки запроса и константы делегирования задаёт спецификация.
            foreach ((array)($req['server'] ?? []) as $key => $value) $_SERVER[$key] = (string)$value;
            if (isset($req['xaccel'])) define('APP_XACCEL_PREFIX', (string)$req['xaccel']);
            if (isset($req['xsendfile'])) define('APP_XSENDFILE', (bool)$req['xsendfile']);
            require_once __DIR__ . '/header-shim.php';
            require_once __DIR__ . '/redirect-shim.php';
            $GLOBALS['__fs_headers'] = [];
            $GLOBALS['__fs_redirect'] = null;
            // Формы с файлами: спецификация кладёт байты (base64), ребёнок
            // материализует временный файл и заполняет $_FILES. Без флага
            // fake_uploads проверка is_uploaded_file() остаётся настоящей.
            foreach ((array)($req['files'] ?? []) as $key => $f) {
                $tmp = STORAGE_PATH . '/fsupload_' . bin2hex(random_bytes(4)) . '.tmp';
                file_put_contents($tmp, base64_decode((string)($f['data_b64'] ?? '')));
                $_FILES[$key] = [
                    'name'     => (string)($f['name'] ?? 'file'),
                    'tmp_name' => $tmp,
                    'error'    => UPLOAD_ERR_OK,
                    'size'     => (int)filesize($tmp),
                ];
            }
            if (!empty($req['fake_uploads'])) {
                require_once __DIR__ . '/upload-shim.php';
                $GLOBALS['__fs_fake_uploads'] = true;
            }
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
                    'headers' => $GLOBALS['__fs_headers'] ?? [],
                    'redirect' => $GLOBALS['__fs_redirect'] ?? null,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            });
            ob_start();
            if (!empty($req['view'])) {
                echo View::render((string)$req['view'], (array)($req['viewData'] ?? []));
            } elseif ($job === 'adminusers') {
                $controller = new AdminUserController();
                $action = (string)($req['action'] ?? '');
                $controller->$action(...array_values((array)($req['args'] ?? [])));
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
                    case 'attachment':
                        $controller = new AttachmentController();
                        break;
                    case 'reaction':
                        $controller = new ReactionController();
                        break;
                    case 'adminreactions':
                        $controller = new AdminReactionController();
                        break;
                    case 'adminattachments':
                        $controller = new AdminAttachmentController();
                        break;
                    case 'adminpolls':
                        $controller = new AdminPollController();
                        break;
                    case 'topic':
                        $controller = new TopicController();
                        break;
                    case 'post':
                        $controller = new PostController();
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
            $spec = json_decode((string)Files::get('test/postcreate.json'), true) ?: [];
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