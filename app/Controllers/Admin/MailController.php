<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Mailer;
use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Settings;

/**
 * v3.8: тест SMTP вызывает Mailer::sendNow() — синхронно, чтобы админ увидел
 * настоящую ошибку сервера. Остальная почта форума идёт через Mailer::queue().
 * v3.9: смена настроек и тестовая отправка пишутся в лог модерации (без секретов).
 */
final class MailController extends BaseController
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    public function index(): void
    {
        $this->requirePermission('admin.mail');
        $settings = Settings::mail();

        $this->view('admin/mail', [
            'title'       => 'Почтовый сервер',
            'settings'    => $settings,
            'hasPassword' => $settings['password'] !== '',
            'ready'       => Settings::mailReady($settings),
        ]);
    }

    public function update(): void
    {
        $this->requirePermission('admin.mail');
        $current = Settings::mail();

        $password = Request::postText('password');
        if ($password === '') $password = $current['password']; // пустое поле — пароль не менять

        $fields = [
            'enabled'    => Request::post('enabled') === '1',
            'host'       => trim(Request::post('host')),
            'port'       => (int)Request::post('port', '465'),
            'encryption' => Request::post('encryption', 'ssl'),
            'username'   => trim(Request::postText('username')),
            'password'   => $password,
            'from_email' => trim(Request::post('from_email')),
            'from_name'  => trim(Request::postText('from_name')),
            'site_url'   => rtrim(trim(Request::postText('site_url')), '/'),
        ];
        if (!isset(Settings::ENCRYPTIONS[$fields['encryption']])) $fields['encryption'] = 'ssl';

        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld($fields); // пароль из old-значений вырезается автоматически
            redirect('/admin/mail');
        }

        $errors = [];
        if ($fields['host'] !== '' && !preg_match('/^[a-zA-Z0-9.\-]+$/', $fields['host'])) {
            $errors[] = 'SMTP-сервер: имя хоста или IP без пробелов и слэшей.';
        }
        if ($fields['port'] < 1 || $fields['port'] > 65535) $errors[] = 'Порт: число от 1 до 65535.';
        if (mb_strlen($fields['username']) > 200) $errors[] = 'Логин: до 200 символов.';
        if (preg_match('/[\r\n]/', $fields['username'] . $fields['password'])) {
            $errors[] = 'Логин и пароль не должны содержать переносов строк.';
        }
        if ($fields['from_email'] !== '' && !filter_var($fields['from_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Адрес отправителя: некорректный e-mail.';
        }
        if (mb_strlen($fields['from_name']) > 100 || preg_match('/[\r\n]/', $fields['from_name'])) {
            $errors[] = 'Имя отправителя: до 100 символов, без переносов строк.';
        }
        if ($fields['site_url'] !== '' && (!preg_match('~^https?://\S+$~i', $fields['site_url']) || mb_strlen($fields['site_url']) > 300)) {
            $errors[] = 'Адрес форума: полная ссылка вида https://example.com (до 300 символов).';
        }
        if ($fields['enabled']) {
            if ($fields['host'] === '') $errors[] = 'Для включения почты укажите SMTP-сервер.';
            if (!filter_var($fields['from_email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Для включения почты укажите корректный адрес отправителя.';
            }
            if (!Settings::validSiteUrl($fields['site_url'])) {
                $errors[] = 'Для включения почты укажите адрес форума вида https://example.com — из него строятся ссылки в письмах.';
            }
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld($fields);
            redirect('/admin/mail');
        }

        Settings::saveMail($fields);

        $changes = ModerationLog::diff($current, $fields, [
            'enabled'    => 'отправка',
            'host'       => 'SMTP-сервер',
            'port'       => 'порт',
            'encryption' => 'шифрование',
            'username'   => 'логин',
            'password'   => 'пароль',
            'from_email' => 'адрес отправителя',
            'from_name'  => 'имя отправителя',
            'site_url'   => 'адрес форума',
        ], ['password']);

        $context = $fields;
        unset($context['password']); // секрет в лог не попадает никогда
        $context['password_changed'] = $fields['password'] !== $current['password'];

        ModerationLog::record(
            'mail.settings',
            $changes === [] ? 'Настройки почты сохранены без изменений' : 'Настройки почты: ' . implode('; ', $changes),
            0,
            $context
        );

        Session::flash('success', 'Настройки почты сохранены.');
        redirect('/admin/mail');
    }

    public function test(): void
    {
        $this->requirePermission('admin.mail');
        $this->throttle('mail.test', 3, 600, '/admin/mail', (string)Auth::id());

        $to = trim(Request::post('test_email'));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            Session::flash('error', 'Укажите корректный адрес получателя.');
            Session::flashOld(['test_email' => $to]);
            redirect('/admin/mail');
        }

        $settings = Settings::mail();
        if (!Settings::mailReady($settings)) {
            Session::flash('error', 'Почта выключена или не настроена — сохраните корректные настройки и включите отправку.');
            redirect('/admin/mail');
        }

        // Синхронно: админ должен увидеть реальную ошибку SMTP
        $result = Mailer::sendNow(
            $settings,
            $to,
            'Тест SMTP — Форум',
            "Это тестовое письмо форума.\n\n"
            . 'Сервер: ' . $settings['host'] . ':' . $settings['port']
            . ' (' . Settings::ENCRYPTIONS[$settings['encryption']] . ")\n"
            . 'Время: ' . date('d.m.Y H:i:s') . "\n\n"
            . 'Если вы получили это письмо — настройки почты работают.'
        );

        ModerationLog::record(
            'mail.test',
            'Тестовое письмо на ' . $to . ': '
                . ($result['ok'] ? 'отправлено' : 'ошибка — ' . mb_substr((string)$result['error'], 0, 200)),
            0,
            ['to' => $to, 'ok' => (bool)$result['ok']]
        );

        if ($result['ok']) {
            Session::flash('success', 'Тестовое письмо отправлено на ' . $to . '.');
        } else {
            Session::flash('error', 'Не удалось отправить: ' . $result['error']);
        }
        redirect('/admin/mail');
    }
}