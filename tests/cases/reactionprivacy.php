<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Gate;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Role;
use App\Models\Topic;

/**
 * Приватность реакции = обнаружение и использование, а не картинка.
 * Чужая приватная не попадает в пикер (ни значком, ни замком), поставить её
 * нельзя. Иконка и название уже стоящей отметки не подменяются: иначе чипы
 * превратились бы в битые img, а состав отметок приватность не меняет.
 *
 * Право reaction.personal gates и свои: без него собственная личная реакция
 * не попадает в пикер и не ставится (usableBy), с правом — попадает.
 */

function reactionPrivacyUser(string $name): int
{
    Db::run(
        'INSERT INTO users(username, name_key, email, email_key, password_hash, created_at) VALUES(?,?,?,?,?,?)',
        [$name, $name, $name . '@example.com', $name . '@example.com', 'x', time()]
    );
    return (int)Db::pdo()->lastInsertId();
}

function reactionPrivacyUp(): array
{
    return ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
}

/** Право reaction.personal владельцу: роль + назначение (Gate читает roles). */
function reactionPrivacyPersonal(int $uid): void
{
    Role::create('rppersonal', 'Личные реакции', 1, ['reaction.personal' => true]);
    Db::run('UPDATE users SET role = ? WHERE id = ?', ['rppersonal', $uid]);
}

/** Отзыв права: роль без reaction.personal (несуществующая роль = прав нет). */
function reactionPrivacyRevoke(int $uid): void
{
    Db::run('UPDATE users SET role = ? WHERE id = ?', ['user', $uid]);
    Gate::flush();
}

test('reactions: чужая приватная в пикер не попадает, своя — попадает', function () {
    $owner = reactionPrivacyUser('rp1');
    $other = reactionPrivacyUser('rp2');
    $id = (int)Reaction::create('Тайная', $owner, false, 0, reactionPrivacyUp())['id'];

    reactionPrivacyPersonal($owner);
    Reaction::flush();
    assertTrue(in_array($id, array_column(Reaction::availableFor($owner), 'id'), true), 'автор с правом видит свою приватную');

    Reaction::flush();
    assertFalse(in_array($id, array_column(Reaction::availableFor($other), 'id'), true), 'чужому приватная не показывается');

    Reaction::flush();
    assertFalse(in_array($id, array_column(Reaction::availableFor(0), 'id'), true), 'гостю приватная не показывается');

    // Отзыв права: своя личная исчезает из пикера (использовать её тоже нельзя).
    reactionPrivacyRevoke($owner);
    Reaction::flush();
    assertFalse(in_array($id, array_column(Reaction::availableFor($owner), 'id'), true), 'после отзыва права своей приватной в пикере нет');
});

test('reactions: публичные чужие и глобальные в пикере остаются, замков нет', function () {
    $owner = reactionPrivacyUser('rp3');
    $other = reactionPrivacyUser('rp4');
    $up = reactionPrivacyUp();
    $pub = (int)Reaction::create('Открытая', $owner, true, 0, $up)['id'];
    $glob = (int)Reaction::create('Общая', 0, true, 1, $up)['id'];
    Reaction::create('Тайная', $owner, false, 0, $up);

    Reaction::flush();
    $picker = Reaction::availableFor($other);
    $ids = array_column($picker, 'id');
    assertTrue(in_array($pub, $ids, true), 'публичная чужая видна');
    assertTrue(in_array($glob, $ids, true), 'глобальная видна');
    assertSame(2, count($ids), 'приватной в списке нет');
    foreach ($picker as $item) {
        assertFalse(array_key_exists('locked', $item), 'флаг замка из пикера убран');
    }
    assertSame('Открытая', array_column($picker, null, 'id')[$pub]['title'], 'название публичной настоящее');
});

test('reactions: иконка и название стоящей приватной отметки не подменяются', function () {
    seedForum();
    $owner = reactionPrivacyUser('rp5');
    $tid = (int)Topic::create(1, $owner, 'Тема')['id'];
    $pid = (int)Post::create($tid, $owner, 'тело')['id'];
    $id = (int)Reaction::create('Тайная', $owner, false, 0, reactionPrivacyUp())['id'];
    Reaction::toggle($tid, $pid, $owner, $id);

    $items = array_column(Reaction::itemsFresh($tid, $pid), null, 'id');
    assertTrue(isset($items[$id]), 'отметка приватной осталась');
    assertSame('Тайная', $items[$id]['title'], 'название настоящее, не заглушка');
    assertTrue(str_contains($items[$id]['url'], '/reaction/' . $id . '/file'), 'адрес настоящей иконки');
    assertSame(1, $items[$id]['count'], 'счётчик не изменён');
});

test('reactions: поставить чужую приватную нельзя, свою — только с правом', function () {
    $owner = reactionPrivacyUser('rp6');
    $other = reactionPrivacyUser('rp7');
    $r = Reaction::find((int)Reaction::create('Тайная', $owner, false, 0, reactionPrivacyUp())['id']);

    reactionPrivacyPersonal($owner);
    assertTrue(Reaction::usableBy($r, $owner), 'автор с правом может использовать');
    assertFalse(Reaction::usableBy($r, $other), 'чужой не может');
    assertFalse(Reaction::usableBy($r, 0), 'гость не может');

    reactionPrivacyRevoke($owner);
    assertFalse(Reaction::usableBy($r, $owner), 'после отзыва права свою использовать нельзя');
});