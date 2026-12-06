<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Глобальная версия публичного контента — для мгновенной инвалидации micro-cache.
 *
 * Источник истины — крошечный файл storage/content_version.json (компактный JSON,
 * запись без fsync). Читается через FileDB::jsonRead: per-request снапшот + общий
 * версионированный кэш → ~1 stat на запрос. Работает одинаково в вебе и в CLI
 * (воркер), в отличие от APCu-счётчика, который расходился бы между процессами.
 *
 * bump() дедуплицируется в пределах процесса: одна публикация = один инкремент,
 * а не по инкременту на каждый записанный файл. Долгий воркер бампает один раз
 * за запуск; свежесть в середине запуска ограничена TTL micro-cache.
 *
 * ВАЖНО: просмотры (views/) и метки прочитанного (reads/) версию НЕ бампают —
 * иначе гостевой кэш никогда бы не попадал.
 */
final class ContentVersion
{
    private const FILE = 'content_version';

    private static ?int $cached = null;
    private static bool $bumped = false;

    public static function get(): int
    {
        if (self::$cached !== null) return self::$cached;
        return self::$cached = (int)(FileDB::jsonRead(self::FILE)['v'] ?? 0);
    }

    public static function bump(): void
    {
        if (self::$bumped) return;
        self::$bumped = true;
        self::$cached = null;

        FileDB::mutate(self::FILE, static function (array &$data): void {
            $data['v'] = (int)($data['v'] ?? 0) + 1;
        }, false);
    }
}