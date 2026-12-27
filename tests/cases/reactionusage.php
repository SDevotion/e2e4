<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Reaction;

/**
 * usageCounts(): счётчики использований каталога одним GROUP BY вместо
 * запроса на каждую реакцию (N+1). Карта id => число отметок; реакции без
 * отметок в карту не попадают (вызывающий подставляет 0). Семантика должна
 * совпадать с поштучным usageCount().
 *
 * Отметки здесь синтетические: проверяется агрегат post_reactions, и для
 * GROUP BY важна только структура строк, а не FK-целостность пользователей/
 * тем. Чтобы не зависеть от схемы users и не создавать пользователей ради
 * счётчика, FK на время вставок выключается и восстанавливается в finally.
 * Реакции — глобальные (owner_id NULL), пользователей не требуют.
 */

test('reactions: usageCounts совпадает с поштучным usageCount и считает отметки', function () {
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $rA = (int)Reaction::create('Альфа', 0, true, 1, $up)['id'];
    $rB = (int)Reaction::create('Бета', 0, true, 2, $up)['id'];
    $rC = (int)Reaction::create('Гамма', 0, true, 3, $up)['id']; // без отметок

    Db::pdo()->exec('PRAGMA foreign_keys = OFF');
    try {
        // A — две отметки, B — одна, C — ноль. PK (topic,post,user,reaction) уникален.
        Db::run('INSERT INTO post_reactions(topic_id, post_id, user_id, reaction_id, created_at) VALUES(?,?,?,?,?)', [1, 1, 1, $rA, time()]);
        Db::run('INSERT INTO post_reactions(topic_id, post_id, user_id, reaction_id, created_at) VALUES(?,?,?,?,?)', [1, 2, 2, $rA, time()]);
        Db::run('INSERT INTO post_reactions(topic_id, post_id, user_id, reaction_id, created_at) VALUES(?,?,?,?,?)', [1, 1, 2, $rB, time()]);

        $map = Reaction::usageCounts();
        assertSame(2, $map[$rA] ?? 0, 'A: две отметки');
        assertSame(1, $map[$rB] ?? 0, 'B: одна отметка');
        assertSame(0, $map[$rC] ?? 0, 'C: без отметок — 0 через ?? 0');
        assertFalse(isset($map[$rC]), 'реакции без отметок нет в карте');

        // Батч эквивалентен поштучному подсчёту для всего каталога.
        foreach (Reaction::catalog() as $r) {
            assertSame(Reaction::usageCount($r['id']), $map[$r['id']] ?? 0, 'расхождение для id ' . $r['id']);
        }
    } finally {
        Db::pdo()->exec('PRAGMA foreign_keys = ON');
    }
});

test('reactions: usageCounts пустого каталога — пустая карта', function () {
    assertSame([], Reaction::usageCounts());
});