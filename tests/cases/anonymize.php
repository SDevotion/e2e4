<?php
declare(strict_types=1);

use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Анонимизация аккаунта (шаг 3): контент остаётся, личные данные обезличены,
 * аккаунт заблокирован; индексы name/email переставлены корректно.
 */

function anSetup(): array
{
    seedForum();
    $u = User::create('spammer', 'spammer@example.com', 'secret123');
    $t = Topic::create(1, (int)$u['id'], 'Тема спамера');
    Post::create((int)$t['id'], (int)$u['id'], 'сообщение спамера');
    return $u;
}

test('анонимизация: контент и счётчики остаются, PII стёрты, аккаунт заблокирован', function () {
    $u = anSetup();
    $id = (int)$u['id'];
    assertTrue(User::anonymize($id));

    $fresh = User::find($id);
    assertTrue(!empty($fresh['anonymized']), 'флаг анонимизации');
    assertTrue(!empty($fresh['is_blocked']), 'заблокирован');
    assertSame('Удалённый пользователь #' . $id, $fresh['username']);
    assertSame('', $fresh['about']);
    assertSame('', $fresh['location']);
    assertSame('', $fresh['website']);
    assertFalse(password_verify('secret123', $fresh['password_hash']), 'пароль перегенерирован');
    assertSame(1, (int)$fresh['topics_count'], 'счётчик тем сохранён');
    assertSame(1, (int)$fresh['posts_count'], 'счётчик сообщений сохранён');

    // контент на месте
    $topics = Topic::liveIndex();
    assertTrue(isset($topics[1]), 'тема осталась');
    assertSame(1, Post::count(1), 'сообщение осталось');
});

test('анонимизация: индексы name/email переставлены, старые ключи не находят', function () {
    $u = anSetup();
    $id = (int)$u['id'];
    User::anonymize($id);

    assertTrue(User::findByName('Удалённый пользователь #' . $id) !== null, 'новое имя находится');
    assertTrue(User::findByName('spammer') === null, 'старое имя не находится');
    assertTrue(User::findByEmail('spammer@example.com') === null, 'старая почта не находится');
    assertTrue(User::findByEmail('anonymized-' . $id) !== null, 'новая почта-заглушка находится');
});

test('анонимизация: идемпотентна', function () {
    $u = anSetup();
    $id = (int)$u['id'];
    assertTrue(User::anonymize($id));
    assertTrue(User::anonymize($id), 'повторный вызов — true');
    assertTrue(User::findByName('Удалённый пользователь #' . $id) !== null);
});

test('анонимизация: вход невозможен (blocked)', function () {
    $u = anSetup();
    User::anonymize((int)$u['id']);
    $fresh = User::find((int)$u['id']);
    // Auth::user() отбрасывает заблокированных; проверяем признак напрямую
    assertTrue(!empty($fresh['is_blocked']));
});

test('анонимизация: несуществующий аккаунт — false', function () {
    assertFalse(User::anonymize(99999));
});