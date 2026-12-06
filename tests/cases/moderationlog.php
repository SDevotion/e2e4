<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Core\Queue;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Report;
use App\Models\Topic;
use App\Models\User;

/** Прогон очереди как в bin/worker.php (только задачи удаления). */
function mlDrainQueue(): void
{
    for ($batch = 0; $batch < 10; $batch++) {
        $tasks = Queue::pending(50);
        if ($tasks === []) return;
        foreach ($tasks as $task) {
            $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
            switch ((string)$task['type']) {
                case 'user.purge':  User::purge($payload); break;
                case 'topic.purge': Topic::purgeTrash($payload); break;
            }
            Queue::complete((int)$task['id']);
        }
        resetLocalSnapshots();
    }
}

function mlActions(): array
{
    return array_column(FileDB::logRead('moderation'), 'action');
}

function mlRow(string $action): ?array
{
    foreach (FileDB::logRead('moderation') as $row) {
        if ((string)$row['action'] === $action) return $row;
    }
    return null;
}

test('лог: у всех действий реестра есть подпись', function () {
    foreach (ModerationLog::ACTIONS as $key => $label) {
        assertTrue($label !== '' && $label !== $key, 'нет подписи у ' . $key);
    }
});

test('лог: без пользователя актор — Система', function () {
    ModerationLog::record('topic.delete', 'Тема «X»', 0);
    $rows = FileDB::logRead('moderation');
    assertSame(1, count($rows));
    assertSame(0, $rows[0]['actor_id']);
    assertSame('Система', $rows[0]['actor_name']);
});

test('лог: контекст сохраняется, порядок — свежие сверху', function () {
    ModerationLog::add('user.role', 7, 'admin', 'роль изменена', 0, ['old_role' => 'user', 'new_role' => 'moderator']);
    ModerationLog::add('topic.pin', 7, 'admin', 'Тема «X»', 12);

    $page = ModerationLog::page(1);
    assertSame(2, $page['total']);
    assertSame('topic.pin', $page['items'][0]['action']);
    assertSame(['old_role' => 'user', 'new_role' => 'moderator'], $page['items'][1]['context']);
});

test('лог: неизвестное действие в debug — ошибка, а не тихая запись', function () {
    expectException(static fn () => ModerationLog::record('nope.nope', 'x'), InvalidArgumentException::class);
});

test('лог: diff не раскрывает секретные поля', function () {
    $changes = ModerationLog::diff(
        ['password' => 'old', 'host' => 'a'],
        ['password' => 'new', 'host' => 'b'],
        ['password' => 'пароль', 'host' => 'сервер'],
        ['password']
    );
    assertSame(['пароль: изменён', 'сервер: «a» → «b»'], $changes);
});

test('лог: удаление сообщения возвращает снятые жалобы', function () {
    seedForum();
    $topic  = Topic::create(1, 10, 'Тема');
    $first  = Post::create((int)$topic['id'], 10, 'первый');
    Topic::onNewPost((int)$topic['id'], 10, (int)$first['id']);
    $second = Post::create((int)$topic['id'], 20, 'второй');
    Topic::onNewPost((int)$topic['id'], 20, (int)$second['id']);

    Report::create([
        'type' => 'post', 'target_id' => (int)$second['id'], 'topic_id' => (int)$topic['id'],
        'target_title' => 'Сообщение', 'author_id' => 30, 'author_name' => 'reporter', 'reason' => 'спам',
    ]);

    $forgotten = [];
    Post::delete((int)$topic['id'], (int)$second['id'], $forgotten);
    assertSame([1], $forgotten);
    assertSame([], Report::all());
});

test('лог: очистка темы пишет topic.purge и report.purge от имени инициатора', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Удаляемая');
    $post  = Post::create((int)$topic['id'], 10, 'текст');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    Report::create([
        'type' => 'topic', 'target_id' => (int)$topic['id'], 'topic_id' => 0,
        'target_title' => 'Удаляемая', 'author_id' => 30, 'author_name' => 'reporter', 'reason' => 'спам',
    ]);

    Topic::delete((int)$topic['id'], 7, 'moderator');
    mlDrainQueue();

    assertTrue(in_array('topic.purge', mlActions(), true));
    $row = mlRow('report.purge');
    assertTrue($row !== null, 'снятие жалоб должно быть в логе');
    assertSame('moderator', $row['actor_name']);
    assertSame([1], $row['context']['report_ids']);
});

test('лог: каскад удаления аккаунта пишет темы, сообщения и итог', function () {
    seedForum();
    $victim = User::create('victim', 'v@example.com', 'secret123');
    $other  = User::create('other', 'o@example.com', 'secret123');

    $own = Topic::create(1, (int)$victim['id'], 'Тема жертвы');
    $p1  = Post::create((int)$own['id'], (int)$victim['id'], 'текст');
    Topic::onNewPost((int)$own['id'], (int)$victim['id'], (int)$p1['id']);

    $foreign = Topic::create(1, (int)$other['id'], 'Чужая тема');
    $p2 = Post::create((int)$foreign['id'], (int)$other['id'], 'привет');
    Topic::onNewPost((int)$foreign['id'], (int)$other['id'], (int)$p2['id']);
    $p3 = Post::create((int)$foreign['id'], (int)$victim['id'], 'ответ жертвы');
    Topic::onNewPost((int)$foreign['id'], (int)$victim['id'], (int)$p3['id']);

    User::delete((int)$victim['id'], 99, 'admin');
    mlDrainQueue();

    $actions = mlActions();
    assertTrue(in_array('topic.delete', $actions, true), 'удаление темы каскадом не залогировано');
    assertTrue(in_array('post.delete', $actions, true), 'удаление сообщений каскадом не залогировано');
    assertTrue(in_array('user.purge', $actions, true), 'итог каскада не залогирован');

    $row = mlRow('user.purge');
    assertSame(99, $row['actor_id']);
    assertSame('admin', $row['actor_name']);
    assertSame(1, $row['context']['topics']);
    assertSame(2, $row['context']['posts']);
});