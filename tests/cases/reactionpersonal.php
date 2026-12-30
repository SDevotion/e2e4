<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Gate;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Role;
use App\Models\Settings;
use App\Models\Topic;
use App\Models\User;

/**
 * Право reaction.personal — полный CRUD и использование своих личных реакций.
 * После отзыва владельцу остаётся только просмотр списка «Мои реакции»:
 * создание/правка/удаление закрыты (403), свои реакции не попадают в пикер
 * и не ставятся тумблером; снять уже стоящую свою отметку можно всегда.
 * Контроллеры завершают запрос через exit — job authrequest, как reactionform.
 */

function rpdLogin(array $permissions, string $name): array
{
    seedForum();
    Role::create('rpdrole', 'Роль владения', 1, $permissions);
    $u = User::create($name, $name . '@example.com', 'secret123');
    User::setRole((int)$u['id'], 'rpdrole');
    return ['user_id' => (int)$u['id'], 'auth_stamp' => (int)$u['password_changed_at']];
}

/** @return array{0:int,1:int,2:int} id реакции, id темы, id сообщения владельца */
function rpdSeed(int $uid): array
{
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $rid = (int)Reaction::create('Моя', $uid, true, 0, $up)['id'];
    $tid = (int)Topic::create(1, $uid, 'Тема')['id'];
    $pid = (int)Post::create($tid, $uid, 'тело')['id'];
    return [$rid, $tid, $pid];
}

function rpdCall(string $action, array $session, array $spec = []): array
{
    $spec += ['controller' => 'reaction', 'action' => $action, 'method' => 'POST', 'session' => $session];
    Files::put('test/authreq.json', json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $runs = runChildren('authrequest', 1, 1);
    if ($runs === []) return [];
    assertChildrenOk($runs);
    $r = childResult($runs[0]);
    resetLocalSnapshots();
    return $r;
}

test('реакции: отзыв права закрывает CRUD — удаление и правка своей 403', function () {
    $s = rpdLogin(['reaction.use' => true], 'rpdowner');
    [$rid] = rpdSeed((int)$s['user_id']);
    $d = rpdCall('delete', $s, ['args' => [(string)$rid]]);
    if ($d === []) return;
    assertSame(403, $d['status'], 'удаление без права запрещено');
    $e = rpdCall('edit', $s, ['method' => 'GET', 'args' => [(string)$rid]]);
    assertSame(403, $e['status'], 'правка без права запрещена');
    assertTrue(Reaction::find($rid) !== null, 'реакция жива');
});

test('реакции: список «Мои реакции» после отзыва — только просмотр', function () {
    $s = rpdLogin(['reaction.use' => true], 'rpdlist');
    [$rid] = rpdSeed((int)$s['user_id']);
    $r = rpdCall('mine', $s, ['method' => 'GET']);
    if ($r === []) return;
    assertSame(200, $r['status']);
    assertTrue(str_contains($r['body'], 'Моя'), 'реакция видна в списке');
    assertTrue(str_contains($r['body'], 'только просмотр'), 'нет пометки о просмотре');
    assertFalse(str_contains($r['body'], '/reactions/new'), 'создание не предлагается');
    assertFalse(str_contains($r['body'], '/reactions/' . $rid . '/edit'), 'правка не предлагается');
    assertFalse(str_contains($r['body'], '/reactions/' . $rid . '/delete'), 'удаление не предлагается');
});

test('реакции: пикер после отзыва не содержит своих личных, с правом — содержит', function () {
    $s = rpdLogin(['reaction.use' => true, 'reaction.personal' => true], 'rpdpicker');
    $uid = (int)$s['user_id'];
    [$rid] = rpdSeed($uid);
    Reaction::flush();
    assertTrue(in_array($rid, array_column(Reaction::availableFor($uid), 'id'), true), 'с правом своя в пикере');

    Role::create('rpduse', 'Только использование', 2, ['reaction.use' => true]);
    Db::run('UPDATE users SET role = ? WHERE id = ?', ['rpduse', $uid]);
    Gate::flush();
    Reaction::flush();
    assertFalse(in_array($rid, array_column(Reaction::availableFor($uid), 'id'), true), 'после отзыва своей в пикере нет');
});

test('реакции: тумблер после отзыва — свою личную поставить нельзя, снять стоящую можно', function () {
    $s = rpdLogin(['reaction.use' => true], 'rpdtoggle');
    $uid = (int)$s['user_id'];
    [$rid, $tid, $pid] = rpdSeed($uid);
    // Сообщение принадлежит тому же пользователю: без allow_self guard отказал
    // бы раньше («реагировать на свои сообщения запрещено»), не дойдя до
    // проверки права личных реакций — и тест мерил бы не тот отказ.
    $cfg = Settings::reactions();
    $cfg['allow_self'] = true;
    Settings::saveReactions($cfg);

    $body = ['reaction_id' => (string)$rid, 'return_to' => '/topic/' . $tid, 'desired' => 'on'];
    $on = rpdCall('toggle', $s, ['args' => [(string)$tid, (string)$pid], 'post' => $body]);
    if ($on === []) return;
    assertTrue(str_contains((string)($on['flash']['error'][0] ?? ''), 'Личные реакции'), 'отказ про отозванное право');
    assertFalse(Reaction::markExists($tid, $pid, $uid, $rid), 'отметка не поставлена');

    // Стоящая отметка (поставлена пока право было): снятие разрешено всегда.
    Reaction::toggle($tid, $pid, $uid, $rid);
    assertTrue(Reaction::markExists($tid, $pid, $uid, $rid));
    $off = rpdCall('toggle', $s, ['args' => [(string)$tid, (string)$pid],
        'post' => ['reaction_id' => (string)$rid, 'return_to' => '/topic/' . $tid, 'desired' => 'off']]);
    assertSame([], $off['flash']['error'] ?? [], 'снятие без ошибки');
    assertFalse(Reaction::markExists($tid, $pid, $uid, $rid), 'своя отметка снята');
});

test('реакции: с правом удаление работает и снимает отметки', function () {
    $s = rpdLogin(['reaction.use' => true, 'reaction.personal' => true], 'rpdok');
    $uid = (int)$s['user_id'];
    [$rid, $tid, $pid] = rpdSeed($uid);
    Reaction::toggle($tid, $pid, $uid, $rid);
    $r = rpdCall('delete', $s, ['args' => [(string)$rid]]);
    if ($r === []) return;
    assertSame(['Реакция удалена (снято отметок: 1).'], $r['flash']['success'] ?? []);
    assertSame(null, Reaction::find($rid), 'реакция удалена');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM post_reactions'), 'отметки сняты каскадом');
});