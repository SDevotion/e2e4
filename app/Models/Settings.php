<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\ContentVersion;
use App\Core\FileDB;

/**
 * Настройки форума в storage/settings/*.json.
 * Файлы закрыты .htaccess хранилища так же, как пользователи и роли.
 *
 *  - settings/mail.json         — почтовый сервер (раздел «Почта»);
 *  - settings/content.json      — «Темы и сообщения»: горячие темы;
 *  - settings/registration.json — «Регистрация»: метод и запрещённые домены;
 *  - settings/posts.json        — «Сообщения»: размер и окно редактирования;
 *  - settings/attachments.json  — «Вложения»: лимиты, форматы, изображения.
 */
final class Settings
{
    public const ENCRYPTIONS = [
        'ssl'  => 'SSL/TLS (обычно порт 465)',
        'tls'  => 'STARTTLS (обычно порт 587)',
        'none' => 'Без шифрования (обычно порт 25)',
    ];

    /** Методы регистрации: полноценный (с активацией) и упрощённый (без). */
    public const REG_METHODS = [
        'full'   => 'Полноценная регистрация',
        'simple' => 'Упрощённая регистрация',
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

    /** Сообщения: границы формы админки. edit_window в минутах, 0 — бессрочно. */
    public const POST_DEFAULT_MAX_LENGTH = 20000;
    public const POST_MIN_MAX_LENGTH     = 100;
    public const POST_MAX_MAX_LENGTH     = 1000000;
    public const POST_DEFAULT_EDIT_WINDOW = 0;
    public const POST_MAX_EDIT_WINDOW     = 525600; // год в минутах

    /** Минимальный размер сообщения (символов): 0 — без минимума. */
    public const POST_DEFAULT_MIN_LENGTH = 2;
    public const POST_MIN_MIN_LENGTH     = 0;
    public const POST_MAX_MIN_LENGTH     = 1000;

    /** Длина заголовка темы (символов). */
    public const POST_DEFAULT_TITLE_MIN_LENGTH = 3;
    public const POST_MIN_TITLE_MIN_LENGTH     = 1;
    public const POST_MAX_TITLE_MIN_LENGTH     = 500;
    public const POST_DEFAULT_TITLE_MAX_LENGTH = 150;
    public const POST_MIN_TITLE_MAX_LENGTH     = 10;
    public const POST_MAX_TITLE_MAX_LENGTH     = 500;

    /** Длина превью сообщения в ленте (символов). */
    public const POST_DEFAULT_EXCERPT_LENGTH = 600;
    public const POST_MIN_EXCERPT_LENGTH     = 100;
    public const POST_MAX_EXCERPT_LENGTH     = 5000;

    /** Вложения: значения по умолчанию и границы формы админки. Размеры в МБ. */
    public const ATT_DEFAULT_MAX_FILE_MB  = 5;
    public const ATT_DEFAULT_MAX_TOTAL_MB = 25;
    public const ATT_DEFAULT_MAX_FILES    = 5;
    public const ATT_MIN_FILE_MB          = 1;
    public const ATT_MAX_FILE_MB          = 100;
    public const ATT_MAX_TOTAL_MB         = 1000;
    public const ATT_MIN_FILES            = 1;
    public const ATT_MAX_FILES            = 20;
    public const ATT_DIM_MIN              = 16;
    public const ATT_DIM_MAX              = 8000;
    public const ATT_DEFAULT_EXTENSIONS   = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'zip'];

    /** Резервное копирование: границы формы админки. */
    public const BACKUP_KEEP_MIN     = 1;
    public const BACKUP_KEEP_MAX     = 30;
    public const BACKUP_PERIOD_MIN_H = 1;
    public const BACKUP_PERIOD_MAX_H = 168;

    /** Категории данных для состава копии: подпись и значение по умолчанию. */
    public const BACKUP_CATEGORIES = [
        'content'    => ['label' => 'Темы, сообщения, опросы', 'default' => true],
        'attachments' => ['label' => 'Вложения (файлы сообщений)', 'default' => true],
        'users'      => ['label' => 'Пользователи и роли', 'default' => true],
        'settings'   => ['label' => 'Настройки форума', 'default' => true],
        'revisions'  => ['label' => 'Ревизии правок и снапшоты опросов', 'default' => true],
        'trash'      => ['label' => 'Корзина (удалённые данные)', 'default' => true],
        'moderation' => ['label' => 'Лог модерации', 'default' => true],
        'reports'    => ['label' => 'Жалобы', 'default' => true],
        'service'    => ['label' => 'Служебные (прочитанное, просмотры, счётчики)', 'default' => false],
    ];

    private const FILE              = 'settings/mail';
    private const CONTENT_FILE      = 'settings/content';
    private const REGISTRATION_FILE = 'settings/registration';
    private const POSTS_FILE        = 'settings/posts';
    private const BACKUP_FILE       = 'settings/backup';
    private const ATTACHMENTS_FILE  = 'settings/attachments';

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

    /** Можно ли реально отправлять письма (site_url обязателен для безопасных ссылок) */
    public static function mailReady(?array $settings = null): bool
    {
        $s = $settings ?? self::mail();
        return !empty($s['enabled'])
            && (string)($s['host'] ?? '') !== ''
            && filter_var((string)($s['from_email'] ?? ''), FILTER_VALIDATE_EMAIL) !== false
            && self::validSiteUrl((string)($s['site_url'] ?? ''));
    }

    /** Корректный базовый адрес форума для ссылок в письмах: http(s)://host. */
    public static function validSiteUrl(string $url): bool
    {
        if ($url === '' || mb_strlen($url) > 300) return false;
        if (!preg_match('~^https?://~i', $url)) return false;
        return filter_var($url, FILTER_VALIDATE_URL) !== false;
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

    /**
     * Раздел «Регистрация». Отсутствующий файл = основной режим (полноценная
     * регистрация с активацией по e-mail) и пустой список запрещённых доменов —
     * миграция не нужна. Значения нормализуются при чтении.
     *
     * @return array{method: string, blocked_domains: array<int, string>}
     */
    public static function registration(): array
    {
        $data = FileDB::jsonRead(self::REGISTRATION_FILE);
        $method = (string)($data['method'] ?? 'full');
        return [
            'method'          => isset(self::REG_METHODS[$method]) ? $method : 'full',
            'blocked_domains' => self::normalizeDomains((array)($data['blocked_domains'] ?? [])),
        ];
    }

    public static function saveRegistration(array $fields): void
    {
        FileDB::mutate(self::REGISTRATION_FILE, function (array &$data) use ($fields): void {
            $data = $fields;
        });

        // Подсказка об активации в модалке регистрации живёт в гостевом
        // micro-cache — смена метода должна его инвалидировать.
        ContentVersion::bump();
    }

    /**
     * Действующий метод регистрации: полноценный возможен только при готовом
     * почтовом сервере, иначе автоматически используется упрощённый.
     */
    public static function registrationMethod(): string
    {
        return self::registration()['method'] === 'full' && self::mailReady() ? 'full' : 'simple';
    }

    /** Требуется ли активация аккаунта после регистрации. */
    public static function registrationRequiresActivation(): bool
    {
        return self::registrationMethod() === 'full';
    }

    /** Запрещён ли домен e-mail: сам домен и любые его поддомены. */
    public static function isBlockedEmailDomain(string $email): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) return false;
        $domain = mb_strtolower(substr($email, $at + 1));
        if ($domain === '') return false;
        foreach (self::registration()['blocked_domains'] as $blocked) {
            if ($domain === $blocked || str_ends_with($domain, '.' . $blocked)) return true;
        }
        return false;
    }

    /**
     * Нормализация списка доменов: нижний регистр, без ведущего @, дедупликация,
     * только корректные доменные имена. Испорченный файл не должен ломать регистрацию.
     *
     * @param array<int, mixed> $domains
     * @return array<int, string>
     */
    public static function normalizeDomains(array $domains): array
    {
        $out = [];
        foreach ($domains as $domain) {
            $domain = ltrim(mb_strtolower(trim((string)$domain)), '@');
            if ($domain === '' || mb_strlen($domain) > 253) continue;
            if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)*$/', $domain)) continue;
            $out[$domain] = true;
        }
        return array_keys($out);
    }

    /**
     * Раздел «Сообщения». Отсутствующий файл = значения по умолчанию
     * (20 000 символов, редактирование бессрочно) — миграция не нужна.
     * Значения нормализуются при чтении: испорченный файл не должен ломать форум.
     *
     * max_length       — предельная длина сообщения в символах;
     * min_length       — минимальная длина сообщения (0 — без минимума);
     * title_min_length — минимальная длина заголовка темы;
     * title_max_length — предельная длина заголовка темы;
     * excerpt_length   — длина превью сообщения в ленте;
     * edit_window      — сколько минут автор может править своё сообщение (0 — бессрочно).
     *
     * @return array{max_length: int, min_length: int, title_min_length: int, title_max_length: int, excerpt_length: int, edit_window: int}
     */
    public static function posts(): array
    {
        $data = FileDB::jsonRead(self::POSTS_FILE);

        $maxLength = self::clamp(
            (int)($data['max_length'] ?? self::POST_DEFAULT_MAX_LENGTH),
            self::POST_MIN_MAX_LENGTH,
            self::POST_MAX_MAX_LENGTH
        );
        $titleMax = self::clamp(
            (int)($data['title_max_length'] ?? self::POST_DEFAULT_TITLE_MAX_LENGTH),
            self::POST_MIN_TITLE_MAX_LENGTH,
            self::POST_MAX_TITLE_MAX_LENGTH
        );

        return [
            'max_length'       => $maxLength,
            'min_length'       => self::clamp(
                (int)($data['min_length'] ?? self::POST_DEFAULT_MIN_LENGTH),
                self::POST_MIN_MIN_LENGTH,
                min(self::POST_MAX_MIN_LENGTH, $maxLength)
            ),
            'title_min_length' => self::clamp(
                (int)($data['title_min_length'] ?? self::POST_DEFAULT_TITLE_MIN_LENGTH),
                self::POST_MIN_TITLE_MIN_LENGTH,
                $titleMax
            ),
            'title_max_length' => $titleMax,
            'excerpt_length'   => self::clamp(
                (int)($data['excerpt_length'] ?? self::POST_DEFAULT_EXCERPT_LENGTH),
                self::POST_MIN_EXCERPT_LENGTH,
                self::POST_MAX_EXCERPT_LENGTH
            ),
            'edit_window'      => self::clamp(
                (int)($data['edit_window'] ?? self::POST_DEFAULT_EDIT_WINDOW),
                0,
                self::POST_MAX_EDIT_WINDOW
            ),
        ];
    }

    public static function savePosts(array $fields): void
    {
        FileDB::mutate(self::POSTS_FILE, function (array &$data) use ($fields): void {
            $data = $fields;
        });

        // Меню правок и формы ответа на страницах тем зависят от этих настроек —
        // сбрасываем гостевой micro-cache (как и другие настройки контента).
        ContentVersion::bump();
    }

    /**
     * Раздел «Вложения». Отсутствующий файл = значения по умолчанию (вложения
     * включены, 5 файлов по 5 МБ, всего 25 МБ, миниатюры 240×160) — миграция
     * не нужна. Значения нормализуются при чтении.
     *
     * Вкладка «Настройки»: enabled, max_file_mb, max_total_mb, max_files, extensions.
     * Вкладка «Изображения»: thumbs, thumb_width/height, image_max_width/height,
     * resize_width/height (уменьшение до рамки, если разрешение выше лимита).
     */
    public static function attachments(): array
    {
        $data = FileDB::jsonRead(self::ATTACHMENTS_FILE);

        $extensions = self::normalizeExtensions($data['extensions'] ?? self::ATT_DEFAULT_EXTENSIONS);
        if ($extensions === []) $extensions = self::ATT_DEFAULT_EXTENSIONS;

        $dim = static fn (string $key, int $default): int => self::clamp(
            (int)($data[$key] ?? $default),
            self::ATT_DIM_MIN,
            self::ATT_DIM_MAX
        );

        return [
            'enabled'          => array_key_exists('enabled', $data) ? !empty($data['enabled']) : true,
            'max_file_mb'      => self::clamp(
                (int)($data['max_file_mb'] ?? self::ATT_DEFAULT_MAX_FILE_MB),
                self::ATT_MIN_FILE_MB,
                self::ATT_MAX_FILE_MB
            ),
            'max_total_mb'     => self::clamp(
                (int)($data['max_total_mb'] ?? self::ATT_DEFAULT_MAX_TOTAL_MB),
                self::ATT_MIN_FILE_MB,
                self::ATT_MAX_TOTAL_MB
            ),
            'max_files'        => self::clamp(
                (int)($data['max_files'] ?? self::ATT_DEFAULT_MAX_FILES),
                self::ATT_MIN_FILES,
                self::ATT_MAX_FILES
            ),
            'extensions'       => $extensions,
            'thumbs'           => array_key_exists('thumbs', $data) ? !empty($data['thumbs']) : true,
            'thumb_width'      => $dim('thumb_width', 240),
            'thumb_height'     => $dim('thumb_height', 160),
            'image_max_width'  => $dim('image_max_width', 1920),
            'image_max_height' => $dim('image_max_height', 1080),
            'resize_width'     => $dim('resize_width', 1280),
            'resize_height'    => $dim('resize_height', 720),
        ];
    }

    public static function saveAttachments(array $fields): void
    {
        FileDB::mutate(self::ATTACHMENTS_FILE, function (array &$data) use ($fields): void {
            $data = $fields;
        });

        // Кнопка «Вложения» и блок вложений под сообщениями зависят от настроек.
        ContentVersion::bump();
    }

    /**
     * Нормализация списка расширений: строка «jpg, png, zip» или массив;
     * нижний регистр, без точки, только латиница/цифры до 10 символов,
     * дедупликация, не больше 40 штук. Заведомо запрещённые форматы
     * (Attachment::DENIED_EXT) отбрасываются, чтобы не показывать их как «разрешённые».
     *
     * @param array<int, mixed>|string $value
     * @return array<int, string>
     */
    public static function normalizeExtensions(array|string $value): array
    {
        $parts = is_array($value) ? $value : (preg_split('/[\s,;]+/', $value) ?: []);
        $out = [];
        foreach ($parts as $ext) {
            $ext = ltrim(strtolower(trim((string)$ext)), '.');
            if ($ext === '' || preg_match('/^[a-z0-9]{1,10}$/', $ext) !== 1) continue;
            // Заведомо запрещённые форматы не показываем как «разрешённые»:
            // create() всё равно их отклонит (Attachment::DENIED_EXT).
            if (in_array($ext, Attachment::DENIED_EXT, true)) continue;
            $out[$ext] = true;
            if (count($out) >= 40) break;
        }
        return array_keys($out);
    }

    /**
     * Раздел «Резервное копирование». Отсутствующий файл = бэкапы включены,
     * 7 копий, раз в сутки, все основные категории (служебные — нет).
     * @return array{enabled: bool, keep: int, period_hours: int, include: array<string, bool>}
     */
    public static function backup(): array
    {
        $data = FileDB::jsonRead(self::BACKUP_FILE);
        $raw  = (array)($data['include'] ?? []);
        $include = [];
        foreach (self::BACKUP_CATEGORIES as $key => $meta) {
            $include[$key] = array_key_exists($key, $raw) ? !empty($raw[$key]) : (bool)$meta['default'];
        }
        return [
            'enabled'      => array_key_exists('enabled', $data) ? !empty($data['enabled']) : true,
            'keep'         => self::clamp((int)($data['keep'] ?? 7), self::BACKUP_KEEP_MIN, self::BACKUP_KEEP_MAX),
            'period_hours' => self::clamp((int)($data['period_hours'] ?? 24), self::BACKUP_PERIOD_MIN_H, self::BACKUP_PERIOD_MAX_H),
            'include'      => $include,
        ];
    }

    public static function saveBackup(array $fields): void
    {
        FileDB::mutate(self::BACKUP_FILE, function (array &$data) use ($fields): void {
            $data = $fields;
        });
    }
}