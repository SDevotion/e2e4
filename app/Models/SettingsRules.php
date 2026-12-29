<?php
declare(strict_types=1);

namespace App\Models;

/**
 * Реестр правил настроек: дефолты, границы, подписи и чистые нормализаторы.
 * Вынесено из Settings — там это были ~200 строк констант перед механикой
 * снапшота, и любое чтение фасада начиналось с прокрутки реестра (этап E.1,
 * тот же приём, что Db → Schema).
 *
 * Класс ЧИСТЫЙ: ни БД, ни файловой системы, ни чтения настроек — только
 * константы и функции над входом. Контракты проверяются напрямую
 * (tests/cases/settingsrules.php); перенос не трогает ни транзакции, ни
 * порядок блокировок, ни per-request снапшот Settings::$local.
 *
 * Публичный API Settings сохранён: константы фасада — ссылки на эти,
 * нормализаторы/хелперы — тонкие обёртки. Единственный источник истины —
 * этот класс; расхождение ссылок ловит тест settingsrules.
 *
 * normalizeExtensions сверяется с Attachment::DENIED_EXT: реестр запрещённых
 * расширений живёт в модели вложений — это её политика безопасности.
 */
final class SettingsRules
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

    public static function validSiteUrl(string $url): bool
    {
        if ($url === '' || mb_strlen($url) > 300) return false;
        if (!preg_match('~^https?://~i', $url)) return false;
        return filter_var($url, FILTER_VALIDATE_URL) !== false;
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
}