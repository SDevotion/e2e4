<?php
declare(strict_types=1);

// Встроенный сервер PHP: статику отдаём напрямую, но только внутри public/
if (php_sapi_name() === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if ($path !== '/' && $path !== null) {
        $file = realpath(__DIR__ . $path);
        $root = realpath(__DIR__);
        if ($file !== false && $root !== false
            && str_starts_with($file, $root . DIRECTORY_SEPARATOR)
            && is_file($file)) {
            return false;
        }
    }
}

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', BASE_PATH . '/storage');
define('APP_DEBUG', false);
define('APP_BASE_URL', '');
// Доверенные обратные прокси: IP или CIDR (например ['127.0.0.1', '10.0.0.0/8']).
// ТОЛЬКО для них RateLimiter берёт адрес клиента из X-Forwarded-For, для всех
// остальных — REMOTE_ADDR. Пусто = прокси нет. Если nginx стоит на том же хосте,
// REMOTE_ADDR у всех посетителей один (127.0.0.1) и лимиты по IP считаются на
// весь форум: впишите адрес прокси сюда и настройте X-Forwarded-For в nginx.
define('APP_TRUSTED_PROXIES', []);
// Принудительный HTTPS на уровне приложения (редирект HTTP->HTTPS + HSTS).
// Включите (true) на проде, если не управляете nginx напрямую. Локально и в
// тестах оставьте false. Рекомендуется также редирект на уровне nginx.
define('FORCE_HTTPS', false);
// Раздача вложений веб-сервером (опционально; по умолчанию выключено — байты
// шлёт PHP-поток). Право/видимость/304 по-прежнему проверяет контроллер,
// сервер получает только внутренний путь к блобу и заголовки. Включайте ОДНО:
//
// nginx (X-Accel-Redirect): internal-location, замапленный на КОРЕНЬ storage
// (пути блобов внутри — attachments/files/xx/<hash>.bin):
//     location /protected-storage/ {
//         internal;
//         alias /var/www/e2e4/storage/;   # слэш на конце обязателен
//     }
// и APP_XACCEL_PREFIX = '/protected-storage'.
//
// Apache (mod_xsendfile): «XSendFile On» + «XSendFilePath /var/www/e2e4/storage»
// и APP_XSENDFILE = true.
//
// Под guard'ом defined(): тесты, CLI и роутер php -S могут переопределить.
defined('APP_XACCEL_PREFIX') || define('APP_XACCEL_PREFIX', '');
defined('APP_XSENDFILE') || define('APP_XSENDFILE', false);

date_default_timezone_set('Europe/Moscow');
mb_internal_encoding('UTF-8');

require APP_PATH . '/helpers.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = APP_PATH . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) require $file;
    }
});

App\Core\App::run();