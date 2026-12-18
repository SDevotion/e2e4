<?php
declare(strict_types=1);

use App\Core\Db;

/**
 * Контракт SQLite-слоя (этапы 0–3C): схема и идемпотентность миграций,
 * транзакции и savepoints, ревизии сущностей, advisory-локи, per-topic ключ posts.
 *
 * Тесты зависят только от Db и уже переехавших таблиц — файловых доменов не
 * касаются. Версия схемы не зашита литералом: сверяется с Db::SCHEMA_VERSION,
 * поэтому файл не нужно править при следующих миграциях.
 */

test('БД: версия схемы совпадает с SCHEMA_VERSION', function () {
    Db::pdo();
    assertSame(Db::SCHEMA_VERSION, (int)Db::scalar('PRAGMA user_version'));
});

test('БД: все переехавшие домены имеют таблицы', function () {
    $names = [];
    foreach (Db::rows("SELECT name FROM sqlite_master WHERE type = 'table'") as $row) {
        $names[] = (string)$row['name'];
    }
    foreach ([
        'meta', 'versions', 'settings', 'locks', 'queue', 'rate_limits', 'cpu_log', 'cron_jobs',
        'users', 'roles', 'sessions', 'auth_tokens', 'categories', 'sections',
        'reads', 'read_baseline', 'views', 'topics', 'posts', 'post_revisions', 'render_cache',
    ] as $table) {
        assertTrue(in_array($table, $names, true), 'нет таблицы ' . $table);
    }
});

test('БД: один коннект на процесс, WAL и foreign_keys включены', function () {
    $pdo = Db::pdo();
    assertSame($pdo, Db::pdo(), 'коннект кэшируется на процесс');
    assertSame('wal', strtolower((string)Db::scalar('PRAGMA journal_mode')));
    assertSame(1, (int)Db::scalar('PRAGMA foreign_keys'));
});

test('БД: повторная миграция идемпотентна и не теряет данные', function () {
    Db::metaSet('probe', 'kept');
    Db::run(
        'INSERT INTO topics(section_id, author_id, title, created_at, last_post_at) VALUES(1, 1, ?, ?, ?)',
        ['Тема', time(), time()]
    );
    $id = (int)Db::pdo()->lastInsertId();

    Db::reset();
    Db::pdo(); // user_version уже равен SCHEMA_VERSION — миграция ничего не делает

    assertSame(Db::SCHEMA_VERSION, (int)Db::scalar('PRAGMA user_version'));
    assertSame('kept', Db::metaGet('probe'));
    assertSame('Тема', (string)Db::scalar('SELECT title FROM topics WHERE id = ?', [$id]));
});

test('БД: tx откатывается целиком при исключении', function () {
    try {
        Db::tx(static function (): void {
            Db::metaSet('a', '1');
            Db::metaSet('b', '2');
            throw new RuntimeException('boom');
        });
        fail('ожидали исключение из транзакции');
    } catch (RuntimeException $e) {
        assertSame('boom', $e->getMessage());
    }
    assertSame(null, Db::metaGet('a'), 'первая запись откачена');
    assertSame(null, Db::metaGet('b'), 'вторая запись откачена');
});

test('БД: вложенная tx — savepoint откатывает только внутреннюю', function () {
    Db::tx(static function (): void {
        Db::metaSet('outer', '1');
        try {
            Db::tx(static function (): void {
                Db::metaSet('inner', '1');
                throw new RuntimeException('inner');
            });
        } catch (RuntimeException $e) {
            // внутренняя откатилась к savepoint, внешняя продолжает работу
        }
        Db::metaSet('after', '1');
    });

    assertSame('1', Db::metaGet('outer'));
    assertSame('1', Db::metaGet('after'), 'внешняя транзакция закоммичена');
    assertSame(null, Db::metaGet('inner'), 'вложенная откатилась');
});

test('БД: ревизии сущностей растут монотонно с нуля', function () {
    assertSame(0, Db::version('probe:entity'), 'неизменявшаяся сущность — ревизия 0');
    Db::bumpVersion('probe:entity');
    assertSame(1, Db::version('probe:entity'));
    Db::tx(static function (): void {
        Db::bumpVersion('probe:entity');
    });
    assertSame(2, Db::version('probe:entity'));
});

test('БД: advisory-лок — один держатель, unlock освобождает', function () {
    assertTrue(Db::lock('probe', 60));
    assertFalse(Db::lock('probe', 60), 'повторный захват отклоняется');
    assertTrue(Db::locked('probe'));

    Db::unlock('probe');
    assertFalse(Db::locked('probe'));
    assertTrue(Db::lock('probe', 60), 'после unlock захват снова доступен');
    Db::unlock('probe');
});

test('БД: истёкший advisory-лок перехватывается', function () {
    Db::run('INSERT INTO locks(name, expires_at) VALUES(?, ?)', ['stale', time() - 10]);
    assertFalse(Db::locked('stale'), 'TTL истёк — замок не считается занятым');
    assertTrue(Db::lock('stale', 60));
    Db::unlock('stale');
});

test('БД: ключ posts — per-topic, дубликат id внутри темы запрещён', function () {
    Db::run('INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(1, 1, 5, ?, ?)', [time(), 'a']);
    Db::run('INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(2, 1, 5, ?, ?)', [time(), 'b']);
    assertSame(2, (int)Db::scalar('SELECT COUNT(*) FROM posts WHERE id = 1'), 'одинаковый id в разных темах допустим');

    expectException(static function (): void {
        Db::run('INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(1, 1, 5, ?, ?)', [time(), 'dup']);
    }, PDOException::class);

    assertSame('a', (string)Db::scalar('SELECT body FROM posts WHERE topic_id = 1 AND id = 1'), 'строка не затёрта');
});