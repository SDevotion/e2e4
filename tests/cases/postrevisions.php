<?php
declare(strict_types=1);

use App\Models\ContentRevision;

/**
 * Ревизии правок (шаг 2): снапшот при любой правке, история, откат, retention.
 * Сам снапшот делает контроллер правки; здесь — хранилище ревизий и его границы.
 */

test('ревизии: savePostBody + forPost: версии свежие сверху', function () {
    $r1 = ContentRevision::savePostBody(1, 1, 'первая версия', 7);
    $r2 = ContentRevision::savePostBody(1, 1, 'вторая версия', 9);
    assertTrue($r1 !== null && $r2 !== null);

    $list = ContentRevision::forPost(1, 1);
    assertSame(2, count($list));
    assertSame('вторая версия', $list[0]['body'], 'свежая сверху');
    assertSame(9, $list[0]['editor_id']);
    assertSame('первая версия', $list[1]['body']);
    assertSame(7, $list[1]['editor_id']);
    assertTrue($list[0]['created_at'] >= $list[1]['created_at']);
});

test('ревизии: get возвращает тело и отсекает traversal/мусор', function () {
    ContentRevision::savePostBody(2, 3, 'тело версии', 1);
    $list = ContentRevision::forPost(2, 3);
    $file = $list[0]['file'];
    assertSame('тело версии', ContentRevision::get(2, 3, $file));
    assertSame(null, ContentRevision::get(2, 3, '../../users/1.json'), 'traversal отклонён');
    assertSame(null, ContentRevision::get(2, 3, 'evil.md'), 'некорректное имя');
    assertSame(null, ContentRevision::get(2, 3, '20200101_000000_1_abcdef.md'), 'несуществующая версия');
});

test('ревизии: хранится не более MAX_PER_POST версий', function () {
    for ($i = 0; $i < ContentRevision::MAX_PER_POST + 5; $i++) {
        ContentRevision::savePostBody(4, 5, 'версия ' . $i, 1);
    }
    $list = ContentRevision::forPost(4, 5);
    assertSame(ContentRevision::MAX_PER_POST, count($list), 'старые вычищены');
    assertSame('версия ' . (ContentRevision::MAX_PER_POST + 4), $list[0]['body'], 'самая свежая на месте');
});

test('ревизии: forPost пуст для сообщения без правок', function () {
    assertSame([], ContentRevision::forPost(99, 99));
});

test('ревизии: delete удаляет версию и валидирует имя', function () {
    ContentRevision::savePostBody(7, 8, 'версия', 1);
    $list = ContentRevision::forPost(7, 8);
    $file = $list[0]['file'];
    assertFalse(ContentRevision::delete(7, 8, '../../users/1'), 'traversal отклонён');
    assertTrue(ContentRevision::delete(7, 8, $file), 'версия удалена');
    assertSame([], ContentRevision::forPost(7, 8), 'история пуста');
});