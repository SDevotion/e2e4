<?php
declare(strict_types=1);

use App\Controllers\Admin\UserController;
use App\Core\Files;
use App\Core\Gate;
use App\Models\Role;
use App\Models\User;

/**
 * Иерархия админ-прав в управлении пользователями: право admin.users без
 * остальных админ-прав не позволяет назначать роль admin и управлять
 * администраторами (блокировка/удаление/смена роли). Контроллер завершает
 * запрос через exit — гоняем в дочернем процессе (job adminusers), как
 * authmodals. Роли в тестах создаются вручную (Installer не запускается).
 */
function adminUsersRequest(array $spec): array
{
    Files::put('test/authreq.json', json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $runs = runChildren('adminusers', 1, 1);
    if ($runs === []) return [];
    assertChildrenOk($runs);
    return childResult($runs[0]);
}

function rhSeedRoles(): array
{
    Role::create('admin', 'Администратор', 3, Gate::fullPermissions());
    Role::create('moderator', 'Модератор', 2, Gate::emptyPermissions());

    $perms = Gate::emptyPermissions();
    $perms['admin.access'] = true;
    $perms['admin.users']  = true;
    Role::create('manager', 'Менеджер пользователей', 4, $perms);

    $manager = User::create('manager', 'manager@example.com', 'secret123');
    User::setRole((int)$manager['id'], 'manager');

    $admin = User::create('root', 'root@example.com', 'secret123');
    User::setRole((int)$admin['id'], 'admin');

    return ['manager' => User::find((int)$manager['id']), 'admin' => User::find((int)$admin['id'])];
}

function rhSession(array $user): array
{
    return ['user_id' => (int)$user['id'], 'auth_stamp' => (int)$user['password_changed_at']];
}

test('иерархия: adminPower видит эффективные админ-права роли', function () {
    seedForum();
    $users = rhSeedRoles();

    $adminPower = UserController::adminPower(['role' => 'admin', 'is_blocked' => 0]);
    assertTrue(isset($adminPower['admin.roles']), 'у admin есть управление ролями');
    assertTrue(isset($adminPower['admin.mail']));

    $managerPower = UserController::adminPower($users['manager']);
    assertTrue(isset($managerPower['admin.users']));
    assertFalse(isset($managerPower['admin.roles']), 'у менеджера нет управления ролями');

    assertSame([], UserController::adminPower(['role' => 'moderator', 'is_blocked' => 0]));
});

test('иерархия: менеджер не может назначить роль admin', function () {
    seedForum();
    $users = rhSeedRoles();
    $victim = User::create('victim', 'victim@example.com', 'secret123');

    $r = adminUsersRequest([
        'controller' => 'adminusers', 'action' => 'role', 'args' => [(string)$victim['id']],
        'session' => rhSession($users['manager']), 'post' => ['role' => 'admin'],
    ]);
    if ($r === []) return;
    assertSame(422, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(false, $data['ok']);
    assertTrue(str_contains($data['errors'][0], 'выше ваших'));
    assertSame('user', User::find((int)$victim['id'])['role'], 'роль не должна измениться');
});

test('иерархия: менеджер не может блокировать администратора', function () {
    seedForum();
    $users = rhSeedRoles();

    $r = adminUsersRequest([
        'controller' => 'adminusers', 'action' => 'block', 'args' => [(string)$users['admin']['id']],
        'session' => rhSession($users['manager']),
    ]);
    if ($r === []) return;
    assertTrue(str_contains($r['flash']['error'][0] ?? '', 'выше ваших'));
    assertSame(0, (int)User::find((int)$users['admin']['id'])['is_blocked'], 'админ не должен быть заблокирован');
});

test('иерархия: менеджер назначает модератора; админ назначает админа', function () {
    seedForum();
    $users = rhSeedRoles();
    $victim = User::create('victim', 'victim@example.com', 'secret123');

    $r = adminUsersRequest([
        'controller' => 'adminusers', 'action' => 'role', 'args' => [(string)$victim['id']],
        'session' => rhSession($users['manager']), 'post' => ['role' => 'moderator'],
    ]);
    if ($r === []) return;
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok'], 'роль без админ-прав менеджер назначать может');
    assertSame('moderator', User::find((int)$victim['id'])['role']);

    $r2 = adminUsersRequest([
        'controller' => 'adminusers', 'action' => 'role', 'args' => [(string)$victim['id']],
        'session' => rhSession($users['admin']), 'post' => ['role' => 'admin'],
    ]);
    if ($r2 === []) return;
    $data2 = json_decode($r2['body'], true);
    assertSame(true, $data2['ok'], 'админ сохраняет полное управление ролями');
    assertSame('admin', User::find((int)$victim['id'])['role']);
});