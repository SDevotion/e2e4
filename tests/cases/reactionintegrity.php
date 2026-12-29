<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Models\Reaction;

/**
 * Целостность картинки реакции: файл неизменяем, имя несёт хэш байтов.
 * Откат правки не должен портить ни строку, ни байты; повторная загрузка тех
 * же байтов не плодит файл; замена в ту же секунду меняет версию адреса.
 */

function reactionIntegrityUp(string $raw, string $ext = 'png'): array
{
    return ['ext' => $ext, 'size' => strlen($raw), 'width' => 1, 'height' => 1, 'raw' => $raw];
}

test('reactions: хэш в строке, версия в имени файла и в адресе', function () {
    $id = (int)Reaction::create('Иконка', 0, true, 1, reactionIntegrityUp('abc'))['id'];
    $r = Reaction::find($id);
    assertSame(hash('sha256', 'abc'), $r['hash'], 'хэш байтов в строке');
    assertSame(16, strlen(Reaction::version($r)));
    $rel = Reaction::rel($id, $r['ext'], $r['hash']);
    assertTrue(str_contains($rel, $id . '-' . Reaction::version($r) . '.png'), 'версия в имени файла');
    assertTrue(is_file(STORAGE_PATH . '/' . $rel));
    assertTrue(str_contains(Reaction::url($id, Reaction::version($r)), '?v=' . Reaction::version($r)));
});

test('reactions: откат правки не портит ни строку, ни байты', function () {
    $id = (int)Reaction::create('Иконка', 0, true, 1, reactionIntegrityUp('abc'))['id'];
    $before = Reaction::find($id);
    $oldRel = Reaction::rel($id, $before['ext'], $before['hash']);
    $newRel = Reaction::rel($id, 'png', hash('sha256', 'def'));
    assertTrue(is_file(STORAGE_PATH . '/' . $oldRel));

    // Транзакция правки падает намеренно: триггер отклоняет UPDATE строки.
    Db::pdo()->exec("CREATE TRIGGER fail_reaction_update BEFORE UPDATE ON reactions BEGIN SELECT RAISE(ABORT, 'test'); END");
    $r = Reaction::update($id, ['title' => 'Новое'], reactionIntegrityUp('def'));
    Db::pdo()->exec('DROP TRIGGER fail_reaction_update');

    assertFalse(!empty($r['ok']), 'правка отклонена');
    $after = Reaction::find($id);
    assertSame($before['title'], $after['title'], 'название прежнее');
    assertSame($before['hash'], $after['hash'], 'хэш прежний');
    assertSame($before['size'], $after['size'], 'размер прежний');
    assertSame($before['updated_at'], $after['updated_at'], 'версия прежняя');
    assertSame('abc', Files::get($oldRel), 'байты живого файла не тронуты');
    assertFalse(is_file(STORAGE_PATH . '/' . $newRel), 'новый файл убран как сирота');
});

test('reactions: замена байтов в ту же секунду меняет версию адреса', function () {
    $id = (int)Reaction::create('Иконка', 0, true, 1, reactionIntegrityUp('abc'))['id'];
    $v1 = Reaction::version(Reaction::find($id));
    $url1 = Reaction::url($id, $v1);

    Reaction::update($id, [], reactionIntegrityUp('def'));
    $r = Reaction::find($id);
    $v2 = Reaction::version($r);
    assertTrue($v1 !== $v2, 'версия от содержимого, а не от секунды');
    assertTrue(Reaction::url($id, $v2) !== $url1, 'адрес сменился');
    assertSame('def', Files::get(Reaction::rel($id, $r['ext'], $r['hash'])));
    assertFalse(is_file(STORAGE_PATH . '/' . Reaction::rel($id, 'png', $v1)), 'старый файл убран');
});

test('reactions: повторная загрузка тех же байтов не плодит файл', function () {
    $up = reactionIntegrityUp('abc');
    $id = (int)Reaction::create('Иконка', 0, true, 1, $up)['id'];
    $rel = Reaction::rel($id, 'png', hash('sha256', 'abc'));

    Reaction::update($id, ['title' => 'Другое'], $up);
    assertTrue(is_file(STORAGE_PATH . '/' . $rel), 'имя то же');
    assertSame(1, count(glob(STORAGE_PATH . '/reactions/' . $id . '*') ?: []), 'файл ровно один');
});