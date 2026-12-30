<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    /** @var array<string, string> поля, отклонённые из-за недопустимой кодировки/символов */
    private static array $invalidText = [];

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    /** Базовый путь: APP_BASE_URL задаёт его явно, иначе автоопределение */
    public static function basePath(): string
    {
        if (defined('APP_BASE_URL') && APP_BASE_URL !== null) {
            return rtrim(APP_BASE_URL, '/');
        }
        return rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    }

    public static function path(): string
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $base = self::basePath();
        if ($base !== '' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base));
        }
        return '/' . trim($uri, '/');
    }

    /**
     * Запрос из модального окна (fetch с X-Requested-With: XMLHttpRequest).
     * throttle() отвечает такому запросу JSON 429 вместо редиректа с flash.
     * Формы модалок всегда шлют этот заголовок и всегда получают JSON.
     */
    public static function wantsJson(): bool
    {
        return strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    }

    /**
     * Сырое значение поля: POST, затем GET. Для чтений вида/фильтров
     * (status, tab) и служебных значений; мутации читают post()/postText(),
     * чтобы query не подмешивался в сохраняемые данные.
     */
    public static function input(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? $_GET[$key] ?? $default;
        return is_string($value) ? $value : $default;
    }

    /**
     * Поле ТОЛЬКО из POST — для мутаций. input() подмешивает $_GET, а снятый
     * чекбокс в POST отсутствует: ссылка с ?enabled=1 включила бы то, что
     * пользователь формой выключил. Значения из query мутацию задавать не могут.
     */
    public static function post(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? $default;
        return is_string($value) ? $value : $default;
    }

    /**
     * Текстовое поле, которое будет сохранено в JSON/JSONL.
     * Невалидный UTF-8 и управляющие символы не допускаются к записи:
     * возвращается $default, поле помечается как отклонённое.
     *
     * Контроллер ОБЯЗАН проверить invalidText() и показать ошибку пользователю.
     * Это второй эшелон защиты: первый — сериализация JSON при записи, которая
     * отказывается сохранять несериализуемые данные, не повреждая хранилище.
     */
    public static function text(string $key, string $default = ''): string
    {
        return self::sanitizeText($key, self::input($key, $default), $default);
    }

    /** text() для мутаций: значение берётся только из POST (см. post()). */
    public static function postText(string $key, string $default = ''): string
    {
        return self::sanitizeText($key, self::post($key, $default), $default);
    }

    private static function sanitizeText(string $key, string $value, string $default): string
    {
        if ($value === '') return $default;

        // mb_check_encoding, в отличие от mb_strlen, реально проверяет корректность UTF-8
        if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
            self::$invalidText[$key] = $key;
            return $default;
        }
        return $value;
    }

    /** @return string[] имена полей, отклонённых из-за кодировки/недопустимых символов */
    public static function invalidText(): array
    {
        return array_values(self::$invalidText);
    }

    /** Массив из POST (например, perm[topic.create]) */
    public static function postArray(string $key): array
    {
        $value = $_POST[$key] ?? [];
        return is_array($value) ? $value : [];
    }
}