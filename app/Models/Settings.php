<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

/**
 * Настройки почтового сервера: storage/settings/mail.json.
 * Файл закрыт .htaccess хранилища так же, как пользователи и роли.
 */
final class Settings
{
    public const ENCRYPTIONS = [
        'ssl'  => 'SSL/TLS (обычно порт 465)',
        'tls'  => 'STARTTLS (обычно порт 587)',
        'none' => 'Без шифрования (обычно порт 25)',
    ];

    private const FILE = 'settings/mail';

    public static function mail(): array
    {
        $data = FileDB::jsonRead(self::FILE);
        $encryption = (string)($data['encryption'] ?? 'ssl');
        return [
            'enabled'    => !empty($data['enabled']),
            'host'       => (string)($data['host'] ?? ''),
            'port'       => (int)($data['port'] ?? 465),
            'encryption' => isset(self::ENCRYPTIONS[$encryption]) ? $encryption : 'ssl',
            'username'   => (string)($data['username'] ?? ''),
            'password'   => (string)($data['password'] ?? ''),
            'from_email' => (string)($data['from_email'] ?? ''),
            'from_name'  => (string)($data['from_name'] ?? 'Форум'),
            'site_url'   => (string)($data['site_url'] ?? ''),
        ];
    }

    public static function saveMail(array $fields): void
    {
        FileDB::mutate(self::FILE, function (array &$data) use ($fields): void {
            $data = $fields;
        });
    }

    /** Можно ли реально отправлять письма */
    public static function mailReady(?array $settings = null): bool
    {
        $s = $settings ?? self::mail();
        return !empty($s['enabled'])
            && (string)($s['host'] ?? '') !== ''
            && filter_var((string)($s['from_email'] ?? ''), FILTER_VALIDATE_EMAIL) !== false;
    }
}