<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Хранилище сессий PHP в таблице sessions (этап 2B).
 * Файлы sess_* больше не создаются. Ленивый старт и read_and_close
 * остаются на стороне Session — handler вызывается только когда PHP
 * реально открывает сессию, поэтому гости без cookie БД не трогают.
 *
 * read() для неизвестного/протухшего id возвращает '' — при use_strict_mode
 * PHP считает сессию несуществующей и выдаёт новый id.
 */
final class SessionStore implements \SessionHandlerInterface
{
    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $row = Db::row('SELECT data FROM sessions WHERE id = ? AND expires_at >= ?', [$id, time()]);
        return $row === null ? '' : (string)$row['data'];
    }

    public function write(string $id, string $data): bool
    {
        Db::run(
            'INSERT INTO sessions(id, data, expires_at) VALUES(?, ?, ?)
             ON CONFLICT(id) DO UPDATE SET data = excluded.data, expires_at = excluded.expires_at',
            [$id, $data, time() + self::lifetime()]
        );
        return true;
    }

    public function destroy(string $id): bool
    {
        Db::run('DELETE FROM sessions WHERE id = ?', [$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return Db::run('DELETE FROM sessions WHERE expires_at < ?', [time()]);
    }

    private static function lifetime(): int
    {
        $ini = (int)ini_get('session.gc_maxlifetime');
        return $ini > 0 ? $ini : 1440;
    }
}