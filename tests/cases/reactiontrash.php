<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Topic;

/**
 * Отметки реакций переживают мягкое удаление сообщения.
 *
 * post_reactions висит на FK к posts: DELETE FROM posts снимает отметки
 * каскадом. Без снапшота в строке корзины (trash_posts.reactions, миграция 27)
 * восстановление возвращало бы тело и вложения, но реакции терялись молча —
 * корзина была бы обратимой лишь наполовину.
 *
 * Отметки, чьи автор или реакция удалены за время хранения, при восстановлении
 * пропускаются: INSERT OR IGNORE чужие FK-нарушения не гасит, поэтому живость
 * проверяется заранее.
 */

/** Пользователь с валидными FK: NOT NULL без дефолта — см. миграцию 4. */
function reactionTrashUser(string $name): int
{
    Db::run(
        'INSERT INTO users(username, name_key, email, email_key, password_hash, created_at) VALUES(?,?,?,?,?,?)',
        [$name, $name, $name . '@example.com', $name . '@example.com', 'x', time()]
    );
    return (int)Db::pdo()->lastInsertId();
}

/**
 * Тема, два сообщения одного автора, две глобальные реакции.
 * @return array{0:int,1:int,2:int,3:int,4:int,5:int} tid, p1, p2, u1, rA, rB
 */
function reactionTrashSetup(): array
{
    seedForum();
    $u1 = reactionTrashUser('rtr1');
    $tid = (int)Topic::create(1, $u1, 'Тема')['id'];
    $p1 = (int)Post::create($tid, $u1, 'первое')['id'];
    $p2 = (int)Post::create($tid, $u1, 'второе')['id'];
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $rA = (int)Reaction::create('Альфа', 0, true, 1, $up)['id'];
    $rB = (int)Reaction::create('Бета', 0, true, 2, $up)['id'];
    return [$tid, $p1, $p2, $u1, $rA, $rB];
}

test('reactions: удаление снапшотит отметки, восстановление возвращает их', function () {
    [$tid, $p1, $p2, $u1, $rA, $rB] = reactionTrashSetup();
    $u2 = reactionTrashUser('rtr2');
    assertSame(true, Reaction::toggle($tid, $p2, $u1, $rA));
    assertSame(true, Reaction::toggle($tid, $p2, $u2, $rB));
    $stamp = (int)Db::scalar('SELECT created_at FROM post_reactions WHERE topic_id = ? AND post_id = ? AND user_id = ?', [$tid, $p2, $u1]);

    assertTrue(Post::delete($tid, $p2), 'сообщение удалено');
    // FK-каскад снял живые отметки...
    assertSame(0, Reaction::usageCount($rA), 'каскад снял отметки');
    assertSame(0, Reaction::usageCount($rB));
    // ...но снапшот лёг в строку корзины.
    $snap = json_decode((string)Db::scalar('SELECT reactions FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$tid, $p2]), true);
    assertSame(2, count($snap), 'в снапшоте две отметки');

    assertTrue(Post::restore($tid, $p2) !== null, 'сообщение восстановлено');
    assertTrue(Reaction::markExists($tid, $p2, $u1, $rA), 'отметка первого автора вернулась');
    assertTrue(Reaction::markExists($tid, $p2, $u2, $rB), 'отметка второго автора вернулась');
    assertSame(1, Reaction::usageCount($rA));
    assertSame(1, Reaction::usageCount($rB));
    assertSame($stamp, (int)Db::scalar('SELECT created_at FROM post_reactions WHERE topic_id = ? AND post_id = ? AND user_id = ?', [$tid, $p2, $u1]), 'момент постановки сохранён');
});

test('reactions: реакция удалена из каталога — её отметка при восстановлении пропускается', function () {
    [$tid, $p1, $p2, $u1, $rA, $rB] = reactionTrashSetup();
    Reaction::toggle($tid, $p2, $u1, $rA);
    Reaction::toggle($tid, $p2, $u1, $rB);
    Post::delete($tid, $p2);

    Reaction::delete($rB); // каталог почистили, пока сообщение в корзине
    assertTrue(Post::restore($tid, $p2) !== null);
    assertTrue(Reaction::markExists($tid, $p2, $u1, $rA), 'живая реакция вернулась');
    assertFalse(Reaction::markExists($tid, $p2, $u1, $rB), 'удалённая реакция не воскрешена');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM post_reactions WHERE topic_id = ? AND post_id = ?', [$tid, $p2]));
});

test('reactions: автор отметки удалён — его отметка при восстановлении пропускается', function () {
    [$tid, $p1, $p2, $u1, $rA, $rB] = reactionTrashSetup();
    $u2 = reactionTrashUser('rtr3');
    Reaction::toggle($tid, $p2, $u1, $rA);
    Reaction::toggle($tid, $p2, $u2, $rA);
    Post::delete($tid, $p2);

    Db::run('DELETE FROM users WHERE id = ?', [$u2]); // аккаунт удалён
    assertTrue(Post::restore($tid, $p2) !== null);
    assertTrue(Reaction::markExists($tid, $p2, $u1, $rA), 'отметка живого автора вернулась');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM post_reactions WHERE topic_id = ? AND post_id = ?', [$tid, $p2]), 'отметка удалённого автора пропущена');
});

test('reactions: окончательная уборка корзины снимает снапшот вместе со строкой', function () {
    [$tid, $p1, $p2, $u1, $rA, $rB] = reactionTrashSetup();
    Reaction::toggle($tid, $p2, $u1, $rA);
    Post::delete($tid, $p2);
    Db::run('UPDATE trash_posts SET deleted_at = ? WHERE topic_id = ? AND post_id = ?', [time() - 8 * 86400, $tid, $p2]);

    assertTrue(Post::gcTrash() > 0, 'просроченная запись убрана');
    assertSame(null, Db::scalar('SELECT reactions FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$tid, $p2]), 'снапшота больше нет');
    assertSame(null, Post::restore($tid, $p2), 'восстановление невозможно');
    assertSame(0, Reaction::usageCount($rA), 'отметки не воскрешены');
});

test('reactions: deleteMany снапшотит отметки каждого сообщения', function () {
    [$tid, $p1, $p2, $u1, $rA, $rB] = reactionTrashSetup();
    Reaction::toggle($tid, $p1, $u1, $rA);
    Reaction::toggle($tid, $p2, $u1, $rB);

    assertSame(2, Post::deleteMany($tid, [$p1, $p2], $u1), 'оба сообщения в корзине');
    assertSame(0, Reaction::usageCount($rA));
    assertSame(0, Reaction::usageCount($rB));

    assertTrue(Post::restore($tid, $p1) !== null);
    assertTrue(Post::restore($tid, $p2) !== null);
    assertTrue(Reaction::markExists($tid, $p1, $u1, $rA), 'отметка первого сообщения вернулась');
    assertTrue(Reaction::markExists($tid, $p2, $u1, $rB), 'отметка второго сообщения вернулась');
});

test('reactions: сообщение без отметок снапшотит пустой список и восстанавливается', function () {
    [$tid, $p1, $p2, $u1, $rA, $rB] = reactionTrashSetup();
    Post::delete($tid, $p2);
    assertSame('[]', (string)Db::scalar('SELECT reactions FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$tid, $p2]));
    assertTrue(Post::restore($tid, $p2) !== null);
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM post_reactions WHERE topic_id = ? AND post_id = ?', [$tid, $p2]));
});