<?php
declare(strict_types=1);

/**
 * Лёгкий тест-раннер (без Composer/PHPUnit).
 *
 *   php tests/run.php
 *   php tests/run.php --filter=logRead
 *
 * Каждый тест получает ПУСТОЕ изолированное хранилище во временном каталоге.
 * Живое storage не трогается. Между тестами сбрасываются per-request static-мемоизации
 * и освобождаются блокировки. Exit 0 — всё зелёное, exit 1 — есть падения.
 *
 * v1.1: runChildren()/childResult() — многопроцессные тесты конкурентности.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

// Весь вывод раннера буферизуем: иначе в CLI после первого echo заголовки
// «отправлены» и http_response_code() перестаёт работать (тесты HttpCache/304).
ob_start();

$opt = getopt('', ['filter::']);
$filter = (string)($opt['filter'] ?? '');

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', sys_get_temp_dir() . '/e2e4-tests-' . bin2hex(random_bytes(6)));
define('APP_DEBUG', true);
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

use App\Core\Cache;
use App\Core\ContentVersion;
use App\Core\FileDB;
use App\Core\HttpCache;
use App\Models\Post;
use App\Models\Topic;

// ---------- Инфраструктура ----------

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

function setStatic(string $class, string $prop, mixed $value): void
{
    $r = new ReflectionProperty($class, $prop);
    $r->setAccessible(true);
    $r->setValue(null, $value);
}

function getStatic(string $class, string $prop): mixed
{
    $r = new ReflectionProperty($class, $prop);
    $r->setAccessible(true);
    return $r->getValue();
}

/** Сброс per-request снапшотов (эмуляция «нового запроса»). */
function resetLocalSnapshots(): void
{
    setStatic(FileDB::class, 'jsonLocal', []);
    setStatic(FileDB::class, 'logLocal', []);
    setStatic(Cache::class, 'local', []);
    setStatic(ContentVersion::class, 'cached', null);
    setStatic(Topic::class, 'live', null);
    setStatic(Post::class, 'sorted', []);
    setStatic(Post::class, 'bodyMap', []);
    setStatic(Cache::class, 'buckets', []);
    setStatic(\App\Core\RenderCache::class, 'maps', []);
    setStatic(\App\Core\RenderCache::class, 'dirty', []);
}

function resetState(): void
{
    $locks = getStatic(FileDB::class, 'locks');
    if (is_array($locks)) {
        foreach ($locks as $entry) {
            if (isset($entry['fh']) && is_resource($entry['fh'])) {
                @flock($entry['fh'], LOCK_UN);
                @fclose($entry['fh']);
            }
        }
    }
    setStatic(FileDB::class, 'locks', []);

    rrmdir(STORAGE_PATH);
    FileDB::ensureDir(STORAGE_PATH);

    resetLocalSnapshots();
    setStatic(ContentVersion::class, 'bumped', false);
    setStatic(Cache::class, 'hits', 0);
    setStatic(Cache::class, 'misses', 0);
    setStatic(HttpCache::class, 'hits', 0);
    setStatic(HttpCache::class, 'misses', 0);
    setStatic(HttpCache::class, 'notModified', 0);

    $_GET = $_POST = $_COOKIE = [];
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    http_response_code(200);
    clearstatcache();
}

/** Минимальный форум: категория + два раздела (id 1 и 2). */
function seedForum(): void
{
    FileDB::insert('categories', ['title' => 'Cat', 'description' => '', 'position' => 1]);
    FileDB::insert('sections', ['category_id' => 1, 'title' => 'S1', 'description' => '', 'position' => 1]);
    FileDB::insert('sections', ['category_id' => 1, 'title' => 'S2', 'description' => '', 'position' => 2]);
}

// ---------- Многопроцессность ----------

/**
 * Запускает $workers дочерних процессов параллельно, ждёт завершения.
 * @return array<int, array{code:int,out:string,err:string}> пустой массив, если proc_open недоступен
 */
function runChildren(string $job, int $workers, int $n, int $timeoutSec = 90): array
{
    if (!function_exists('proc_open')) return [];

    $script = __DIR__ . '/child.php';
    $procs = [];
    for ($w = 0; $w < $workers; $w++) {
        $cmd = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, $script,
            '--storage=' . STORAGE_PATH,
            '--job=' . $job,
            '--id=' . $w,
            '--n=' . $n,
            '--offset=' . ($w * $n),
        ]));
        $pipes = [];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH);
        if (!is_resource($proc)) fail('не удалось запустить дочерний процесс');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $procs[$w] = ['proc' => $proc, 'pipes' => $pipes, 'out' => '', 'err' => ''];
    }

    $results = [];
    $deadline = microtime(true) + $timeoutSec;

    while ($procs !== []) {
        foreach (array_keys($procs) as $w) {
            $procs[$w]['out'] .= (string)stream_get_contents($procs[$w]['pipes'][1]);
            $procs[$w]['err'] .= (string)stream_get_contents($procs[$w]['pipes'][2]);
            $st = proc_get_status($procs[$w]['proc']);
            if ($st['running']) continue;

            $procs[$w]['out'] .= (string)stream_get_contents($procs[$w]['pipes'][1]);
            $procs[$w]['err'] .= (string)stream_get_contents($procs[$w]['pipes'][2]);
            fclose($procs[$w]['pipes'][1]);
            fclose($procs[$w]['pipes'][2]);
            $code = proc_close($procs[$w]['proc']);
            $results[] = ['code' => $code, 'out' => $procs[$w]['out'], 'err' => $procs[$w]['err']];
            unset($procs[$w]);
        }

        if ($procs === []) break;
        if (microtime(true) > $deadline) {
            foreach ($procs as $p) { @proc_terminate($p['proc']); }
            fail('дочерние процессы не завершились за ' . $timeoutSec . 'с');
        }
        usleep(10000);
    }

    return $results;
}

/** Декодирует строку RESULT {...} из вывода дочернего процесса. */
function childResult(array $run): array
{
    if (!preg_match('/^RESULT (\{.*\})$/m', $run['out'], $m)) {
        fail('дочерний процесс не вернул RESULT (exit ' . $run['code'] . '): ' . trim($run['err'] . ' ' . $run['out']));
    }
    $data = json_decode($m[1], true);
    return is_array($data) ? $data : [];
}

function assertChildrenOk(array $runs): void
{
    foreach ($runs as $r) {
        assertSame(0, $r['code'], 'дочерний процесс упал: ' . trim($r['err']));
    }
}

// ---------- Ассерты ----------

function fail(string $message): never
{
    throw new RuntimeException($message);
}

function dump(mixed $v): string
{
    return is_scalar($v) || $v === null ? var_export($v, true) : json_encode($v, JSON_UNESCAPED_UNICODE);
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        fail(($msg !== '' ? $msg . ': ' : '') . 'ожидали ' . dump($expected) . ', получили ' . dump($actual));
    }
}

function assertTrue(bool $cond, string $msg = 'ожидали true'): void
{
    if (!$cond) fail($msg);
}

function assertFalse(bool $cond, string $msg = 'ожидали false'): void
{
    if ($cond) fail($msg);
}

function expectException(callable $fn, string $class = RuntimeException::class): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) return;
        fail('ожидали ' . $class . ', получили ' . get_class($e) . ': ' . $e->getMessage());
    }
    fail('ожидали исключение ' . $class . ', но его не было');
}

$GLOBALS['__tests'] = ['pass' => 0, 'fail' => 0, 'failures' => []];

function test(string $name, callable $fn): void
{
    global $filter;
    if ($filter !== '' && !str_contains($name, $filter)) return;

    resetState();
    try {
        $fn();
        $GLOBALS['__tests']['pass']++;
        echo "  ✓ {$name}\n";
    } catch (Throwable $e) {
        $GLOBALS['__tests']['fail']++;
        $GLOBALS['__tests']['failures'][] = $name . ' — ' . $e->getMessage();
        echo "  ✗ {$name} — " . $e->getMessage() . "\n";
    }
}

// ---------- Прогон ----------

echo 'tests: storage=' . STORAGE_PATH . ' cache-driver=' . Cache::driver() . "\n";
if (!function_exists('proc_open')) {
    echo "ВНИМАНИЕ: proc_open недоступен — тесты конкурентности будут пропущены\n";
}

$cases = glob(__DIR__ . '/cases/*.php') ?: [];
sort($cases);
foreach ($cases as $case) {
    echo basename($case) . "\n";
    require $case;
}

rrmdir(STORAGE_PATH);

$t = $GLOBALS['__tests'];
echo "\nитог: {$t['pass']} passed, {$t['fail']} failed\n";
if ($t['fail'] > 0) {
    echo "\nпадения:\n";
    foreach ($t['failures'] as $f) echo '  - ' . $f . "\n";
}
ob_end_flush();
exit($t['fail'] === 0 ? 0 : 1);