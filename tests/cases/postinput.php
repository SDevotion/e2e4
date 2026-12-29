<?php
declare(strict_types=1);

use App\Models\Post;
use App\Models\Settings;
use App\Models\Topic;

/**
 * Характеризационные тесты общего пайплайна ввода сообщения (этап E.9).
 * Закрепляют ТЕКУЩЕЕ поведение ПЕРЕД выносом проверки текста и создания
 * сообщения в PostInput: порядок ошибок (заголовок → минимум → максимум),
 * состав old, РАЗНЫЕ политики обрезки тела (создание темы оставляет тело
 * целиком, ответ обрезает до лимита), проверка заголовка только у первого
 * сообщения, отказ в закрытой теме и успешные пути под блокировкой темы.
 *
 * Контроллеры завершают запрос через exit, поэтому вызовы идут ребёнком
 * (authRequest из authmodals.php); роль/пользователь — pollLogin из poll.php.
 * Оба файла грузятся раньше по алфавиту. Продакшн-код не меняется.
 */

/** Сессия для ребёнка: id и отметка пароля пользователя. */
function piSession(array $user): array
{
    return ['user_id' => (int)$user['id'], 'auth_stamp' => (int)$user['password_changed_at'], '_token' => 't'];
}

/** Тема с первым сообщением автора $userId. */
function piTopic(int $userId, string $title = 'Тема для ввода'): int
{
    $topic = Topic::create(1, $userId, $title);
    $id    = (int)$topic['id'];
    $post  = Post::create($id, $userId, 'Первое сообщение темы');
    Topic::onNewPost($id, $userId, (int)$post['id']);
    return $id;
}

test('ввод поста: создание темы — ошибки идут заголовок → минимум, old возвращается целиком', function () {
    seedForum();
    $user = pollLogin(['post.create' => true, 'topic.create' => true]);
    $r = authRequest([
        'controller' => 'topic', 'action' => 'store', 'args' => ['1'],
        'session' => piSession($user),
        'post' => ['title' => 'аб', 'body' => 'x', '_token' => 't'],
    ]);
    if ($r === []) return;

    assertSame('/section/1/new-topic', $r['redirect']);
    assertSame([
        'Заголовок: от 3 до 150 символов.',
        'Сообщение слишком короткое: минимум 2 символов.',
    ], $r['flash']['error'], 'порядок ошибок: заголовок, затем минимум');
    assertSame('аб', $r['old']['title']);
    assertSame('x', $r['old']['body']);
    assertSame('0', $r['old']['poll_enabled']);
    assertSame('0', $r['old']['schedule_enabled']);
    assertSame(0, Topic::countBySection(1), 'тема не создана');
});

test('ввод поста: создание темы — длинное тело НЕ обрезается в old', function () {
    seedForum();
    $user = pollLogin(['post.create' => true, 'topic.create' => true]);
    Settings::savePosts(['max_length' => 100]);
    resetLocalSnapshots();
    $body = str_repeat('я', 150);

    $r = authRequest([
        'controller' => 'topic', 'action' => 'store', 'args' => ['1'],
        'session' => piSession($user),
        'post' => ['title' => 'Заголовок темы', 'body' => $body, '_token' => 't'],
    ]);
    if ($r === []) return;

    assertSame(['Сообщение слишком длинное: максимум 100 символов.'], $r['flash']['error']);
    assertSame($body, $r['old']['body'], 'создание темы возвращает тело целиком');
    assertSame(150, mb_strlen($r['old']['body']));
    assertSame(0, Topic::countBySection(1));
});

test('ввод поста: ответ — короткое тело, old целиком и возврат к форме ответа', function () {
    seedForum();
    $user = pollLogin(['post.create' => true]);
    $id = piTopic((int)$user['id']);

    $r = authRequest([
        'controller' => 'topic', 'action' => 'reply', 'args' => [(string)$id],
        'session' => piSession($user),
        'post' => ['body' => 'x', '_token' => 't'],
    ]);
    if ($r === []) return;

    assertSame('/topic/' . $id . '?page=1#reply', $r['redirect']);
    assertSame(['Сообщение слишком короткое: минимум 2 символов.'], $r['flash']['error']);
    assertSame('x', $r['old']['body']);
    assertSame(1, Post::count($id), 'ответ не добавлен');
});

test('ввод поста: ответ — длинное тело ОБРЕЗАЕТСЯ в old до лимита', function () {
    seedForum();
    $user = pollLogin(['post.create' => true]);
    $id = piTopic((int)$user['id']);
    Settings::savePosts(['max_length' => 100]);
    resetLocalSnapshots();

    $r = authRequest([
        'controller' => 'topic', 'action' => 'reply', 'args' => [(string)$id],
        'session' => piSession($user),
        'post' => ['body' => str_repeat('я', 150), '_token' => 't'],
    ]);
    if ($r === []) return;

    assertSame(['Сообщение слишком длинное: максимум 100 символов.'], $r['flash']['error']);
    assertSame(str_repeat('я', 100), $r['old']['body'], 'ответ обрезает тело до лимита — отличие от создания темы');
    assertSame(1, Post::count($id));
});

test('ввод поста: закрытая тема отклоняет ответ до проверки тела', function () {
    seedForum();
    $user = pollLogin(['post.create' => true]);
    $id = piTopic((int)$user['id']);
    Topic::toggleFlag($id, 'is_closed');

    $r = authRequest([
        'controller' => 'topic', 'action' => 'reply', 'args' => [(string)$id],
        'session' => piSession($user),
        'post' => ['body' => 'x', '_token' => 't'],
    ]);
    if ($r === []) return;

    assertSame('/topic/' . $id, $r['redirect']);
    assertSame(['Тема закрыта для ответов.'], $r['flash']['error'], 'проверка тела не выполнялась');
    assertSame([], $r['old'], 'old не заполняется');
});

test('ввод поста: правка проверяет заголовок только у первого сообщения', function () {
    seedForum();
    $user = pollLogin(['post.create' => true, 'post.edit' => 'own']);
    $uid = (int)$user['id'];
    $id  = piTopic($uid);
    $reply = Post::create($id, $uid, 'Ответ автора');
    Topic::onNewPost($id, $uid, (int)$reply['id']);

    // Не первое сообщение: короткий заголовок игнорируется, правка проходит.
    $ok = authRequest([
        'controller' => 'post', 'action' => 'update', 'args' => [(string)$id, (string)$reply['id']],
        'session' => piSession($user),
        'post' => ['title' => 'аб', 'body' => 'Новый текст ответа', '_token' => 't'],
    ]);
    if ($ok === []) return;
    assertSame(['Сообщение изменено.'], $ok['flash']['success']);
    assertSame('Новый текст ответа', Post::find($id, (int)$reply['id'])['body']);
    assertSame('Тема для ввода', Topic::find($id)['title'], 'заголовок темы не тронут');

    // Первое сообщение: тот же заголовок даёт ошибку и возврат в форму правки.
    $bad = authRequest([
        'controller' => 'post', 'action' => 'update', 'args' => [(string)$id, '1'],
        'session' => piSession($user),
        'post' => ['title' => 'аб', 'body' => 'Новый текст лида', '_token' => 't'],
    ]);
    assertSame('/topic/' . $id . '/post/1/edit', $bad['redirect']);
    assertSame(['Заголовок: от 3 до 150 символов.'], $bad['flash']['error']);
    assertSame('аб', $bad['old']['title']);
    assertSame('Первое сообщение темы', Post::find($id, 1)['body'], 'тело не изменено');
});

test('ввод поста: успешное создание темы — сообщение и вложения под одной блокировкой', function () {
    seedForum();
    $user = pollLogin(['post.create' => true, 'topic.create' => true]);
    $r = authRequest([
        'controller' => 'topic', 'action' => 'store', 'args' => ['1'],
        'session' => piSession($user),
        'post' => ['title' => 'Новая тема форума', 'body' => 'Тело новой темы', '_token' => 't'],
    ]);
    if ($r === []) return;

    assertSame(1, Topic::countBySection(1));
    $topic = Topic::forSection(1, 1)['items'][0];
    $id = (int)$topic['id'];
    assertSame('/topic/' . $id, $r['redirect']);
    assertSame(['Тема создана.'], $r['flash']['success']);
    assertSame(1, Post::count($id));
    assertSame('Тело новой темы', Post::first($id)['body']);
    assertSame(1, (int)$topic['posts_count']);
});

test('ввод поста: успешный ответ ведёт на своё сообщение', function () {
    seedForum();
    $user = pollLogin(['post.create' => true]);
    $id = piTopic((int)$user['id']);

    $r = authRequest([
        'controller' => 'topic', 'action' => 'reply', 'args' => [(string)$id],
        'session' => piSession($user),
        'post' => ['body' => 'Ответ форума', '_token' => 't'],
    ]);
    if ($r === []) return;

    assertSame(['Сообщение добавлено.'], $r['flash']['success']);
    assertSame('/topic/' . $id . '?page=1#post-2', $r['redirect']);
    assertSame(2, Post::count($id));
    assertSame('Ответ форума', Post::find($id, 2)['body']);
    assertSame(2, (int)Topic::find($id)['posts_count']);
});