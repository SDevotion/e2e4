<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Settings;

/**
 * Раздел админки «Регистрация» (категория «Пользователи»). Три отдельные
 * страницы, переключение обычными ссылками (partials/admin/registration-nav):
 *   /admin/registration         — метод регистрации (полноценный/упрощённый);
 *   /admin/registration/domains — запрещённые почтовые домены;
 *   /admin/registration/params  — параметры регистрации (имя, пароль, активация).
 * Право всех — admin.users.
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

        $method = Request::post('method', 'simple');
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

        $raw = preg_split('/[\s,;]+/', Request::postText('blocked_domains')) ?: [];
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
                'blocked_domains' => Request::postText('blocked_domains'),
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

    /** Страница «Параметры регистрации». */
    public function params(): void
    {
        $this->requirePermission('admin.users');

        $this->view('admin/registration_params', [
            'title'    => 'Параметры регистрации',
            'settings' => Settings::registrationParams(),
        ]);
    }

    /** Сохранение параметров регистрации (метод и домены не трогаем). */
    public function updateParams(): void
    {
        $this->requirePermission('admin.users');
        $current = Settings::registrationParams();

        $chars    = Request::postArray('name_chars');
        $nameMin  = (int)Request::post('name_min', (string)$current['name_min']);
        $nameMax  = (int)Request::post('name_max', (string)$current['name_max']);
        $passMin  = (int)Request::post('pass_min', (string)$current['pass_min']);
        $passMax  = (int)Request::post('pass_max', (string)$current['pass_max']);
        $actHours = (int)Request::post('activation_hours', (string)$current['activation_hours']);

        // Только известные группы символов; пустой набор недопустим.
        $selected = [];
        foreach (Settings::REG_NAME_CHARS as $key => $meta) {
            if (in_array($key, $chars, true)) $selected[] = $key;
        }

        $errors = [];
        if ($selected === []) {
            $errors[] = 'Разрешённые символы: отметьте хотя бы одну группу.';
        }
        if ($nameMin < Settings::REG_NAME_MIN_BOUND || $nameMin > Settings::REG_NAME_MAX_BOUND) {
            $errors[] = 'Минимальная длина имени: укажите число от ' . Settings::REG_NAME_MIN_BOUND . ' до ' . Settings::REG_NAME_MAX_BOUND . '.';
        }
        if ($nameMax < Settings::REG_NAME_MIN_BOUND || $nameMax > Settings::REG_NAME_MAX_BOUND) {
            $errors[] = 'Максимальная длина имени: укажите число от ' . Settings::REG_NAME_MIN_BOUND . ' до ' . Settings::REG_NAME_MAX_BOUND . '.';
        }
        if ($nameMin > $nameMax) {
            $errors[] = 'Минимальная длина имени не может превышать максимальную.';
        }
        if ($passMin < Settings::REG_PASS_MIN_BOUND || $passMin > Settings::REG_PASS_MAX_BOUND) {
            $errors[] = 'Минимальная длина пароля: укажите число от ' . Settings::REG_PASS_MIN_BOUND . ' до ' . Settings::REG_PASS_MAX_BOUND . '.';
        }
        if ($passMax < Settings::REG_PASS_MIN_BOUND || $passMax > Settings::REG_PASS_MAX_BOUND) {
            $errors[] = 'Максимальная длина пароля: укажите число от ' . Settings::REG_PASS_MIN_BOUND . ' до ' . Settings::REG_PASS_MAX_BOUND . '.';
        }
        if ($passMin > $passMax) {
            $errors[] = 'Минимальная длина пароля не может превышать максимальную.';
        }
        if ($actHours < Settings::REG_ACT_MIN_HOURS || $actHours > Settings::REG_ACT_MAX_HOURS) {
            $errors[] = 'Срок действия ссылки активации: укажите число часов от ' . Settings::REG_ACT_MIN_HOURS . ' до ' . Settings::REG_ACT_MAX_HOURS . '.';
        }

        $fields = [
            'name_chars'       => $selected,
            'name_min'         => $nameMin,
            'name_max'         => $nameMax,
            'pass_min'         => $passMin,
            'pass_max'         => $passMax,
            'activation_hours' => $actHours,
        ];

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields + ['form' => 'regparams']);
            redirect('/admin/registration/params');
        }

        Settings::saveRegistrationParams($fields);

        $changes = ModerationLog::diff($current, $fields, [
            'name_chars'       => 'разрешённые символы имени',
            'name_min'         => 'минимальная длина имени',
            'name_max'         => 'максимальная длина имени',
            'pass_min'         => 'минимальная длина пароля',
            'pass_max'         => 'максимальная длина пароля',
            'activation_hours' => 'срок действия ссылки активации, ч',
        ]);

        ModerationLog::record(
            'registration.settings',
            $changes === [] ? 'Параметры регистрации сохранены без изменений' : 'Параметры регистрации: ' . implode('; ', $changes),
            0,
            $fields
        );

        Session::flash('success', 'Параметры регистрации сохранены.');
        redirect('/admin/registration/params');
    }

    /** Короткий список для лога/ошибки: первые 10 и «и ещё N». */
    private static function shortList(array $items): string
    {
        $head = implode(', ', array_slice($items, 0, 10));
        return count($items) > 10 ? $head . ' и ещё ' . (count($items) - 10) : $head;
    }
}