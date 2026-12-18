<?php
declare(strict_types=1);

/**
 * Генератор бенч-датасета. ИЗОЛИРОВАННОЕ хранилище (по умолчанию storage-bench).
 *
 *   php bin/seed-bench.php --users=2000 --topics=5000 --posts=50000 --reports=2000 --deleted=500
 *   php bin/seed-bench.php --storage=/tmp/e2e4-bench --topics=20000 --posts=200000
 *
 * Этап 6a: посев идёт ПРЯМО В ТАБЛИЦЫ SQLite (users/topics/posts/reads/reports),
 * как и живое приложение после этапов 2…5. Файловых журналов и JSON больше нет:
 * прежний посев создавал раскладку, которую код уже не читает, и бенч мерил
 * пустоту. Bulk-запись — подготовленные запросы пачками в транзакции, один
 * bcrypt на всех пользователей. Живое storage не изменяется (защита + --allow-live).
 *
 * Дырки id (--deleted) эмулируют удалённые темы: id расходуется, строки нет.
 * Счётчики авторов проставляются до Stats::rebuildAll(), чтобы агрегат
 * «топ авторов» и лента были честными.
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

use App\Core\Db;
use App\Core\Installer;
use App\Core\Paginator;
use App\Models\Section;
use App\Models\Stats;

$N_USERS   = max(1, (int)($opt['users'] ?? 2000));
$N_TOPICS  = max(1, (int)($opt['topics'] ?? 5000));
$N_POSTS   = max($N_TOPICS, (int)($opt['posts'] ?? 50000));
$N_REPORTS = max(0, (int)($opt['reports'] ?? 2000));
$N_DELETED = min($N_TOPICS - 1, max(0, (int)($opt['deleted'] ?? 500)));

$t0 = microtime(true);
Installer::run();

/** Пачки строк в одной транзакции: без fsync на строку и без автокоммита. */
const BATCH = 2000;

// ---------- Пользователи (bulk, один bcrypt) ----------
$hash = password_hash('bench123', PASSWORD_DEFAULT);
$nextU = (int)(Db::scalar('SELECT COALESCE(MAX(id), 0) FROM users') ?? 0);
$firstBenchUser = $nextU + 1;
$userIds = [];
$now = time();

Db::tx(static function () use (&$nextU, &$userIds, $N_USERS, $hash, $now): void {
    $st = Db::pdo()->prepare(
        'INSERT INTO users(id, username, name_key, email, email_key, password_hash, role,
                is_blocked, is_activated, created_at, about, location, website,
                topics_count, posts_count, password_changed_at, must_change_password, anonymized)
         VALUES(?, ?, ?, ?, ?, ?, ?, 0, 1, ?, ?, ?, ?, 0, 0, 0, 0, 0)'
    );
    for ($i = 1; $i <= $N_USERS; $i++) {
        $id = ++$nextU;
        $name = 'bench_user_' . $id;
        $email = $name . '@bench.local';
        $st->execute([
            $id, $name, mb_strtolower($name), $email, mb_strtolower($email), $hash, 'user',
            $now - 86400, '', '', '',
        ]);
        $userIds[] = $id;
    }
});

// Счётчик роли — как его ведёт User::create (meta.role_counts).
$counts = json_decode((string)(Db::metaGet('role_counts') ?? '{}'), true);
if (!is_array($counts)) $counts = [];
$counts['user'] = (int)($counts['user'] ?? 0) + $N_USERS;
Db::metaSet('role_counts', json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

// ---------- Темы / сообщения (bulk) ----------
$sections = Section::all();
$sectionIds = array_map(static fn (array $s): int => (int)$s['id'], $sections);
$nextT = (int)(Db::scalar('SELECT COALESCE(MAX(id), 0) FROM topics') ?? 0);
$base = $now - $N_TOPICS * 60;
$perTopic = intdiv($N_POSTS, $N_TOPICS);
$extra = $N_POSTS % $N_TOPICS;
$deletedSet = $N_DELETED > 0 ? array_flip(range(1, $N_DELETED)) : [];
$topicsCreated = 0;
$postsCreated = 0;
$topicCounters = [];
$postCounters = [];
$readsRows = [];

$topicSql = 'INSERT INTO topics(id, section_id, author_id, title, created_at, last_post_at,
        last_post_user_id, posts_count, last_post_id, is_pinned, is_closed, hot_until,
        recent_posts, last_post_author_id, last_post_created_at, last_post_page, post_seq)
     VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?)';
$postSql = 'INSERT INTO posts(topic_id, id, author_id, created_at, updated_at, updated_by, body)
     VALUES(?, ?, ?, ?, 0, 0, ?)';

$pending = 0;
$pdo = Db::pdo();
$pdo->exec('BEGIN IMMEDIATE');
$topics = $pdo->prepare($topicSql);
$posts  = $pdo->prepare($postSql);

for ($i = 1; $i <= $N_TOPICS; $i++) {
    $id = ++$nextT;

    // Дырка id: строки темы и сообщений не создаём (эмуляция удалённых тем).
    if (isset($deletedSet[$i])) continue;

    $sid = $sectionIds[($i - 1) % count($sectionIds)];
    $author = $userIds[array_rand($userIds)];
    $count = $perTopic + ($i <= $extra ? 1 : 0);
    $created = $base + $i * 60;
    $lastAt = $created + $count * 30;
    $lastAuthor = $author;
    $pinned = ($i % 50 === 0) ? 1 : 0;

    for ($p = 1; $p <= $count; $p++) {
        $a = $userIds[array_rand($userIds)];
        $lastAuthor = $a;
        $posts->execute([
            $id, $p, $a, $created + $p * 30,
            "Сообщение #$p в теме #$id.\n\nТекст для бенчмарка: **markdown**, `code`, список.\n\n- пункт один\n- пункт два\n",
        ]);
        $postCounters[$a] = ($postCounters[$a] ?? 0) + 1;
    }

    $lastPage = intdiv(max(0, $count - 1), Paginator::PER_PAGE) + 1;
    $topics->execute([
        $id, $sid, $author, 'Бенч-тема #' . $id . ' о производительности форума на SQLite',
        $created, $lastAt, $lastAuthor, $count, $count, $pinned, '[]',
        $lastAuthor, $lastAt, $lastPage, $count,
    ]);
    $topicCounters[$author] = ($topicCounters[$author] ?? 0) + 1;

    if ($i % 2 === 0) $readsRows[] = [$firstBenchUser, $id, $count];
    $topicsCreated++;
    $postsCreated += $count;

    if (++$pending >= BATCH) {
        $pdo->exec('COMMIT');
        $pdo->exec('BEGIN IMMEDIATE');
        $pending = 0;
    }
}
$pdo->exec('COMMIT');

// ---------- Прочитанное и счётчики авторов ----------
Db::tx(static function () use ($readsRows, $topicCounters, $postCounters): void {
    $reads = Db::pdo()->prepare('INSERT OR IGNORE INTO reads(user_id, topic_id, last_post_id) VALUES(?, ?, ?)');
    foreach ($readsRows as $row) $reads->execute($row);

    $upd = Db::pdo()->prepare('UPDATE users SET topics_count = ?, posts_count = ? WHERE id = ?');
    foreach ($postCounters as $uid => $n) {
        $upd->execute([(int)($topicCounters[$uid] ?? 0), (int)$n, (int)$uid]);
    }
    foreach ($topicCounters as $uid => $n) {
        if (!isset($postCounters[$uid])) $upd->execute([(int)$n, 0, (int)$uid]);
    }
});

// ---------- Жалобы (bulk) ----------
if ($N_REPORTS > 0) {
    Db::tx(static function () use ($N_REPORTS, $N_TOPICS, $nextT, $userIds, $now): void {
        $st = Db::pdo()->prepare(
            'INSERT INTO reports(id, type, target_id, topic_id, target_title, author_id, author_name,
                    reason, created_at, status, resolved_by, resolved_name, resolved_at)
             VALUES(?, ?, ?, 0, ?, ?, ?, ?, ?, ?, 0, ?, 0)'
        );
        for ($r = 1; $r <= $N_REPORTS; $r++) {
            $st->execute([
                $r, 'topic', $nextT - ($r % max(1, $N_TOPICS)), 'жалоба ' . $r,
                $userIds[array_rand($userIds)], 'bench', 'причина ' . $r, $now - $r, 'open', '',
            ]);
        }
    });
}

Stats::rebuildAll();

printf(
    "seed-bench: storage=%s users=%d topics=%d posts=%d reports=%d deleted=%d за %.1f с\n",
    STORAGE_PATH, $N_USERS, $topicsCreated, $postsCreated, $N_REPORTS, $N_DELETED, microtime(true) - $t0
);
echo "Первый бенч-пользователь: id={$firstBenchUser} (пароль bench123).\n";
echo 'Запусти: php bin/bench.php --storage=' . STORAGE_PATH . "\n";