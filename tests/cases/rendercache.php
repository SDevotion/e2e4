<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Core\Gate;
use App\Core\RenderCache;
use App\Core\Session;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Кэш рендера: один файл на тему, content-addressed (правка тела → перерендер
 * только этого сообщения), тёплая страница не гоняет Markdown заново.
 *
 * Смотрящий должен иметь право attachment.view: гостевой/безправный рендер
 * role-dependent и намеренно не кэшируется (RenderCache::hideAttachments).
 */

function rcSetup(): array
{
    seedForum();
    FileDB::insert('roles', [
        'name'        => 'member',
        'label'       => 'Участник',
        'position'    => 1,
        'permissions' => ['attachment.view' => true],
    ]);
    Gate::flush();

    $u = User::create('author', 'a@example.com', 'secret123');
    FileDB::mutate('users/' . (int)$u['id'], static function (array &$d): void {
        $d['role'] = 'member';
    });

    Session::start();
    $_SESSION['user_id']    = (int)$u['id'];
    $_SESSION['auth_stamp'] = (int)$u['password_changed_at'];

    $t = Topic::create(1, (int)$u['id'], 'Тема');
    return [(int)$u['id'], (int)$t['id']];
}

test('рендер-кэш: page создаёт один файл на тему и кэширует HTML', function () {
    [$uid, $tid] = rcSetup();
    Post::create($tid, $uid, '**привет**');
    Post::create($tid, $uid, 'второе');
    Post::page($tid, 1);
    assertTrue(is_file(STORAGE_PATH . '/cache/render_' . $tid . '.v2.ser'), 'файл кэша рендера создан');
    assertSame(1, count(glob(STORAGE_PATH . '/cache/render_*.ser') ?: []), 'один файл на тему');
    $raw = unserialize((string)FileDB::get('cache/render_' . $tid . '.v2.ser'), ['allowed_classes' => false]);
    assertSame(2, count($raw), 'две записи (по сообщениям)');
    assertTrue(str_contains($raw[1][1], '<strong>привет</strong>'));
});

test('рендер-кэш: правка тела перерендеривает только это сообщение', function () {
    [$uid, $tid] = rcSetup();
    $p = Post::create($tid, $uid, 'старое');
    $pid = (int)$p['id'];
    Post::page($tid, 1);
    $before = unserialize((string)FileDB::get('cache/render_' . $tid . '.v2.ser'), ['allowed_classes' => false]);
    Post::updateBody($tid, $pid, $uid, 'новое **тело**');
    Post::page($tid, 1);
    $after = unserialize((string)FileDB::get('cache/render_' . $tid . '.v2.ser'), ['allowed_classes' => false]);
    assertTrue($after[$pid][0] !== $before[$pid][0], 'хэш тела изменился');
    assertTrue(str_contains($after[$pid][1], '<strong>тело</strong>'));
});

test('рендер-кэш: тёплый рендер отдаёт тот же HTML', function () {
    [$uid, $tid] = rcSetup();
    Post::create($tid, $uid, '# Заголовок');
    $h1 = Post::rendered($tid, 1);
    $h2 = Post::rendered($tid, 1);
    assertSame($h1, $h2);
    assertTrue(str_contains($h1, '<h1>Заголовок</h1>'));
});