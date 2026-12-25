<?php
declare(strict_types=1);

/**
 * Инвентаризация блокировок в исходниках.
 *
 * Механический grep по app/ и bin/: продакшн-код не должен обращаться к
 * advisory-локам (Db::lock/unlock/locked) и к таблице locks ни в SQL, ни в
 * вызовах. Единственный механизм взаимного исключения — App\Core\Lock (flock);
 * дроссели и маркеры живут в meta/cron_jobs, а не в замках.
 *
 * Зачем тест, а не разовый поиск: файлов много, а глаз пропускает. Сканер
 * ловит и возврат старого паттерна в будущем, и потребителя в файле, который
 * никто не открывал. Имя начинается с подчёркивания — кейс идёт первым, чтобы
 * список проблем печатался раньше любого возможного фатала.
 *
 * Фаза B: исключение для Db.php СНЯТО — методы удалены, CREATE TABLE locks
 * убран из миграции 1, DROP в миграции 24 написан как «DROP TABLE IF EXISTS»
 * и потому не попадает под паттерн (он ловит CREATE/INSERT/UPDATE/SELECT-цели).
 * Теперь сканер покрывает и сам шлюз.
 *
 * Ограничение: сканер построчный. SQL, разорванный как "FROM\n locks", он не
 * поймает — в этом коде ключевое слово и имя таблицы всегда на одной строке.
 */

/** Единый паттерн сканера (используется и самопроверкой). */
function lockSrcPattern(): string
{
    return '/(?:\b(?:Db|self|static)::(?:lock|unlock|locked)\s*\('
        . '|\b(?:FROM|INTO|UPDATE|JOIN|TABLE)\s+(?:IF\s+NOT\s+EXISTS\s+)?locks\b)/i';
}

/** Файлы продакшн-кода: app/ и bin/, без исключений. */
function lockSrcFiles(): array
{
    $out = [];
    foreach ([APP_PATH, BASE_PATH . '/bin'] as $dir) {
        if (!is_dir($dir)) continue;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
            $out[] = $f->getPathname();
        }
    }
    sort($out);
    return $out;
}

test('locks: продакшн-код не использует advisory-локи и таблицу locks', function () {
    $files = lockSrcFiles();
    assertTrue(count($files) > 20, 'сканер должен видеть дерево исходников, найдено файлов: ' . count($files));
    assertTrue(in_array(APP_PATH . '/Core/Db.php', $files, true), 'шлюз БД тоже сканируется');

    $found = [];
    foreach ($files as $path) {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) continue;
        foreach ($lines as $i => $line) {
            if (preg_match(lockSrcPattern(), $line) === 1) {
                $found[] = str_replace(BASE_PATH . '/', '', $path) . ':' . ($i + 1) . '  ' . trim($line);
            }
        }
    }

    assertSame([], $found, 'остались потребители advisory-локов (' . count($found) . '): ' . implode(' | ', $found));
});

test('locks: сканер действительно ловит потребителей (самопроверка)', function () {
    // Заведомо плохие строки — обязаны ловиться. Сломанный паттерн, который
    // «проходит» всё, хуже отсутствующего сканера.
    foreach ([
        "if (!Db::lock('worker', 600)) {",
        "Db::unlock('cron_queue');",
        "'busy' => Db::locked('cron_' . \$job),",
        "Db::run('DELETE FROM locks WHERE expires_at < ?', [time()]);",
        "'CREATE TABLE IF NOT EXISTS locks (name TEXT PRIMARY KEY)',",
        "'INSERT INTO locks(name, expires_at) VALUES(?, ?)',",
        "return (bool)self::tx(static function () { return self::lock('x', 1); });",
    ] as $bad) {
        assertSame(1, preg_match(lockSrcPattern(), $bad), 'сканер не ловит: ' . $bad);
    }

    // Заведомо чистые строки нового механизма — ложных срабатываний быть не должно.
    foreach ([
        "\$release = Lock::guard(Lock::jobFile('worker'), 0.0, Lock::POLL_US, 'worker');",
        "return STORAGE_PATH . '/locks/' . \$name . '.lock';",
        "if (str_starts_with(\$base, 'cron_')) return self::RANK_GROUP;",
        "\$fh = @fopen(\$lockFile, 'rb');",
        "Files::withLock('topics/1.json', \$fn);",
        "if (Lock::isHeld(\$lockFile)) { echo 'занято'; }",
        "Db::metaSet('scheduled_tick_at', (string)time());",
        "'DROP TABLE IF EXISTS locks',",
    ] as $good) {
        assertSame(0, preg_match(lockSrcPattern(), $good), 'ложное срабатывание: ' . $good);
    }
});