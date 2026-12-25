<?php
declare(strict_types=1);

/**
 * Контракт единого фасада блокировок (App\Core\Lock) и его связки с Files.
 *
 * Проверяем то, что легко потерять при рефакторинге:
 *  - реентерабельность по LOCK-ФАЙЛУ, включая коллизию пула;
 *  - правило «пул или сайдкар» и прежние таймауты/исключения;
 *  - деградацию guard в null и идемпотентность освобождающего callable;
 *  - jobFile/isHeld и иерархию фоновых рангов;
 *  - строгий режим: нарушение порядка бросает LogicException ДО захвата,
 *    но факт всё равно фиксируется; в нестрогом режиме — только фиксация.
 *
 * Конкуренция внутри одного процесса воспроизводится честно: flock различает
 * независимые open-описания, поэтому второй fopen того же файла конфликтует
 * с первым даже в одном процессе.
 */

use App\Core\Files;
use App\Core\Lock;

/** Два относительных пути, попадающих в один слот пула (sha1[0:2]). */
function lockCasePoolCollision(): array
{
    $seen = [];
    for ($i = 0; $i < 5000; $i++) {
        $rel  = 'attachments/files/probe_' . $i . '.bin';
        $slot = substr(sha1(STORAGE_PATH . '/' . $rel), 0, 2);
        if (isset($seen[$slot])) return [$seen[$slot], $rel];
        $seen[$slot] = $rel;
    }
    throw new RuntimeException('не найдена коллизия пула');
}

test('lock: вложенный захват того же пути реентерабелен', function (): void {
    $rel = 'topics/1.json';
    Files::withLock($rel, function () use ($rel): void {
        Files::withLock($rel, function (): void {
            $held = Lock::held();
            assertSame(1, count($held));
            assertSame(2, $held[0]['depth']);
        });
        assertSame(1, Lock::held()[0]['depth']);
    });
    assertSame([], Lock::held());
});

test('lock: коллизия пула — один захват, а не самоблокировка', function (): void {
    [$a, $b] = lockCasePoolCollision();
    Files::withLock($a, function () use ($b): void {
        Files::withLock($b, function (): void {
            $held = Lock::held();
            assertSame(1, count($held));
            assertSame(2, $held[0]['depth']);
        });
    });
    assertSame([], Lock::held());
});

test('lock: правило пула и сайдкара сохранено', function (): void {
    assertTrue(Files::isPooledLock(STORAGE_PATH . '/attachments/files/aa/bb.bin'));
    assertFalse(Files::isPooledLock(STORAGE_PATH . '/topics/1.json'));
    assertFalse(Files::isPooledLock(STORAGE_PATH . '/scheduled/1.json'));
});

test('lock: таймаут ожидания — RuntimeException, тело не выполняется', function (): void {
    $lockFile = STORAGE_PATH . '/topics/7.json.lock';
    Files::ensureDir(dirname($lockFile));
    $fh = fopen($lockFile, 'c+');
    assertTrue(is_resource($fh));
    assertTrue(flock($fh, LOCK_EX));

    $ran = false;
    try {
        expectException(static function () use ($lockFile, &$ran): void {
            Lock::withLock($lockFile, static function () use (&$ran): void {
                $ran = true;
            }, 0.05, 5000);
        });
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    assertFalse($ran);
    assertSame([], Lock::held());
});

test('lock: guard деградирует в null и освобождается идемпотентно', function (): void {
    $lockFile = STORAGE_PATH . '/locks/http_probe.lock';
    Files::ensureDir(dirname($lockFile));
    $fh = fopen($lockFile, 'c+');
    assertTrue(is_resource($fh));
    assertTrue(flock($fh, LOCK_EX));
    assertSame(null, Lock::guard($lockFile, 0.05, 5000));
    flock($fh, LOCK_UN);
    fclose($fh);

    $release = Lock::guard($lockFile, 0.05, 5000);
    assertTrue(is_callable($release));
    assertSame(1, count(Lock::held()));
    $release();
    $release(); // повторный вызов не должен ронять счётчик глубины
    assertSame([], Lock::held());
});

test('lock: reset закрывает захваты процесса', function (): void {
    $release = Lock::guard(STORAGE_PATH . '/locks/http_reset.lock', 0.1, 5000);
    assertTrue(is_callable($release));
    Lock::reset();
    assertSame([], Lock::held());
    $release(); // после reset вызов безопасен
    assertSame([], Lock::held());
});

test('lock: обратный порядок рангов запрещён в строгом режиме', function (): void {
    Files::withLock('attachments/files/aa/order.bin', static function (): void {
        expectException(static function (): void {
            Lock::guard(STORAGE_PATH . '/locks/http_order.lock', 0.1, 5000);
        }, LogicException::class);
    });
    // Замок не был захвачен, внешний отпущен, факт зафиксирован.
    assertSame([], Lock::held());
    assertTrue(in_array('rank_descend', array_column(Lock::violations(), 'kind'), true));
});

test('lock: вложенные сайдкары одного ранга запрещены в строгом режиме', function (): void {
    Files::withLock('topics/9.json', static function (): void {
        expectException(static function (): void {
            Files::withLock('scheduled/9.json', static fn (): int => 1);
        }, LogicException::class);
        assertSame(1, count(Lock::held()), 'вложенный замок не захвачен');
    });
    assertSame([], Lock::held());
    assertTrue(in_array('rank_equal', array_column(Lock::violations(), 'kind'), true));
});

test('lock: в нестрогом режиме нарушение только фиксируется', function (): void {
    Lock::strictMode(false);
    try {
        $r = Files::withLock('topics/9.json', static fn () => Files::withLock('scheduled/9.json', static fn (): int => 42));
        assertSame(42, $r, 'захват прошёл — режим наблюдения не ломает работу');
        assertTrue(in_array('rank_equal', array_column(Lock::violations(), 'kind'), true));
        assertSame([], Lock::held());
    } finally {
        Lock::strictMode(null);
    }
});

test('lock: held() не отдаёт ресурсы наружу', function (): void {
    Files::withLock('topics/11.json', static function (): void {
        $held = Lock::held();
        assertSame(1, count($held));
        foreach ($held as $row) {
            foreach ($row as $v) assertTrue(is_scalar($v));
        }
    });
});

test('lock: jobFile — фиксированный путь и ранг фоновой задачи', function (): void {
    $file = Lock::jobFile('cron_queue');
    assertSame(STORAGE_PATH . '/locks/cron_queue.lock', $file);
    assertSame(Lock::RANK_GROUP, Lock::rankOf($file));
    assertSame(Lock::RANK_WORKER, Lock::rankOf(Lock::jobFile('worker')));
    assertSame(Lock::RANK_ITEM, Lock::rankOf(Lock::jobFile('sched_7')));
    assertTrue(Lock::RANK_GROUP < Lock::RANK_WORKER);
    assertTrue(Lock::RANK_WORKER < Lock::RANK_ITEM);
    assertTrue(Lock::RANK_ITEM < Lock::rankOf(STORAGE_PATH . '/topics/1.json.lock'));
});

test('lock: группа → воркер → запись — восходящий порядок, нарушений нет', function (): void {
    $group = Lock::guard(Lock::jobFile('cron_queue'), 0.0);
    assertTrue(is_callable($group));
    $worker = Lock::guard(Lock::jobFile('worker'), 0.0);
    assertTrue(is_callable($worker));
    $item = Lock::guard(Lock::jobFile('sched_3'), 0.0);
    assertTrue(is_callable($item));
    $item();
    $worker();
    $group();
    assertSame([], Lock::violations());
    assertSame([], Lock::held());
});

test('lock: isHeld видит свой захват и освобождение', function (): void {
    $file = Lock::jobFile('cron_queue');
    assertFalse(Lock::isHeld($file), 'файла ещё нет — никто не держит');
    $release = Lock::guard($file, 0.0);
    assertTrue(is_callable($release));
    assertTrue(Lock::isHeld($file));
    $release();
    assertFalse(Lock::isHeld($file));
});

test('lock: isHeld видит чужой захват на другом дескрипторе', function (): void {
    $file = Lock::jobFile('worker');
    Files::ensureDir(dirname($file));
    $fh = fopen($file, 'c+');
    assertTrue(is_resource($fh));
    assertTrue(flock($fh, LOCK_EX));

    assertTrue(Lock::isHeld($file), 'эксклюзив на другом fd — замок занят');
    assertSame(null, Lock::guard($file, 0.0), 'try-lock не проходит');

    flock($fh, LOCK_UN);
    fclose($fh);

    assertFalse(Lock::isHeld($file));
    $release = Lock::guard($file, 0.0);
    assertTrue(is_callable($release));
    $release();
});

test('lock: jobFile отвергает недопустимое имя', function (): void {
    expectException(static fn () => Lock::jobFile('../escape'), InvalidArgumentException::class);
    expectException(static fn () => Lock::jobFile('a/b'), InvalidArgumentException::class);
    expectException(static fn () => Lock::jobFile(''), InvalidArgumentException::class);
});