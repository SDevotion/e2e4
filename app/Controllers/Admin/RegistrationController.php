<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Settings;

/**
 * Раздел админки «Регистрация» (категория «Пользователи»). Две отдельные
 * страницы, переключение обычными ссылками (partials/admin/registration-nav):
 *   /admin/registration         — метод регистрации (полноценный/упрощённый);
 *   /admin/registration/domains — запрещённые почтовые домены.
 * Право обеих — admin.users.
 *
 * Полноценный метод (активация по e-mail) можно включить только при готовом
 * почтовом сервере; если почта недоступна, действует упрощённый метод.
 * Сохранение пишется в лог модерации и сбрасывает гостевой кэш (подсказка
 * об активации живёт в модалке регистрации).
 */
final class RegistrationController extends BaseController
{
    /** Страница «Метод регистрации». */
    public function index(): void
    {
        $this->requirePermission('admin.users');

        $this->view('admin/registration', [
            'title'     => 'Регистрация',
            'settings'  => Settings::registration(),
            'mailReady' => Settings::mailReady(),
            'effective' => Settings::registrationMethod(),
        ]);
    }

    /** Сохранение метода регистрации (домены не трогаем). */
    public function update(): void
    {
        $this->requirePermission('admin.users');
        $current = Settings::registration();

        $method = Request::input('method', 'simple');
        if (!isset(Settings::REG_METHODS[$method])) $method = 'simple';

        if ($method === 'full' && !Settings::mailReady()) {
            Session::flash('error', 'Полноценная регистрация требует настроенного и работающего почтового сервера. '
                . 'Настройте почту в разделе «Обслуживание → Почтовый сервер» или выберите упрощённую регистрацию.');
            Session::flashOld(['method' => $method, 'form' => 'registration']);
            redirect('/admin/registration');
        }

        Settings::saveRegistration([
            'method'          => $method,
            'blocked_domains' => $current['blocked_domains'],
        ]);

        $details = $method === $current['method']
            ? 'Метод регистрации сохранён без изменений'
            : 'Метод регистрации: ' . (Settings::REG_METHODS[$current['method']] ?? $current['method'])
                . ' → ' . (Settings::REG_METHODS[$method] ?? $method);

        ModerationLog::record('registration.settings', $details, 0, ['method' => $method]);

        Session::flash('success', 'Метод регистрации сохранён.');
        redirect('/admin/registration');
    }

    /** Страница «Запрещённые домены». */
    public function domains(): void
    {
        $this->requirePermission('admin.users');

        $this->view('admin/registration_domains', [
            'title'    => 'Запрещённые домены',
            'settings' => Settings::registration(),
        ]);
    }

    /** Сохранение списка запрещённых доменов (метод не трогаем). */
    public function updateDomains(): void
    {
        $this->requirePermission('admin.users');
        $current = Settings::registration();

        $raw = preg_split('/[\s,;]+/', Request::text('blocked_domains')) ?: [];
        $domains = [];
        $invalid = [];
        foreach ($raw as $entry) {
            $entry = ltrim(mb_strtolower(trim($entry)), '@');
            if ($entry === '') continue;
            if (mb_strlen($entry) > 253
                || !preg_match('/^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)*$/', $entry)) {
                $invalid[] = $entry;
                continue;
            }
            $domains[$entry] = true;
        }
        $domains = array_keys($domains);

        $errors = [];
        if (Request::invalidText() !== []) {
            $errors[] = 'Список доменов содержит недопустимые символы: ожидается корректный UTF-8.';
        }
        if ($invalid !== []) {
            $errors[] = 'Некорректные домены: ' . self::shortList($invalid) . '.';
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld([
                'form'            => 'domains',
                'blocked_domains' => Request::text('blocked_domains'),
            ]);
            redirect('/admin/registration/domains');
        }

        Settings::saveRegistration([
            'method'          => $current['method'],
            'blocked_domains' => $domains,
        ]);

        $changes = [];
        $added   = array_values(array_diff($domains, $current['blocked_domains']));
        $removed = array_values(array_diff($current['blocked_domains'], $domains));
        if ($added !== [])   $changes[] = 'домены добавлены: ' . self::shortList($added);
        if ($removed !== []) $changes[] = 'домены убраны: ' . self::shortList($removed);

        ModerationLog::record(
            'registration.settings',
            $changes === [] ? 'Запрещённые домены сохранены без изменений' : 'Запрещённые домены: ' . implode('; ', $changes),
            0,
            ['blocked_domains' => $domains]
        );

        Session::flash('success', 'Список запрещённых доменов сохранён.');
        redirect('/admin/registration/domains');
    }

    /** Короткий список для лога/ошибки: первые 10 и «и ещё N». */
    private static function shortList(array $items): string
    {
        $head = implode(', ', array_slice($items, 0, 10));
        return count($items) > 10 ? $head . ' и ещё ' . (count($items) - 10) : $head;
    }
}