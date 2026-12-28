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