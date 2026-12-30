<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Gate;
use App\Core\View;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Settings;
use App\Models\Topic;

/**
 * Состав отметок для интерфейса: тултип чипа (первые Reaction::TIP_USERS имён
 * в порядке постановки, счётчик полный) и модалка «Реакции» (полный список с
 * подписью роли и стилем аватара). Контроллер details завершает запрос через
 * exit — гоняем в дочернем процессе (job authrequest, как reportmodal.php).
 *
 * Регрессия: имена пишутся в снапшот по явному индексу — ссылочный foreach
 * по `self::$items[$key] ?? []` итерировал копию (?? отдаёт значение), и
 * users молча оставался пустым. Тесты ниже ловят возврат этого паттерна
 * на обоих путях прайминга: primeForPosts (тема) и primeForPairs (лента).
 */

function reactionDetailsUser(string $name): int
{
    Db::run(
        'INSERT INTO users(username, name_key, email, email_key, password_hash, created_at) VALUES(?,?,?,?,?,?)',
        [$name, $name, $name . '@example.com', $name . '@example.com', 'x', time()]
    );
    return (int)Db::pdo()->lastInsertId();
}

function reactionDetailsUp(): array
{
    return ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
}

/** @return array{0:int,1:int,2:int,3:int[]} topicId, postId, reactionId, userIds */
function reactionDetailsSetup(int $users = 5): array
{
    seedForum();
    $author = reactionDetailsUser('rdauthor');
    $tid = (int)Topic::create(1, $author, 'Тема')['id'];
    $pid = (int)Post::create($tid, $author, 'тело')['id'];
    $rid = (int)Reaction::create('Goose', 0, true, 1, reactionDetailsUp())['id'];
    $uids = [];
    for ($i = 1; $i <= $users; $i++) {
        $uid = reactionDetailsUser('rduser' . $i);
        $uids[] = $uid;
        Reaction::toggle($tid, $pid, $uid, $rid);
        // Порядок постановки фиксируем явно: time() у всех одна секунда.
        Db::run('UPDATE post_reactions SET created_at = ? WHERE topic_id = ? AND post_id = ? AND user_id = ? AND reaction_id = ?',
            [1000 + $i, $tid, $pid, $uid, $rid]);
    }
    Reaction::flush();
    return [$tid, $pid, $rid, $uids];
}

function reactionDetailsRequest(array $spec): array
{
    Files::put('test/authreq.json', json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $runs = runChildren('authrequest', 1, 1);
    if ($runs === []) return [];
    assertChildrenOk($runs);
    return childResult($runs[0]);
}

test('реакции: тултип — первые три имени в порядке постановки, счётчик полный', function () {
    [$tid, $pid, $rid] = reactionDetailsSetup();
    $items = array_column(Reaction::itemsFresh($tid, $pid), null, 'id');
    assertSame(5, $items[$rid]['count'], 'счётчик не обрезан');
    assertSame(['rduser1', 'rduser2', 'rduser3'], $items[$rid]['users'], 'первые три по порядку отметок');
});

test('реакции: тултип — снятие отметки сдвигает имена', function () {
    [$tid, $pid, $rid, $uids] = reactionDetailsSetup();
    Reaction::toggle($tid, $pid, $uids[1], $rid, null, false);
    Reaction::flush();
    $items = array_column(Reaction::itemsFresh($tid, $pid), null, 'id');
    assertSame(4, $items[$rid]['count']);
    assertSame(['rduser1', 'rduser3', 'rduser4'], $items[$rid]['users']);
});

test('реакции: тултип — батч ленты (primeForPairs) тоже несёт имена', function () {
    [$tid, $pid, $rid] = reactionDetailsSetup(2);
    // Именно ленточный прайминг парами: снапшот заполняется до panelForPost,
    // itemViews обязана взять его из memo (отдельный загрузчик loadTipNamesPairs).
    Reaction::primeForPairs([[$tid, $pid]]);
    $items = Reaction::panelForPost($tid, $pid, 0, false)['items'];
    assertSame(['rduser1', 'rduser2'], array_column($items, null, 'id')[$rid]['users']);
});

test('реакции: модалка — полный список с ролью и аватаром', function () {
    [$tid, $pid, $rid, $uids] = reactionDetailsSetup();
    Db::run('INSERT INTO roles(name, label, position, is_system, permissions) VALUES(?,?,?,?,?)',
        ['user', 'Пользователи', 1, 1, json_encode(Gate::emptyPermissions())]);
    Db::run('INSERT INTO roles(name, label, position, is_system, permissions) VALUES(?,?,?,?,?)',
        ['admin', 'Администраторы', 2, 1, json_encode(Gate::fullPermissions())]);
    Db::run('UPDATE users SET role = ? WHERE id = ?', ['admin', $uids[0]]);
    Gate::flush();
    Reaction::flush();

    $items = array_column(Reaction::detailsForPost($tid, $pid), null, 'id');
    $users = $items[$rid]['users'];
    assertSame(5, count($users), 'полный список, не три');
    assertSame(array_column($users, 'username'), ['rduser1', 'rduser2', 'rduser3', 'rduser4', 'rduser5'], 'порядок постановки');
    assertSame('Администраторы', $users[0]['role_label'], 'подпись роли из roles');
    assertSame('Пользователи', $users[1]['role_label']);
    assertTrue(str_contains($users[0]['avatar'], 'background: hsl('), 'стиль аватара серверный');
});

test('реакции: контроллер details — гость получает JSON состава', function () {
    [$tid, $pid, $rid] = reactionDetailsSetup();
    $r = reactionDetailsRequest(['controller' => 'reaction', 'action' => 'details',
        'args' => [(string)$tid, (string)$pid], 'method' => 'GET', 'ajax' => true]);
    if ($r === []) return;
    assertSame(200, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    $items = array_column($data['items'], null, 'id');
    assertSame(5, count($items[$rid]['users']));
    assertSame('rduser1', $items[$rid]['users'][0]['username']);
});

test('реакции: контроллер details — выключенные реакции закрывают состав (404)', function () {
    [$tid, $pid] = reactionDetailsSetup(1);
    $s = Settings::reactions();
    $s['enabled'] = false;
    Settings::saveReactions($s);
    $r = reactionDetailsRequest(['controller' => 'reaction', 'action' => 'details',
        'args' => [(string)$tid, (string)$pid], 'method' => 'GET', 'ajax' => true]);
    if ($r === []) return;
    assertSame(404, $r['status']);
});

test('реакции: контроллер details — несуществующее сообщение 404', function () {
    [$tid] = reactionDetailsSetup(1);
    $r = reactionDetailsRequest(['controller' => 'reaction', 'action' => 'details',
        'args' => [(string)$tid, '999999'], 'method' => 'GET', 'ajax' => true]);
    if ($r === []) return;
    assertSame(404, $r['status']);
});

test('реакции: партиал несёт данные тултипа и адрес модалки; каркас рендерит окно', function () {
    [$tid, $pid, $rid] = reactionDetailsSetup();
    $authorId = (int)Db::scalar('SELECT author_id FROM posts WHERE topic_id = ? AND id = ?', [$tid, $pid]);
    $html = View::partial('partials/post/reactions', [
        'topic' => ['id' => $tid, 'is_closed' => 0],
        'post'  => ['id' => $pid, 'author_id' => $authorId],
    ]);
    assertTrue(str_contains($html, 'data-reaction-tip='), 'нет данных тултипа на чипе');
    assertTrue(str_contains($html, 'data-details-url="' . url('/topic/' . $tid . '/post/' . $pid . '/reactions') . '"'), 'нет адреса модалки');
    assertTrue(str_contains($html, 'rduser1'), 'имена в JSON тултипа');

    $page = View::partial('layouts/main', ['content' => $html, 'title' => 'Тест']);
    assertTrue(str_contains($page, 'data-reactions-modal'), 'окно состава не отрендерено');
    $plain = View::partial('layouts/main', ['content' => '<p>без реакций</p>', 'title' => 'Тест']);
    assertFalse(str_contains($plain, 'data-reactions-modal'), 'окно не нужно странице без реакций');
});