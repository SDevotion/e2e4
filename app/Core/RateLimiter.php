<?php
declare(strict_types=1);

namespace App\Core;

use App\Core\Db;

/**
 * Троттлинг на SQLite. Атомарный upsert счётчика + решение о блокировке
 * в одной транзакции BEGIN IMMEDIATE. Исключает race condition при
 * параллельных запросах и гарантирует, что проверка пароля не выполняется,
 * если лимит исчерпан.
 *
 * Ключи: строковые идентификаторы (например 'login.ip:1.2.3.4', 'login.user:admin').
 * TTL записи = TTL окна накопления (устраняет немонотонность таймера).
 */
final class RateLimiter
{
    /**
     * Попытка действия с проверкой лимита.
     *
     * @return array{allowed: bool, remaining: int, retryAfter: int}
     *   allowed    — true, если действие разрешено (счётчик < max)
     *   remaining  — сколько попыток осталось в текущем окне
     *   retryAfter — секунд до сброса окна (0, если allowed=true)
     */
    public static function attempt(string $key, int $maxAttempts, int $windowSeconds): array
    {
        if ($maxAttempts <= 0 || $windowSeconds <= 0) {
            return ['allowed' => false, 'remaining' => 0, 'retryAfter' => 0];
        }

        $now = time();
        $expiresAt = $now + $windowSeconds;

        // Атомарный upsert: инкремент счётчика + обновление expires_at в одной tx.
        // DELETE протухших строк делается ДО upsert, чтобы не мешать уникальности.
        Db::run('DELETE FROM rate_limits WHERE expires_at <= ?', [$now]);

        $result = Db::tx(static function () use ($key, $maxAttempts, $windowSeconds, $now, $expiresAt): array {
            // Читаем текущее состояние ПОД блокировкой
            $row = Db::row(
                'SELECT attempts, expires_at FROM rate_limits WHERE key = ? AND expires_at > ?',
                [$key, $now]
            );

            if ($row === null) {
                // Первая попытка в окне — создаём запись
                Db::run(
                    'INSERT INTO rate_limits(key, attempts, expires_at) VALUES(?, 1, ?)',
                    [$key, $expiresAt]
                );
                return ['allowed' => true, 'remaining' => max(0, $maxAttempts - 1), 'retryAfter' => 0];
            }

            $attempts = (int)$row['attempts'];
            $currentExpires = (int)$row['expires_at'];

            if ($attempts >= $maxAttempts) {
                // Уже заблокировано — НЕ инкрементируем, возвращаем остаток времени
                $retryAfter = max(0, $currentExpires - $now);
                return ['allowed' => false, 'remaining' => 0, 'retryAfter' => $retryAfter];
            }

            // Инкремент в пределах окна
            $newAttempts = $attempts + 1;
            Db::run(
                'UPDATE rate_limits SET attempts = ?, expires_at = ? WHERE key = ? AND expires_at > ?',
                [$newAttempts, $currentExpires, $key, $now]
            );

            $allowed = $newAttempts < $maxAttempts;
            $remaining = max(0, $maxAttempts - $newAttempts);
            $retryAfter = $allowed ? 0 : max(0, $currentExpires - $now);

            return ['allowed' => $allowed, 'remaining' => $remaining, 'retryAfter' => $retryAfter];
        });

        return $result;
    }

    /**
     * Проверка без инкремента (для отображения статуса / предварительной проверки).
     * Не влияет на счётчик.
     */
    public static function check(string $key, int $maxAttempts): bool
    {
        $now = time();
        $row = Db::row(
            'SELECT attempts FROM rate_limits WHERE key = ? AND expires_at > ?',
            [$key, $now]
        );
        if ($row === null) return true;
        return (int)$row['attempts'] < $maxAttempts;
    }

    /**
     * Устаревший API для обратной совместимости.
     * Вызывает attempt() и возвращает только булево значение.
     *
     * @deprecated Используйте attempt() для получения полной информации.
     */
    public static function hit(string $key, int $maxAttempts, int $windowSeconds): bool
    {
        $result = self::attempt($key, $maxAttempts, $windowSeconds);
        return $result['allowed'];
    }

    /**
     * Полный сброс лимита по ключу (выход из системы, успешная аутентификация).
     */
    public static function clear(string $key): void
    {
        Db::run('DELETE FROM rate_limits WHERE key = ?', [$key]);
    }

    /**
     * Очистка протухших записей. Вызывается из Cron/GC.
     */
    public static function gc(): int
    {
        return Db::run('DELETE FROM rate_limits WHERE expires_at <= ?', [time()]);
    }

    /**
     * Статистика для админки / отладки.
     * @return array{total: int, blocked: int}
     */
    public static function stats(): array
    {
        $now = time();
        $total = (int)(Db::scalar('SELECT COUNT(*) FROM rate_limits WHERE expires_at > ?', [$now]) ?? 0);
        // "Заблокированные" — те, у кого attempts >= порога. Порог неизвестен здесь,
        // поэтому считаем все активные записи. Для точной статистики нужен порог.
        return ['total' => $total, 'blocked' => $total];
    }
}