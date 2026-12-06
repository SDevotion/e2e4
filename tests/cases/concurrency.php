<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Core\Queue;
use App\Models\Reads;

test('конкурентность: mutate под flock не теряет инкременты', function () {
    $runs = runChildren('counter', 4, 150);
    if ($runs === []) { echo "    (proc_open недоступен — пропуск)\n"; return; }
    assertChildrenOk($runs);

    resetLocalSnapshots();
    assertSame(600, (int)FileDB::jsonRead('conc/counter')['n'], '4 процесса × 150 инкрементов');
});

test('конкурентность: logAppend не теряет и не портит строки', function () {
    $runs = runChildren('append', 4, 50);
    if ($runs === []) { echo "    (proc_open недоступен — пропуск)\n"; return; }
    assertChildrenOk($runs);

    resetLocalSnapshots();
    $rows = FileDB::logRead('conc/journal');
    assertSame(200, count($rows));

    $ids = array_map(static fn (array $r): int => (int)$r['id'], $rows);
    sort($ids);
    assertSame(range(1, 200), $ids, 'id должны быть уникальны и без пропусков');
    assertFalse(is_file(STORAGE_PATH . '/conc/journal.jsonl.corrupt'), 'журнал не должен быть помечен повреждённым');
});

test('конкурентность: Queue — уникальные id, задачи не теряются', function () {
    $runs = runChildren('queue', 4, 40);
    if ($runs === []) { echo "    (proc_open недоступен — пропуск)\n"; return; }
    assertChildrenOk($runs);

    resetLocalSnapshots();
    $pending = Queue::pending(PHP_INT_MAX);
    assertSame(160, count($pending));

    $ids = array_map(static fn (array $t): int => (int)$t['id'], $pending);
    assertSame(count($ids), count(array_unique($ids)), 'auto_increment под блокировкой не должен давать дубли');
});

test('конкурентность: putNew — ровно один победитель, данные не затёрты', function () {
    $runs = runChildren('putnew', 5, 1);
    if ($runs === []) { echo "    (proc_open недоступен — пропуск)\n"; return; }
    assertChildrenOk($runs);

    $created = 0;
    foreach ($runs as $r) {
        $d = childResult($r);
        if (!empty($d['created'])) $created++;
    }
    assertSame(1, $created, 'создать файл должен ровно один процесс');

    resetLocalSnapshots();
    assertTrue(str_starts_with((string)FileDB::get('conc/race.md'), 'winner-'));
});

test('конкурентность: метка прочитанного не откатывается назад', function () {
    $runs = runChildren('mark', 4, 50);
    if ($runs === []) { echo "    (proc_open недоступен — пропуск)\n"; return; }
    assertChildrenOk($runs);

    resetLocalSnapshots();
    assertSame(200, Reads::watermark(500, 1), 'итоговая метка = максимум из записанных');
});

test('конкурентность: компакция планируется ровно один раз и не теряет строки', function () {
    $runs = runChildren('bigappend', 4, 60);
    if ($runs === []) { echo "    (proc_open недоступен — пропуск)\n"; return; }
    assertChildrenOk($runs);

    resetLocalSnapshots();
    $tasks = array_values(array_filter(
        Queue::pending(PHP_INT_MAX),
        static fn (array $t): bool => ($t['type'] ?? '') === 'log.compact'
    ));
    assertSame(1, count($tasks), 'маркер-дедупликатор должен дать одну задачу компакции');
    assertSame('conc/big', $tasks[0]['payload']['name']);

    FileDB::compactLog('conc/big');
    resetLocalSnapshots();
    assertSame(240, count(FileDB::logRead('conc/big')), 'компакция не должна потерять строки');
});
