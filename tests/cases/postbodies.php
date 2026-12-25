<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Paginator;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Этап 3C-2: тела сообщений живут в таблице posts вместе с метаданными.
 * Файловых журналов posts/topic_{id}.jsonl, posts/bodies_{id}_{chunk}.jsonl и
 * posts/meta_{id}.json больше нет; id — per-topic из счётчика topics.post_seq.
 * Этап 4B: корзина — строки trash_posts (сообщение) и trash_topics (тема);
 * вложения корзины помечаются deleted_at и держат блобы, retention — TTL.
 */

function pbSetup(): array
{
    seedForum();
    $author = User::create('author', 'author@example.com', 'secret123');
    $topic  = Topic::create(1, (int)$author['id'], 'Тема');
    return [(int)$author['id'], (int)$topic['id']];
}

test('тела: create пишет строку в posts, файловых журналов нет', function () {
    [$uid, $tid] = pbSetup();
    $p = Post::create($tid, $uid, '**привет**');
    $pid = (int)$p['id'];

    assertSame('**привет**', (string)Db::scalar('SELECT body FROM posts WHERE topic_id = ? AND id = ?', [$tid, $pid]));
    assertSame([], glob(STORAGE_PATH . '/posts/*.jsonl') ?: [], 'журналов сообщений нет');
    assertSame([], glob(STORAGE_PATH . '/posts/*.json') ?: [], 'файла next_id нет');
    assertFalse(is_dir(STORAGE_PATH . '/posts/topic_' . $tid), 'каталога тел нет');

    assertSame('**привет**', Post::bodyGet($tid, $pid));
    $found = Post::find($tid, $pid);
    assertTrue($found !== null && $found['body'] === '**привет**');
    assertTrue(str_contains(Post::rendered($tid, $pid), '<strong>привет</strong>'));
    $first = Post::first($tid);
    assertTrue($first !== null && str_contains($first['html'], '<strong>привет</strong>'));
    $page = Post::page($tid, 1)['items'];
    assertTrue(str_contains($page[0]['html'], '<strong>привет</strong>'));
});

test('тела: правка — last-wins, HTML обновляется', function () {
    [$uid, $tid] = pbSetup();
    $p = Post::create($tid, $uid, 'старое');
    $pid = (int)$p['id'];
    Post::updateBody($tid, $pid, $uid, 'новое **тело**');

    assertSame('новое **тело**', Post::bodyGet($tid, $pid));
    assertTrue(str_contains(Post::rendered($tid, $pid), '<strong>тело</strong>'));
    assertFalse(str_contains(Post::rendered($tid, $pid), 'старое'));
});

test('тела: правка не плодит строк — одна строка на сообщение', function () {
    [$uid, $tid] = pbSetup();
    $p = Post::create($tid, $uid, 'версия 1');
    $pid = (int)$p['id'];
    Post::updateBody($tid, $pid, $uid, 'версия 2');
    Post::updateBody($tid, $pid, $uid, 'версия 3');

    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ?', [$tid]));
    assertSame('версия 3', Post::bodyGet($tid, $pid));
    $found = Post::find($tid, $pid);
    assertTrue((int)$found['updated_at'] > 0 && (int)$found['updated_by'] === $uid, 'отметка правки сохранена');
});

test('тела: удаление — строки нет, тело в корзине; restore возвращает', function () {
    [$uid, $tid] = pbSetup();
    $p = Post::create($tid, $uid, 'тело');
    $pid = (int)$p['id'];
    Post::delete($tid, $pid);

    assertTrue(Post::bodyGet($tid, $pid) === null, 'тело убрано из таблицы');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ? AND id = ?', [$tid, $pid]));
    assertSame('тело', (string)Db::scalar('SELECT body FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$tid, $pid]),
        'тело в корзине');

    Post::restore($tid, $pid);
    assertSame('тело', Post::bodyGet($tid, $pid), 'тело восстановлено в таблице');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$tid, $pid]),
        'корзина очищена');
});

test('тела: id per-topic и не переиспользуется после удаления', function () {
    [$uid, $tid] = pbSetup();
    $a = Post::create($tid, $uid, 'a');
    $b = Post::create($tid, $uid, 'b');
    assertSame(1, (int)$a['id']);
    assertSame(2, (int)$b['id']);

    Post::delete($tid, (int)$b['id']);
    $c = Post::create($tid, $uid, 'c');
    assertSame(3, (int)$c['id'], 'id удалённого сообщения не переиспользуется');

    // Другая тема начинает свою нумерацию с единицы.
    $other = Topic::create(1, $uid, 'Другая');
    $o = Post::create((int)$other['id'], $uid, 'в другой теме');
    assertSame(1, (int)$o['id']);
});

test('тела: удаление темы уносит тела в корзину, purge дочистит', function () {
    [$uid, $tid] = pbSetup();
    Post::create($tid, $uid, 'тело');
    $topic = Topic::find($tid);
    Topic::delete($tid);

    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ?', [$tid]), 'строк темы не осталось');
    $key = Db::scalar('SELECT trash_key FROM trash_topics WHERE topic_id = ?', [$tid]);
    assertTrue($key !== null, 'корзина темы — строка таблицы');
    $bodies = json_decode((string)Db::scalar('SELECT bodies FROM trash_topics WHERE trash_key = ?', [$key]), true);
    assertSame('тело', (string)$bodies[0]['body'], 'тела сообщений в корзине темы');
    assertSame([], glob(STORAGE_PATH . '/trash/topic_' . $tid . '_*') ?: [], 'каталог корзины темы не создаётся');

    Topic::purgeTrash(['trash' => 'trash/' . $key, 'topic_id' => $tid, 'topic' => $topic]);
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE trash_key = ?', [$key]), 'корзина темы очищена');
});

test('тела: корзина темы убирается по TTL, даже если задача потеряна', function () {
    [$uid, $tid] = pbSetup();
    Post::create($tid, $uid, 'тело');
    Topic::delete($tid);

    $key = (string)Db::scalar('SELECT trash_key FROM trash_topics WHERE topic_id = ?', [$tid]);
    assertTrue($key !== '', 'запись корзины на месте');
    assertSame(0, Topic::gcTrash(), 'свежая запись не убирается');

    // Задача topic.purge потеряна (ушла в dead) — retention всё равно срабатывает.
    Db::run('UPDATE trash_topics SET deleted_at = ? WHERE trash_key = ?', [time() - 8 * 86400, $key]);
    assertSame(1, Topic::gcTrash(), 'просроченная запись убрана');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE trash_key = ?', [$key]));
});

test('тела: bodyGet отсутствующего — null, excerpt пустого — пустая строка', function () {
    [$uid, $tid] = pbSetup();
    assertTrue(Post::bodyGet($tid, 999) === null);
    assertSame('', Post::excerpt($tid, 999));
});

test('тела: страница за границей PER_PAGE читает свои тела', function () {
    [$uid, $tid] = pbSetup();
    $n = Paginator::PER_PAGE * 2 + 2;
    for ($i = 0; $i < $n; $i++) {
        Post::create($tid, $uid, 'сообщение ' . ($i + 1));
    }
    assertSame($n, Post::count($tid));
    assertSame('сообщение 1', Post::bodyGet($tid, 1));
    assertSame('сообщение ' . $n, Post::bodyGet($tid, $n));

    $page2 = Post::page($tid, 2);
    assertSame(2, $page2['page']);
    assertSame(3, $page2['pages']);
    foreach ($page2['items'] as $row) {
        assertTrue(str_contains($row['html'], 'сообщение ' . (int)$row['id']), 'тело своего сообщения');
    }
    assertSame(2, Post::pageOf($tid, Paginator::PER_PAGE + 1), 'посадка на вторую страницу');
});

test('тела: конкурентное создание в одну тему — без потерь и дублей id', function () {
    if (!function_exists('proc_open')) { echo "    (пропуск: proc_open недоступен)\n"; return; }
    [$uid, $tid] = pbSetup();
    Files::put('test/postcreate.json', json_encode(['topic_id' => $tid, 'author_id' => $uid], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $workers = 4; $n = 25;
    $runs = runChildren('postcreate', $workers, $n);
    if ($runs === []) return;
    assertChildrenOk($runs);
    resetLocalSnapshots();

    $rows = Post::rows($tid);
    assertSame($workers * $n, count($rows), 'все сообщения созданы');
    $ids = array_map(static fn (array $r): int => (int)$r['id'], $rows);
    assertSame(count($ids), count(array_unique($ids)), 'id уникальны');
    assertSame(range(1, $workers * $n), $ids, 'id подряд, без пропусков');
    foreach ($rows as $r) {
        assertTrue(Post::bodyGet($tid, (int)$r['id']) !== null, 'тело на месте для id ' . $r['id']);
    }
    assertSame([], glob(STORAGE_PATH . '/posts/*.jsonl') ?: [], 'файловых журналов нет');
});