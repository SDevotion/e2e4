<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Db;
use App\Core\Gate;
use App\Core\RenderCache;
use App\Core\Session;
use App\Models\Post;
use App\Models\Role;
use App\Models\Topic;
use App\Models\User;

/**
 * Кэш рендера в таблице render_cache (этап 3C-3): строка на сообщение,
 * content-addressed по хэшу тела (правка → перерендер только этого сообщения),
 * тёплая страница не гоняет Markdown заново. Файлов cache/render_*.ser больше нет.
 *
 * Смотрящий должен иметь право attachment.view: гостевой/безправный рендер
 * role-dependent и намеренно не кэшируется (RenderCache::hideAttachments).
 *
 * GC вызывается из flush() случайно (1/50), поэтому в тестах он вызывается
 * напрямую — иначе ветка уборки сирот и давних строк не покрыта вовсе.
 */
function rcSetup(): array
{
    seedForum();
    Role::create('member', 'Участник', 1, ['attachment.view' => true]);
    Gate::flush();

    $u = User::create('author', 'a@example.com', 'secret123');
    User::setRole((int)$u['id'], 'member');

    // Per-request мемоизация Auth переживает resetState между тестами.
    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
    setStatic(Auth::class, 'resolved', false);

    Session::start();
    $_SESSION['user_id']    = (int)$u['id'];
    $_SESSION['auth_stamp'] = (int)$u['password_changed_at'];

    $t = Topic::create(1, (int)$u['id'], 'Тема');
    return [(int)$u['id'], (int)$t['id']];
}

test('рендер-кэш: page создаёт строки на тему и кэширует HTML', function () {
    [$uid, $tid] = rcSetup();
    Post::create($tid, $uid, '**привет**');
    Post::create($tid, $uid, 'второе');
    Post::page($tid, 1);

    assertSame(2, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ?', [$tid]), 'строка на сообщение');
    $html = (string)Db::scalar('SELECT html FROM render_cache WHERE topic_id = ? AND post_id = ?', [$tid, 1]);
    assertTrue(str_contains($html, '<strong>привет</strong>'));
    assertSame([], glob(STORAGE_PATH . '/cache/render_*.ser') ?: [], 'файлов кэша рендера нет');
});

test('рендер-кэш: правка тела перерендеривает только это сообщение', function () {
    [$uid, $tid] = rcSetup();
    $p = Post::create($tid, $uid, 'старое');
    $pid = (int)$p['id'];

    Post::page($tid, 1);
    $before = (string)Db::scalar('SELECT body_hash FROM render_cache WHERE topic_id = ? AND post_id = ?', [$tid, $pid]);

    Post::updateBody($tid, $pid, $uid, 'новое **тело**');
    Post::page($tid, 1);
    $row = Db::row('SELECT body_hash, html FROM render_cache WHERE topic_id = ? AND post_id = ?', [$tid, $pid]);

    assertTrue($row['body_hash'] !== $before, 'хэш тела изменился');
    assertTrue(str_contains((string)$row['html'], '<strong>тело</strong>'));
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ?', [$tid]), 'строка не размножилась');
});

test('рендер-кэш: тёплый рендер отдаёт тот же HTML', function () {
    [$uid, $tid] = rcSetup();
    Post::create($tid, $uid, '# Заголовок');
    $h1 = Post::rendered($tid, 1);
    $h2 = Post::rendered($tid, 1);
    assertSame($h1, $h2);
    assertTrue(str_contains($h1, '<h1>Заголовок</h1>'));
});

test('рендер-кэш: превью не переносится на новое тело', function () {
    [$uid, $tid] = rcSetup();
    $p = Post::create($tid, $uid, 'старое превью');
    $pid = (int)$p['id'];

    $e1 = Post::excerpt($tid, $pid);
    assertTrue(str_contains($e1, 'старое превью'));

    Post::updateBody($tid, $pid, $uid, 'новое превью');
    resetLocalSnapshots();
    $e2 = Post::excerpt($tid, $pid);

    assertTrue(str_contains($e2, 'новое превью'), 'превью пересчитано');
    assertFalse(str_contains($e2, 'старое превью'), 'старое превью не должно остаться');
    $limit = (int)Db::scalar('SELECT excerpt_limit FROM render_cache WHERE topic_id = ? AND post_id = ?', [$tid, $pid]);
    assertTrue($limit > 0, 'лимит превью сохранён');
});

test('рендер-кэш: GC убирает строки удалённых сообщений и тем', function () {
    [$uid, $tid] = rcSetup();
    $a = Post::create($tid, $uid, 'первое');
    $b = Post::create($tid, $uid, 'второе');
    Post::page($tid, 1);
    assertSame(2, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ?', [$tid]));

    Post::delete($tid, (int)$b['id']);
    RenderCache::gc();

    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ?', [$tid]), 'сирота убрана');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ? AND post_id = ?', [$tid, (int)$a['id']]));
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ? AND post_id = ?', [$tid, (int)$b['id']]));

    Topic::delete($tid);
    RenderCache::gc();
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ?', [$tid]), 'после удаления темы кэш пуст');
});

test('рендер-кэш: GC убирает давние неиспользуемые строки', function () {
    [$uid, $tid] = rcSetup();
    Post::create($tid, $uid, 'текст');
    Post::page($tid, 1);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ?', [$tid]));

    // Строка старше 7 суток — восстановимый кэш не держим вечно.
    Db::run('UPDATE render_cache SET updated_at = ? WHERE topic_id = ?', [time() - 8 * 86400, $tid]);
    RenderCache::gc();
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM render_cache WHERE topic_id = ?', [$tid]));

    // И кэш прозрачно пересобирается заново.
    resetLocalSnapshots();
    assertTrue(str_contains(Post::rendered($tid, 1), 'текст'));
});