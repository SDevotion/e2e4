<?php
declare(strict_types=1);

use App\Core\Cron;
use App\Core\Db;
use App\Core\Files;
use App\Core\Lock;
use App\Core\Queue;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Пропуск фоновых групп в тестах очереди: маркеры свежие — tick их не трогает.
 * Обслуживание иначе писало бы снапшот Backup в реальный BASE_PATH/backups,
 * а дедупликация добавляла бы свою строку в Cron::stats() и ломала проверку
 * «занятая группа ничего не запускала». Этап 1B: маркер — cron_jobs.last_run.
 *
 * Фаза A1: замок группы — flock через Lock, а не строка в таблице locks.
 * «Занято» имитируется сырым flock на отдельном дескрипторе: flock различает
 * open-описания, поэтому конфликтует даже внутри одного процесса.
 */
function cronSkipMaintenance(): void
{
    foreach (['maintenance', 'dedup'] as $job) {
        Db::run(
            'INSERT INTO cron_jobs(name, last_run, runs, stats) VALUES(?, ?, 0, ?)
             ON CONFLICT(name) DO UPDATE SET last_run = excluded.last_run',
            [$job, time(), '{}']
        );
    }
}

test('cron: tick выполняет задачи очереди и пишет статистику', function () {
    seedForum();
    cronSkipMaintenance();
    Queue::enqueue('topic.purge', ['trash' => 'trash/cron_probe', 'topic_id' => 1]);

    Cron::tick();

    assertSame([], Queue::pending());
    $stats = Cron::stats();
    assertSame(1, (int)$stats['queue']['runs']);
    assertSame(1, (int)$stats['queue']['processed']);
    assertTrue((int)$stats['queue']['last_run'] > 0);
});

test('cron: повторный tick раньше срока пропускается, forceRun обходит TTL', function () {
    seedForum();
    cronSkipMaintenance();
    Cron::tick(); // первый проход — очередь пуста
    Queue::enqueue('topic.purge', ['trash' => 'trash/cron_empty', 'topic_id' => 1]);
    Cron::tick(); // срок ещё не подошёл — задача остаётся в очереди
    assertSame(1, count(Queue::pending()));

    $r = Cron::forceRun('queue');
    assertTrue($r['ok']);
    assertSame([], Queue::pending());
    $stats = Cron::stats();
    assertSame(2, (int)$stats['queue']['runs']);
});

test('cron: tick публикует созревшие отложенные темы', function () {
    seedForum();
    cronSkipMaintenance();
    $user = User::create('author', 'a@example.com', 'secret123');
    ScheduledTopic::create([
        'section_id'  => 1,
        'author_id'   => (int)$user['id'],
        'author_name' => 'author',
        'title'       => 'Отложенная тема',
        'body'        => 'Текст темы',
        'poll'        => null,
        'is_pinned'   => false,
        'is_closed'   => false,
        'publish_at'  => time() - 5,
    ]);

    Cron::tick();

    assertSame(1, Topic::countBySection(1));
    $stats = Cron::stats();
    assertSame(1, (int)$stats['queue']['published']);
});

test('cron: сбойная задача помечается failed и попадает в статистику', function () {
    seedForum();
    cronSkipMaintenance();
    Queue::enqueue('nope.unknown', []);
    Cron::tick();
    $stats = Cron::stats();
    assertSame(1, (int)$stats['queue']['failed']);
    // Backoff: failed-задача ждёт задержку перед повтором и не готова сразу,
    // но остаётся повторяемой в backlog (stats/count).
    assertSame(0, count(Queue::pending()), 'failed-задача ждёт backoff перед повтором');
    assertSame(1, Queue::stats()['retryable'], 'задача остаётся повторяемой');
});

test('cron: занятая группа не запускается повторно', function () {
    seedForum();
    cronSkipMaintenance();

    // Замок группы держит другой держатель, срок прохода уже подошёл.
    $lockFile = Lock::jobFile('cron_queue');
    Files::ensureDir(dirname($lockFile));
    $fh = fopen($lockFile, 'c+');
    assertTrue(is_resource($fh));
    assertTrue(flock($fh, LOCK_EX));

    try {
        $r = Cron::forceRun('queue');
        assertFalse($r['ok'], 'занятый замок — запуск отклоняется');
        assertTrue(Lock::isHeld($lockFile), 'диспетчер видит занятую группу');
        Cron::tick(); // не должен упасть и не должен работать
        assertSame([], Cron::stats());
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    // Замок освобождён — группа снова запускается.
    assertFalse(Lock::isHeld($lockFile));
    assertTrue(Cron::forceRun('queue')['ok']);
});

test('cron: forceRun неизвестной группы — ошибка', function () {
    $r = Cron::forceRun('nope');
    assertFalse($r['ok']);
});

test('cron: status отдаёт интервалы, счётчики и ближайший срок', function () {
    seedForum();
    cronSkipMaintenance();
    Cron::forceRun('queue');
    $status = Cron::status();
    assertTrue(isset($status['queue'], $status['maintenance'], $status['dedup']));
    assertSame(30, $status['queue']['interval']);
    assertSame(900, $status['maintenance']['interval']);
    assertSame(900, $status['dedup']['interval']);
    assertSame(1, $status['queue']['runs']);
    assertFalse($status['queue']['busy']);
    assertTrue($status['queue']['next_due'] > time());
    assertSame(0, $status['maintenance']['runs']);
    assertSame(0, $status['dedup']['runs']);
});

test('cron: maintenance убирает старый trash и пишет статистику', function () {
    seedForum();
    // Свежий «снапшот», чтобы Backup::maybeRun не создавал настоящий архив
    // в реальном каталоге проекта. После теста всё за собой убираем.
    $dir     = BASE_PATH . '/backups';
    $existed = is_dir($dir);
    if (!$existed) mkdir($dir, 0775, true);
    $dummy   = $dir . '/storage_00000000_000000.tar.gz';
    $created = !is_file($dummy);
    if ($created) file_put_contents($dummy, '');
    touch($dummy);

    try {
        // Старый каталог корзины: mtime — 8 дней назад
        Files::put('trash/topic_1_dead/body.md', 'x');
        touch(STORAGE_PATH . '/trash/topic_1_dead', time() - 8 * 86400);

        $r = Cron::forceRun('maintenance');
        assertTrue($r['ok']);
        assertSame(1, (int)$r['result']['purged']);
        assertFalse(is_dir(STORAGE_PATH . '/trash/topic_1_dead'));

        $stats = Cron::stats();
        assertSame(1, (int)$stats['maintenance']['runs']);
        assertSame(1, (int)$stats['maintenance']['purged']);
    } finally {
        if ($created) @unlink($dummy);
        if (!$existed) {
            @unlink($dir . '/.htaccess'); // мог создать Backup::protect
            @rmdir($dir);
        }
    }
});