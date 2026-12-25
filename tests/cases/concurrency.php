<?php
declare(strict_types=1);

use App\Core\Files;
use App\Core\Queue;
use App\Models\Reads;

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
    assertTrue(str_starts_with((string)Files::get('conc/race.md'), 'winner-'));
});

test('конкурентность: метка прочитанного не откатывается назад', function () {
    $runs = runChildren('mark', 4, 50);
    if ($runs === []) { echo "    (proc_open недоступен — пропуск)\n"; return; }
    assertChildrenOk($runs);

    resetLocalSnapshots();
    assertSame(200, Reads::watermark(500, 1), 'итоговая метка = максимум из записанных');
});