<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Хранилище сессий PHP в таблице sessions (этап 2B).
 * Файлы sess_* больше не создаются. Ленивый старт и read_and_close
 * остаются на стороне Session — handler вызывается только когда PHP
 * реально открывает сессию, поэтому гости без cookie БД не трогают.
 *
 * create_sid()/validateId() обязательны в PHP 9.0; PHP 8.6+ заранее
 * предупреждает об их отсутствии. validateId() включает НАСТОЯЩИЙ
 * use_strict_mode: без него штатный валидатор PHP — заглушка, принимающая
 * ЛЮБОЙ id из cookie (php_session_validate_sid всегда возвращает SUCCESS),
 * и пустой read() сам по себе id не заменяет. Теперь неизвестный/протухший
 * id отклоняется валидатором, и PHP выдаёт новый id через create_sid().
 * read() для неизвестного/протухшего id возвращает '' — требование
 * интерфейса (не FAILURE).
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

    /**
     * Новый id сессии: 32 hex-символа, 128 бит CSPRNG — формат и энтропия
     * штатного генератора PHP (sid_length=32, sid_bits_per_character=4),
     * поэтому cookie и колонка id TEXT подмены не замечают. Проверка
     * коллизии — просмотр по PRIMARY KEY, как в mod_files: write() работает
     * через UPSERT и не должен случайно перезаписать чужую строку.
     * На 128 битах цикл практически всегда завершается с первой попытки.
     */
    public function create_sid(): string
    {
        do {
            $id = bin2hex(random_bytes(16));
        } while (Db::row('SELECT 1 FROM sessions WHERE id = ?', [$id]) !== null);
        return $id;
    }

    /**
     * use_strict_mode: id валиден, только если в sessions есть ЖИВАЯ строка.
     * Протухшая строка невалидна (read() тоже фильтрует по expires_at) — PHP
     * выдаст новый id вместо «оживления» протухшего. Строка с пустыми data
     * валидна: сессия существует, данные просто пусты. Только чтение: TTL
     * не продлевается — срок жизни обновляет write().
     */
    public function validateId(string $id): bool
    {
        return Db::row('SELECT 1 FROM sessions WHERE id = ? AND expires_at >= ?', [$id, time()]) !== null;
    }

    private static function lifetime(): int
    {
        $ini = (int)ini_get('session.gc_maxlifetime');
        return $ini > 0 ? $ini : 1440;
    }
}