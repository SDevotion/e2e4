<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Мягкое удаление сообщений и восстановление. Этап 4B-1: тело и снапшот
 * метаданных — строка trash_posts (TTL по deleted_at), бинарники вложений
 * остаются файлами в trash/post_{t}_{p}/. Восстановление возвращает сообщение
 * с тем же id, и page() ставит его на своё место.
 */

function ptSetup(): array
{
    seedForum();
    $author = User::create('author', 'author@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Тема для корзины');
    return [(int)$author['id'], (int)$topic['id']];
}

/** Строка корзины сообщения (или null). */
function ptRow(int $tid, int $pid): ?array
{
    return Db::row('SELECT * FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$tid, $pid]);
}

test('корзина: удаление уезжает в trash, тело и метаданные сохраняются', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'тело сообщения');
    $pid = (int)$p['id'];
    $forgotten = [];
    assertTrue(Post::delete($tid, $pid, $forgotten));
    assertFalse(is_file(STORAGE_PATH . '/posts/topic_' . $tid . '/' . $pid . '.md'), 'отдельных .md больше нет');
    assertTrue(Post::bodyGet($tid, $pid) === null, 'тело ушло из живой таблицы');

    $t = ptRow($tid, $pid);
    assertTrue($t !== null, 'запись корзины в таблице');
    assertSame('тело сообщения', (string)$t['body'], 'тело в корзине');
    assertSame('Тема для корзины', (string)$t['topic_title']);
    assertSame('author', (string)$t['author_name']);
    assertTrue((int)$t['deleted_at'] > 0);
    $row = json_decode((string)$t['row'], true);
    assertSame($pid, (int)$row['id'], 'снапшот метаданных сохранён');
    assertSame($uid, (int)$row['author_id']);
    assertSame([], glob(STORAGE_PATH . '/trash/post_*/*.md') ?: [], 'файлов тела в корзине нет');
    assertSame([], glob(STORAGE_PATH . '/trash/*.jsonl') ?: [], 'журнала индекса корзины нет');

    assertTrue(Post::find($tid, $pid) === null, 'живой строки нет');
    assertSame(0, (int)User::find($uid)['posts_count'], 'счётчик уменьшен');
});

test('корзина: восстановление возвращает тело, счётчик и убирает корзину', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'тело сообщения');
    $pid = (int)$p['id'];
    Post::delete($tid, $pid);
    $row = Post::restore($tid, $pid);
    assertTrue($row !== null);
    $found = Post::find($tid, $pid);
    assertTrue($found !== null && $found['body'] === 'тело сообщения', 'тело вернулось');
    assertSame(1, (int)User::find($uid)['posts_count'], 'счётчик восстановлен');
    assertTrue(ptRow($tid, $pid) === null, 'запись корзины снята');
});

test('корзина: восстановленное сообщение на своём месте в page()', function () {
    [$uid, $tid] = ptSetup();
    $a = Post::create($tid, $uid, 'первое');
    $b = Post::create($tid, $uid, 'второе');
    $c = Post::create($tid, $uid, 'третье');
    Post::delete($tid, (int)$b['id']);
    Post::restore($tid, (int)$b['id']);
    $ids = array_map(static fn (array $r): int => (int)$r['id'], Post::page($tid, 1)['items']);
    assertSame([(int)$a['id'], (int)$b['id'], (int)$c['id']], $ids, 'порядок по id');
});

test('корзина: deleteMany пачкой в корзину', function () {
    [$uid, $tid] = ptSetup();
    $a = Post::create($tid, $uid, 'a');
    $b = Post::create($tid, $uid, 'b');
    $forgotten = [];
    assertSame(2, Post::deleteMany($tid, [(int)$a['id'], (int)$b['id']], $uid, $forgotten));
    assertTrue(ptRow($tid, (int)$a['id']) !== null);
    assertTrue(ptRow($tid, (int)$b['id']) !== null);
    assertSame(2, count(Post::trashed()));
});

test('корзина: восстановление в удалённую тему невозможно', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'x');
    $pid = (int)$p['id'];
    Post::delete($tid, $pid);
    Topic::delete($tid);
    assertTrue(Post::restore($tid, $pid) === null);
});

test('корзина: повторное восстановление живого — null', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'x');
    $pid = (int)$p['id'];
    Post::delete($tid, $pid);
    assertTrue(Post::restore($tid, $pid) !== null);
    assertTrue(Post::restore($tid, $pid) === null);
});

test('корзина: TTL 7 дней считается по deleted_at', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'x');
    $pid = (int)$p['id'];
    Post::delete($tid, $pid);
    assertSame(1, count(Post::trashed()), 'свежая запись остаётся');

    // Запись «протухла»: срок хранения считается от deleted_at, а не от mtime.
    Db::run('UPDATE trash_posts SET deleted_at = ? WHERE topic_id = ? AND post_id = ?',
        [time() - 8 * 86400, $tid, $pid]);

    assertSame([], Post::trashed(), 'просроченная запись убрана из листинга');
    assertTrue(ptRow($tid, $pid) === null, 'строка корзины удалена');
    assertTrue(Post::restore($tid, $pid) === null, 'восстановление просроченного невозможно');
});