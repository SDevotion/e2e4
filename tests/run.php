<?php
declare(strict_types=1);

/**
 * Лёгкий тест-раннер (без Composer/PHPUnit).
 *
 *   php tests/run.php
 *   php tests/run.php --filter=logRead
 *
 * Каждый тест получает ПУСТОЕ изолированное хранилище во временном каталоге
 * (бинарники Files + свежая база SQLite). Живое storage не трогается.
 *
 * v1.2 (этап 0): Db::reset() перед пересозданием хранилища; сброс снапшота Settings.
 * v1.3: код возврата ребёнка берётся из proc_get_status(), а не proc_close().
 * v1.4 (этап 2A): сброс per-request карты ролей Gate.
 * v1.5 (этап 2B): сессии в SQLite — закрываем сессию ДО сноса хранилища.
 * v1.6: БД создаётся и мигрируется РОДИТЕЛЕМ до порождения детей; сессия
 * сбрасывается на диск перед runChildren.
 * v1.7 (этап 3A): seedForum() создаёт категории/разделы через модели (SQLite).
 * v1.8 (этап 5D): кэш в таблице cache — сброс карт файловых шардов не нужен.
 * v1.9 (этап 5E-3c): FileDB удалён — реестр замков и ensureDir в Files;
 * per-request снапшотов файловых журналов/JSON больше нет.
 * v1.10 (perf): список сбрасываемых снапшотов дополнен новыми per-request
 * картами (Section/Stats/Attachment/ViewCounter/Reads/Poll). Каждый тест живёт
 * в СВОЕЙ базе — снапшот из соседнего теста не должен переживать resetState().
 * v1.11 (perf, F7): HttpCache::$renderKey (ключ записи, зафиксированный на
 * промахе) сбрасывается между тестами вместе со счётчиками HttpCache.
 * v1.12 (perf, F8): per-request мемо ревизий Db::$versions сбрасывается между
 * тестами, как и остальные снапшоты.
 * v1.13: блокировки — единый фасад Lock. Реестр захватов сбрасывается через
 * Lock::reset() (раньше раннер вручную закрывал Files::$locks). Дополнительно
 * раннер копит наблюдения Lock за порядком захвата по ВСЕМ тестам и печатает
 * сводку в конце: это инвентаризация реальных путей блокировок, а не догадки.
 * v1.14: сброс per-request мемо Auth (cached/cachedId/resolved) в resetState.
 * Раньше он переживал снос хранилища, и тест, поставивший $_SESSION['user_id']
 * с тем же id, что и предыдущий тест, получал УСТАРЕВШИЙ массив пользователя
 * (чужие роль/права) — order-dependent падения. admindash закрывал это локально;
 * теперь сброс центральный, для всех файлов.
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
use App\Core\Db;
use App\Core\Files;
use App\Core\Gate;
use App\Core\HttpCache;
use App\Core\Lock;
use App\Core\Session;
use App\Models\Category;
use App\Models\Post;
use App\Models\Section;
use App\Models\Settings;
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
    setStatic(Cache::class, 'local', []);
    setStatic(ContentVersion::class, 'cached', null);
    setStatic(Settings::class, 'local', []);
    setStatic(Db::class, 'versions', []);
    setStatic(Topic::class, 'live', null);
    setStatic(Post::class, 'sorted', []);
    setStatic(Post::class, 'bodyMap', []);
    setStatic(\App\Core\RenderCache::class, 'maps', []);
    setStatic(\App\Core\RenderCache::class, 'dirty', []);
    setStatic(\App\Core\ViewCounter::class, 'memo', []);
    setStatic(\App\Models\Reads::class, 'maps', []);
    setStatic(\App\Models\Reads::class, 'baselines', []);
    setStatic(Section::class, 'list', null);
    setStatic(Section::class, 'byId', []);
    setStatic(\App\Models\Stats::class, 'snapshot', null);
    setStatic(\App\Models\Attachment::class, 'postMap', []);
    setStatic(\App\Models\Attachment::class, 'topicLoaded', []);
    setStatic(\App\Models\Attachment::class, 'asks', []);
    setStatic(\App\Models\Poll::class, 'defs', []);
    setStatic(\App\Models\Poll::class, 'votes', []);
    // Auth мемоизирует пользователя на запрос; без сброса он переживает снос
    // хранилища и отдаёт устаревший массив в следующий тест с тем же user_id.
    setStatic(\App\Core\Auth::class, 'cached', null);
    setStatic(\App\Core\Auth::class, 'cachedId', 0);
    setStatic(\App\Core\Auth::class, 'resolved', false);
    Gate::flush();
    // Снапшоты реакций (агрегаты/метаданные/пикер) живут на процесс: без сброса
    // переживают снос хранилища и отдают данные предыдущего теста.
    \App\Models\Reaction::flush();
}

function resetState(): void
{
    // Единый реестр flock-захватов (Files + HttpCache). Закрываем ДО сноса
    // хранилища, иначе процесс продолжит держать fd удалённого inode.
    Lock::reset();

    // Сессию закрываем ДО сноса хранилища: handler пишет в SQLite, и открытая
    // сессия на shutdown пересоздала бы удалённый каталог/файл БД.
    Session::close();

    // Закрыть SQLite-коннект ДО удаления каталога: иначе процесс продолжит
    // писать в удалённый inode, а новый коннект создаст другой файл.
    Db::reset();

    rrmdir(STORAGE_PATH);
    Files::ensureDir(STORAGE_PATH);

    // БД создаёт и мигрирует РОДИТЕЛЬ. Иначе несколько дочерних процессов
    // одновременно открывают свежий файл и каждый пытается конвертировать
    // его в WAL — на медленной ФС хостинга это даёт SQLITE_BUSY.
    Db::pdo();

    resetLocalSnapshots();
    setStatic(ContentVersion::class, 'bumped', false);
    setStatic(Cache::class, 'hits', 0);
    setStatic(Cache::class, 'misses', 0);
    setStatic(HttpCache::class, 'hits', 0);
    setStatic(HttpCache::class, 'misses', 0);
    setStatic(HttpCache::class, 'notModified', 0);
    setStatic(HttpCache::class, 'renderKey', null);
    setStatic(HttpCache::class, 'renderScope', null);

    $_GET = $_POST = $_COOKIE = [];
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    unset($_SERVER['HTTP_IF_NONE_MATCH']);
    http_response_code(200);
    clearstatcache();
}

/** Минимальный форум: категория + два раздела (id 1 и 2). Этап 3A — через модели. */
function seedForum(): void
{
    Category::create('Cat', '', 1);
    Section::create(1, 'S1', '', 1);
    Section::create(1, 'S2', '', 2);
}

// ---------- Наблюдение за блокировками ----------

/**
 * Копим нарушения порядка захвата по всем тестам (Lock сбрасывается между
 * тестами, поэтому собираем до следующего resetState). Это фаза наблюдения:
 * факты собираются, но ни один тест из-за них не падает.
 */
function collectLockWatch(string $test): void
{
    foreach (Lock::violations() as $v) {
        $sig = $v['kind'] . '|' . $v['outer'] . '|' . $v['inner'];
        if (!isset($GLOBALS['__lock_watch'][$sig])) {
            $GLOBALS['__lock_watch'][$sig] = [
                'kind'  => $v['kind'],
                'outer' => $v['outer'],
                'inner' => $v['inner'],
                'ranks' => $v['rank_outer'] . '→' . $v['rank_inner'],
                'count' => 0,
                'test'  => $test,
            ];
        }
        $GLOBALS['__lock_watch'][$sig]['count'] += $v['count'];
    }
}

// ---------- Многопроцессность ----------

/**
 * Запускает $workers дочерних процессов параллельно, ждёт завершения.
 * @return array<int, array{code:int,out:string,err:string}> пустой массив, если proc_open недоступен
 */
function runChildren(string $job, int $workers, int $n, int $timeoutSec = 90): array
{
    if (!function_exists('proc_open')) return [];

    // Состояние родителя должно быть на диске ДО форка: сессии теперь в
    // SQLite, и незакрытая сессия живёт только в памяти родителя — ребёнок
    // прочитал бы пустую сессию и решил, что пользователь не вошёл.
    Session::close();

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
        $procs[$w] = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH);
        if (!is_resource($procs[$w])) fail('не удалось запустить дочерний процесс');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $procs[$w] = ['proc' => $procs[$w], 'pipes' => $pipes, 'out' => '', 'err' => ''];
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

            // Реальный код возврата — из ПЕРВОГО non-running proc_get_status().
            // proc_close() после этого на ряде сборок PHP возвращает -1.
            $code = (int)$st['exitcode'];
            if ($code === -1 && !empty($st['signaled'])) {
                $code = 128 + (int)$st['termsig'];
            }
            @proc_close($procs[$w]['proc']);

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
        fail('дочерний процесс не вернул RESULT (exit ' . $run['code'] . '): ' . trim($run['err'] . "\n" . substr($run['out'], -300)));
    }
    $data = json_decode($m[1], true);
    return is_array($data) ? $data : [];
}

function assertChildrenOk(array $runs): void
{
    foreach ($runs as $r) {
        assertSame(0, $r['code'], 'дочерний процесс упал (exit ' . $r['code'] . '): ' . trim($r['err'] . "\n" . substr($r['out'], -300)));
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

function assertTrue(bool $cond, string $msg = ''): void
{
    if (!$cond) fail($msg !== '' ? $msg : 'ожидали true');
}

function assertFalse(bool $cond, string $msg = ''): void
{
    if ($cond) fail($msg !== '' ? $msg : 'ожидали false');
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
$GLOBALS['__lock_watch'] = [];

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
        echo "  ✗ {$name} — {$e->getMessage()}\n";
    } finally {
        collectLockWatch($name);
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

Session::close();
Db::reset();
rrmdir(STORAGE_PATH);

$t = $GLOBALS['__tests'];
echo "\nитог: {$t['pass']} passed, {$t['fail']} failed\n";
if ($t['fail'] > 0) {
    echo "\nпадения:\n";
    foreach ($t['failures'] as $f) echo '  - ' . $f . "\n";
}

$w = $GLOBALS['__lock_watch'];
if ($w !== []) {
    echo "\nнаблюдение блокировок (Lock): " . count($w) . " сигнатур\n";
    $i = 0;
    foreach ($w as $row) {
        if ($i++ >= 30) {
            echo '  … ещё ' . (count($w) - 30) . "\n";
            break;
        }
        echo "  [{$row['kind']}] {$row['outer']} → {$row['inner']} ({$row['ranks']}) ×{$row['count']}, впервые: {$row['test']}\n";
    }
}

ob_end_flush();
exit($t['fail'] === 0 ? 0 : 1);