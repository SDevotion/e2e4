<?php
declare(strict_types=1);

/**
 * Генератор бенч-датасета. ИЗОЛИРОВАННОЕ хранилище (по умолчанию storage-bench).
 *
 *   php bin/seed-bench.php --users=2000 --topics=5000 --posts=50000 --reports=2000 --deleted=500
 *   php bin/seed-bench.php --storage=/tmp/e2e4-bench --topics=20000 --posts=200000
 *
 * Bulk-запись (без fsync и без bcrypt на каждую сущность). Живое storage не
 * изменяется (защита + явный --allow-live).
 *
 * v5.1: тела пишутся в чанковые журналы posts/bodies_{id}_{chunk}.jsonl (а не в
 * отдельные .md на каждое сообщение), темы/индекс содержат денормализованные
 * поля last_post_* — раскладка соответствует приложению, бенч честный, файлов
 * умеренное количество.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$opt = getopt('', ['storage::', 'users::', 'topics::', 'posts::', 'reports::', 'deleted::', 'allow-live::']);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');

$storage = (string)($opt['storage'] ?? BASE_PATH . '/storage-bench');
if (!str_starts_with($storage, '/')) $storage = BASE_PATH . '/' . $storage;
$storage = rtrim($storage, '/');

if ($storage === BASE_PATH . '/storage' && !isset($opt['allow-live'])) {
    fwrite(STDERR, "seed-bench: отказ: целевое хранилище = живое storage. Используй --storage=... или --allow-live.\n");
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

use App\Core\FileDB;
use App\Core\Installer;
use App\Models\Section;
use App\Models\Stats;

$N_USERS   = max(1, (int)($opt['users'] ?? 2000));
$N_TOPICS  = max(1, (int)($opt['topics'] ?? 5000));
$N_POSTS   = max($N_TOPICS, (int)($opt['posts'] ?? 50000));
$N_REPORTS = max(0, (int)($opt['reports'] ?? 2000));
$N_DELETED = min($N_TOPICS - 1, max(0, (int)($opt['deleted'] ?? 500)));

$t0 = microtime(true);
Installer::run();

// ---------- Пользователи (bulk, один bcrypt) ----------
$hash = password_hash('bench123', PASSWORD_DEFAULT);
$index = FileDB::jsonRead('users/index');
$nextU = (int)($index['next_id'] ?? 0);
$firstBenchUser = $nextU + 1;

for ($i = 1; $i <= $N_USERS; $i++) {
    $id = ++$nextU;
    $name = 'bench_user_' . $id;
    FileDB::put('users/' . $id . '.json', json_encode([
        'id' => $id, 'username' => $name, 'email' => $name . '@bench.local',
        'password_hash' => $hash, 'role' => 'user', 'is_blocked' => false, 'is_activated' => true,
        'created_at' => time() - 86400, 'about' => '', 'location' => '', 'website' => '',
        'topics_count' => 0, 'posts_count' => 0, 'password_changed_at' => 0,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false);
    $index['ids'][] = $id;
    $index['by_name'][$name] = $id;
    $index['by_email'][$name . '@bench.local'] = $id;
    $index['role_counts']['user'] = (int)($index['role_counts']['user'] ?? 0) + 1;
}
$index['next_id'] = $nextU;
$index['counters_ready'] = true;
FileDB::put('users/index.json', json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false);
$userIds = array_map('intval', $index['ids']);

// ---------- Темы / сообщения (bulk) ----------
$sections = Section::all();
$sectionIds = array_map(static fn (array $s): int => (int)$s['id'], $sections);
$nextT = (int)(FileDB::jsonRead('topics/meta')['next_id'] ?? 0);
$base = time() - $N_TOPICS * 60;
$perTopic = intdiv($N_POSTS, $N_TOPICS);
$extra = $N_POSTS % $N_TOPICS;
$indexRows = [];
$deletedSet = $N_DELETED > 0 ? array_flip(range(1, $N_DELETED)) : [];
$readsMap = [];
$topicsCreated = 0;
$postsCreated = 0;

for ($i = 1; $i <= $N_TOPICS; $i++) {
    $id = ++$nextT;

    // Дырка id: запись/индекс/тела не создаём (эмуляция удалённых тем)
    if (isset($deletedSet[$i])) {
        continue;
    }

    $sid = $sectionIds[($i - 1) % count($sectionIds)];
    $author = $userIds[array_rand($userIds)];
    $count = $perTopic + ($i <= $extra ? 1 : 0);
    $created = $base + $i * 60;
    $lastAt = $created + $count * 30;
    $lastAuthor = $author;
    $pinned = ($i % 50 === 0);

    // Тела — в чанковых журналах posts/bodies_{id}_{chunk}.jsonl (раскладка
    // v3.7+), а не в отдельных .md на каждое сообщение: умеренное число файлов
    // и честный бенч (Post::bodyGet читает именно чанки).
    $journal = '';
    $bodyChunks = [];
    for ($p = 1; $p <= $count; $p++) {
        $a = $userIds[array_rand($userIds)];
        $lastAuthor = $a;
        $journal .= json_encode(
            ['id' => $p, 'topic_id' => $id, 'author_id' => $a, 'created_at' => $created + $p * 30],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . "\n";
        $chunk = intdiv($p - 1, \App\Models\Post::BODY_CHUNK);
        $bodyChunks[$chunk] = ($bodyChunks[$chunk] ?? '') . json_encode(
            ['id' => $p, 'body' => "Сообщение #$p в теме #$id.\n\nТекст для бенчмарка: **markdown**, `code`, список.\n\n- пункт один\n- пункт два\n"],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) . "\n";
    }
    FileDB::put('posts/topic_' . $id . '.jsonl', $journal, false);
    foreach ($bodyChunks as $chunk => $rows) {
        FileDB::put('posts/bodies_' . $id . '_' . $chunk . '.jsonl', $rows, false);
    }
    FileDB::put('posts/meta_' . $id . '.json', json_encode(['next_id' => $count]), false);

    $lastPage = intdiv(max(0, $count - 1), \App\Core\Paginator::PER_PAGE) + 1;
    FileDB::put('topics/' . $id . '.json', json_encode([
        'id' => $id, 'section_id' => $sid, 'author_id' => $author,
        'title' => 'Бенч-тема #' . $id . ' о производительности файловой БД',
        'created_at' => $created, 'last_post_at' => $lastAt, 'last_post_user_id' => $lastAuthor,
        'posts_count' => $count, 'last_post_id' => $count, 'is_pinned' => $pinned, 'is_closed' => false,
        'recent_posts' => [], 'hot_until' => 0,
        // Денормализация v5: лента строит карточку без чтения журнала постов.
        'last_post_author_id' => $lastAuthor, 'last_post_created_at' => $lastAt, 'last_post_page' => $lastPage,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false);

    $indexRows[$sid] = ($indexRows[$sid] ?? '') . json_encode([
        'id' => $id, 'last_post_at' => $lastAt, 'is_pinned' => $pinned,
        'posts_count' => $count, 'last_post_id' => $count, 'hot_until' => 0,
        'last_post_author_id' => $lastAuthor, 'last_post_created_at' => $lastAt, 'last_post_page' => $lastPage,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    if ($i % 2 === 0) $readsMap[$id] = $count;
    $topicsCreated++;
    $postsCreated += $count;
}

foreach ($indexRows as $sid => $rows) {
    $existing = FileDB::get('topics/section_' . $sid . '.jsonl') ?? '';
    FileDB::put('topics/section_' . $sid . '.jsonl', $existing . $rows, false);
}
FileDB::put('topics/meta.json', json_encode(['next_id' => $nextT, 'last_post_id_ready' => true]), false);
FileDB::put('reads/user_' . $firstBenchUser . '.json', json_encode($readsMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false);

// ---------- Жалобы (bulk) ----------
if ($N_REPORTS > 0) {
    $rj = '';
    for ($r = 1; $r <= $N_REPORTS; $r++) {
        $rj .= json_encode([
            'id' => $r, 'type' => 'topic', 'target_id' => $nextT - ($r % max(1, $N_TOPICS)),
            'topic_id' => 0, 'target_title' => 'жалоба ' . $r, 'author_id' => $userIds[array_rand($userIds)],
            'author_name' => 'bench', 'reason' => 'причина ' . $r, 'created_at' => time() - $r,
            'status' => 'open', 'resolved_by' => 0, 'resolved_name' => '', 'resolved_at' => 0,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
    FileDB::put('reports.jsonl', $rj, false);
    FileDB::put('reports/meta.json', json_encode(['next_id' => $N_REPORTS]), false);
}

Stats::rebuildAll();

printf(
    "seed-bench: storage=%s users=%d topics=%d posts=%d reports=%d deleted=%d за %.1f с\n",
    STORAGE_PATH, $N_USERS, $topicsCreated, $postsCreated, $N_REPORTS, $N_DELETED, microtime(true) - $t0
);
echo "Первый бенч-пользователь: id={$firstBenchUser} (пароль bench123).\n";
echo 'Запусти: php bin/bench.php --storage=' . STORAGE_PATH . "\n";