<?php
declare(strict_types=1);

use App\Core\FileDB;

test('atomicWrite: запись читается, мусорных .tmp нет', function () {
    FileDB::put('x.txt', 'hello');
    assertSame('hello', FileDB::get('x.txt'));
    assertSame([], glob(STORAGE_PATH . '/*.tmp') ?: []);
});

test('fail-closed: битый JSON не затирается, копия .corrupt создана', function () {
    FileDB::put('bad.json', '{oops');
    expectException(static fn () => FileDB::jsonRead('bad'));
    assertSame('{oops', FileDB::get('bad.json'));
    assertTrue(is_file(STORAGE_PATH . '/bad.json.corrupt'));
});

test('fail-closed: пустой JSON-файл считается порчей', function () {
    FileDB::put('empty.json', '');
    expectException(static fn () => FileDB::jsonRead('empty'));
});

test('putNew: запрет перезаписи существующего файла', function () {
    FileDB::putNew('a.md', 'one');
    expectException(static fn () => FileDB::putNew('a.md', 'two'));
    assertSame('one', FileDB::get('a.md'));
});

test('recordCreate: защита от переиспользования id', function () {
    FileDB::recordCreate('topics', 1, ['id' => 1, 'title' => 't']);
    expectException(static fn () => FileDB::recordCreate('topics', 1, ['id' => 1, 'title' => 'x']));
    assertSame('t', FileDB::recordGet('topics', 1)['title']);
});

test('mutate: запись видна после инвалидации снапшота', function () {
    FileDB::mutate('c', static function (array &$d): void { $d['n'] = 1; });
    assertSame(1, FileDB::jsonRead('c')['n']);
    FileDB::mutate('c', static function (array &$d): void { $d['n'] = 2; });
    assertSame(2, FileDB::jsonRead('c')['n']);
});

test('per-request снапшот: внешняя правка не видна в том же запросе', function () {
    FileDB::mutate('s', static function (array &$d): void { $d['n'] = 1; });
    assertSame(1, FileDB::jsonRead('s')['n']);
    file_put_contents(STORAGE_PATH . '/s.json', json_encode(['n' => 9]));
    assertSame(1, FileDB::jsonRead('s')['n']);
    resetLocalSnapshots();
    assertSame(9, FileDB::jsonRead('s')['n']);
});

test('валидация путей: .. и NUL запрещены', function () {
    expectException(static fn () => FileDB::get('../secret'), InvalidArgumentException::class);
    expectException(static fn () => FileDB::get("a\0b"), InvalidArgumentException::class);
    assertFalse(FileDB::deleteDir('..'));
});

test('logRead: инкрементальное слияние нового хвоста', function () {
    FileDB::logAppend('j', ['id' => 1, 'v' => 'a']);
    FileDB::logAppend('j', ['id' => 2, 'v' => 'b']);
    assertSame(2, count(FileDB::logRead('j')));

    resetLocalSnapshots();
    FileDB::logAppend('j', ['id' => 3, 'v' => 'c']);
    $rows = FileDB::logRead('j');
    assertSame(3, count($rows));
    assertSame('c', $rows[2]['v']);
});

test('logRead: tombstone удаляет строку', function () {
    FileDB::logAppend('j', ['id' => 1]);
    FileDB::logAppend('j', ['id' => 2]);
    FileDB::logAppend('j', ['id' => 1, 'deleted' => true]);
    resetLocalSnapshots();
    $rows = FileDB::logRead('j');
    assertSame(1, count($rows));
    assertSame(2, (int)$rows[0]['id']);
});

test('logRead: оборванный хвост игнорируется до завершения строки', function () {
    FileDB::logAppend('j', ['id' => 1, 'v' => 'ok']);
    $f = STORAGE_PATH . '/j.jsonl';
    file_put_contents($f, json_encode(['id' => 2, 'v' => 'partial']), FILE_APPEND); // без \n
    resetLocalSnapshots();
    assertSame(1, count(FileDB::logRead('j')));

    file_put_contents($f, "\n", FILE_APPEND);
    resetLocalSnapshots();
    assertSame(2, count(FileDB::logRead('j')));
});

test('logRead: битая завершённая строка → fail-closed', function () {
    FileDB::logAppend('j', ['id' => 1]);
    file_put_contents(STORAGE_PATH . '/j.jsonl', "{broken}\n", FILE_APPEND);
    resetLocalSnapshots();
    expectException(static fn () => FileDB::logRead('j'));
});

test('compactLog: корректность после компакции (новый inode)', function () {
    for ($i = 1; $i <= 5; $i++) FileDB::logAppend('j', ['id' => $i]);
    FileDB::logAppend('j', ['id' => 2, 'deleted' => true]);
    FileDB::compactLog('j');
    resetLocalSnapshots();
    assertSame(4, count(FileDB::logRead('j')));
});

test('compactLog: маркер снимается даже если журнал удалён', function () {
    $marker = 'queue/compact_' . sha1('gone') . '.json';
    FileDB::putNew($marker, '{}');
    FileDB::compactLog('gone');
    assertFalse(is_file(STORAGE_PATH . '/' . $marker));
});

test('logSlice: пагинация, total и pages', function () {
    for ($i = 1; $i <= 40; $i++) FileDB::logAppend('j', ['id' => $i]);
    $p2 = FileDB::logSlice('j', 2, 15, static fn (array $a, array $b): int => $a['id'] <=> $b['id'], 't');
    assertSame(40, $p2['total']);
    assertSame(3, $p2['pages']);
    assertSame(16, (int)$p2['items'][0]['id']);
});

test('пул блокировок: тела .md не создают сайдкары рядом с данными', function () {
    FileDB::putNew('posts/topic_1/1.md', 'body');
    assertFalse(is_file(STORAGE_PATH . '/posts/topic_1/1.md.lock'));
    assertTrue(is_dir(STORAGE_PATH . '/locks'));
    assertTrue(count(glob(STORAGE_PATH . '/locks/*.lock') ?: []) > 0);
});

test('withLock: реентерабельность вложенного захвата', function () {
    $r = FileDB::withLock('topics/1.json', static fn () => FileDB::withLock('topics/1.json', static fn () => 42));
    assertSame(42, $r);
});

test('rename + deleteDir: O(1)-перемещение в trash и рекурсивное удаление', function () {
    FileDB::putNew('posts/topic_9/1.md', 'x');
    assertTrue(FileDB::rename('posts/topic_9', 'trash/topic_9_ab'));
    assertFalse(is_dir(STORAGE_PATH . '/posts/topic_9'));
    assertTrue(is_file(STORAGE_PATH . '/trash/topic_9_ab/1.md'));
    assertTrue(FileDB::deleteDir('trash/topic_9_ab'));
    assertFalse(is_dir(STORAGE_PATH . '/trash/topic_9_ab'));
});