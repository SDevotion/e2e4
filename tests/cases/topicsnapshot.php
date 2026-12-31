<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Topic;
use App\Models\TopicTrash;

/**
 * v6.11 (perf): снапшот тел удалённой темы собирает SQLite, а не PHP.
 *
 * Контракты: строка корзины прежняя (JSON-массив {id, body} в порядке id),
 * пустая тема записи не создаёт, память PHP не растёт с числом сообщений,
 * запасной путь (хост без JSON1) даёт ту же строку.
 * Хелперы с префиксом ts*, чтобы не пересекаться с topictrash.php/postbodies.php.
 */

/** Доступен ли JSON1 в этой сборке SQLite (запасной путь иначе). */
function tsJson1(): bool
{
    try {
        Db::scalar("SELECT json_group_array(json_object('id', 1))");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** Тема с $n сообщениями по $len байт; вставка сырым SQL (дёшево по памяти). */
function tsBigTopic(int $n, int $len): int
{
    $topic = Topic::create(1, 10, 'Мега');
    $tid = (int)$topic['id'];
    $body = str_repeat('я', max(1, intdiv($len, 2)));
    $now = time();
    Db::tx(static function () use ($tid, $n, $body, $now): void {
        $ins = Db::pdo()->prepare('INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(?, ?, 10, ?, ?)');
        for ($i = 1; $i <= $n; $i++) $ins->execute([$tid, $i, $now - $n + $i, $body]);
        Db::run('UPDATE topics SET posts_count = ?, last_post_id = ?, post_seq = ?, last_post_at = ? WHERE id = ?',
            [$n, $n, $n, $now, $tid]);
    });
    setStatic(Post::class, 'sorted', []);
    setStatic(Post::class, 'bodyMap', []);
    return $tid;
}

/** Строка корзины темы (или null). */
function tsBodies(int $tid): ?string
{
    $v = Db::scalar('SELECT bodies FROM trash_topics WHERE topic_id = ?', [$tid]);
    return $v === null ? null : (string)$v;
}

/** Эталон прежнего пути: тела в PHP + json_encode с теми же флагами. */
function tsPhpJson(int $tid): string
{
    $rows = Db::rows('SELECT id, body FROM posts WHERE topic_id = ? ORDER BY id', [$tid]);
    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['body'] = (string)$row['body'];
    }
    unset($row);
    return (string)json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

test('снапшот тел: память PHP не растёт с числом сообщений', function () {
    seedForum();
    // 3000 сообщений по 2 КБ ≈ 6 МБ тел; прежний путь держал их в PHP трижды.
    $tid = tsBigTopic(3000, 2000);
    $before = memory_get_peak_usage(true);
    assertTrue(Topic::delete($tid, 99, 'admin'));
    $grew = memory_get_peak_usage(true) - $before;
    assertTrue($grew < 1048576, 'пик памяти вырос на ' . round($grew / 1048576, 2) . ' МБ — тела не должны читаться в PHP');

    $bodies = json_decode((string)tsBodies($tid), true);
    assertSame(3000, count($bodies));
    assertSame(1, $bodies[0]['id']);
    assertSame(3000, $bodies[2999]['id']);
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ?', [$tid]));
});

test('снапшот тел: строка байт-в-байт как прежняя json_encode (спецсимволы)', function () {
    seedForum();
    if (!tsJson1()) return; // запасной путь проверен отдельным тестом
    $topic = Topic::create(1, 10, 'Спецсимволы');
    $tid = (int)$topic['id'];
    foreach ([
        'простой текст',
        "кавычки \" и слэш \\ и /пути/",
        "перевод\nстроки\tтаб",
        'эмодзи 🚀 и 日本語 и «ёлочки»',
        '{"already":"json"}',
        '',
    ] as $body) {
        $p = Post::create($tid, 10, $body);
        Topic::onNewPost($tid, 10, (int)$p['id']);
    }
    $expected = tsPhpJson($tid);
    assertTrue(Topic::delete($tid, 99, 'admin'));
    assertSame($expected, tsBodies($tid), 'строка JSON совпадает с прежним путём');
});

test('снапшот тел: порядок id и типы полей сохранены', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Вразнобой');
    $tid = (int)$topic['id'];
    $ins = Db::pdo()->prepare('INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(?, ?, 10, ?, ?)');
    foreach ([7, 2, 9, 1, 5] as $id) $ins->execute([$tid, $id, time(), 'тело ' . $id]);
    Db::run('UPDATE topics SET posts_count = 5, last_post_id = 9, post_seq = 9 WHERE id = ?', [$tid]);

    assertTrue(Topic::delete($tid, 99, 'admin'));
    assertSame([
        ['id' => 1, 'body' => 'тело 1'],
        ['id' => 2, 'body' => 'тело 2'],
        ['id' => 5, 'body' => 'тело 5'],
        ['id' => 7, 'body' => 'тело 7'],
        ['id' => 9, 'body' => 'тело 9'],
    ], json_decode((string)tsBodies($tid), true));
});

test('снапшот тел: пустая тема записи корзины не создаёт', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Пустая');
    $tid = (int)$topic['id'];
    assertTrue(Topic::delete($tid, 99, 'admin'));
    assertTrue(tsBodies($tid) === null, 'тел нет — строки корзины нет');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE topic_id = ?', [$tid]));
});

test('снапшот тел: запасной путь PHP даёт ту же строку', function () {
    seedForum();
    if (!tsJson1()) return;
    $topic = Topic::create(1, 10, 'Сравнение путей');
    $tid = (int)$topic['id'];
    foreach (['первое', "со \"кавычками\" и \\слэшем", 'юникод 日本語 🚀'] as $body) {
        $p = Post::create($tid, 10, $body);
        Topic::onNewPost($tid, 10, (int)$p['id']);
    }
    $expected = tsPhpJson($tid);

    assertTrue(TopicTrash::snapshotBodies($tid, 'topic_' . $tid . '_11111111'));
    $sqlRow = (string)Db::scalar('SELECT bodies FROM trash_topics WHERE trash_key = ?', ['topic_' . $tid . '_11111111']);

    $m = new ReflectionMethod(TopicTrash::class, 'snapshotBodiesPhp');
    $m->setAccessible(true);
    assertTrue((bool)$m->invoke(null, $tid, 'topic_' . $tid . '_22222222'));
    $phpRow = (string)Db::scalar('SELECT bodies FROM trash_topics WHERE trash_key = ?', ['topic_' . $tid . '_22222222']);

    assertSame($expected, $sqlRow);
    assertSame($expected, $phpRow, 'запасной путь не меняет контракт строки');
});

test('снапшот тел: состав совпадает с журналом, сообщения удалены', function () {
    seedForum();
    $tid = tsBigTopic(50, 100);
    $journal = Db::rows('SELECT id, body FROM posts WHERE topic_id = ? ORDER BY id', [$tid]);
    $expected = [];
    foreach ($journal as $r) $expected[] = ['id' => (int)$r['id'], 'body' => (string)$r['body']];

    assertTrue(Topic::delete($tid, 99, 'admin'));
    assertSame($expected, json_decode((string)tsBodies($tid), true));
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ?', [$tid]));
    assertTrue(Topic::find($tid) === null);
});

test('снапшот тел: битый UTF-8 в наследованных телах не теряет снапшот', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Наследие');
    $tid = (int)$topic['id'];
    $ins = Db::pdo()->prepare('INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(?, ?, 10, ?, ?)');
    $ins->execute([$tid, 1, time(), 'нормальное']);
    $ins->execute([$tid, 2, time(), "\xFF\xFE битый utf8"]);
    Db::run('UPDATE topics SET posts_count = 2, last_post_id = 2, post_seq = 2 WHERE id = ?', [$tid]);

    assertTrue(Topic::delete($tid, 99, 'admin'));
    $raw = tsBodies($tid);
    assertTrue($raw !== null, 'строка корзины создана');
    if (tsJson1()) {
        // SQLite сохраняет байты как есть: строка валидна по его правилам и
        // содержит оба тела. json_decode PHP на битом UTF-8 вернёт null —
        // это ожидаемо: тела корзины тем архивные, приложение их не читает.
        // Прежний путь на таких данных не мог построить снапшот вовсе
        // (json_encode === false) и писал пустую строку, теряя все тела.
        assertSame(1, (int)Db::scalar('SELECT json_valid(?)', [$raw]));
        assertTrue(str_contains((string)$raw, 'нормальное'), 'целое тело сохранено');
        assertTrue(str_contains((string)$raw, 'битый utf8'), 'второе тело тоже сохранено');
        assertFalse(mb_check_encoding((string)$raw, 'UTF-8'), 'байты наследия не подменены');
    }
});