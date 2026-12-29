<?php
declare(strict_types=1);

use App\Core\Cron;
use App\Core\Db;
use App\Core\Files;
use App\Core\Lock;
use App\Core\Queue;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;

/**
 * Характеризационные тесты исполняющей стороны планировщика (этап E.8).
 * Закрепляют ТЕКУЩЕЕ поведение ПЕРЕД выносом runQueue/runDedup/runMaintenance
 * и gc-хелперов в CronJobs: общий замок воркера, состав счётчика purged,
 * накопление статистики по прогонам, форма status() для пропущенных групп,
 * дроссель уборки меток прочитанного и независимость отдельных уборок.
 *
 * Замок группы/воркера имитируется сырым flock на отдельном дескрипторе —
 * как в tests/cases/cron.php (flock различает open-описания даже в одном
 * процессе). Продакшн-код на момент добавления этих тестов не меняется.
 */

/** Свежий «архив», чтобы Backup::maybeRun не создавал настоящий снапшот. */
function cjBackupGuard(): array
{
    $dir     = BASE_PATH . '/backups';
    $existed = is_dir($dir);
    if (!$existed) mkdir($dir, 0775, true);
    $dummy   = $dir . '/storage_00000000_000000.tar.gz';
    $created = !is_file($dummy);
    if ($created) file_put_contents($dummy, '');
    touch($dummy);
    return [$dir, $dummy, $existed, $created];
}

function cjBackupCleanup(array $g): void
{
    [$dir, $dummy, $existed, $created] = $g;
    if ($created) @unlink($dummy);
    if (!$existed) {
        @unlink($dir . '/.htaccess');
        @rmdir($dir);
    }
}

/** Держать flock-замок фоновой задачи до конца колбэка. */
function cjHoldLock(string $name, callable $fn): void
{
    $file = Lock::jobFile($name);
    Files::ensureDir(dirname($file));
    $fh = fopen($file, 'c+');
    assertTrue(is_resource($fh));
    assertTrue(flock($fh, LOCK_EX));
    try {
        $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

test('планировщик: занятый замок воркера — очередь не обрабатывается, проход засчитан', function () {
    seedForum();
    Queue::enqueue('topic.purge', ['trash' => 'trash/cj_probe', 'topic_id' => 1]);

    cjHoldLock('worker', static function () {
        $r = Cron::forceRun('queue');
        assertTrue($r['ok'], 'группа отработала — замок воркера не её замок');
        assertSame(0, (int)$r['result']['processed'], 'под занятым воркером задачи не берутся');
        assertSame(0, (int)$r['result']['published']);
        assertSame(1, count(Queue::pending()), 'задача осталась в очереди');
    });

    $stats = Cron::stats();
    assertSame(1, (int)$stats['queue']['runs'], 'проход группы записан даже без работы');
    assertSame(0, (int)$stats['queue']['processed']);

    // Замок освобождён — задача обрабатывается.
    assertTrue(Cron::forceRun('queue')['ok']);
    assertSame([], Queue::pending());
});

test('планировщик: purged обслуживания считает и каталоги корзины, и строки сообщений', function () {
    seedForum();
    $g = cjBackupGuard();
    try {
        $user  = User::create('author', 'a@example.com', 'secret123');
        $topic = Topic::create(1, (int)$user['id'], 'Тема');
        $post  = Post::create((int)$topic['id'], (int)$user['id'], 'тело');
        Post::delete((int)$topic['id'], (int)$post['id']);
        Db::run('UPDATE trash_posts SET deleted_at = ?', [time() - 8 * 86400]);

        Files::put('trash/topic_9_dead/body.md', 'x');
        touch(STORAGE_PATH . '/trash/topic_9_dead', time() - 8 * 86400);

        $r = Cron::forceRun('maintenance');
        assertTrue($r['ok']);
        assertSame(2, (int)$r['result']['purged'], 'каталог legacy-корзины + строка корзины сообщений');
        assertFalse(is_dir(STORAGE_PATH . '/trash/topic_9_dead'));
        assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_posts'));
        assertSame(2, (int)Cron::stats()['maintenance']['purged'], 'статистика группы повторяет результат прохода');
    } finally {
        cjBackupCleanup($g);
    }
});

test('планировщик: статистика накапливается по прогонам, длительность и ошибка пишутся', function () {
    seedForum();
    Queue::enqueue('nope.unknown', []);
    Cron::forceRun('queue');
    $first = Cron::stats()['queue'];
    assertSame(1, (int)$first['runs']);
    assertSame(1, (int)$first['failed']);
    assertTrue((int)$first['last_duration_ms'] >= 0, 'длительность прохода записана');
    assertSame('', (string)$first['last_error'], 'сбой задачи — не сбой группы');

    Queue::enqueue('topic.purge', ['trash' => 'trash/cj_second', 'topic_id' => 1]);
    Cron::forceRun('queue');
    $second = Cron::stats()['queue'];
    assertSame(2, (int)$second['runs']);
    assertSame(1, (int)$second['failed'], 'прежний счётчик сохранён');
    assertSame(1, (int)$second['processed'], 'новый счётчик добавлен к накопленному');
    assertTrue((int)$second['last_run'] >= (int)$first['last_run']);
});

test('планировщик: status показывает срок пропущенной группы, stats её не содержит', function () {
    seedForum();
    // Маркер last_run без прогонов — так cron.php пропускает обслуживание.
    Db::run('INSERT INTO cron_jobs(name, last_run, runs, stats) VALUES(?, ?, 0, ?)',
        ['maintenance', time(), '{}']);

    $status = Cron::status();
    assertSame(0, (int)$status['maintenance']['runs']);
    assertTrue((int)$status['maintenance']['next_due'] > time(), 'срок следующего прохода виден и без прогонов');
    assertSame(900, (int)$status['maintenance']['interval']);
    assertSame('Обслуживание хранилища', (string)$status['maintenance']['label']);
    assertFalse($status['maintenance']['busy']);
    assertSame(0, (int)$status['maintenance']['purged']);
    assertSame('', (string)$status['maintenance']['last_error']);

    assertFalse(isset(Cron::stats()['maintenance']), 'группа без прогонов в накопленную статистику не попадает');
    assertSame(0, (int)$status['dedup']['runs']);
    assertSame(0, (int)$status['dedup']['next_due'], 'группа ещё не запускалась — срока нет');
});

test('планировщик: уборка меток прочитанного не чаще раза в час', function () {
    seedForum();
    $g = cjBackupGuard();
    try {
        assertTrue(Db::metaGet('gc_reads_orphans_at') === null);
        Cron::forceRun('maintenance');
        $first = (int)Db::metaGet('gc_reads_orphans_at');
        assertTrue($first > 0, 'первый проход ставит отметку');

        // Отметка свежая — следующий проход уборку не повторяет и отметку не двигает.
        $known = time() - 100;
        Db::metaSet('gc_reads_orphans_at', (string)$known);
        Cron::forceRun('maintenance');
        assertSame($known, (int)Db::metaGet('gc_reads_orphans_at'), 'свежая отметка не перезаписывается');

        // Отметка устарела — уборка снова разрешена.
        Db::metaSet('gc_reads_orphans_at', (string)(time() - 3700));
        Cron::forceRun('maintenance');
        assertTrue((int)Db::metaGet('gc_reads_orphans_at') > time() - 60, 'устаревшая отметка обновлена');
    } finally {
        cjBackupCleanup($g);
    }
});

test('планировщик: сбой отдельной уборки не роняет группу обслуживания', function () {
    seedForum();
    $g = cjBackupGuard();
    try {
        Files::put('trash/topic_8_dead/body.md', 'x');
        touch(STORAGE_PATH . '/trash/topic_8_dead', time() - 8 * 86400);
        // Операционная гигиена обращения к auth_tokens сломается — её catch
        // не должен отменять остальные уборки и ронять группу.
        Db::run('DROP TABLE auth_tokens');

        $r = Cron::forceRun('maintenance');
        assertTrue($r['ok'], 'группа завершилась успешно');
        assertSame(1, (int)$r['result']['purged'], 'уборка каталогов всё равно посчитана');
        assertFalse(is_dir(STORAGE_PATH . '/trash/topic_8_dead'));
        assertSame('', (string)Cron::stats()['maintenance']['last_error']);
    } finally {
        cjBackupCleanup($g);
    }
});