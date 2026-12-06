<?php
declare(strict_types=1);

/**
 * Внутренний микро-бенч горячих путей с перф-порогами (p95).
 *
 *   php bin/seed-bench.php --topics=5000 --posts=50000
 *   php bin/bench.php --storage=storage-bench --iterations=30
 *
 * Между итерациями сбрасываются per-request мемоизации (FileDB/Cache/Topic/Post),
 * чтобы мерить честную стоимость «первого вызова в запросе», а не мемоизированного.
 * Exit 0 — пороги выдержаны; exit 1 — регрессия.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$opt = getopt('', [
    'storage::', 'iterations::', 'user::',
    'max-section::', 'max-topic::', 'max-unread::', 'max-live::', 'max-logread::', 'max-markall::',
]);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
$storage = (string)($opt['storage'] ?? BASE_PATH . '/storage-bench');
if (!str_starts_with($storage, '/')) $storage = BASE_PATH . '/' . $storage;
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

use App\Core\Cache;
use App\Core\FileDB;
use App\Models\Post;
use App\Models\Reads;
use App\Models\Section;
use App\Models\Topic;
use App\Models\User;

$iterations = max(5, (int)($opt['iterations'] ?? 30));
$sections = Section::all();
if ($sections === []) { fwrite(STDERR, "bench: нет разделов — сначала запусти seed-bench\n"); exit(1); }
$sectionId = (int)$sections[0]['id'];
$topicId = (int)(FileDB::jsonRead('topics/meta')['next_id'] ?? 1);
$userId = (int)($opt['user'] ?? 2);

$thresholds = [
    'section_page'    => (float)($opt['max-section'] ?? 120),
    'topic_page_warm' => (float)($opt['max-topic'] ?? 90),
    'unread_page'     => (float)($opt['max-unread'] ?? 120),
    'live_index'      => (float)($opt['max-live'] ?? 90),
    'log_read_big'    => (float)($opt['max-logread'] ?? 60),
    'mark_all'        => (float)($opt['max-markall'] ?? 250),
];

/** Сброс per-request мемоизаций (только для бенча). */
function resetMemos(): void
{
    foreach ([
        [FileDB::class, 'jsonLocal', []],
        [FileDB::class, 'logLocal', []],
        [Cache::class, 'local', []],
        [Topic::class, 'live', null],
        [Post::class, 'sorted', []],
    ] as [$class, $prop, $value]) {
        $r = new ReflectionProperty($class, $prop);
        $r->setValue(null, $value);
    }
}

function measure(callable $fn, int $iterations): array
{
    resetMemos();
    $fn(); // прогрев .html-кэша и общего кэша
    $samples = [];
    for ($i = 0; $i < $iterations; $i++) {
        resetMemos();
        $s = hrtime(true);
        $fn();
        $samples[] = (hrtime(true) - $s) / 1e6;
    }
    sort($samples);
    return [
        'avg' => array_sum($samples) / count($samples),
        'p95' => $samples[(int)ceil(0.95 * count($samples)) - 1],
        'max' => end($samples),
    ];
}

$scenarios = [
    'section_page' => static function () use ($sectionId): void {
        $r = Topic::forSection($sectionId, 1);
        User::mapFor(array_merge(
            array_column($r['items'], 'author_id'),
            array_column($r['items'], 'last_post_user_id')
        ));
    },
    'topic_page_warm' => static function () use ($topicId): void {
        Post::page($topicId, 1);
    },
    'unread_page' => static function () use ($userId): void {
        Reads::unreadPage($userId, 1);
    },
    'live_index' => static function (): void {
        Topic::liveIndex();
    },
    'log_read_big' => static function () use ($sectionId): void {
        FileDB::logRead('topics/section_' . $sectionId);
    },
    'mark_all' => static function () use ($userId): void {
        Reads::markAll($userId);
    },
];

echo 'bench: storage=' . STORAGE_PATH . ' driver=' . Cache::driver() . " iterations={$iterations}\n";
printf("%-18s %10s %10s %10s %10s  %s\n", 'scenario', 'avg_ms', 'p95_ms', 'max_ms', 'limit_ms', 'status');

$failed = 0;
foreach ($scenarios as $name => $fn) {
    $m = measure($fn, $iterations);
    $limit = $thresholds[$name];
    $ok = $m['p95'] <= $limit;
    if (!$ok) $failed++;
    printf("%-18s %10.1f %10.1f %10.1f %10.1f  %s\n", $name, $m['avg'], $m['p95'], $m['max'], $limit, $ok ? 'OK' : 'REGRESSION');
}

echo $failed === 0 ? "bench: все пороги выдержаны\n" : "bench: регрессий {$failed}\n";
exit($failed === 0 ? 0 : 1);