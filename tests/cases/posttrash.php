<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Мягкое удаление сообщений и восстановление (шаг 1 плана обратимых удалений).
 * Удаление уезжает в trash/post_{t}_{p}/, восстановление возвращает тело и
 * строку журнала; page() ставит восстановленное сообщение на своё место.
 */

function ptSetup(): array
{
    seedForum();
    $author = User::create('author', 'author@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Тема для корзины');
    return [(int)$author['id'], (int)$topic['id']];
}

test('корзина: удаление уезжает в trash, тело и метаданные сохраняются', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'тело сообщения');
    $pid = (int)$p['id'];
    $forgotten = [];
    assertTrue(Post::delete($tid, $pid, $forgotten));
    assertFalse(is_file(STORAGE_PATH . '/posts/topic_' . $tid . '/' . $pid . '.md'), 'отдельных .md больше нет');
    assertTrue(Post::bodyGet($tid, $pid) === null, 'тело ушло из живого журнала');
    assertTrue(is_file(STORAGE_PATH . '/trash/post_' . $tid . '_' . $pid . '/body.md'), 'тело в корзине');
    assertTrue(is_file(STORAGE_PATH . '/trash/post_' . $tid . '_' . $pid . '/meta.json'), 'метаданные в корзине');
    assertTrue(Post::find($tid, $pid) === null, 'tombstone');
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
    assertFalse(is_file(STORAGE_PATH . '/trash/post_' . $tid . '_' . $pid . '/body.md'), 'корзина очищена');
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
    assertTrue(is_file(STORAGE_PATH . '/trash/post_' . $tid . '_' . (int)$a['id'] . '/body.md'));
    assertTrue(is_file(STORAGE_PATH . '/trash/post_' . $tid . '_' . (int)$b['id'] . '/body.md'));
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

test('корзина: gcTrash уважает 7 дней', function () {
    [$uid, $tid] = ptSetup();
    $p = Post::create($tid, $uid, 'x');
    $pid = (int)$p['id'];
    Post::delete($tid, $pid);
    $dir = STORAGE_PATH . '/trash/post_' . $tid . '_' . $pid;
    FileDB::gcTrash(true);
    assertTrue(is_dir($dir), 'свежее остаётся');
    touch($dir, time() - 8 * 86400);
    clearstatcache(true, $dir);
    FileDB::gcTrash(true);
    assertFalse(is_dir($dir), 'старше 7 дней удалено');
});