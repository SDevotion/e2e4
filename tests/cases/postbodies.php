<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Тела сообщений в журнале posts/bodies_{topic}.jsonl (оптимизация #1):
 * один файл на тему вместо отдельного .md на сообщение. Семантика журнала
 * (last-wins, tombstone, компакция) общая с метаданными; корзина без изменений.
 */

function pbSetup(): array
{
    seedForum();
    $author = User::create('author', 'author@example.com', 'secret123');
    $topic  = Topic::create(1, (int)$author['id'], 'Тема');
    return [(int)$author['id'], (int)$topic['id']];
}

test('тела: create пишет в журнал, отдельных .md/.html нет', function () {
    [$uid, $tid] = pbSetup();
    $p = Post::create($tid, $uid, '**привет**');
    $pid = (int)$p['id'];

    assertTrue(is_file(STORAGE_PATH . '/posts/bodies_' . $tid . '.jsonl'), 'журнал тел создан');
    assertFalse(is_file(STORAGE_PATH . '/posts/topic_' . $tid . '/' . $pid . '.md'), 'отдельного .md нет');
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

test('тела: удаление — tombstone в журнале, тело в корзине; restore возвращает', function () {
    [$uid, $tid] = pbSetup();
    $p = Post::create($tid, $uid, 'тело');
    $pid = (int)$p['id'];
    Post::delete($tid, $pid);

    assertTrue(Post::bodyGet($tid, $pid) === null, 'тело убрано из журнала');
    assertTrue(is_file(STORAGE_PATH . '/trash/post_' . $tid . '_' . $pid . '/body.md'), 'тело в корзине');

    Post::restore($tid, $pid);
    assertSame('тело', Post::bodyGet($tid, $pid), 'тело восстановлено в журнале');
    assertFalse(is_file(STORAGE_PATH . '/trash/post_' . $tid . '_' . $pid . '/body.md'), 'корзина очищена');
});

test('тела: компакция журнала оставляет живые тела и убирает перезаписи', function () {
    [$uid, $tid] = pbSetup();
    $p = Post::create($tid, $uid, 'версия 1');
    $pid = (int)$p['id'];
    Post::updateBody($tid, $pid, $uid, 'версия 2');
    Post::updateBody($tid, $pid, $uid, 'версия 3');

    $rel = 'posts/bodies_' . $tid . '.jsonl';
    $linesBefore = count(array_filter(explode("\n", (string)FileDB::get($rel)), static fn ($l) => trim($l) !== ''));
    assertSame(3, $linesBefore, 'три записи тела до компакции');

    FileDB::compactLog('posts/bodies_' . $tid);
    resetLocalSnapshots();

    $linesAfter = count(array_filter(explode("\n", (string)FileDB::get($rel)), static fn ($l) => trim($l) !== ''));
    assertSame(1, $linesAfter, 'после компакции одна живая запись');
    assertSame('версия 3', Post::bodyGet($tid, $pid));
});

test('тела: удаление темы уносит журнал тел в корзину, purge дочистит', function () {
    [$uid, $tid] = pbSetup();
    Post::create($tid, $uid, 'тело');
    $topic = Topic::find($tid);
    Topic::delete($tid);

    assertFalse(is_file(STORAGE_PATH . '/posts/bodies_' . $tid . '.jsonl'), 'журнал тел ушёл из живых');
    $trash = glob(STORAGE_PATH . '/trash/topic_' . $tid . '_*', GLOB_ONLYDIR) ?: [];
    assertSame(1, count($trash), 'каталог корзины темы создан');
    $rel = substr($trash[0], strlen(STORAGE_PATH) + 1);
    assertTrue(is_file($trash[0] . '/bodies.jsonl'), 'журнал тел в корзине');

    Topic::purgeTrash(['trash' => $rel, 'topic_id' => $tid, 'topic' => $topic]);
    assertFalse(is_dir($trash[0]), 'корзина темы очищена');
});

test('тела: bodyGet отсутствующего — null, excerpt пустого — пустая строка', function () {
    [$uid, $tid] = pbSetup();
    assertTrue(Post::bodyGet($tid, 999) === null);
    assertSame('', Post::excerpt($tid, 999));
});

test('тела: конкурентное создание в одну тему — без потерь и дублей id', function () {
    if (!function_exists('proc_open')) { echo "    (пропуск: proc_open недоступен)\n"; return; }
    [$uid, $tid] = pbSetup();
    FileDB::mutate('test/postcreate', static function (array &$d) use ($tid, $uid): void {
        $d = ['topic_id' => $tid, 'author_id' => $uid];
    });
    $workers = 4; $n = 25;
    $runs = runChildren('postcreate', $workers, $n);
    if ($runs === []) return;
    assertChildrenOk($runs);
    resetLocalSnapshots();

    $rows = Post::rows($tid);
    assertSame($workers * $n, count($rows), 'все сообщения созданы');
    $ids = array_map(static fn (array $r): int => (int)$r['id'], $rows);
    assertSame(count($ids), count(array_unique($ids)), 'id уникальны');
    foreach ($rows as $r) {
        assertTrue(Post::bodyGet($tid, (int)$r['id']) !== null, 'тело на месте для id ' . $r['id']);
    }
    assertFalse(is_dir(STORAGE_PATH . '/posts/topic_' . $tid), 'отдельных файлов тел нет');
});