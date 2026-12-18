<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\ContentVersion;
use App\Core\Db;
use App\Core\Gate;
use App\Core\RenderCache;
use App\Core\Session;
use App\Core\ViewCounter;
use App\Models\Post;
use App\Models\Reads;
use App\Models\Role;
use App\Models\Topic;
use App\Models\User;

/**
 * Глобальная версия публичного контента (ContentVersion) в эпоху SQLite:
 * просмотры и метки прочитанного пишутся в БД напрямую и версию НЕ бампают;
 * запись темы/сообщения — бампает; кэш рендера восстановимый и версию не меняет.
 */

test('ContentVersion: бамп дедуплицируется в пределах процесса', function () {
    $v0 = ContentVersion::get();
    ContentVersion::bump();
    $v1 = ContentVersion::get();
    assertSame($v0 + 1, $v1);
    ContentVersion::bump();
    assertSame($v1, ContentVersion::get());
});

test('ContentVersion: просмотры НЕ инвалидируют публичный кэш', function () {
    $v0 = ContentVersion::get();
    ViewCounter::ping(1);
    ViewCounter::ping(1);
    assertSame(2, ViewCounter::get(1), 'счётчик растёт');
    setStatic(ContentVersion::class, 'cached', null);
    assertSame($v0, ContentVersion::get());
});

test('ContentVersion: метки прочитанного НЕ инвалидируют публичный кэш', function () {
    $v0 = ContentVersion::get();
    Reads::mark(1, 5, 9);
    assertSame(9, Reads::watermark(1, 5), 'метка записана');
    setStatic(ContentVersion::class, 'cached', null);
    assertSame($v0, ContentVersion::get());
});

test('ContentVersion: запись темы инвалидирует кэш', function () {
    seedForum();
    $v0 = ContentVersion::get();
    Topic::create(1, 10, 'Тема');
    setStatic(ContentVersion::class, 'cached', null);
    assertTrue(ContentVersion::get() > $v0);
});

test('ContentVersion: кэш рендера не меняет версию', function () {
    seedForum();
    Role::create('member', 'Участник', 1, ['attachment.view' => true]);
    Gate::flush();
    $u = User::create('author', 'a@example.com', 'secret123');
    User::setRole((int)$u['id'], 'member');
    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
    setStatic(Auth::class, 'resolved', false);
    Session::start();
    $_SESSION['user_id']    = (int)$u['id'];
    $_SESSION['auth_stamp'] = (int)$u['password_changed_at'];
    $t = Topic::create(1, (int)$u['id'], 'Тема');
    $p = Post::create((int)$t['id'], (int)$u['id'], 'тело');

    setStatic(ContentVersion::class, 'bumped', false);
    $v0 = ContentVersion::get();
    RenderCache::render((int)$t['id'], (int)$p['id'], 'тело');
    RenderCache::flush((int)$t['id']);
    setStatic(ContentVersion::class, 'cached', null);
    assertSame($v0, ContentVersion::get());
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ?', [(int)$t['id']]), 'кэш записан');
});