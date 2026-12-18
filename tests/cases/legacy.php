<?php
declare(strict_types=1);

use App\Core\Files;
use App\Core\Legacy;

/**
 * Этап 5E-3b: контракт legacy-слоя (чтение старых журналов и JSON импортёром).
 * Ровно те свойства, ради которых импортёр работает напрямую с файлами:
 * fail-closed на битом JSON и битой завершённой строке, оборванный хвост
 * игнорируется, tombstone/last-wins, мутация без снапшотов, компакция.
 * Этап 5E-3c-1: запись сущностей (recordPut/recordCreate) с защитой id.
 */

test('legacy: битый JSON не затирается, копия .corrupt создана', function () {
    Files::put('bad.json', '{не json');
    expectException(static fn () => Legacy::jsonRead('bad'));
    assertTrue(is_file(STORAGE_PATH . '/bad.json.corrupt'));
    assertSame('{не json', Files::get('bad.json'));
});

test('legacy: пустой JSON-файл считается порчей', function () {
    Files::put('empty.json', '');
    expectException(static fn () => Legacy::jsonRead('empty'));
});

test('legacy: журнал — last-wins и tombstone', function () {
    Legacy::logAppend('j', ['id' => 1, 'v' => 'a']);
    Legacy::logAppend('j', ['id' => 2, 'v' => 'b']);
    Legacy::logAppend('j', ['id' => 1, 'v' => 'c']);
    Legacy::logAppend('j', ['id' => 2, 'deleted' => true]);

    $rows = Legacy::logRead('j');
    assertSame(1, count($rows));
    assertSame('c', $rows[0]['v'], 'последняя запись по id побеждает');
});

test('legacy: оборванный хвост игнорируется до завершения строки', function () {
    Legacy::logAppend('torn', ['id' => 1, 'v' => 'ok']);
    Files::put('torn.jsonl', (string)Files::get('torn.jsonl') . '{"id":2,"v":');
    $rows = Legacy::logRead('torn');
    assertSame(1, count($rows));
    assertSame('ok', $rows[0]['v']);

    // Дописанная строка становится видимой.
    Files::put('torn.jsonl', (string)Files::get('torn.jsonl') . '"done"}' . "\n");
    assertSame(2, count(Legacy::logRead('torn')));
});

test('legacy: битая завершённая строка журнала — fail-closed', function () {
    Files::put('broken.jsonl', "{\"id\":1}\n{битая строка}\n");
    expectException(static fn () => Legacy::logRead('broken'));
    assertTrue(is_file(STORAGE_PATH . '/broken.jsonl.corrupt'));
});

test('legacy: mutate виден сразу, compactLog оставляет живые и снимает маркер', function () {
    Legacy::mutate('meta', static function (array &$d): void { $d['next_id'] = 7; });
    assertSame(7, Legacy::jsonRead('meta')['next_id'], 'без per-request снапшотов');

    Legacy::logAppend('big', ['id' => 1, 'v' => 'a']);
    Legacy::logAppend('big', ['id' => 1, 'v' => 'b']);
    Legacy::logAppend('big', ['id' => 2, 'deleted' => true]);
    $marker = 'queue/compact_' . sha1('big') . '.json';
    Files::put($marker, '{"queued_at":1}');

    Legacy::compactLog('big');
    assertFalse(is_file(STORAGE_PATH . '/' . $marker), 'маркер задачи снят');
    $rows = Legacy::logRead('big');
    assertSame(1, count($rows));
    assertSame('b', $rows[0]['v']);
    assertSame(1, substr_count((string)Files::get('big.jsonl'), "\n"), 'журнал компактирован');
});

test('legacy: recordCreate защищает id, recordPut перезаписывает', function () {
    Legacy::recordCreate('topics', 1, ['id' => 1, 'title' => 't']);
    expectException(static fn () => Legacy::recordCreate('topics', 1, ['id' => 1, 'title' => 'x']));
    assertSame('t', Legacy::recordGet('topics', 1)['title']);

    Legacy::recordPut('topics', 1, ['id' => 1, 'title' => 'new']);
    assertSame('new', Legacy::recordGet('topics', 1)['title']);
    assertSame(null, Legacy::recordGet('topics', 404), 'нет записи — null');
});