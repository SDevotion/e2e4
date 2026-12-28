<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Queue;

test('Queue: enqueue → pending → complete убирает задачу', function () {
    $id = Queue::enqueue('topic.purge', ['topic_id' => 5]);
    $pending = Queue::pending();
    assertSame(1, count($pending));
    assertSame($id, (int)$pending[0]['id']);
    assertSame('topic.purge', $pending[0]['type']);

    Queue::complete($id);
    assertSame([], Queue::pending());
});

test('Queue: fail увеличивает attempts, после MAX задача становится dead', function () {
    $id = Queue::enqueue('mail.send', ['to' => 'a@b.test']);

    for ($i = 0; $i < Queue::MAX_ATTEMPTS; $i++) {
        // Отматываем failed_at за пределы любой задержки backoff —
        // тест про исчерпание попыток, а не про ожидание.
        Db::run('UPDATE queue SET failed_at = ? WHERE id = ?', [time() - 7200, $id]);
        $tasks = Queue::pending();
        assertSame(1, count($tasks), 'задача должна оставаться в очереди до исчерпания попыток');
        Queue::fail($tasks[0], 'smtp down');
    }

    assertSame([], Queue::pending());
    $stats = Queue::stats();
    assertSame(1, $stats['dead']);
    assertSame(1, $stats['failed']);
    assertSame(0, $stats['retryable']);
});

test('Queue: backoff — failed задача не готова сразу и готова после задержки', function () {
    $id = Queue::enqueue('mail.send', ['to' => 'a@b.test']);
    $tasks = Queue::pending();
    assertSame(1, count($tasks));
    Queue::fail($tasks[0], 'smtp down');

    assertSame([], Queue::pending(), 'первая повторная попытка — не раньше чем через 60 с');
    assertSame(1, Queue::count(), 'в backlog задача остаётся (для дашборда)');
    assertSame(1, Queue::stats()['retryable']);

    Db::run('UPDATE queue SET failed_at = ? WHERE id = ?', [time() - 61, $id]);
    assertSame(1, count(Queue::pending()), 'после задержки задача снова готова');
});

test('Queue: backoff сравнивается численно, а не по порядку типов (регрессия CAST)', function () {
    // Левая часть порога — арифметическое выражение (COALESCE(failed_at,0) +
    // CASE…) БЕЗ affinity, правая — bound-параметр, который Db связывает
    // строкой. Без CAST(? AS INTEGER) SQLite сравнивает такие операнды по
    // порядку типов (INTEGER < TEXT всегда), условие истинно ВСЕГДА, и
    // упавшая задача возвращается сразу — backoff не действует.
    // Отступы взяты с запасом от границы, чтобы переход секунды между
    // UPDATE и pending() не делал тест флакающим.
    $id = Queue::enqueue('mail.send', ['to' => 'a@b.test']);
    Queue::fail(Queue::pending()[0], 'smtp down'); // attempts=1 → задержка 60 с

    Db::run('UPDATE queue SET failed_at = ? WHERE id = ?', [time() - 30, $id]);
    assertSame([], Queue::pending(), '30 с при задержке 60 с — задача ещё ждёт');

    Db::run('UPDATE queue SET failed_at = ? WHERE id = ?', [time() - 90, $id]);
    assertSame(1, count(Queue::pending()), '90 с при задержке 60 с — задача готова');
});

test('Queue: backoff второй попытки длиннее первой', function () {
    $id = Queue::enqueue('mail.send', ['to' => 'a@b.test']);
    Queue::fail(Queue::pending()[0], 'smtp down'); // attempts=1
    Db::run('UPDATE queue SET failed_at = ? WHERE id = ?', [time() - 7200, $id]);
    Queue::fail(Queue::pending()[0], 'smtp down'); // attempts=2 → задержка 300 с

    // 120 с хватило бы первой попытке (60 с), но не второй (300 с).
    Db::run('UPDATE queue SET failed_at = ? WHERE id = ?', [time() - 120, $id]);
    assertSame([], Queue::pending(), 'вторая попытка ждёт 300 с, а не 60 с');

    Db::run('UPDATE queue SET failed_at = ? WHERE id = ?', [time() - 400, $id]);
    assertSame(1, count(Queue::pending()), 'после 300 с задача готова');
});

test('Queue: legacy-задача без failed_at готова сразу', function () {
    // COALESCE(failed_at, 0): строки до миграции backoff не должны зависнуть.
    $id = Queue::enqueue('mail.send', ['to' => 'a@b.test']);
    Queue::fail(Queue::pending()[0], 'smtp down');
    Db::run('UPDATE queue SET failed_at = NULL WHERE id = ?', [$id]);

    assertSame(1, count(Queue::pending()), 'legacy без failed_at — готова сразу');
});

test('Queue::stats: pending/retryable/dead по типам', function () {
    Queue::enqueue('user.purge', ['id' => 1]);
    $mid = Queue::enqueue('mail.send', ['to' => 'a@b.test']);
    $tasks = Queue::pending();
    foreach ($tasks as $t) {
        if ((int)$t['id'] === $mid) Queue::fail($t, 'err');
    }

    $s = Queue::stats();
    assertSame(2, $s['total']);
    assertSame(1, $s['pending']);
    assertSame(1, $s['retryable']);
    assertSame(1, $s['by_type']['user.purge']['pending']);
    assertSame(1, $s['by_type']['mail.send']['retryable']);
});