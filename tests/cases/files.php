<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\StorageGC;

/**
 * Контракт файлового помощника Files (этапы 5E-1…5E-3c).
 * Атомарность без мусора .tmp, запрет перезаписи putNew, валидация путей,
 * пул блокировок для бинарников и сайдкар для мьютекса темы, реентерабельность
 * withLock, O(1)-rename и рекурсивное удаление каталога. Реестр замков живёт
 * в Files (FileDB удалён на 5E-3c). Разовая вычистка legacy-кэша — StorageGC.
 */

test('files: put/get атомарны, мусорных .tmp нет', function () {
    Files::put('attachments/files/1.jpg', 'binary-data');
    assertSame('binary-data', Files::get('attachments/files/1.jpg'));
    assertSame([], glob(STORAGE_PATH . '/attachments/files/*.tmp') ?: []);
    assertSame([], glob(STORAGE_PATH . '/*.tmp') ?: []);
    assertSame(null, Files::get('attachments/files/404.jpg'));

    Files::put('attachments/files/1.jpg', 'replaced', false);
    assertSame('replaced', Files::get('attachments/files/1.jpg'), 'перезапись разрешена');
});

test('files: putNew не перезаписывает существующий файл', function () {
    Files::putNew('attachments/files/2.png', 'one');
    expectException(static fn () => Files::putNew('attachments/files/2.png', 'two'));
    assertSame('one', Files::get('attachments/files/2.png'));
});

test('files: валидация путей — .. и NUL запрещены', function () {
    expectException(static fn () => Files::get('../secret'), InvalidArgumentException::class);
    expectException(static fn () => Files::get("a\0b"), InvalidArgumentException::class);
    expectException(static fn () => Files::put('', 'x'), InvalidArgumentException::class);
    assertFalse(Files::deleteDir('..'), 'недопустимый каталог — false, не исключение');
    assertFalse(Files::deleteDir('нет-такого'));
});

test('files: бинарники берут замок из пула, а не сайдкар рядом с данными', function () {
    Files::putNew('attachments/files/3.jpg', 'x');
    assertFalse(is_file(STORAGE_PATH . '/attachments/files/3.jpg.lock'));
    assertTrue(is_dir(STORAGE_PATH . '/locks'));
    assertTrue(count(glob(STORAGE_PATH . '/locks/*.lock') ?: []) > 0, 'пул блокировок создан');
});

test('files: мьютекс темы остаётся сайдкаром и не создаёт файл данных', function () {
    $r = Files::withLock('topics/7.json', static fn (): int => 7);
    assertSame(7, $r);
    assertTrue(is_file(STORAGE_PATH . '/topics/7.json.lock'), 'сайдкар мьютекса темы');
    assertFalse(is_file(STORAGE_PATH . '/topics/7.json'), 'данных в файле нет');
});

test('files: withLock реентерабелен', function () {
    $r = Files::withLock('topics/1.json', static fn () => Files::withLock('topics/1.json', static fn () => 42));
    assertSame(42, $r);

    // После выхода замок свободен: повторный захват не зависает.
    assertSame(43, Files::withLock('topics/1.json', static fn (): int => 43));
});

test('files: rename переносит каталог в корзину, deleteDir вычищает рекурсивно', function () {
    Files::putNew('attachments/files/9.jpg', 'x');
    Files::putNew('attachments/files/9_thumb.jpg', 'y');
    assertTrue(Files::rename('attachments/files', 'trash/post_1_2/attachments'));
    assertFalse(is_dir(STORAGE_PATH . '/attachments/files'));
    assertTrue(is_file(STORAGE_PATH . '/trash/post_1_2/attachments/9.jpg'));
    assertTrue(is_file(STORAGE_PATH . '/trash/post_1_2/attachments/9_thumb.jpg'));

    Files::put('trash/post_1_2/attachments.json', '[]');
    assertTrue(Files::deleteDir('trash/post_1_2'));
    assertFalse(is_dir(STORAGE_PATH . '/trash/post_1_2'));
    assertFalse(Files::rename('trash/post_1_2', 'trash/again'), 'несуществующий путь — false');
});

test('files: правило пула — массовые leaf в пуле, мьютексы сайдкаром', function () {
    foreach ([
        'attachments/files/1.jpg' => true,
        'reactions/1.png' => true,
        'posts/topic_1/1.md' => true,
        'topics/1.json' => false,
        'trash/post_1_2/attachments/1.jpg' => false,
        'trash/post_1_2/attachments.json' => false,
    ] as $rel => $pooled) {
        assertSame($pooled, Files::isPooledLock(STORAGE_PATH . '/' . $rel), 'пул/сайдкар для ' . $rel);
    }
});

test('files: уборка файловой части — протухший .tmp и старая корзина', function () {
    Files::put('attachments/files/5.jpg', 'x');
    Files::put('attachments/files/stale.tmp', 'garbage');
    Files::put('attachments/files/fresh.tmp', 'garbage');
    touch(STORAGE_PATH . '/attachments/files/stale.tmp', time() - 2 * 86400);

    // Обход инкрементальный: курсор может потребовать несколько проходов.
    for ($i = 0; $i < 10 && is_file(STORAGE_PATH . '/attachments/files/stale.tmp'); $i++) {
        Files::gcTmp(true);
    }
    assertFalse(is_file(STORAGE_PATH . '/attachments/files/stale.tmp'), 'протухший .tmp убран');
    assertTrue(is_file(STORAGE_PATH . '/attachments/files/fresh.tmp'), 'свежий .tmp оставлен');
    assertTrue(is_file(STORAGE_PATH . '/attachments/files/5.jpg'), 'данные не задеты');

    Files::put('trash/post_1_2/attachments/1.jpg', 'x');
    Files::put('trash/post_3_4/attachments/2.jpg', 'y');
    touch(STORAGE_PATH . '/trash/post_1_2', time() - 8 * 86400);

    Files::gcTrash(true);
    assertFalse(is_dir(STORAGE_PATH . '/trash/post_1_2'), 'старая корзина убрана целиком');
    assertTrue(is_dir(STORAGE_PATH . '/trash/post_3_4'), 'свежая корзина осталась');
});

test('files: legacy-кэш вычищается один раз под маркером (StorageGC)', function () {
    Files::put('cache/b/shard.ser', 'legacy');
    Files::put('cache/render_1.v2.ser', 'legacy');
    Files::put('attachments/files/7.jpg', 'binary');

    StorageGC::run(true);
    assertFalse(is_dir(STORAGE_PATH . '/cache'), 'файловый кэш удалён');
    assertTrue(is_file(STORAGE_PATH . '/attachments/files/7.jpg'), 'бинарники вложений не задеты');
    assertTrue(Db::metaGet('legacy_cache_cleaned') !== null, 'маркер вычистки установлен');

    // Повторный проход идемпотентен и не падает.
    StorageGC::run(true);
    assertFalse(is_dir(STORAGE_PATH . '/cache'));
});

test('files: мьютексы сущностей не вычищаются как сироты (StorageGC)', function () {
    // Замок темы/отложенной живой и без файла данных (данные в БД).
    Files::withLock('topics/1.json', static fn (): int => 1);
    Files::withLock('scheduled/3.json', static fn (): int => 3);
    touch(STORAGE_PATH . '/topics/1.json.lock', time() - 8 * 86400);
    touch(STORAGE_PATH . '/scheduled/3.json.lock', time() - 8 * 86400);

    // Осиротевший сайдкар legacy-журнала: данные ушли в .bak, замок не нужен.
    Files::put('reports.jsonl', '');
    Files::rename('reports.jsonl', 'reports.jsonl.bak');
    touch(STORAGE_PATH . '/reports.jsonl.lock', time() - 8 * 86400);
    clearstatcache();

    for ($i = 0; $i < 10 && is_file(STORAGE_PATH . '/reports.jsonl.lock'); $i++) {
        StorageGC::run(true);
    }

    assertTrue(is_file(STORAGE_PATH . '/topics/1.json.lock'), 'мьютекс темы сохранён');
    assertTrue(is_file(STORAGE_PATH . '/scheduled/3.json.lock'), 'мьютекс отложенной сохранён');
    assertFalse(is_file(STORAGE_PATH . '/reports.jsonl.lock'), 'осиротевший сайдкар журнала убран');
});