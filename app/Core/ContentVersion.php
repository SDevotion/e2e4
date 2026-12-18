<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Глобальная версия публичного контента — для мгновенной инвалидации micro-cache.
 *
 * Этап 0 SQLite: источник истины — строка versions('global') в базе.
 * Чтение — per-request мемоизация + один точечный SELECT; работает одинаково
 * в вебе и в CLI (воркер), в отличие от APCu-счётчика, который расходился бы
 * между процессами.
 *
 * bump() дедуплицируется в пределах процесса: одна публикация = один инкремент,
 * а не по инкременту на каждый записанный файл. Долгий воркер бампает один раз
 * за запуск; свежесть в середине запуска ограничена TTL micro-cache.
 * Инкремент — атомарный UPDATE, вызывается ПОСЛЕ освобождения файловых блокировок.
 *
 * ВАЖНО: просмотры (views/) и метки прочитанного (reads/) версию НЕ бампают —
 * иначе гостевой кэш никогда бы не попадал.
 */
final class ContentVersion
{
    private const KEY = 'global';

    private static ?int $cached = null;
    private static bool $bumped = false;

    public static function get(): int
    {
        if (self::$cached !== null) return self::$cached;
        return self::$cached = (int)Db::scalar('SELECT rev FROM versions WHERE key = ?', [self::KEY]);
    }

    public static function bump(): void
    {
        if (self::$bumped) return;
        self::$bumped = true;
        self::$cached = null;

        Db::run('UPDATE versions SET rev = rev + 1 WHERE key = ?', [self::KEY]);
    }
}