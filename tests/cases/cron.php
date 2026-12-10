<?php
declare(strict_types=1);

use App\Core\Cron;
use App\Core\FileDB;
use App\Core\Queue;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Пропуск группы обслуживания в тестах очереди: маркер свежий — tick её
 * не трогает (иначе Backup писал бы снапшот в реальный BASE_PATH/backups).
 */
function cronSkipMaintenance(): void
{
    FileDB::ensureDir(STORAGE_PATH . '/cron');
    touch(STORAGE_PATH . '/cron/maintenance.lock');
}

test('cron: tick выполняет задачи очереди и пишет статистику', function () {
    seedForum();
    cronSkipMaintenance();

    FileDB::logAppend('cron/testlog', ['id' => 1, 'v' => 'a']);
    FileDB::logAppend('cron/testlog', ['id' => 1, 'v' => 'b']);
    Queue::enqueue('log.compact', ['name' => 'cron/testlog']);

    Cron::tick();

    assertSame([], Queue::pending());
    $stats = FileDB::jsonRead('cron/stats');
    assertSame(1, (int)$stats['queue']['runs']);
    assertSame(1, (int)$stats['queue']['processed']);
    assertTrue((int)$stats['queue']['last_run'] > 0);
});

test('cron: повторный tick раньше срока пропускается, forceRun обходит TTL', function () {
    seedForum();
    cronSkipMaintenance();

    Cron::tick(); // первый проход — очередь пуста

    Queue::enqueue('log.compact', ['name' => 'cron/empty']);
    Cron::tick(); // TTL свежий — задача остаётся в очереди
    assertSame(1, count(Queue::pending()));

    $r = Cron::forceRun('queue');
    assertTrue($r['ok']);
    assertSame([], Queue::pending());

    $stats = FileDB::jsonRead('cron/stats');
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
    $stats = FileDB::jsonRead('cron/stats');
    assertSame(1, (int)$stats['queue']['published']);
});

test('cron: сбойная задача помечается failed и попадает в статистику', function () {
    seedForum();
    cronSkipMaintenance();

    Queue::enqueue('nope.unknown', []);
    Cron::tick();

    $stats = FileDB::jsonRead('cron/stats');
    assertSame(1, (int)$stats['queue']['failed']);
    assertSame(1, count(Queue::pending()), 'retryable-задача остаётся в очереди');
});

test('cron: занятая группа не запускается повторно', function () {
    seedForum();
    cronSkipMaintenance();

    $marker = STORAGE_PATH . '/cron/queue.lock';
    FileDB::ensureDir(dirname($marker));
    $fh = fopen($marker, 'c+');
    assertTrue(is_resource($fh));
    flock($fh, LOCK_EX);
    touch($marker, time() - 3600); // TTL истёк, но замок занят другим держателем

    try {
        $r = Cron::forceRun('queue');
        assertFalse($r['ok'], 'занятый замок — запуск отклоняется');

        Cron::tick(); // не должен упасть и не должен работать
        assertSame([], FileDB::jsonRead('cron/stats'));
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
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

    assertTrue(isset($status['queue'], $status['maintenance']));
    assertSame(30, $status['queue']['interval']);
    assertSame(900, $status['maintenance']['interval']);
    assertSame(1, $status['queue']['runs']);
    assertFalse($status['queue']['busy']);
    assertTrue($status['queue']['next_due'] > time());
    assertSame(0, $status['maintenance']['runs']);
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
        FileDB::put('trash/topic_1_dead/body.md', 'x');
        touch(STORAGE_PATH . '/trash/topic_1_dead', time() - 8 * 86400);

        $r = Cron::forceRun('maintenance');
        assertTrue($r['ok']);
        assertSame(1, (int)$r['result']['purged']);
        assertFalse(is_dir(STORAGE_PATH . '/trash/topic_1_dead'));

        $stats = FileDB::jsonRead('cron/stats');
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