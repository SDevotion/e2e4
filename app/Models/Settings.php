<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\ContentVersion;
use App\Core\Db;

/**
 * Настройки форума в таблице settings базы SQLite (этап 0 миграции).
 * Одна строка на группу: name — ключ группы, value — JSON с полями.
 *
 *  - mail         — почтовый сервер (раздел «Почта»);
 *  - content      — «Темы и сообщения»: горячие темы;
 *  - registration — «Регистрация»: метод и запрещённые домены;
 *  - regparams    — «Регистрация»: параметры имени/пароля/активации;
 *  - posts        — «Сообщения»: размер и окно редактирования;
 *  - polls        — «Опросы»: включение, лимиты и длительности;
 *  - reactions    — «Реакции»: включение, лимиты и форматы картинок, личные реакции;
 *  - attachments  — «Вложения»: лимиты, форматы, изображения, пробник по хэшу;
 *  - backup       — «Резервное копирование».
 *
 * Per-request снапшот строк (self::$local) — по одному чтению на запрос.
 * ЗАПИСЬ СБРАСЫВАЕТ снапшот, а не кэширует записанное:
 * следующее чтение идёт в БД и видит записи других процессов (воркер/дочерние).
 */
final class Settings
{
    public const ENCRYPTIONS = [
        'ssl'  => 'SSL/TLS (обычно порт 465)',
        'tls'  => 'STARTTLS (обычно порт 587)',
        'none' => 'Без шифрования (обычно порт 25)',
    ];

    public const REG_METHODS = [
        'full'   => 'Полноценная регистрация',
        'simple' => 'Упрощённая регистрация',
    ];

    /**
     * Параметры регистрации (админка → Пользователи → Регистрация → Параметры).
     * Дефолты в точности повторяют прежние константы AuthController/EmailVerification:
     * имя 3–20 (латиница, кириллица, цифры, подчёркивание), пароль от 6 символов,
     * ссылка активации 72 часа (3 дня). Без изменения настроек поведение не меняется.
     */
    public const REG_NAME_CHARS = [
        'latin'      => ['label' => 'Латинские буквы (a–z, A–Z)', 'short' => 'латинские буквы', 'class' => 'a-zA-Z', 'default' => true],
        'cyrillic'   => ['label' => 'Кириллические буквы (а–я, А–Я, ё, Ё)', 'short' => 'кириллические буквы', 'class' => 'а-яА-ЯёЁ', 'default' => true],
        'digits'     => ['label' => 'Цифры (0–9)', 'short' => 'цифры', 'class' => '0-9', 'default' => true],
        'underscore' => ['label' => 'Подчёркивание (_)', 'short' => 'подчёркивание', 'class' => '_', 'default' => true],
        'hyphen'     => ['label' => 'Дефис (-)', 'short' => 'дефис', 'class' => '\-', 'default' => false],
        'dot'        => ['label' => 'Точка (.)', 'short' => 'точка', 'class' => '.', 'default' => false],
        'space'      => ['label' => 'Пробел', 'short' => 'пробел', 'class' => ' ', 'default' => false],
    ];
    public const REG_NAME_DEFAULT_MIN  = 3;
    public const REG_NAME_DEFAULT_MAX  = 20;
    public const REG_NAME_MIN_BOUND    = 1;
    public const REG_NAME_MAX_BOUND    = 64;
    public const REG_PASS_DEFAULT_MIN  = 6;
    public const REG_PASS_DEFAULT_MAX  = 72; // bcrypt хэширует не более 72 байт
    public const REG_PASS_MIN_BOUND    = 4;
    public const REG_PASS_MAX_BOUND    = 72;
    public const REG_ACT_DEFAULT_HOURS = 72;  // 3 дня — прежний EmailVerification::TTL
    public const REG_ACT_MIN_HOURS     = 1;
    public const REG_ACT_MAX_HOURS     = 720; // 30 дней

    public const HOT_DEFAULT_WINDOW   = 60;
    public const HOT_DEFAULT_POSTS    = 10;
    public const HOT_DEFAULT_DURATION = 60;
    public const HOT_MIN_WINDOW       = 5;
    public const HOT_MAX_WINDOW       = 1440;
    public const HOT_MIN_POSTS        = 1;
    public const HOT_MAX_POSTS        = 1000;
    public const HOT_MIN_DURATION     = 5;
    public const HOT_MAX_DURATION     = 10080;

    public const POST_DEFAULT_MAX_LENGTH = 20000;
    public const POST_MIN_MAX_LENGTH     = 100;
    public const POST_MAX_MAX_LENGTH     = 1000000;
    public const POST_DEFAULT_EDIT_WINDOW = 0;
    public const POST_MAX_EDIT_WINDOW     = 525600;

    public const POST_DEFAULT_MIN_LENGTH = 2;
    public const POST_MIN_MIN_LENGTH     = 0;
    public const POST_MAX_MIN_LENGTH     = 1000;

    public const POST_DEFAULT_TITLE_MIN_LENGTH = 3;
    public const POST_MIN_TITLE_MIN_LENGTH     = 1;
    public const POST_MAX_TITLE_MIN_LENGTH     = 500;
    public const POST_DEFAULT_TITLE_MAX_LENGTH = 150;
    public const POST_MIN_TITLE_MAX_LENGTH     = 10;
    public const POST_MAX_TITLE_MAX_LENGTH     = 500;

    public const POST_DEFAULT_EXCERPT_LENGTH = 600;
    public const POST_MIN_EXCERPT_LENGTH     = 100;
    public const POST_MAX_EXCERPT_LENGTH     = 5000;

    /**
     * Опросы. Дефолты в точности повторяют прежние константы Poll
     * (MIN_OPTIONS=2, MAX_OPTIONS=10, MAX_QUESTION=200, MAX_OPTION=120,
     * минимум вопроса 3, минимум варианта 1, список длительностей),
     * поэтому без изменения настроек поведение форума не меняется.
     */
    public const POLL_MIN_OPTIONS          = 2;
    public const POLL_MAX_OPTIONS          = 30;
    public const POLL_DEFAULT_MIN_OPTIONS  = 2;
    public const POLL_DEFAULT_MAX_OPTIONS  = 10;
    public const POLL_MIN_QUESTION         = 1;
    public const POLL_MAX_QUESTION         = 500;
    public const POLL_DEFAULT_QUESTION_MIN = 3;
    public const POLL_DEFAULT_QUESTION_MAX = 200;
    public const POLL_MIN_OPTION           = 1;
    public const POLL_MAX_OPTION           = 300;
    public const POLL_DEFAULT_OPTION_MIN   = 1;
    public const POLL_DEFAULT_OPTION_MAX   = 120;
    public const POLL_MAX_DURATION         = 525600;
    public const POLL_MAX_DURATIONS        = 12;
    public const POLL_DEFAULT_DURATIONS    = [0, 60, 360, 720, 1440, 10080];

    /**
     * Реакции (админка → Форум → Реакции). Реакции — маленькие иконки,
     * поэтому лимиты скромнее вложений: файл в КБ, картинка в пикселях.
     * Превышение размеров — отказ загрузки (без ресайза: анимация GIF/WebP
     * сохраняется). Анимированные WebP и GIF разрешены самим форматом.
     * personal_limit — сколько личных реакций может создать пользователь
     * с правом reaction.personal; 0 — создание недоступно.
     */
    public const REACT_FORMATS = [
        'png'  => 'PNG',
        'jpg'  => 'JPG',
        'jpeg' => 'JPEG',
        'webp' => 'WebP (включая анимированный)',
        'gif'  => 'GIF (анимированный)',
    ];
    public const REACT_DEFAULT_MAX_KB   = 256;
    public const REACT_MIN_KB           = 1;
    public const REACT_MAX_KB           = 2048;
    public const REACT_DIM_MIN          = 16;
    public const REACT_DIM_MAX          = 512;
    public const REACT_DEFAULT_WIDTH    = 128;
    public const REACT_DEFAULT_HEIGHT   = 128;
    public const REACT_PERSONAL_MIN     = 0;
    public const REACT_PERSONAL_MAX     = 100;
    public const REACT_DEFAULT_PERSONAL = 10;
    /** Сколько разных реакций один пользователь может держать на одном сообщении (0 — без лимита). */
    public const REACT_PER_POST_MIN     = 0;
    public const REACT_PER_POST_MAX     = 100;
    public const REACT_DEFAULT_PER_POST = 10;
    /** Квота диска на пользователя для личных реакций, КБ (0 — без лимита). */
    public const REACT_QUOTA_MIN        = 0;
    public const REACT_QUOTA_MAX        = 102400;
    public const REACT_DEFAULT_QUOTA    = 2048;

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

    public const BACKUP_KEEP_MIN     = 1;
    public const BACKUP_KEEP_MAX     = 30;
    public const BACKUP_PERIOD_MIN_H = 1;
    public const BACKUP_PERIOD_MAX_H = 168;

    public const BACKUP_CATEGORIES = [
        'content'    => ['label' => 'Темы, сообщения, опросы', 'default' => true],
        'attachments' => ['label' => 'Вложения (файлы сообщений)', 'default' => true],
        'reactions'  => ['label' => 'Реакции (иконки)', 'default' => true],
        'users'      => ['label' => 'Пользователи и роли', 'default' => true],
        'settings'   => ['label' => 'Настройки форума', 'default' => true],
        'revisions'  => ['label' => 'Ревизии правок и снапшоты опросов', 'default' => true],
        'trash'      => ['label' => 'Корзина (удалённые данные)', 'default' => true],
        'moderation' => ['label' => 'Лог модерации', 'default' => true],
        'reports'    => ['label' => 'Жалобы', 'default' => true],
        'service'    => ['label' => 'Служебные (прочитанное, просмотры, счётчики)', 'default' => false],
    ];

    /** @var array<string, array> per-request снапшот строк settings */
    private static array $local = [];

    private static function read(string $name): array
    {
        if (isset(self::$local[$name])) return self::$local[$name];
        $data = [];
        $raw = Db::scalar('SELECT value FROM settings WHERE name = ?', [$name]);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $data = $decoded;
        }
        return self::$local[$name] = $data;
    }

    private static function write(string $name, array $fields): void
    {
        $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Db::run(
            'INSERT INTO settings(name, value) VALUES(?, ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value',
            [$name, $json]
        );
        // Сбрасываем снапшот, а не кэшируем записанное —
        // следующее чтение идёт в БД (видно записи других процессов).
        unset(self::$local[$name]);
    }

    public static function mail(): array
    {
        $data = self::read('mail');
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
        self::write('mail', $fields);
    }

    public static function mailReady(?array $settings = null): bool
    {
        $s = $settings ?? self::mail();
        return !empty($s['enabled'])
            && (string)($s['host'] ?? '') !== ''
            && filter_var((string)($s['from_email'] ?? ''), FILTER_VALIDATE_EMAIL) !== false
            && self::validSiteUrl((string)($s['site_url'] ?? ''));
    }

    public static function validSiteUrl(string $url): bool
    {
        if ($url === '' || mb_strlen($url) > 300) return false;
        if (!preg_match('~^https?://~i', $url)) return false;
        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * @return array{hot_enabled: bool, hot_window: int, hot_posts: int, hot_duration: int}
     */
    public static function content(): array
    {
        $data = self::read('content');
        return [
            'hot_enabled'  => array_key_exists('hot_enabled', $data) ? !empty($data['hot_enabled']) : true,
            'hot_window'   => self::clamp((int)($data['hot_window'] ?? self::HOT_DEFAULT_WINDOW), self::HOT_MIN_WINDOW, self::HOT_MAX_WINDOW),
            'hot_posts'    => self::clamp((int)($data['hot_posts'] ?? self::HOT_DEFAULT_POSTS), self::HOT_MIN_POSTS, self::HOT_MAX_POSTS),
            'hot_duration' => self::clamp(self::durationMinutes($data), self::HOT_MIN_DURATION, self::HOT_MAX_DURATION),
        ];
    }

    public static function saveContent(array $fields): void
    {
        self::write('content', $fields);
        ContentVersion::bump();
    }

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
     * @return array{method: string, blocked_domains: array<int, string>}
     */
    public static function registration(): array
    {
        $data = self::read('registration');
        $method = (string)($data['method'] ?? 'full');
        return [
            'method'          => isset(self::REG_METHODS[$method]) ? $method : 'full',
            'blocked_domains' => self::normalizeDomains((array)($data['blocked_domains'] ?? [])),
        ];
    }

    public static function saveRegistration(array $fields): void
    {
        self::write('registration', $fields);
        ContentVersion::bump();
    }

    public static function registrationMethod(): string
    {
        return self::registration()['method'] === 'full' && self::mailReady() ? 'full' : 'simple';
    }

    public static function registrationRequiresActivation(): bool
    {
        return self::registrationMethod() === 'full';
    }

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
     * Параметры регистрации: допустимые символы и длина имени, длина пароля,
     * срок действия ссылки активации. Отдельная группа settings (regparams),
     * не пересекается с методом/доменами (registration).
     *
     * @return array{name_chars: array<int,string>, name_min: int, name_max: int, pass_min: int, pass_max: int, activation_hours: int}
     */
    public static function registrationParams(): array
    {
        $data = self::read('regparams');
        $nameMax = self::clamp((int)($data['name_max'] ?? self::REG_NAME_DEFAULT_MAX), self::REG_NAME_MIN_BOUND, self::REG_NAME_MAX_BOUND);
        $passMax = self::clamp((int)($data['pass_max'] ?? self::REG_PASS_DEFAULT_MAX), self::REG_PASS_MIN_BOUND, self::REG_PASS_MAX_BOUND);
        return [
            'name_chars'       => self::normalizeNameChars($data['name_chars'] ?? self::defaultNameChars()),
            'name_min'         => self::clamp((int)($data['name_min'] ?? self::REG_NAME_DEFAULT_MIN), self::REG_NAME_MIN_BOUND, $nameMax),
            'name_max'         => $nameMax,
            'pass_min'         => self::clamp((int)($data['pass_min'] ?? self::REG_PASS_DEFAULT_MIN), self::REG_PASS_MIN_BOUND, $passMax),
            'pass_max'         => $passMax,
            'activation_hours' => self::clamp((int)($data['activation_hours'] ?? self::REG_ACT_DEFAULT_HOURS), self::REG_ACT_MIN_HOURS, self::REG_ACT_MAX_HOURS),
        ];
    }

    public static function saveRegistrationParams(array $fields): void
    {
        self::write('regparams', $fields);
        ContentVersion::bump();
    }

    /** @return array<int,string> */
    public static function defaultNameChars(): array
    {
        $out = [];
        foreach (self::REG_NAME_CHARS as $key => $meta) if ($meta['default']) $out[] = $key;
        return $out;
    }

    /**
     * Оставляет только известные группы символов в порядке реестра, без повторов.
     * Пустой/мусорный набор откатывается к дефолтному (как normalizeDurations).
     * @param array<int,mixed> $chars
     * @return array<int,string>
     */
    public static function normalizeNameChars(array $chars): array
    {
        $out = [];
        foreach (self::REG_NAME_CHARS as $key => $meta) {
            if (in_array($key, $chars, true)) $out[] = $key;
        }
        return $out === [] ? self::defaultNameChars() : $out;
    }

    /** Regex имени пользователя из настроек (классы символов — константы, не ввод). */
    public static function usernamePattern(?array $params = null): string
    {
        $p = $params ?? self::registrationParams();
        $class = '';
        foreach ($p['name_chars'] as $key) $class .= self::REG_NAME_CHARS[$key]['class'];
        return '/^[' . $class . ']{' . $p['name_min'] . ',' . $p['name_max'] . '}$/u';
    }

    /** Человекочитаемое правило имени для ошибок и подсказок форм. */
    public static function usernameRuleText(?array $params = null): string
    {
        $p = $params ?? self::registrationParams();
        $parts = [];
        foreach ($p['name_chars'] as $key) $parts[] = self::REG_NAME_CHARS[$key]['short'];
        return $p['name_min'] . '–' . $p['name_max'] . ' символов: ' . implode(', ', $parts);
    }

    /**
     * Ошибки длины пароля по настройкам (минимум/максимум в символах) и
     * жёсткому лимиту bcrypt в 72 байта. $label — префикс сообщения.
     * @return array<int,string>
     */
    public static function passwordLengthErrors(string $password, string $label = 'Пароль'): array
    {
        $p = self::registrationParams();
        $errors = [];
        $len = mb_strlen($password);
        if ($len < $p['pass_min']) {
            $errors[] = $label . ': минимум ' . $p['pass_min'] . ' ' . self::plural($p['pass_min'], 'символ', 'символа', 'символов') . '.';
        }
        if ($len > $p['pass_max']) {
            $errors[] = $label . ': максимум ' . $p['pass_max'] . ' ' . self::plural($p['pass_max'], 'символ', 'символа', 'символов') . '.';
        }
        if (strlen($password) > 72) {
            $errors[] = $label . ': слишком длинный — предел хэширования 72 байта (символы кириллицы занимают 2 байта).';
        }
        return $errors;
    }

    /** Срок действия ссылки активации текстом: «3 дня», «12 часов», «1 час». */
    public static function activationTtlText(?int $hours = null): string
    {
        $hours ??= self::registrationParams()['activation_hours'];
        if ($hours >= 24 && $hours % 24 === 0) {
            $days = intdiv($hours, 24);
            return $days . ' ' . self::plural($days, 'день', 'дня', 'дней');
        }
        return $hours . ' ' . self::plural($hours, 'час', 'часа', 'часов');
    }

    /** Русская форма множественного числа: 1 символ / 2 символа / 5 символов. */
    public static function plural(int $n, string $one, string $few, string $many): string
    {
        $m10 = $n % 10;
        $m100 = $n % 100;
        if ($m10 === 1 && $m100 !== 11) return $one;
        if ($m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14)) return $few;
        return $many;
    }

    /**
     * @return array{max_length: int, min_length: int, title_min_length: int, title_max_length: int, excerpt_length: int, edit_window: int}
     */
    public static function posts(): array
    {
        $data = self::read('posts');
        $maxLength = self::clamp((int)($data['max_length'] ?? self::POST_DEFAULT_MAX_LENGTH), self::POST_MIN_MAX_LENGTH, self::POST_MAX_MAX_LENGTH);
        $titleMax = self::clamp((int)($data['title_max_length'] ?? self::POST_DEFAULT_TITLE_MAX_LENGTH), self::POST_MIN_TITLE_MAX_LENGTH, self::POST_MAX_TITLE_MAX_LENGTH);
        return [
            'max_length'       => $maxLength,
            'min_length'       => self::clamp((int)($data['min_length'] ?? self::POST_DEFAULT_MIN_LENGTH), self::POST_MIN_MIN_LENGTH, min(self::POST_MAX_MIN_LENGTH, $maxLength)),
            'title_min_length' => self::clamp((int)($data['title_min_length'] ?? self::POST_DEFAULT_TITLE_MIN_LENGTH), self::POST_MIN_TITLE_MIN_LENGTH, $titleMax),
            'title_max_length' => $titleMax,
            'excerpt_length'   => self::clamp((int)($data['excerpt_length'] ?? self::POST_DEFAULT_EXCERPT_LENGTH), self::POST_MIN_EXCERPT_LENGTH, self::POST_MAX_EXCERPT_LENGTH),
            'edit_window'      => self::clamp((int)($data['edit_window'] ?? self::POST_DEFAULT_EDIT_WINDOW), 0, self::POST_MAX_EDIT_WINDOW),
        ];
    }

    public static function savePosts(array $fields): void
    {
        self::write('posts', $fields);
        ContentVersion::bump();
    }

    /**
     * Опросы (админка → Форум → Опросы). Минимумы не могут превышать
     * максимумы — clamp по тому же правилу, что и posts().
     *
     * @return array{enabled: bool, min_options: int, max_options: int, question_min_length: int, question_max_length: int, option_min_length: int, option_max_length: int, durations: array<int, int>}
     */
    public static function polls(): array
    {
        $data = self::read('polls');
        $maxOptions  = self::clamp((int)($data['max_options'] ?? self::POLL_DEFAULT_MAX_OPTIONS), self::POLL_MIN_OPTIONS, self::POLL_MAX_OPTIONS);
        $questionMax = self::clamp((int)($data['question_max_length'] ?? self::POLL_DEFAULT_QUESTION_MAX), self::POLL_MIN_QUESTION, self::POLL_MAX_QUESTION);
        $optionMax   = self::clamp((int)($data['option_max_length'] ?? self::POLL_DEFAULT_OPTION_MAX), self::POLL_MIN_OPTION, self::POLL_MAX_OPTION);
        return [
            'enabled'             => array_key_exists('enabled', $data) ? !empty($data['enabled']) : true,
            'min_options'         => self::clamp((int)($data['min_options'] ?? self::POLL_DEFAULT_MIN_OPTIONS), self::POLL_MIN_OPTIONS, $maxOptions),
            'max_options'         => $maxOptions,
            'question_min_length' => self::clamp((int)($data['question_min_length'] ?? self::POLL_DEFAULT_QUESTION_MIN), self::POLL_MIN_QUESTION, $questionMax),
            'question_max_length' => $questionMax,
            'option_min_length'   => self::clamp((int)($data['option_min_length'] ?? self::POLL_DEFAULT_OPTION_MIN), self::POLL_MIN_OPTION, $optionMax),
            'option_max_length'   => $optionMax,
            'durations'           => self::normalizeDurations($data['durations'] ?? self::POLL_DEFAULT_DURATIONS),
        ];
    }

    public static function savePolls(array $fields): void
    {
        self::write('polls', $fields);
        ContentVersion::bump();
    }

    /**
     * Список длительностей голосования в минутах: целые 0…POLL_MAX_DURATION,
     * без повторов, по возрастанию, не больше POLL_MAX_DURATIONS.
     * Пустой/мусорный список откатывается к прежнему набору пресетов.
     *
     * @param array<int, mixed>|string $value
     * @return array<int, int>
     */
    public static function normalizeDurations(array|string $value): array
    {
        $parts = is_array($value) ? $value : (preg_split('/[\s,;]+/', $value) ?: []);
        $out = [];
        foreach ($parts as $part) {
            $part = trim((string)$part);
            if ($part === '' || preg_match('/^\d{1,7}$/', $part) !== 1) continue;
            $minutes = (int)$part;
            if ($minutes > self::POLL_MAX_DURATION) continue;
            $out[$minutes] = true;
            if (count($out) >= self::POLL_MAX_DURATIONS) break;
        }
        if ($out === []) $out = array_fill_keys(self::POLL_DEFAULT_DURATIONS, true);
        $minutes = array_keys($out);
        sort($minutes);
        return $minutes;
    }

    /**
     * Реакции (админка → Форум → Реакции).
     * enabled — общий тумблер; allow_self — можно ли реагировать на свои
     * сообщения; max_file_kb — размер загружаемого файла; max_width/max_height —
     * предел размеров картинки (превышение — отказ, без ресайза); formats —
     * разрешённые форматы (анимация WebP/GIF разрешена самим форматом);
     * personal_limit — число личных реакций на пользователя (0 — создание
     * недоступно даже с правом reaction.personal).
     *
     * @return array{enabled: bool, allow_self: bool, max_file_kb: int, max_width: int, max_height: int, formats: array<int, string>, personal_limit: int}
     */
    public static function reactions(): array
    {
        $data = self::read('reactions');
        $formats = self::normalizeReactionFormats($data['formats'] ?? array_keys(self::REACT_FORMATS));
        if ($formats === []) $formats = array_keys(self::REACT_FORMATS);
        return [
            'enabled'        => array_key_exists('enabled', $data) ? !empty($data['enabled']) : true,
            'allow_self'     => !empty($data['allow_self']),
            'max_file_kb'    => self::clamp((int)($data['max_file_kb'] ?? self::REACT_DEFAULT_MAX_KB), self::REACT_MIN_KB, self::REACT_MAX_KB),
            'max_width'      => self::clamp((int)($data['max_width'] ?? self::REACT_DEFAULT_WIDTH), self::REACT_DIM_MIN, self::REACT_DIM_MAX),
            'max_height'     => self::clamp((int)($data['max_height'] ?? self::REACT_DEFAULT_HEIGHT), self::REACT_DIM_MIN, self::REACT_DIM_MAX),
            'formats'        => $formats,
            'personal_limit' => self::clamp((int)($data['personal_limit'] ?? self::REACT_DEFAULT_PERSONAL), self::REACT_PERSONAL_MIN, self::REACT_PERSONAL_MAX),
            'max_per_post'   => self::clamp((int)($data['max_per_post'] ?? self::REACT_DEFAULT_PER_POST), self::REACT_PER_POST_MIN, self::REACT_PER_POST_MAX),
            'personal_quota_kb' => self::clamp((int)($data['personal_quota_kb'] ?? self::REACT_DEFAULT_QUOTA), self::REACT_QUOTA_MIN, self::REACT_QUOTA_MAX),
        ];
    }

    public static function saveReactions(array $fields): void
    {
        self::write('reactions', $fields);
        ContentVersion::bump();
    }

    /**
     * Только известные форматы реакций, в порядке реестра, без повторов.
     * Пустой результат — ошибка формы (контроллер), геттер откатывается
     * к полному набору, как normalizeExtensions у вложений.
     *
     * @param array<int, mixed>|string $value
     * @return array<int, string>
     */
    public static function normalizeReactionFormats(array|string $value): array
    {
        $parts = is_array($value) ? $value : (preg_split('/[\s,;]+/', $value) ?: []);
        $parts = array_map(static fn ($v): string => strtolower(trim((string)$v)), $parts);
        $out = [];
        foreach (self::REACT_FORMATS as $key => $label) {
            if (in_array($key, $parts, true)) $out[] = $key;
        }
        return $out;
    }

    /**
     * Вложения. Хранилище всегда контент-адресуемое: один физический файл на
     * уникальное содержимое, повторная загрузка ссылается на существующий блоб
     * (это архитектура, а не опция — тумблера у неё нет).
     *
     * dedup_probe — единственная настройка дедупликации: клиентский пробник по
     * хэшу. Браузер считает SHA-256 и спрашивает сервер, есть ли такой файл;
     * при совпадении байты по сети не передаются. Требует HTTPS (crypto.subtle);
     * выключение возвращает обычную загрузку, но файлы по-прежнему не дублируются.
     */
    public static function attachments(): array
    {
        $data = self::read('attachments');
        $extensions = self::normalizeExtensions($data['extensions'] ?? self::ATT_DEFAULT_EXTENSIONS);
        if ($extensions === []) $extensions = self::ATT_DEFAULT_EXTENSIONS;
        $dim = static fn (string $key, int $default): int => self::clamp((int)($data[$key] ?? $default), self::ATT_DIM_MIN, self::ATT_DIM_MAX);
        return [
            'enabled'          => array_key_exists('enabled', $data) ? !empty($data['enabled']) : true,
            'max_file_mb'      => self::clamp((int)($data['max_file_mb'] ?? self::ATT_DEFAULT_MAX_FILE_MB), self::ATT_MIN_FILE_MB, self::ATT_MAX_FILE_MB),
            'max_total_mb'     => self::clamp((int)($data['max_total_mb'] ?? self::ATT_DEFAULT_MAX_TOTAL_MB), self::ATT_MIN_FILE_MB, self::ATT_MAX_TOTAL_MB),
            'max_files'        => self::clamp((int)($data['max_files'] ?? self::ATT_DEFAULT_MAX_FILES), self::ATT_MIN_FILES, self::ATT_MAX_FILES),
            'extensions'       => $extensions,
            'thumbs'           => array_key_exists('thumbs', $data) ? !empty($data['thumbs']) : true,
            'thumb_width'      => $dim('thumb_width', 240),
            'thumb_height'     => $dim('thumb_height', 160),
            'image_max_width'  => $dim('image_max_width', 1920),
            'image_max_height' => $dim('image_max_height', 1080),
            'resize_width'     => $dim('resize_width', 1280),
            'resize_height'    => $dim('resize_height', 720),
            'dedup_probe'      => array_key_exists('dedup_probe', $data) ? !empty($data['dedup_probe']) : true,
        ];
    }

    public static function saveAttachments(array $fields): void
    {
        self::write('attachments', $fields);
        ContentVersion::bump();
    }

    /**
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
            if (in_array($ext, Attachment::DENIED_EXT, true)) continue;
            $out[$ext] = true;
            if (count($out) >= 40) break;
        }
        return array_keys($out);
    }

    /**
     * @return array{enabled: bool, keep: int, period_hours: int, include: array<string, bool>}
     */
    public static function backup(): array
    {
        $data = self::read('backup');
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
        self::write('backup', $fields);
    }
}