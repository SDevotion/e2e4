<?php
declare(strict_types=1);

/**
 * Внутренний микро-бенч горячих путей с перф-порогами (p95).
 *
 *   php bin/seed-bench.php --topics=5000 --posts=50000
 *   php bin/bench.php --storage=storage-bench --iterations=30
 *
 * Этап 6a: меряются пути SQLite-версии. Сценарий log_read_big (чтение файлового
 * журнала раздела) заменён на post_rows_big. Прежний ключ --max-logread
 * принимается как алиас --max-rows.
 *
 * Этап 6b (perf): сценарии главной ленты (feed_page) и счётчика непрочитанного
 * в шапке (unread_count).
 *
 * Этап 6c (perf): resetMemos() приведён в соответствие с кодом — снапшоты
 * Section/Stats/Attachment/ViewCounter/Reads/Poll.Topic::$found удалён из
 * списка вместе с самим снапшотом (find() снова всегда свежий).
 *
 * v6.3 (perf, F8): в resetMemos() добавлено per-request мемо ревизий Db::$versions.
 *
 * v6.5 (perf): честная методология и покрытие write-пути:
 *  - unread_count меряется ДО mark_all и с принудительным сбросом baseline:
 *    раньше mark_all ставил baseline=now-1, диапазон был пуст, и сценарий
 *    мерил пустоту (~0.02 мс вместо реальных миллисекунд полного скана);
 *  - unread_count_worst — пользователь без меток (непрочитано ВСЁ);
 *  - has_unread — быстрый путь шапки (EXISTS … LIMIT 1, ранний выход);
 *  - feed_page_deep — глубокая страница ленты (большой OFFSET);
 *  - post_create — полный путь ответа (Post::create + Topic::onNewPost):
 *    write-транзакции, счётчики, ревизии. Хранилище бенча растёт на
 *    iterations+1 сообщений за прогон — осознанно, storage изолирован.
 *
 * Exit 0 — пороги выдержаны; exit 1 — регрессия.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$opt = getopt('', [
    'storage::', 'iterations::', 'user::',
    'max-section::', 'max-topic::', 'max-unread::', 'max-live::', 'max-rows::', 'max-logread::', 'max-markall::',
    'max-feed::', 'max-unreadcount::', 'max-unreadworst::', 'max-hasunread::', 'max-feeddeep::', 'max-postcreate::',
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
    if (str_starts_with($class, 'App')) {
        $file = APP_PATH . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) require $file;
    }
});

use App\Core\Cache;
use App\Core\ContentVersion;
use App\Core\Db;
use App\Core\Gate;
use App\Core\RenderCache;
use App\Core\ViewCounter;
use App\Models\Attachment;
use App\Models\Feed;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Reads;
use App\Models\Section;
use App\Models\Settings;
use App\Models\Stats;
use App\Models\Topic;
use App\Models\User;

$iterations = max(5, (int)($opt['iterations'] ?? 30));
$sections = Section::all();
if ($sections === []) { fwrite(STDERR, "bench: нет разделов — сначала запусти seed-bench\n"); exit(1); }
$sectionId = (int)$sections[0]['id'];
$topicId = (int)(Db::scalar('SELECT id FROM topics ORDER BY id DESC LIMIT 1') ?? 1);
$userId = (int)($opt['user'] ?? 2);

$thresholds = [
    'section_page'    => (float)($opt['max-section'] ?? 120),
    'topic_page_warm' => (float)($opt['max-topic'] ?? 90),
    'unread_page'     => (float)($opt['max-unread'] ?? 120),
    'live_index'      => (float)($opt['max-live'] ?? 90),
    'post_rows_big'   => (float)($opt['max-rows'] ?? $opt['max-logread'] ?? 60),
    'mark_all'        => (float)($opt['max-markall'] ?? 250),
    'feed_page'       => (float)($opt['max-feed'] ?? 60),
    'unread_count'    => (float)($opt['max-unreadcount'] ?? 25),
    'unread_count_worst' => (float)($opt['max-unreadworst'] ?? 40),
    'has_unread'      => (float)($opt['max-hasunread'] ?? 25),
    'feed_page_deep'  => (float)($opt['max-feeddeep'] ?? 150),
    'post_create'     => (float)($opt['max-postcreate'] ?? 30),
];

// Детерминизм между прогонами: mark_all прошлого прогона оставил baseline,
// и unread_count мерил бы пустой диапазон. Сбрасываем baseline пользователя
// (метки reads из сида остаются — сценарий типичного читателя). Worst-сценарий
// берёт пользователя без меток вовсе и зачищает его на всякий случай.
$worstUserId = (int)(Db::scalar('SELECT MAX(id) FROM users') ?? $userId);
if ($worstUserId === $userId) $worstUserId = max(1, $userId - 1);
Db::run('DELETE FROM read_baseline WHERE user_id = ?', [$userId]);
Db::run('DELETE FROM reads WHERE user_id = ?', [$worstUserId]);
Db::run('DELETE FROM read_baseline WHERE user_id = ?', [$worstUserId]);

/**
 * Сброс per-request мемоизаций (только для бенча).
 * ВАЖНО: список должен покрывать все снапшоты моделей — иначе замер врёт.
 */
function resetMemos(): void
{
    foreach ([
        [Cache::class, 'local', []],
        [ContentVersion::class, 'cached', null],
        [Settings::class, 'local', []],
        [Db::class, 'versions', []],
        [Topic::class, 'live', null],
        [Post::class, 'sorted', []],
        [Post::class, 'bodyMap', []],
        [RenderCache::class, 'maps', []],
        [RenderCache::class, 'dirty', []],
        [ViewCounter::class, 'memo', []],
        [Reads::class, 'maps', []],
        [Reads::class, 'baselines', []],
        [Section::class, 'list', null],
        [Section::class, 'byId', []],
        [Stats::class, 'snapshot', null],
        [Attachment::class, 'postMap', []],
        [Attachment::class, 'topicLoaded', []],
        [Attachment::class, 'asks', []],
        [Poll::class, 'defs', []],
    ] as [$class, $prop, $value]) {
        $r = new ReflectionProperty($class, $prop);
        $r->setAccessible(true);
        $r->setValue(null, $value);
    }
    Gate::flush();
}

function measure(callable $fn, int $iterations): array
{
    resetMemos();
    $fn(); // прогрев кэша рендера и общего кэша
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

// Порядок важен: unread_* и has_unread — ДО mark_all (он ставит baseline
// и обнуляет диапазон); post_create — до mark_all, чтобы его записи не
// влияли на измеренные чтения; mark_all — последним (мутирует метки).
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
    'unread_count' => static function () use ($userId): void {
        Reads::countUnread($userId);
    },
    'unread_count_worst' => static function () use ($worstUserId): void {
        Reads::countUnread($worstUserId);
    },
    'has_unread' => static function () use ($userId): void {
        Reads::hasUnread($userId);
    },
    'live_index' => static function (): void {
        Topic::liveIndex();
    },
    'post_rows_big' => static function () use ($topicId): void {
        Post::rows($topicId);
    },
    'feed_page' => static function (): void {
        Feed::page(1);
    },
    'feed_page_deep' => static function (): void {
        Feed::page(100);
    },
    'post_create' => static function () use ($topicId, $userId): void {
        $post = Post::create($topicId, $userId, 'Бенч-ответ: полный путь записи (счётчики, ревизии, reads).');
        Topic::onNewPost($topicId, $userId, (int)$post['id']);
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