<?php
declare(strict_types=1);

use App\Core\Files;
use App\Core\Lock;
use App\Models\Reaction;

/**
 * Файловый жизненный цикл реакций: уборка сирот и правило замков.
 *
 * gcFiles судит ТОЛЬКО по живости id: файл живого id не трогает (гонка записи
 * при создании/замене), посторонние имена вне шаблона {id}.{ext} — не его
 * забота. Уборка теперь идёт в cron (неконтролируемо), поэтому поведение
 * закреплено тестами, а не комментарием в модели.
 *
 * Замок картинки — слот пула (RANK_LEAF), а не сайдкар рядом с файлом:
 * сайдкар копился бы вечно (Lock не делает unlink, StorageGC такие пути не
 * знает) и получал бы ранг сущности вместо leaf.
 *
 * Пользователи здесь не нужны: реакции глобальные (owner_id NULL), отметки
 * не создаются — тест не зависит от схемы users.
 */

test('reactions: gcFiles убирает файл без строки и бережёт живой', function () {
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $id = (int)Reaction::create('Иконка', 0, true, 1, $up)['id'];
    $live = STORAGE_PATH . '/reactions/' . $id . '.png';
    assertTrue(is_file($live), 'файл создан вместе со строкой');

    Files::put('reactions/999999.png', 'orphan');
    assertSame(1, Reaction::gcFiles(), 'убран ровно один сирота');
    assertFalse(is_file(STORAGE_PATH . '/reactions/999999.png'), 'сирота удалён');
    assertTrue(is_file($live), 'файл живой реакции не тронут');
});

test('reactions: gcFiles не трогает живое id с другим расширением и посторонние имена', function () {
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $id = (int)Reaction::create('Иконка', 0, true, 1, $up)['id'];

    // Другое расширение того же живого id: gcFiles судит по id, не по ext.
    Files::put('reactions/' . $id . '.webp', 'stage');
    // Постороннее имя вне шаблона {id}.{ext} — не забота gcFiles.
    Files::put('reactions/garbage.txt', 'x');

    assertSame(0, Reaction::gcFiles(), 'сирот нет — ничего не удалено');
    assertTrue(is_file(STORAGE_PATH . '/reactions/' . $id . '.png'));
    assertTrue(is_file(STORAGE_PATH . '/reactions/' . $id . '.webp'), 'живой id не трогаем');
    assertTrue(is_file(STORAGE_PATH . '/reactions/garbage.txt'), 'постороннее имя вне шаблона');
});

test('reactions: gcFiles без каталога — ноль и каталог не создаётся', function () {
    assertFalse(is_dir(STORAGE_PATH . '/reactions'));
    assertSame(0, Reaction::gcFiles());
    assertFalse(is_dir(STORAGE_PATH . '/reactions'), 'скан не создаёт каталог');
});

test('reactions: замок картинки — слот пула с рангом leaf, не сайдкар', function () {
    $file = STORAGE_PATH . '/reactions/1.png';
    assertTrue(Files::isPooledLock($file), 'картинка блокируется из пула');

    $slot = STORAGE_PATH . '/locks/' . substr(sha1($file), 0, 2) . '.lock';
    assertSame(Lock::RANK_LEAF, Lock::rankOf($slot), 'слот пула — внутренний ранг');

    Files::put('reactions/1.png', 'x');
    assertFalse(is_file(STORAGE_PATH . '/reactions/1.png.lock'), 'сайдкар рядом с картинкой не создаётся');
});

test('reactions: delete убирает строку и файл', function () {
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $id = (int)Reaction::create('Иконка', 0, true, 1, $up)['id'];
    $path = STORAGE_PATH . '/reactions/' . $id . '.png';
    assertTrue(is_file($path));

    $r = Reaction::delete($id);
    assertTrue(!empty($r['ok']), 'удаление успешно');
    assertSame(0, $r['removed'], 'отметок не было');
    assertSame(null, Reaction::find($id), 'строки нет');
    assertFalse(is_file($path), 'файл удалён после коммита');
});

test('reactions: update со сменой расширения убирает старый файл', function () {
    $up  = ['ext' => 'png',  'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $new = ['ext' => 'webp', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'def'];
    $id = (int)Reaction::create('Иконка', 0, true, 1, $up)['id'];

    $r = Reaction::update($id, ['title' => 'Новое'], $new);
    assertTrue(!empty($r['ok']), 'правка успешна');
    assertSame('webp', Reaction::find($id)['ext'], 'расширение обновлено');
    assertTrue(is_file(STORAGE_PATH . '/reactions/' . $id . '.webp'), 'новый файл на месте');
    assertFalse(is_file(STORAGE_PATH . '/reactions/' . $id . '.png'), 'старый файл убран');
});