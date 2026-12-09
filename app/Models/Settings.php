<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\ContentVersion;
use App\Core\FileDB;

/**
 * Настройки форума в storage/settings/*.json.
 * Файлы закрыты .htaccess хранилища так же, как пользователи и роли.
 *
 *  - settings/mail.json    — почтовый сервер (раздел «Почта»);
 *  - settings/content.json — «Темы и сообщения»: горячие темы.
 */
final class Settings
{
    public const ENCRYPTIONS = [
        'ssl'  => 'SSL/TLS (обычно порт 465)',
        'tls'  => 'STARTTLS (обычно порт 587)',
        'none' => 'Без шифрования (обычно порт 25)',
    ];

    /**
     * Горячие темы: значения по умолчанию и границы формы админки.
     * Время везде в минутах — и период подсчёта, и срок «горячести».
     */
    public const HOT_DEFAULT_WINDOW   = 60;    // за сколько минут считаем сообщения
    public const HOT_DEFAULT_POSTS    = 10;    // сколько сообщений нужно
    public const HOT_DEFAULT_DURATION = 60;    // сколько минут тема горячая
    public const HOT_MIN_WINDOW       = 5;
    public const HOT_MAX_WINDOW       = 1440;  // сутки
    public const HOT_MIN_POSTS        = 1;
    public const HOT_MAX_POSTS        = 1000;
    public const HOT_MIN_DURATION     = 5;
    public const HOT_MAX_DURATION     = 10080; // неделя

    private const FILE         = 'settings/mail';
    private const CONTENT_FILE = 'settings/content';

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

    /**
     * Раздел «Темы и сообщения». Отсутствующий файл/ключ = значение по умолчанию
     * (горячие темы включены, 10 сообщений за 60 минут, срок 60 минут) — миграция
     * не нужна. Значения нормализуются при чтении: испорченный файл не должен
     * ломать списки тем.
     *
     * hot_window   — за сколько минут считаем сообщения; оно же период «тишины»;
     * hot_duration — сколько минут тема остаётся горячей.
     *
     * Совместимость: раньше срок хранился в часах (hot_hours) — при чтении
     * переводим его в минуты, при первом сохранении ключ заменяется на hot_duration.
     *
     * @return array{hot_enabled: bool, hot_window: int, hot_posts: int, hot_duration: int}
     */
    public static function content(): array
    {
        $data = FileDB::jsonRead(self::CONTENT_FILE);

        return [
            'hot_enabled'  => array_key_exists('hot_enabled', $data) ? !empty($data['hot_enabled']) : true,
            'hot_window'   => self::clamp(
                (int)($data['hot_window'] ?? self::HOT_DEFAULT_WINDOW),
                self::HOT_MIN_WINDOW,
                self::HOT_MAX_WINDOW
            ),
            'hot_posts'    => self::clamp(
                (int)($data['hot_posts'] ?? self::HOT_DEFAULT_POSTS),
                self::HOT_MIN_POSTS,
                self::HOT_MAX_POSTS
            ),
            'hot_duration' => self::clamp(
                self::durationMinutes($data),
                self::HOT_MIN_DURATION,
                self::HOT_MAX_DURATION
            ),
        ];
    }

    public static function saveContent(array $fields): void
    {
        FileDB::mutate(self::CONTENT_FILE, function (array &$data) use ($fields): void {
            $data = $fields;
        });

        // settings/ не входит в FileDB::affectsPublicJson(), а настройки
        // меняют публичные списки тем — версию гостевого кэша бампаем сами.
        ContentVersion::bump();
    }

    /** Срок «горячести» в минутах: новый ключ, иначе legacy-часы, иначе умолчание. */
    private static function durationMinutes(array $data): int
    {
        $minutes = (int)($data['hot_duration'] ?? 0);
        if ($minutes > 0) return $minutes;

        $hours = (int)($data['hot_hours'] ?? 0);
        return $hours > 0 ? $hours * 60 : self::HOT_DEFAULT_DURATION;
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}