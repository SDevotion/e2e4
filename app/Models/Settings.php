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
 * Реестр правил (дефолты/границы/подписи) и чистые нормализаторы вынесены
 * в SettingsRules (этап E.1): фасад хранит снапшот, чтение/запись групп и
 * политики, читающие настройки. Публичный API прежний — константы-ссылки
 * и тонкие обёртки; сброс снапшота в tests/run.php не меняется.
 *
 * Per-request снапшот строк (self::$local) — по одному чтению на запрос.
 * ЗАПИСЬ СБРАСЫВАЕТ снапшот, а не кэширует записанное:
 * следующее чтение идёт в БД и видит записи других процессов (воркер/дочерние).
 */
final class Settings
{
    /**
     * Реестр правил (дефолты, границы, подписи) — в SettingsRules.
     * Публичные константы фасада сохранены как ссылки: вызывающие
     * (контроллеры, виды, тесты) не меняются. Единственный источник
     * истины — SettingsRules; расхождение ловит тест settingsrules.
     */
    public const ENCRYPTIONS = SettingsRules::ENCRYPTIONS;
    // Регистрация: метод, символы/длина имени, пароль, активация.
    public const REG_METHODS = SettingsRules::REG_METHODS;
    public const REG_NAME_CHARS = SettingsRules::REG_NAME_CHARS;
    public const REG_NAME_DEFAULT_MIN = SettingsRules::REG_NAME_DEFAULT_MIN;
    public const REG_NAME_DEFAULT_MAX = SettingsRules::REG_NAME_DEFAULT_MAX;
    public const REG_NAME_MIN_BOUND = SettingsRules::REG_NAME_MIN_BOUND;
    public const REG_NAME_MAX_BOUND = SettingsRules::REG_NAME_MAX_BOUND;
    public const REG_PASS_DEFAULT_MIN = SettingsRules::REG_PASS_DEFAULT_MIN;
    public const REG_PASS_DEFAULT_MAX = SettingsRules::REG_PASS_DEFAULT_MAX;
    public const REG_PASS_MIN_BOUND = SettingsRules::REG_PASS_MIN_BOUND;
    public const REG_PASS_MAX_BOUND = SettingsRules::REG_PASS_MAX_BOUND;
    public const REG_ACT_DEFAULT_HOURS = SettingsRules::REG_ACT_DEFAULT_HOURS;
    public const REG_ACT_MIN_HOURS = SettingsRules::REG_ACT_MIN_HOURS;
    public const REG_ACT_MAX_HOURS = SettingsRules::REG_ACT_MAX_HOURS;
    // Горячие темы.
    public const HOT_DEFAULT_WINDOW = SettingsRules::HOT_DEFAULT_WINDOW;
    public const HOT_DEFAULT_POSTS = SettingsRules::HOT_DEFAULT_POSTS;
    public const HOT_DEFAULT_DURATION = SettingsRules::HOT_DEFAULT_DURATION;
    public const HOT_MIN_WINDOW = SettingsRules::HOT_MIN_WINDOW;
    public const HOT_MAX_WINDOW = SettingsRules::HOT_MAX_WINDOW;
    public const HOT_MIN_POSTS = SettingsRules::HOT_MIN_POSTS;
    public const HOT_MAX_POSTS = SettingsRules::HOT_MAX_POSTS;
    public const HOT_MIN_DURATION = SettingsRules::HOT_MIN_DURATION;
    public const HOT_MAX_DURATION = SettingsRules::HOT_MAX_DURATION;
    // Сообщения.
    public const POST_DEFAULT_MAX_LENGTH = SettingsRules::POST_DEFAULT_MAX_LENGTH;
    public const POST_MIN_MAX_LENGTH = SettingsRules::POST_MIN_MAX_LENGTH;
    public const POST_MAX_MAX_LENGTH = SettingsRules::POST_MAX_MAX_LENGTH;
    public const POST_DEFAULT_EDIT_WINDOW = SettingsRules::POST_DEFAULT_EDIT_WINDOW;
    public const POST_MAX_EDIT_WINDOW = SettingsRules::POST_MAX_EDIT_WINDOW;
    public const POST_DEFAULT_MIN_LENGTH = SettingsRules::POST_DEFAULT_MIN_LENGTH;
    public const POST_MIN_MIN_LENGTH = SettingsRules::POST_MIN_MIN_LENGTH;
    public const POST_MAX_MIN_LENGTH = SettingsRules::POST_MAX_MIN_LENGTH;
    public const POST_DEFAULT_TITLE_MIN_LENGTH = SettingsRules::POST_DEFAULT_TITLE_MIN_LENGTH;
    public const POST_MIN_TITLE_MIN_LENGTH = SettingsRules::POST_MIN_TITLE_MIN_LENGTH;
    public const POST_MAX_TITLE_MIN_LENGTH = SettingsRules::POST_MAX_TITLE_MIN_LENGTH;
    public const POST_DEFAULT_TITLE_MAX_LENGTH = SettingsRules::POST_DEFAULT_TITLE_MAX_LENGTH;
    public const POST_MIN_TITLE_MAX_LENGTH = SettingsRules::POST_MIN_TITLE_MAX_LENGTH;
    public const POST_MAX_TITLE_MAX_LENGTH = SettingsRules::POST_MAX_TITLE_MAX_LENGTH;
    public const POST_DEFAULT_EXCERPT_LENGTH = SettingsRules::POST_DEFAULT_EXCERPT_LENGTH;
    public const POST_MIN_EXCERPT_LENGTH = SettingsRules::POST_MIN_EXCERPT_LENGTH;
    public const POST_MAX_EXCERPT_LENGTH = SettingsRules::POST_MAX_EXCERPT_LENGTH;
    // Опросы.
    public const POLL_MIN_OPTIONS = SettingsRules::POLL_MIN_OPTIONS;
    public const POLL_MAX_OPTIONS = SettingsRules::POLL_MAX_OPTIONS;
    public const POLL_DEFAULT_MIN_OPTIONS = SettingsRules::POLL_DEFAULT_MIN_OPTIONS;
    public const POLL_DEFAULT_MAX_OPTIONS = SettingsRules::POLL_DEFAULT_MAX_OPTIONS;
    public const POLL_MIN_QUESTION = SettingsRules::POLL_MIN_QUESTION;
    public const POLL_MAX_QUESTION = SettingsRules::POLL_MAX_QUESTION;
    public const POLL_DEFAULT_QUESTION_MIN = SettingsRules::POLL_DEFAULT_QUESTION_MIN;
    public const POLL_DEFAULT_QUESTION_MAX = SettingsRules::POLL_DEFAULT_QUESTION_MAX;
    public const POLL_MIN_OPTION = SettingsRules::POLL_MIN_OPTION;
    public const POLL_MAX_OPTION = SettingsRules::POLL_MAX_OPTION;
    public const POLL_DEFAULT_OPTION_MIN = SettingsRules::POLL_DEFAULT_OPTION_MIN;
    public const POLL_DEFAULT_OPTION_MAX = SettingsRules::POLL_DEFAULT_OPTION_MAX;
    public const POLL_MAX_DURATION = SettingsRules::POLL_MAX_DURATION;
    public const POLL_MAX_DURATIONS = SettingsRules::POLL_MAX_DURATIONS;
    public const POLL_DEFAULT_DURATIONS = SettingsRules::POLL_DEFAULT_DURATIONS;
    // Реакции.
    public const REACT_FORMATS = SettingsRules::REACT_FORMATS;
    public const REACT_DEFAULT_MAX_KB = SettingsRules::REACT_DEFAULT_MAX_KB;
    public const REACT_MIN_KB = SettingsRules::REACT_MIN_KB;
    public const REACT_MAX_KB = SettingsRules::REACT_MAX_KB;
    public const REACT_DIM_MIN = SettingsRules::REACT_DIM_MIN;
    public const REACT_DIM_MAX = SettingsRules::REACT_DIM_MAX;
    public const REACT_DEFAULT_WIDTH = SettingsRules::REACT_DEFAULT_WIDTH;
    public const REACT_DEFAULT_HEIGHT = SettingsRules::REACT_DEFAULT_HEIGHT;
    public const REACT_PERSONAL_MIN = SettingsRules::REACT_PERSONAL_MIN;
    public const REACT_PERSONAL_MAX = SettingsRules::REACT_PERSONAL_MAX;
    public const REACT_DEFAULT_PERSONAL = SettingsRules::REACT_DEFAULT_PERSONAL;
    public const REACT_PER_POST_MIN = SettingsRules::REACT_PER_POST_MIN;
    public const REACT_PER_POST_MAX = SettingsRules::REACT_PER_POST_MAX;
    public const REACT_DEFAULT_PER_POST = SettingsRules::REACT_DEFAULT_PER_POST;
    public const REACT_QUOTA_MIN = SettingsRules::REACT_QUOTA_MIN;
    public const REACT_QUOTA_MAX = SettingsRules::REACT_QUOTA_MAX;
    public const REACT_DEFAULT_QUOTA = SettingsRules::REACT_DEFAULT_QUOTA;
    // Вложения.
    public const ATT_DEFAULT_MAX_FILE_MB = SettingsRules::ATT_DEFAULT_MAX_FILE_MB;
    public const ATT_DEFAULT_MAX_TOTAL_MB = SettingsRules::ATT_DEFAULT_MAX_TOTAL_MB;
    public const ATT_DEFAULT_MAX_FILES = SettingsRules::ATT_DEFAULT_MAX_FILES;
    public const ATT_MIN_FILE_MB = SettingsRules::ATT_MIN_FILE_MB;
    public const ATT_MAX_FILE_MB = SettingsRules::ATT_MAX_FILE_MB;
    public const ATT_MAX_TOTAL_MB = SettingsRules::ATT_MAX_TOTAL_MB;
    public const ATT_MIN_FILES = SettingsRules::ATT_MIN_FILES;
    public const ATT_MAX_FILES = SettingsRules::ATT_MAX_FILES;
    public const ATT_DIM_MIN = SettingsRules::ATT_DIM_MIN;
    public const ATT_DIM_MAX = SettingsRules::ATT_DIM_MAX;
    public const ATT_DEFAULT_EXTENSIONS = SettingsRules::ATT_DEFAULT_EXTENSIONS;
    // Резервное копирование.
    public const BACKUP_KEEP_MIN = SettingsRules::BACKUP_KEEP_MIN;
    public const BACKUP_KEEP_MAX = SettingsRules::BACKUP_KEEP_MAX;
    public const BACKUP_PERIOD_MIN_H = SettingsRules::BACKUP_PERIOD_MIN_H;
    public const BACKUP_PERIOD_MAX_H = SettingsRules::BACKUP_PERIOD_MAX_H;
    public const BACKUP_CATEGORIES = SettingsRules::BACKUP_CATEGORIES;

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

    /** Проверка URL сайта для писем — см. SettingsRules::validSiteUrl(). */
    public static function validSiteUrl(string $url): bool
    {
        return SettingsRules::validSiteUrl($url);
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

    /** Нормализация списка запрещённых доменов — см. SettingsRules::normalizeDomains(). */
    public static function normalizeDomains(array $domains): array
    {
        return SettingsRules::normalizeDomains($domains);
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

    /** Дефолтный набор групп символов имени — см. SettingsRules::defaultNameChars(). */
    public static function defaultNameChars(): array
    {
        return SettingsRules::defaultNameChars();
    }

    /** Нормализация набора групп символов имени — см. SettingsRules::normalizeNameChars(). */
    public static function normalizeNameChars(array $chars): array
    {
        return SettingsRules::normalizeNameChars($chars);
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

    /** Русская форма множественного числа — см. SettingsRules::plural(). */
    public static function plural(int $n, string $one, string $few, string $many): string
    {
        return SettingsRules::plural($n, $one, $few, $many);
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

    /** Нормализация списка длительностей голосования — см. SettingsRules::normalizeDurations(). */
    public static function normalizeDurations(array|string $value): array
    {
        return SettingsRules::normalizeDurations($value);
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

    /** Нормализация списка форматов реакций — см. SettingsRules::normalizeReactionFormats(). */
    public static function normalizeReactionFormats(array|string $value): array
    {
        return SettingsRules::normalizeReactionFormats($value);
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

    /** Нормализация списка расширений вложений — см. SettingsRules::normalizeExtensions(). */
    public static function normalizeExtensions(array|string $value): array
    {
        return SettingsRules::normalizeExtensions($value);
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