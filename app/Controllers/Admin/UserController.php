<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Gate;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\EmailVerification;
use App\Models\ModerationLog;
use App\Models\Role;
use App\Models\User;

final class UserController extends BaseController
{
    public function index(): void
    {
        $this->requirePermission('admin.users');
        $result = User::page(Paginator::currentPage());

        $this->view('admin/users', [
            'title'      => 'Пользователи',
            'users'      => $result['items'],
            'pagination' => $result,
            'roles'      => Role::all(),
        ]);
    }

    public function role(string $id): void
    {
        $this->requirePermission('admin.users');
        $user = $this->findTarget($id);

        $role = Request::input('role');
        if (Role::findByName($role) === null) {
            $this->formFail(['Неизвестная роль.'], [], '/admin/users');
        }

        $old = (string)($user['role'] ?? 'user');
        User::setRole((int)$user['id'], $role);

        if ($old !== (string)$role) {
            ModerationLog::record(
                'user.role',
                'Пользователь ' . $user['username'] . ': роль «' . Gate::roleLabel($old)
                    . '» → «' . Gate::roleLabel((string)$role) . '»',
                0,
                ['user_id' => (int)$user['id'], 'old_role' => $old, 'new_role' => (string)$role]
            );
        }

        // Модалка перезагрузит список (роль в таблице обновится, flash покажется);
        // без JS — обычный редирект запасной формы.
        Session::flash('success', 'Роль пользователя ' . $user['username'] . ' → ' . Gate::roleLabel($role) . '.');
        $this->formRedirect('/admin/users');
    }

    public function block(string $id): void
    {
        $this->requirePermission('admin.users');
        $user = $this->findTarget($id);

        $blocked = empty($user['is_blocked']);
        User::setBlocked((int)$user['id'], $blocked);

        ModerationLog::record(
            $blocked ? 'user.block' : 'user.unblock',
            'Пользователь ' . $user['username']
                . ' (роль: ' . Gate::roleLabel((string)($user['role'] ?? 'user')) . ') '
                . ($blocked ? 'заблокирован' : 'разблокирован'),
            0,
            ['user_id' => (int)$user['id']]
        );

        Session::flash('success', $blocked ? 'Пользователь заблокирован.' : 'Пользователь разблокирован.');
        redirect('/admin/users');
    }

    /** Ручная активация: если письмо потеряно или почта была недоступна */
    public function activate(string $id): void
    {
        $this->requirePermission('admin.users');
        $user = $this->findTarget($id);

        if (User::isActivated($user)) {
            Session::flash('error', 'Аккаунт уже активирован.');
            redirect('/admin/users');
        }

        User::setActivated((int)$user['id'], true);
        EmailVerification::forgetForUser((int)$user['id']);

        ModerationLog::record(
            'user.activate',
            'Аккаунт ' . $user['username'] . ' активирован вручную, без подтверждения e-mail',
            0,
            ['user_id' => (int)$user['id']]
        );

        Session::flash('success', 'Аккаунт ' . $user['username'] . ' активирован вручную.');
        redirect('/admin/users');
    }

    /**
     * Удаление аккаунта каскадно убирает его темы, сообщения и связанные данные.
     * Сам каскад асинхронный: его итог пишет лог User::purge (user.purge).
     */
    public function delete(string $id): void
    {
        $this->requirePermission('admin.users');
        $user = $this->findTarget($id);

        [$actorId, $actorName] = ModerationLog::actor();
        User::delete((int)$user['id'], $actorId, $actorName);

        ModerationLog::add(
            'user.delete',
            $actorId,
            $actorName,
            'Пользователь ' . $user['username']
                . ' (роль: ' . Gate::roleLabel((string)($user['role'] ?? 'user'))
                . ', тем: ' . (int)($user['topics_count'] ?? 0)
                . ', сообщений: ' . (int)($user['posts_count'] ?? 0)
                . '); каскад удаления поставлен в очередь',
            0,
            ['user_id' => (int)$user['id']]
        );

        Session::flash('success', 'Пользователь ' . $user['username'] . ' удалён вместе со всеми темами и сообщениями.');
        redirect('/admin/users');
    }

    private function findTarget(string $id): array
    {
        $user = User::find((int)$id);
        if (!$user) $this->abort(404, 'Пользователь не найден.');
        if ((int)$user['id'] === Auth::id()) {
            Session::flash('error', 'Нельзя выполнять это действие над самим собой.');
            redirect('/admin/users');
        }
        return $user;
    }
}