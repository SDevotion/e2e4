<?php
declare(strict_types=1);

/**
 * Бенч КОНКУРЕНТНОЙ записи и чтения под write-нагрузкой.
 *
 *   php bin/bench-write.php                          # 8 воркеров, одна горячая тема
 *   php bin/bench-write.php --scenario=reply_spread  # каждый в свою тему
 *   php bin/bench-write.php --scenario=mixed         # 90% чтения / 10% записи
 *   php bin/bench-write.php --c=16 --n=100
 *   php bin/bench-write.php --sync=full              # цена durability
 *
 * Зачем: bench.php меряет data-layer в ОДНОМ процессе, bench-http.php — только
 * гостевые GET. Реальный потолок форума задаёт единственный писатель SQLite
 * (BEGIN IMMEDIATE), и он не измерялся ничем. Этот бенч закрывает пробел.
 *
 * Сценарии:
 *   reply_hot    — все воркеры пишут в ОДНУ тему (худший случай: hot-тема,
 *                  конкуренция за строку topics + счётчик post_seq);
 *   reply_spread — каждый воркер в СВОЮ тему (типичный форум: параллельные
 *                  обсуждения, конкуренция только за журнал БД);
 *   mixed        — 90% чтений списка раздела / 10% ответов: проверка, что
 *                  читатели WAL не блокируются писателем.
 *
 * Что меряется: латентность полного пути ответа (Post::create + Topic::onNewPost
 * — транзакции, счётчики, ревизии, метки прочитанного), пропускная способность,
 * латентность чтения под нагрузкой, число ИСЧЕРПАННЫХ busy_timeout.
 *
 * Чего измерить нельзя: SQLite не отдаёт через PDO счётчик ожиданий busy-handler.
 * Время в очереди за писателем видно только косвенно — по хвостам латентности
 * (p99/max против p50). Прямой метрики ожидания не существует.
 *
 * ВАЖНО про интерпретацию: при workers > числа CPU хвосты меряют в первую
 * очередь очередь планировщика ОС, а не конкуренцию за писателя SQLite.
 * Бенч печатает число CPU и предупреждает об этом; для вывода о потолке БД
 * берите workers <= CPU либо машину с запасом ядер. Абсолютные числа
 * пропускной способности зависят от цены fsync на конкретном диске (в
 * контейнере с overlay/tmpfs она занижена) — сравнивайте прогоны между собой
 * на ОДНОЙ машине, а не с чужими цифрами.
 *
 * Хранилище ИЗОЛИРОВАННОЕ (storage-bench-write), живое storage не трогается:
 * отказ без --allow-live, как в seed-bench.php. Датасет досевается сам.
 *
 * Exit 0 — пороги выдержаны и отказов по busy нет; exit 1 — регрессия.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$opt = getopt('', [
    'storage::', 'c::', 'n::', 'scenario::', 'sync::', 'timeout::',
    'users::', 'topics::', 'posts::',
    'max-p95::', 'max-read-p95::', 'allow-live::',
    'child::', 'topic::', 'section::',
]);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');

$storage = (string)($opt['storage'] ?? BASE_PATH . '/storage-bench-write');
if (!str_starts_with($storage, '/')) $storage = BASE_PATH . '/' . $storage;
$storage = rtrim($storage, '/');

if ($storage === BASE_PATH . '/storage' && !isset($opt['allow-live'])) {
    fwrite(STDERR, "bench-write: отказ: целевое хранилище = живое storage. Используй --storage=... или --allow-live.\n");
    exit(1);
}

define('STORAGE_PATH', $storage);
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

use App\Core\Db;
use App\Core\Installer;
use App\Core\Paginator;
use App\Models\Post;
use App\Models\Section;
use App\Models\Topic;

// ---------- Общие помощники ----------

/** Перцентиль по ОТСОРТИРОВАННОМУ массиву (пустой — 0.0). */
function bwPct(array $sorted, float $p): float
{
    $n = count($sorted);
    if ($n === 0) return 0.0;
    $i = (int)ceil($p * $n) - 1;
    return (float)$sorted[max(0, min($i, $n - 1))];
}

/** Отказ из-за исчерпанного busy_timeout (а не логическая ошибка). */
function bwIsBusy(\Throwable $e): bool
{
    $m = $e->getMessage();
    return stripos($m, 'locked') !== false || stripos($m, 'busy') !== false;
}

// ---------- Дочерний воркер ----------

/**
 * Прогон n операций своим процессом. Печатает RESULT {json} последней строкой
 * (протокол tests/child.php). Ошибка одной операции не рвёт прогон: считаем
 * её и продолжаем — иначе замер хвостов был бы невозможен.
 */
function bwChild(int $id, string $scenario, int $n, int $topicId, int $sectionId, string $sync): void
{
    Db::pdo();
    if ($sync === 'full') {
        Db::pdo()->exec('PRAGMA synchronous = FULL');
    }

    // Свой автор на воркер: иначе конкуренция за строку users исказила бы
    // замер (нас интересует писательский путь темы/сообщения).
    // OFFSET интерполируется целым — bound-строка в LIMIT/OFFSET не нужна.
    $uid = (int)(Db::scalar('SELECT id FROM users ORDER BY id LIMIT 1 OFFSET ' . $id) ?? 0);
    if ($uid <= 0) {
        $uid = (int)(Db::scalar('SELECT id FROM users ORDER BY id LIMIT 1') ?? 1);
    }

    // Прогрев: первый вызов наполняет кэш рендера/настроек и не должен
    // попадать в выборку (иначе p99 меряет холодный старт, а не конкуренцию).
    if ($scenario === 'mixed') {
        Topic::forSection($sectionId, 1);
    } else {
        Topic::find($topicId);
    }

    $writes = [];
    $reads  = [];
    $errors = 0;
    $busy   = 0;

    $t0 = hrtime(true);
    for ($i = 0; $i < $n; $i++) {
        // mixed: каждая десятая итерация — запись, остальные чтения.
        if ($scenario === 'mixed' && $i % 10 !== 0) {
            $s = hrtime(true);
            try {
                Topic::forSection($sectionId, 1);
                $reads[] = (hrtime(true) - $s) / 1e6;
            } catch (\Throwable $e) {
                $errors++;
                if (bwIsBusy($e)) $busy++;
            }
            continue;
        }

        $s = hrtime(true);
        try {
            $post = Post::create($topicId, $uid, 'Бенч-ответ ' . $id . ':' . $i);
            Topic::onNewPost($topicId, $uid, (int)$post['id']);
            $writes[] = (hrtime(true) - $s) / 1e6;
        } catch (\Throwable $e) {
            $errors++;
            if (bwIsBusy($e)) $busy++;
        }
    }
    $wallMs = (hrtime(true) - $t0) / 1e6;

    echo 'RESULT ' . json_encode([
        'worker'  => $id,
        'ops'     => count($writes),
        'reads'   => $reads,
        'writes'  => $writes,
        'errors'  => $errors,
        'busy'    => $busy,
        'wall_ms' => $wallMs,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

// ---------- Посев датасета ----------

/**
 * Досев до запрошенных объёмов (идемпотентно). Bulk пачками в транзакции,
 * один bcrypt на всех — как в seed-bench.php. Существующие строки не трогаются.
 */
function bwSeed(int $needUsers, int $needTopics, int $needPosts): void
{
    Installer::run();

    $sections = Section::all();
    if ($sections === []) {
        fwrite(STDERR, "bench-write: нет разделов после установки — посев невозможен\n");
        exit(1);
    }
    $sectionIds = array_map(static fn (array $s): int => (int)$s['id'], $sections);

    $haveUsers = (int)(Db::scalar('SELECT COUNT(*) FROM users') ?? 0);
    if ($haveUsers < $needUsers) {
        $hash = password_hash('bench123', PASSWORD_DEFAULT);
        $next = (int)(Db::scalar('SELECT COALESCE(MAX(id), 0) FROM users') ?? 0);
        $now = time();
        Db::tx(static function () use (&$next, $needUsers, $haveUsers, $hash, $now): void {
            $st = Db::pdo()->prepare(
                'INSERT INTO users(id, username, name_key, email, email_key, password_hash, role,
                        is_blocked, is_activated, created_at, about, location, website,
                        topics_count, posts_count, password_changed_at, must_change_password, anonymized)
                 VALUES(?, ?, ?, ?, ?, ?, ?, 0, 1, ?, ?, ?, ?, 0, 0, 0, 0, 0)'
            );
            for ($i = $haveUsers; $i < $needUsers; $i++) {
                $id = ++$next;
                $name = 'bw_user_' . $id;
                $email = $name . '@bench.local';
                $st->execute([$id, $name, mb_strtolower($name), $email, mb_strtolower($email), $hash, 'user', $now - 86400, '', '', '']);
            }
        });
    }

    $userIds = array_map('intval', array_column(Db::rows('SELECT id FROM users ORDER BY id'), 'id'));
    if ($userIds === []) {
        fwrite(STDERR, "bench-write: нет пользователей\n");
        exit(1);
    }

    $haveTopics = (int)(Db::scalar('SELECT COUNT(*) FROM topics') ?? 0);
    if ($haveTopics < $needTopics) {
        $perTopic = max(1, intdiv($needPosts, max(1, $needTopics)));
        $next = (int)(Db::scalar('SELECT COALESCE(MAX(id), 0) FROM topics') ?? 0);
        $now = time();

        $topicSql = 'INSERT INTO topics(id, section_id, author_id, title, created_at, last_post_at,
                last_post_user_id, posts_count, last_post_id, is_pinned, is_closed, hot_until,
                recent_posts, last_post_author_id, last_post_created_at, last_post_page, post_seq)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?, ?)';
        $postSql = 'INSERT INTO posts(topic_id, id, author_id, created_at, updated_at, updated_by, body)
             VALUES(?, ?, ?, ?, 0, 0, ?)';

        $pdo = Db::pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        $topics = $pdo->prepare($topicSql);
        $posts  = $pdo->prepare($postSql);
        $pending = 0;

        for ($i = $haveTopics; $i < $needTopics; $i++) {
            $id = ++$next;
            $sid = $sectionIds[$i % count($sectionIds)];
            $author = $userIds[array_rand($userIds)];
            $created = $now - 86400 + $i;
            $lastAt = $created + $perTopic * 30;

            for ($p = 1; $p <= $perTopic; $p++) {
                $posts->execute([$id, $p, $author, $created + $p * 30, "Стартовое тело темы #$id, сообщение $p."]);
            }
            $lastPage = intdiv(max(0, $perTopic - 1), Paginator::PER_PAGE) + 1;
            $topics->execute([
                $id, $sid, $author, 'Бенч-тема #' . $id,
                $created, $lastAt, $author, $perTopic, $perTopic,
                '[]', $author, $lastAt, $lastPage, $perTopic,
            ]);

            if (++$pending >= 500) {
                $pdo->exec('COMMIT');
                $pdo->exec('BEGIN IMMEDIATE');
                $pending = 0;
            }
        }
        $pdo->exec('COMMIT');
    }
}

// ---------- Родитель ----------

$scenario = (string)($opt['scenario'] ?? 'reply_hot');
if (!in_array($scenario, ['reply_hot', 'reply_spread', 'mixed'], true)) {
    fwrite(STDERR, "bench-write: неизвестный сценарий '{$scenario}' (reply_hot|reply_spread|mixed)\n");
    exit(1);
}

$c       = max(1, min(64, (int)($opt['c'] ?? 8)));
$n       = max(1, (int)($opt['n'] ?? 100));
$sync    = strtolower((string)($opt['sync'] ?? 'normal')) === 'full' ? 'full' : 'normal';
$timeout = max(10, (int)($opt['timeout'] ?? 180));
$limitW  = (float)($opt['max-p95'] ?? 250);
$limitR  = (float)($opt['max-read-p95'] ?? 50);

// Режим воркера: никакой печати, кроме RESULT.
if (isset($opt['child'])) {
    bwChild(
        (int)$opt['child'],
        $scenario,
        $n,
        (int)($opt['topic'] ?? 1),
        (int)($opt['section'] ?? 1),
        $sync
    );
    exit(0);
}

if (!function_exists('proc_open')) {
    fwrite(STDERR, "bench-write: proc_open недоступен — конкурентный замер невозможен\n");
    exit(1);
}

bwSeed(
    max($c + 2, (int)($opt['users'] ?? 32)),
    max($c + 2, (int)($opt['topics'] ?? 64)),
    max(1, (int)($opt['posts'] ?? 640))
);

$sections = Section::all();
$sectionId = (int)$sections[0]['id'];

// Темы для воркеров: горячая — одна на всех, остальные — по одной на воркер.
$topicIds = array_map('intval', array_column(
    Db::rows('SELECT id FROM topics WHERE last_post_id > 0 ORDER BY id DESC LIMIT ' . max($c, 1)), 'id'
));
if ($topicIds === []) {
    fwrite(STDERR, "bench-write: нет тем с сообщениями\n");
    exit(1);
}
$hotTopic = (int)(Db::scalar('SELECT id FROM topics ORDER BY id DESC LIMIT 1') ?? $topicIds[0]);

// Число CPU: без него хвосты при workers > CPU нельзя трактовать как
// конкуренцию за писателя — это очередь планировщика ОС.
$cpus = 0;
if (is_readable('/proc/cpuinfo')) {
    $cpus = preg_match_all('/^processor\s*:/m', (string)file_get_contents('/proc/cpuinfo'));
}
if ($cpus <= 0) $cpus = (int)shell_exec('nproc 2>/dev/null');
if ($cpus <= 0) $cpus = 1;

echo "bench-write: storage={$storage} scenario={$scenario} workers={$c} n={$n} sync={$sync} cpu={$cpus}\n";
if ($c > $cpus) {
    echo "ВНИМАНИЕ: workers ({$c}) > CPU ({$cpus}) — хвосты p99/max отражают\n";
    echo "очередь планировщика ОС, а не только ожидание писателя SQLite.\n";
    echo "Для вывода о потолке БД прогоните --c=" . $cpus . " или возьмите машину с запасом ядер.\n";
}
echo 'topics: ' . (int)Db::scalar('SELECT COUNT(*) FROM topics')
    . ', posts: ' . (int)Db::scalar('SELECT COUNT(*) FROM posts') . "\n";

$procs = [];
for ($w = 0; $w < $c; $w++) {
    $tid = $scenario === 'reply_hot' ? $hotTopic : $topicIds[$w % count($topicIds)];
    $cmd = implode(' ', array_map('escapeshellarg', [
        PHP_BINARY, __FILE__,
        '--storage=' . STORAGE_PATH,
        '--child=' . $w,
        '--scenario=' . $scenario,
        '--n=' . $n,
        '--topic=' . $tid,
        '--section=' . $sectionId,
        '--sync=' . $sync,
        '--allow-live',
    ]));
    $pipes = [];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH);
    if (!is_resource($p)) {
        fwrite(STDERR, "bench-write: не удалось запустить воркер {$w}\n");
        exit(1);
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $procs[$w] = ['proc' => $p, 'pipes' => $pipes, 'out' => '', 'err' => ''];
}

$results = [];
$deadline = microtime(true) + $timeout;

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

        // Код возврата — из ПЕРВОГО non-running proc_get_status():
        // proc_close() после него на ряде сборок PHP возвращает -1.
        $code = (int)$st['exitcode'];
        if ($code === -1 && !empty($st['signaled'])) $code = 128 + (int)$st['termsig'];
        @proc_close($procs[$w]['proc']);

        if (!preg_match('/^RESULT (\{.*\})$/m', $procs[$w]['out'], $m)) {
            fwrite(STDERR, "bench-write: воркер {$w} не вернул RESULT (exit {$code}): "
                . trim($procs[$w]['err'] . "\n" . substr($procs[$w]['out'], -300)) . "\n");
            exit(1);
        }
        $d = json_decode($m[1], true);
        if (is_array($d)) $results[] = $d;
        unset($procs[$w]);
    }

    if ($procs === []) break;
    if (microtime(true) > $deadline) {
        foreach ($procs as $p) { @proc_terminate($p['proc']); }
        fwrite(STDERR, "bench-write: воркеры не завершились за {$timeout}с\n");
        exit(1);
    }
    usleep(5000);
}

$allW = [];
$allR = [];
$ops = 0;
$errors = 0;
$busy = 0;
$maxWall = 0.0;
foreach ($results as $r) {
    foreach ((array)($r['writes'] ?? []) as $v) $allW[] = (float)$v;
    foreach ((array)($r['reads'] ?? []) as $v)  $allR[] = (float)$v;
    $ops    += (int)($r['ops'] ?? 0);
    $errors += (int)($r['errors'] ?? 0);
    $busy   += (int)($r['busy'] ?? 0);
    $maxWall = max($maxWall, (float)($r['wall_ms'] ?? 0));
}
sort($allW);
sort($allR);

$wP50 = bwPct($allW, 0.50);
$wP95 = bwPct($allW, 0.95);
$wP99 = bwPct($allW, 0.99);
$wMax = $allW === [] ? 0.0 : (float)end($allW);
$rP50 = bwPct($allR, 0.50);
$rP95 = bwPct($allR, 0.95);
$rMax = $allR === [] ? 0.0 : (float)end($allR);
$throughput = $maxWall > 0 ? $ops / ($maxWall / 1000) : 0.0;

printf("\n%-22s %10s\n", 'metric', 'value');
printf("%-22s %10d\n", 'write ops (ok)', $ops);
printf("%-22s %10.1f\n", 'throughput ops/s', $throughput);
printf("%-22s %10.2f\n", 'write p50 ms', $wP50);
printf("%-22s %10.2f\n", 'write p95 ms', $wP95);
printf("%-22s %10.2f\n", 'write p99 ms', $wP99);
printf("%-22s %10.2f\n", 'write max ms', $wMax);
if ($allR !== []) {
    printf("%-22s %10d\n", 'read ops', count($allR));
    printf("%-22s %10.2f\n", 'read p50 ms', $rP50);
    printf("%-22s %10.2f\n", 'read p95 ms', $rP95);
    printf("%-22s %10.2f\n", 'read max ms', $rMax);
}
printf("%-22s %10d\n", 'errors', $errors);
printf("%-22s %10d\n", 'busy_timeout hits', $busy);

echo "\nпороги: write p95 <= {$limitW} ms";
if ($allR !== []) echo ", read p95 <= {$limitR} ms";
echo ", busy = 0\n";
echo "хвосты (p99/p50) — косвенная оценка ожидания единственного писателя:\n";
echo "прямой метрики ожидания SQLite через PDO не отдаёт.\n";
if ($c > $cpus) {
    echo "workers > CPU: часть хвоста — планировщик ОС, не БД (см. предупреждение выше).\n";
}
$tailRatio = $wP50 > 0 ? $wP99 / $wP50 : 0.0;
printf("p99/p50 = %.1f× — во столько раз хвост дороже медианы.\n", $tailRatio);
if ($sync === 'full') {
    echo "sync=FULL: каждый коммит ждёт fsync — сравните с прогоном по умолчанию (NORMAL).\n";
}

$failed = 0;
if ($wP95 > $limitW) { $failed++; echo "REGRESSION: write p95 {$wP95} > {$limitW}\n"; }
if ($allR !== [] && $rP95 > $limitR) { $failed++; echo "REGRESSION: read p95 {$rP95} > {$limitR}\n"; }
if ($busy > 0) { $failed++; echo "REGRESSION: busy_timeout исчерпан {$busy} раз\n"; }

echo $failed === 0 ? "bench-write: все пороги выдержаны\n" : "bench-write: регрессий {$failed}\n";
exit($failed === 0 ? 0 : 1);