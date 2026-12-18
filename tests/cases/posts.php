<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Gate;
use App\Core\Session;
use App\Core\View;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Role;
use App\Models\Settings;
use App\Models\User;

/**
 * Раздел «Сообщения»: настраиваемый лимит длины и окно редактирования.
 * Переиспользует adminDashLogin()/adminDashRender() из admindash.php и
 * authRequest() из authmodals.php (грузятся раньше по алфавиту).
 *
 * Этап 2A: роль создаётся в таблице roles через модель Role.
 * Лог модерации читается контрактом ModerationLog (таблица moderation_log).
 */

/** Вход под ролью с заданным уровнем post.edit (own/all). */
function postsLoginWithEdit(string $level): array
{
    Role::create('editor', 'Редактор', 1, array_merge(Gate::emptyPermissions(), [
        'post.create' => true, 'post.edit' => $level,
    ]));
    Gate::flush();

    $user = User::create('editor', 'editor@example.com', 'secret123');
    User::setRole((int)$user['id'], 'editor');
    $user = User::find((int)$user['id']);

    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
    setStatic(Auth::class, 'resolved', false);

    Session::start();
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['auth_stamp'] = (int)$user['password_changed_at'];
    $_SESSION['_token']     = 'test-token';

    return $user;
}

/** Запрос к контроллеру «Сообщения» в дочернем процессе. */
function postAdminRequest(array $post, array $user): array
{
    return authRequest([
        'controller' => 'posts',
        'action'     => 'update',
        'session'    => ['user_id' => (int)$user['id'], 'auth_stamp' => (int)$user['password_changed_at'], '_token' => 't'],
        'post'       => $post + ['_token' => 't'],
    ]);
}

test('сообщения: умолчания — лимит 20000, редактирование бессрочно', function () {
    assertSame(['max_length' => 20000, 'min_length' => 2, 'title_min_length' => 3, 'title_max_length' => 150, 'excerpt_length' => 600, 'edit_window' => 0], Settings::posts());
    assertSame(20000, Post::maxBody());
});

test('сообщения: сохранение и нормализация при чтении', function () {
    Settings::savePosts(['max_length' => 5000, 'edit_window' => 30]);
    assertSame(['max_length' => 5000, 'min_length' => 2, 'title_min_length' => 3, 'title_max_length' => 150, 'excerpt_length' => 600, 'edit_window' => 30], Settings::posts());
    assertSame(5000, Post::maxBody(), 'Post::maxBody берётся из настроек');

    // Испорченные значения не должны ломать форум: они зажимаются в границы.
    Settings::savePosts(['max_length' => 1, 'edit_window' => -5]);
    resetLocalSnapshots();
    $p = Settings::posts();
    assertSame(Settings::POST_MIN_MAX_LENGTH, $p['max_length']);
    assertSame(0, $p['edit_window']);
});

test('сообщения: раздел админки показывает обе настройки и форму', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    Settings::savePosts(['max_length' => 8000, 'edit_window' => 60]);
    $html = adminDashRender('/admin/posts', 'admin/posts', [
        'title'    => 'Сообщения',
        'settings' => Settings::posts(),
    ]);

    assertTrue(str_contains($html, 'Максимальный размер сообщения'), 'нет настройки размера');
    assertTrue(str_contains($html, 'Время для редактирования сообщения'), 'нет настройки окна');
    assertTrue(str_contains($html, 'name="max_length" value="8000"'), 'нет значения размера');
    assertTrue(str_contains($html, 'name="edit_window" value="60"'), 'нет значения окна');
    assertTrue(str_contains($html, 'action="' . url('/admin/posts') . '"'), 'нет формы');
    assertTrue(str_contains($html, 'name="_token"'), 'нет CSRF-токена');
});

test('сообщения: контроллер сохраняет настройки и пишет лог', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    $r = postAdminRequest(['max_length' => '12000', 'edit_window' => '45'], $user);
    if ($r === []) return;

    assertTrue(str_contains($r['flash']['success'][0] ?? '', 'сохранены'), 'нет flash успеха');
    resetLocalSnapshots();
    assertSame(['max_length' => 12000, 'min_length' => 2, 'title_min_length' => 3, 'title_max_length' => 150, 'excerpt_length' => 600, 'edit_window' => 45], Settings::posts());

    $actions = ModerationLog::actions();
    assertTrue(in_array('post.settings', $actions, true), 'нет записи в логе модерации');
});

test('сообщения: контроллер отклоняет выход за границы', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    $r = postAdminRequest(['max_length' => '5', 'edit_window' => '45'], $user);
    if ($r === []) return;

    assertTrue(str_contains($r['flash']['error'][0] ?? '', 'Максимальный размер сообщения'), 'нет ошибки о размере');
    resetLocalSnapshots();
    assertSame(20000, Settings::posts()['max_length'], 'размер не должен был сохраниться');

    $r2 = postAdminRequest(['max_length' => '12000', 'edit_window' => '-1'], $user);
    assertTrue(str_contains($r2['flash']['error'][0] ?? '', 'Время редактирования'), 'нет ошибки об окне');
});

test('сообщения: окно правки ограничивает своё сообщение, 0 — бессрочно', function () {
    $user = postsLoginWithEdit('own');
    $uid = (int)$user['id'];

    Settings::savePosts(['max_length' => 20000, 'edit_window' => 30]);
    assertTrue(can_edit_post($uid, time()), 'свежее своё сообщение можно править');
    assertFalse(can_edit_post($uid, time() - 31 * 60), 'после окна правка закрыта');

    Settings::savePosts(['max_length' => 20000, 'edit_window' => 0]);
    assertTrue(can_edit_post($uid, time() - 999999), '0 — бессрочно');
});

test('сообщения: право «Все» не ограничено окном правки', function () {
    $user = postsLoginWithEdit('all');
    $uid = (int)$user['id'];

    Settings::savePosts(['max_length' => 20000, 'edit_window' => 30]);
    assertTrue(can_edit_post($uid, time() - 999999), 'модератор правит своё старое сообщение');
    assertTrue(can_edit_post($uid + 999, time() - 999999), 'и чужое старое тоже');
});

test('сообщения: пункт «Изменить» в меню скрыт после окна правки', function () {
    $user = postsLoginWithEdit('own');
    $uid = (int)$user['id'];
    Settings::savePosts(['max_length' => 20000, 'edit_window' => 30]);

    $base = ['topicId' => 1, 'postId' => 1, 'authorId' => $uid, 'isFirst' => false, 'topicTitle' => 'Тема'];
    $fresh = View::partial('partials/post/menu', $base + ['createdAt' => time()]);
    assertTrue(str_contains($fresh, '/post/1/edit'), 'у свежего сообщения есть правка');

    $old = View::partial('partials/post/menu', $base + ['createdAt' => time() - 31 * 60]);
    assertFalse(str_contains($old, '/post/1/edit'), 'после окна пункта правки нет');
});

test('сообщения: крошки и ссылка раздела в категории «Форум»', function () {
    seedForum();
    assertSame(['Панель администрации', 'Сообщения'], array_column(\App\ViewModels\Breadcrumbs::build('/admin/posts'), 'title'));

    adminDashLogin(Gate::fullPermissions());
    $html = adminDashRender('/admin', 'admin/dashboard', ['title' => 'Сводка', 'cpu' => \App\Core\Profiler::today()]);
    assertTrue(str_contains($html, 'href="' . url('/admin/posts') . '"'), 'нет ссылки раздела на главной');
    assertTrue(str_contains($html, 'Сообщения'), 'нет названия раздела');
});

test('сообщения: новые лимиты — умолчания и нормализация', function () {
    $p = Settings::posts();
    assertSame(2, $p['min_length']);
    assertSame(3, $p['title_min_length']);
    assertSame(150, $p['title_max_length']);
    assertSame(600, $p['excerpt_length']);
    assertSame(2, Post::minBody());
    assertSame(600, Post::excerptLength());
    assertSame([3, 150], Post::titleLimits());

    // min_length не больше max_length; title_min не больше title_max.
    Settings::savePosts(['max_length' => 200, 'min_length' => 5000, 'title_min_length' => 900, 'title_max_length' => 100, 'excerpt_length' => 600, 'edit_window' => 0]);
    resetLocalSnapshots();
    $p = Settings::posts();
    assertTrue($p['min_length'] <= $p['max_length'], 'min_length зажат в max_length');
    assertTrue($p['title_min_length'] <= $p['title_max_length'], 'title_min зажат в title_max');
});

test('сообщения: контроллер сохраняет новые лимиты', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    $r = postAdminRequest([
        'max_length' => '20000', 'min_length' => '5',
        'title_min_length' => '5', 'title_max_length' => '200',
        'excerpt_length' => '400', 'edit_window' => '0',
    ], $user);
    if ($r === []) return;

    assertTrue(str_contains($r['flash']['success'][0] ?? '', 'сохранены'), 'нет flash успеха');
    resetLocalSnapshots();
    $p = Settings::posts();
    assertSame(5, $p['min_length']);
    assertSame(5, $p['title_min_length']);
    assertSame(200, $p['title_max_length']);
    assertSame(400, $p['excerpt_length']);
});

test('сообщения: контроллер отклоняет min больше max', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    $r = postAdminRequest([
        'max_length' => '100', 'min_length' => '500',
        'title_min_length' => '3', 'title_max_length' => '150',
        'excerpt_length' => '600', 'edit_window' => '0',
    ], $user);
    if ($r === []) return;

    $errs = implode(' ', $r['flash']['error'] ?? []);
    assertTrue(str_contains($errs, 'превышать максимальный'), 'нет ошибки min>max');
});

test('сообщения: контроллер отклоняет title_min больше title_max', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    $r = postAdminRequest([
        'max_length' => '20000', 'min_length' => '2',
        'title_min_length' => '200', 'title_max_length' => '100',
        'excerpt_length' => '600', 'edit_window' => '0',
    ], $user);
    if ($r === []) return;

    $errs = implode(' ', $r['flash']['error'] ?? []);
    assertTrue(str_contains($errs, 'Минимальная длина заголовка не может превышать'), 'нет ошибки title_min>title_max');
});

test('сообщения: длина превью берётся из настроек', function () {
    seedForum();
    $u = \App\Models\User::create('author', 'a@example.com', 'secret123');
    $t = \App\Models\Topic::create(1, (int)$u['id'], 'Тема');
    $long = str_repeat('слово ', 400);
    $p = Post::create((int)$t['id'], (int)$u['id'], $long);
    \App\Models\Topic::onNewPost((int)$t['id'], (int)$u['id'], (int)$p['id']);

    Settings::savePosts(['max_length' => 20000, 'min_length' => 2, 'title_min_length' => 3, 'title_max_length' => 150, 'excerpt_length' => 200, 'edit_window' => 0]);
    resetLocalSnapshots();
    $short = Post::excerpt((int)$t['id'], (int)$p['id']);

    Settings::savePosts(['max_length' => 20000, 'min_length' => 2, 'title_min_length' => 3, 'title_max_length' => 150, 'excerpt_length' => 600, 'edit_window' => 0]);
    resetLocalSnapshots();
    $longer = Post::excerpt((int)$t['id'], (int)$p['id']);

    assertTrue(mb_strlen($longer) > mb_strlen($short), 'большее excerpt_length даёт более длинное превью');
});