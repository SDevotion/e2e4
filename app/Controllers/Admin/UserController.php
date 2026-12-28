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

/**
 * Управление пользователями.
 *
 * Иерархия админ-прав: право admin.users само по себе не делает обладателя
 * всемогущим. Нельзя назначить роль, чьи админ-права (группа 'admin' реестра)
 * шире ваших, и нельзя управлять пользователем, чьи админ-права шире ваших
 * (блокировка/активация/удаление/смена роли). Иначе «менеджер пользователей»
 * повышал второй свой аккаунт до admin или разжаловывал/блокировал действующего
 * администратора. Опора на позиции ролей ненадёжна (позиции произвольны) —
 * сравниваются именно эффективные права через Gate (с fallback отсутствующих
 * ключей). Два админа равны по правам — взаимное управление сохранено.
 */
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
            $this->formFail(['Неизвестная роль.']);
        }

        // Назначаемая роль не должна давать админ-права, которых нет у вас.
        $actor = Auth::user();
        if ($actor !== null
            && array_diff_key(self::adminPower(['role' => $role, 'is_blocked' => 0]), self::adminPower($actor)) !== []) {
            $this->formFail(['Нельзя назначить роль с админ-правами выше ваших.']);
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

        // Модалка перезагрузит список (роль в таблице обновится, flash покажется).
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
     * Удаление аккаунта. Режим по умолчанию — анонимизация (контент остаётся,
     * личные данные обезличиваются, аккаунт блокируется). Опция purge —
     * каскадное удаление вместе с контентом (для спамеров); тела уезжают
     * в корзину на 7 дней (мягкое удаление), итог каскада пишет user.purge.
     * Действие живёт только в модалке: formRedirect/formFail отдают JSON.
     */
    public function delete(string $id): void
    {
        $this->requirePermission('admin.users');
        $user = $this->findTarget($id);
        $mode = Request::input('mode', 'anonymize');

        [$actorId, $actorName] = ModerationLog::actor();

        if ($mode === 'purge') {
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
            Session::flash('success', 'Пользователь ' . $user['username'] . ' удалён вместе с темами и сообщениями (тела в корзине 7 дней).');
            $this->formRedirect('/admin/users');
        }

        // По умолчанию — анонимизация: контент сохраняется, данные обезличиваются.
        if (!User::anonymize((int)$user['id'])) {
            $this->formFail(['Не удалось анонимизировать пользователя.']);
        }
        ModerationLog::add(
            'user.anonymize',
            $actorId,
            $actorName,
            'Пользователь ' . $user['username']
                . ' (роль: ' . Gate::roleLabel((string)($user['role'] ?? 'user'))
                . ', тем: ' . (int)($user['topics_count'] ?? 0)
                . ', сообщений: ' . (int)($user['posts_count'] ?? 0)
                . ') анонимизирован: контент сохранён, личные данные обезличены, аккаунт заблокирован',
            0,
            ['user_id' => (int)$user['id']]
        );
        Session::flash('success', 'Пользователь ' . $user['username'] . ' анонимизирован: контент сохранён, данные обезличены.');
        $this->formRedirect('/admin/users');
    }

    /**
     * Эффективные админ-права (группа 'admin' реестра): ключ => true.
     * Принимает пользователя или псевдо-пользователь роли
     * (['role' => name, 'is_blocked' => 0]) — Gate применяет те же fallback'и
     * отсутствующих ключей, что и при проверке доступа.
     * @return array<string, true>
     */
    public static function adminPower(array $user): array
    {
        $power = [];
        foreach (Gate::definitions() as $key => $def) {
            if (($def['group'] ?? '') !== 'admin') continue;
            $has = $def['type'] === 'level'
                ? Gate::level($user, $key) !== 'none'
                : Gate::allows($user, $key);
            if ($has) $power[$key] = true;
        }
        return $power;
    }

    private function findTarget(string $id): array
    {
        $user = User::find((int)$id);
        if (!$user) $this->abort(404, 'Пользователь не найден.');
        if ((int)$user['id'] === Auth::id()) {
            Session::flash('error', 'Нельзя выполнять это действие над самим собой.');
            redirect('/admin/users');
        }

        // Цель не должна обладать админ-правами, которых нет у вас: иначе
        // менеджер пользователей блокировал/удалял/разжаловал администраторов.
        $actor = Auth::user();
        if ($actor !== null && array_diff_key(self::adminPower($user), self::adminPower($actor)) !== []) {
            Session::flash('error', 'Нельзя управлять пользователем, чьи админ-права выше ваших.');
            redirect('/admin/users');
        }

        return $user;
    }
}