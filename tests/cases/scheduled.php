<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Gate;
use App\Core\Lock;
use App\Core\Queue;
use App\Models\ModerationLog;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Role;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Этап 2A: роли создаются в таблице roles через модель Role.
 * Этап 3E: отложенные публикации живут в таблице scheduled; индекс и запись —
 * одна строка.
 * Фаза A2: проход планировщика — отметка scheduled_tick_at в meta (дроссель),
 * замок записи — flock locks/sched_{id % ITEM_LOCK_SLOTS}.lock.
 * Фаза B: таблицы locks больше нет вовсе — тест tick проверяет её отсутствие
 * через sqlite_master, а не запросом к самой таблице.
 * Лог модерации читается контрактом ModerationLog (таблица moderation_log).
 */

/** Черновик отложенной публикации (по умолчанию — выход через час). */
function schedDraft(int $sectionId = 1, int $authorId = 10, ?int $publishAt = null, array $extra = []): array
{
    return ScheduledTopic::create(array_merge([
        'section_id'  => $sectionId,
        'author_id'   => $authorId,
        'author_name' => 'author',
        'title'       => 'Отложенная тема',
        'body'        => 'Текст темы',
        'poll'        => null,
        'is_pinned'   => false,
        'is_closed'   => false,
        'publish_at'  => $publishAt ?? time() + 3600,
    ], $extra));
}

/** Прогон очереди как в bin/worker.php (задачи удаления). */
function schedDrainQueue(): void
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

function schedRow(string $action): ?array
{
    return ModerationLog::find($action);
}

/** Файл замка записи — тот же слот, что берёт ScheduledTopic::withItemLock. */
function schedItemLockFile(int $id): string
{
    return Lock::jobFile('sched_' . ($id % ScheduledTopic::ITEM_LOCK_SLOTS));
}

test('отложенные: create сохраняет черновик pending и строку индекса', function () {
    seedForum();
    $item = schedDraft();
    assertSame('pending', $item['status']);
    assertSame(0, (int)$item['topic_id']);
    $found = ScheduledTopic::find((int)$item['id']);
    assertSame('Отложенная тема', $found['title']);
    assertSame('Текст темы', $found['body']);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM scheduled'), 'строка публикации в таблице');
    assertSame([], glob(STORAGE_PATH . '/scheduled/*.json') ?: [], 'файлов записей нет');
    assertSame([], glob(STORAGE_PATH . '/scheduled/*.jsonl') ?: [], 'журнала индекса нет');
    assertSame([], ScheduledTopic::due(), 'срок ещё не настал');
});

test('отложенные: parseTime строго валидирует, timeError ограничивает горизонт', function () {
    $ts = ScheduledTopic::parseTime(date('Y-m-d\TH:i', time() + 3600));
    assertTrue($ts !== null);
    assertSame(date('Y-m-d\TH:i', $ts), ScheduledTopic::inputTime($ts));
    assertTrue(ScheduledTopic::parseTime(date('Y-m-d\TH:i:s', time() + 3600)) !== null, 'формат с секундами');
    assertSame(null, ScheduledTopic::parseTime(''));
    assertSame(null, ScheduledTopic::parseTime('завтра в 10'));
    assertSame(null, ScheduledTopic::parseTime('2026-02-30T10:00'), 'несуществующая дата');
    assertSame(null, ScheduledTopic::parseTime('2026-13-01T10:00'), 'несуществующий месяц');
    assertSame(null, ScheduledTopic::timeError(time() + 3600));
    assertTrue(ScheduledTopic::timeError(null) !== null);
    assertTrue(ScheduledTopic::timeError(time()) !== null, 'прошлое запрещено');
    assertTrue(ScheduledTopic::timeError(time() + 2 * ScheduledTopic::MAX_HORIZON) !== null, 'дальше года нельзя');
});

test('отложенные: publishDue выпускает тему с опросом и флагами, лог — Система', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $poll = Poll::normalize(['question' => 'Как дела?', 'options' => ['Хорошо', 'Плохо'], 'type' => 'single'])['data'];
    $item = schedDraft(1, (int)$user['id'], time() - 5, [
        'poll' => $poll, 'is_pinned' => true, 'is_closed' => true,
    ]);
    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['published']);
    assertSame(0, $done['failed']);
    $fresh = ScheduledTopic::find((int)$item['id']);
    assertSame('published', $fresh['status']);
    $topic = Topic::find((int)$fresh['topic_id']);
    assertTrue($topic !== null);
    assertSame('Отложенная тема', $topic['title']);
    assertTrue(!empty($topic['is_pinned']));
    assertTrue(!empty($topic['is_closed']));
    assertSame(1, (int)$topic['posts_count']);
    assertSame('Текст темы', Post::first((int)$topic['id'])['body']);
    assertTrue(Poll::find((int)$topic['id']) !== null, 'опрос должен опубликоваться вместе с темой');
    $row = schedRow('scheduled.publish');
    assertTrue($row !== null);
    assertSame(0, $row['actor_id']);
    assertSame('Система', $row['actor_name']);
    assertSame((int)$topic['id'], (int)$row['topic_id']);
    assertTrue(schedRow('poll.create') !== null, 'создание опроса при публикации логируется');
});

test('отложенные: публикация идемпотентна, replace опубликованной запрещён', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $item = schedDraft(1, (int)$user['id'], time() - 5);
    $one = ScheduledTopic::publishOne((int)$item['id']);
    assertTrue($one['ok']);
    $two = ScheduledTopic::publishOne((int)$item['id']);
    assertFalse($two['ok'], 'повторная публикация не должна создавать дубль');
    assertSame(1, Topic::countBySection(1));
    assertSame(0, ScheduledTopic::publishDue()['published']);
    $replaced = ScheduledTopic::replace((int)$item['id'], [
        'section_id' => 1, 'title' => 'Другой', 'body' => 'текст',
        'poll' => null, 'is_pinned' => false, 'is_closed' => false, 'publish_at' => time() + 3600,
    ]);
    assertSame(null, $replaced, 'опубликованную запись редактировать нельзя');
});

test('отложенные: досрочная публикация force пишет актора', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $item = schedDraft(1, (int)$user['id']); // выход через час
    $early = ScheduledTopic::publishOne((int)$item['id']);
    assertFalse($early['ok'], 'без force срок не настал — публикации быть не должно');
    assertSame('pending', ScheduledTopic::find((int)$item['id'])['status']);
    $forced = ScheduledTopic::publishOne((int)$item['id'], true, 99, 'moderator');
    assertTrue($forced['ok']);
    $row = schedRow('scheduled.publish');
    assertSame(99, $row['actor_id']);
    assertSame('moderator', $row['actor_name']);
    assertTrue(str_contains($row['details'], 'досрочно'));
});

test('отложенные: удалённый раздел → failed и лог отмены', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $item = schedDraft(999, (int)$user['id'], time() - 5); // раздела не существует
    $done = ScheduledTopic::publishDue();
    assertSame(0, $done['published']);
    assertSame(1, $done['failed']);
    $fresh = ScheduledTopic::find((int)$item['id']);
    assertSame('failed', $fresh['status']);
    assertSame('раздел удалён', $fresh['error']);
    assertTrue(schedRow('scheduled.fail') !== null);
    assertSame(0, Topic::countBySection(1), 'тема не должна создаваться');
});

test('отложенные: удалённый автор → failed', function () {
    seedForum();
    $item = schedDraft(1, 777, time() - 5); // автора не существует
    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['failed']);
    assertSame('автор удалён', ScheduledTopic::find((int)$item['id'])['error']);
    assertSame(0, Topic::countBySection(1));
});

test('отложенные: заблокированный автор → failed', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    User::setBlocked((int)$user['id'], true);
    $item = schedDraft(1, (int)$user['id'], time() - 5);
    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['failed']);
    assertSame('автор заблокирован', ScheduledTopic::find((int)$item['id'])['error']);
    assertSame(0, Topic::countBySection(1));
});

test('отложенные: replace меняет поля, delete убирает запись и индекс', function () {
    seedForum();
    $item = schedDraft();
    $updated = ScheduledTopic::replace((int)$item['id'], [
        'section_id' => 2, 'title' => 'Новый заголовок', 'body' => 'Новый текст',
        'poll' => null, 'is_pinned' => true, 'is_closed' => false, 'publish_at' => time() + 7200,
    ]);
    assertSame($item['id'], $updated['id']);
    assertSame('Новый заголовок', $updated['title']);
    assertSame(2, (int)$updated['section_id']);
    assertTrue(!empty($updated['is_pinned']));
    assertSame('pending', $updated['status']);
    $deleted = ScheduledTopic::delete((int)$item['id']);
    assertTrue($deleted !== null);
    assertSame(null, ScheduledTopic::find((int)$item['id']));
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM scheduled'), 'строка удалена из таблицы');
    assertSame(null, ScheduledTopic::delete((int)$item['id']), 'повторное удаление идемпотентно');
});

test('отложенные: page фильтрует по автору и произвольным фильтром', function () {
    seedForum();
    schedDraft(1, 10);
    schedDraft(1, 20);
    schedDraft(2, 10);
    $mine = ScheduledTopic::page(1, 10);
    assertSame(2, $mine['total']);
    foreach ($mine['items'] as $item) assertSame(10, (int)$item['author_id']);
    assertSame(3, ScheduledTopic::page(1)['total']);
    $filtered = ScheduledTopic::page(1, null, static fn (array $row): bool => (int)$row['author_id'] === 20);
    assertSame(1, $filtered['total']);
    assertSame(20, (int)$filtered['items'][0]['author_id']);
});

test('отложенные: page со статусом pending скрывает опубликованные и отменённые', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $pending = schedDraft(1, (int)$user['id']);
    schedDraft(1, (int)$user['id'], time() - 5);   // созревшая → published
    schedDraft(999, (int)$user['id'], time() - 5); // раздел не существует → failed
    ScheduledTopic::publishDue();
    assertSame(3, ScheduledTopic::page(1)['total'], 'без фильтра видна вся история');
    $only = ScheduledTopic::page(1, null, null, 'pending');
    assertSame(1, $only['total'], 'в списке только ожидающие');
    assertSame($pending['id'], (int)$only['items'][0]['id']);
    $mine = ScheduledTopic::page(1, (int)$user['id'], null, 'pending');
    assertSame(1, $mine['total']);
});

test('отложенные: countPendingBySection считает только ожидающие', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    schedDraft(1, (int)$user['id']);
    schedDraft(2, (int)$user['id']);
    schedDraft(1, (int)$user['id'], time() - 5);
    ScheduledTopic::publishDue(); // третья запись станет published
    assertSame(1, ScheduledTopic::countPendingBySection(1));
    assertSame(1, ScheduledTopic::countPendingBySection(2));
    assertSame(0, ScheduledTopic::countPendingBySection(999));
});

test('отложенные: tick публикует созревшее и уважает маркер прохода', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $first = schedDraft(1, (int)$user['id'], time() - 5);
    ScheduledTopic::tick();
    assertSame('published', ScheduledTopic::find((int)$first['id'])['status']);

    // create() сбрасывает отметку (forgetTick), но свежая отметка пропускает проход
    $second = schedDraft(1, (int)$user['id'], time() - 5);
    Db::metaSet('scheduled_tick_at', (string)time());
    ScheduledTopic::tick();
    assertSame('pending', ScheduledTopic::find((int)$second['id'])['status'], 'свежая отметка — проход пропускается');

    // отметка устарела — проход снова разрешён
    Db::metaSet('scheduled_tick_at', (string)(time() - 60));
    ScheduledTopic::tick();
    assertSame('published', ScheduledTopic::find((int)$second['id'])['status']);

    assertFalse(is_file(STORAGE_PATH . '/scheduled/tick.lock'), 'файлового маркера нет');
    assertSame(
        null,
        Db::scalar("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'locks'"),
        'таблицы advisory-локов больше нет'
    );
});

test('отложенные: замок записи не даёт параллельной публикации', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $item = schedDraft(1, (int)$user['id'], time() - 5);

    // Замок держит другой держатель: сырой flock на отдельном дескрипторе.
    $lockFile = schedItemLockFile((int)$item['id']);
    Files::ensureDir(dirname($lockFile));
    $fh = fopen($lockFile, 'c+');
    assertTrue(is_resource($fh));
    assertTrue(flock($fh, LOCK_EX));

    try {
        $r = ScheduledTopic::publishOne((int)$item['id']);
        assertFalse($r['ok'], 'занятый замок — публикации нет');
        assertTrue(str_contains((string)$r['error'], 'обрабатывается'));
        assertSame('pending', ScheduledTopic::find((int)$item['id'])['status'], 'запись не потеряна');
        assertSame(0, Topic::countBySection(1), 'дубль темы не создан');
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    // Замок освобождён — публикация проходит.
    assertTrue(ScheduledTopic::publishOne((int)$item['id'])['ok']);
    assertSame(1, Topic::countBySection(1));
});

test('отложенные: каскад удаления аккаунта убирает записи и пишет лог', function () {
    seedForum();
    $victim  = User::create('victim', 'v@example.com', 'secret123');
    $other   = User::create('other', 'o@example.com', 'secret123');
    $draft   = schedDraft(1, (int)$victim['id']);
    $ready   = schedDraft(1, (int)$victim['id'], time() - 5, ['title' => 'Уже вышла']);
    $foreign = schedDraft(1, (int)$other['id']);
    ScheduledTopic::publishDue();
    $topicId = (int)ScheduledTopic::find((int)$ready['id'])['topic_id'];
    User::delete((int)$victim['id'], 99, 'admin');
    schedDrainQueue();
    assertSame(null, ScheduledTopic::find((int)$draft['id']), 'черновик автора удалён каскадом');
    assertSame(null, ScheduledTopic::find((int)$ready['id']), 'история автора удалена каскадом');
    assertTrue(ScheduledTopic::find((int)$foreign['id']) !== null, 'чужая запись должна остаться');
    assertSame(null, Topic::find($topicId), 'опубликованная тема автора удаляется каскадом тем');
    $row = schedRow('scheduled.delete');
    assertTrue($row !== null, 'удаление отложенной публикации каскадом не залогировано');
    assertSame(99, $row['actor_id']);
    assertSame('admin', $row['actor_name']);
    assertSame((int)$victim['id'], $row['context']['user_id']);
    assertSame('user.purge', $row['context']['cascade']);
    $summary = schedRow('user.purge');
    assertTrue($summary !== null);
    assertSame(2, $summary['context']['scheduled']);
});

test('отложенные: права scheduled.* в реестре и уровни own/all', function () {
    $defs = Gate::definitions();
    assertTrue(isset($defs['scheduled.create'], $defs['scheduled.edit'], $defs['scheduled.publish'], $defs['scheduled.delete']));
    assertSame('bool', $defs['scheduled.create']['type']);
    assertSame('level', $defs['scheduled.edit']['type']);
    assertSame('level', $defs['scheduled.publish']['type']);
    assertSame('level', $defs['scheduled.delete']['type']);

    // Редактирование больше не включает досрочную публикацию
    Role::create('planner', 'Планировщик', 1, array_merge(Gate::emptyPermissions(), [
        'scheduled.create' => true, 'scheduled.edit' => 'own', 'scheduled.delete' => 'own',
    ]));
    Gate::flush();
    $user = ['id' => 10, 'role' => 'planner', 'is_blocked' => false];
    assertTrue(Gate::allows($user, 'scheduled.create'));
    assertTrue(Gate::allows($user, 'scheduled.edit'), 'уровень own — право есть');
    assertTrue(Gate::allowsFor($user, 'scheduled.edit', 10));
    assertFalse(Gate::allowsFor($user, 'scheduled.edit', 20), 'own не даёт чужие записи');
    assertFalse(Gate::allowsFor($user, 'scheduled.delete', 20));
    assertFalse(Gate::allows($user, 'scheduled.publish'), 'досрочная публикация — отдельное право');
    assertFalse(Gate::allowsFor($user, 'scheduled.publish', 10), 'даже свои без выданного права нельзя');

    Role::create('boss', 'Босс', 2, array_merge(Gate::emptyPermissions(), [
        'scheduled.edit' => 'all', 'scheduled.publish' => 'all', 'scheduled.delete' => 'all',
    ]));
    Gate::flush();
    $boss = ['id' => 1, 'role' => 'boss', 'is_blocked' => false];
    assertTrue(Gate::allowsFor($boss, 'scheduled.edit', 20));
    assertTrue(Gate::allowsFor($boss, 'scheduled.publish', 20));
    assertTrue(Gate::allowsFor($boss, 'scheduled.delete', 20));
    assertFalse(Gate::allows($boss, 'scheduled.create'), 'создание выдано не было');

    // Уровень «свои» на досрочную публикацию: только свои записи
    Role::create('selfpub', 'Сам себе редактор', 3, array_merge(Gate::emptyPermissions(), ['scheduled.publish' => 'own']));
    Gate::flush();
    $selfpub = ['id' => 30, 'role' => 'selfpub', 'is_blocked' => false];
    assertTrue(Gate::allowsFor($selfpub, 'scheduled.publish', 30));
    assertFalse(Gate::allowsFor($selfpub, 'scheduled.publish', 10));
});

test('отложенные: ответ (kind=post) публикуется в тему через publishDue', function () {
    seedForum();
    $user  = User::create('author', 'a@example.com', 'secret123');
    $topic = Topic::create(1, (int)$user['id'], 'Тема для ответа');
    $lead  = Post::create((int)$topic['id'], (int)$user['id'], 'первое');
    Topic::onNewPost((int)$topic['id'], (int)$user['id'], (int)$lead['id']);
    $item = schedDraft(1, (int)$user['id'], time() - 5, [
        'kind' => 'post', 'target_topic_id' => (int)$topic['id'], 'title' => '',
    ]);
    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['published']);
    $fresh = ScheduledTopic::find((int)$item['id']);
    assertSame('published', $fresh['status']);
    assertSame((int)$topic['id'], (int)$fresh['topic_id']);
    assertTrue((int)$fresh['post_id'] > 0);
    assertSame(2, Topic::find((int)$topic['id'])['posts_count']);
});

test('отложенные: publishOne ответа идемпотентен', function () {
    seedForum();
    $user  = User::create('author', 'a@example.com', 'secret123');
    $topic = Topic::create(1, (int)$user['id'], 'Тема');
    $item  = schedDraft(1, (int)$user['id'], time() - 5, ['kind' => 'post', 'target_topic_id' => (int)$topic['id'], 'title' => '']);
    $one = ScheduledTopic::publishOne((int)$item['id']);
    assertTrue($one['ok']);
    $two = ScheduledTopic::publishOne((int)$item['id']);
    assertFalse($two['ok']);
    assertSame(1, Topic::find((int)$topic['id'])['posts_count']);
});

test('отложенные: закрытая тема → failed', function () {
    seedForum();
    $user  = User::create('author', 'a@example.com', 'secret123');
    $topic = Topic::create(1, (int)$user['id'], 'Тема');
    Topic::toggleFlag((int)$topic['id'], 'is_closed');
    $item  = schedDraft(1, (int)$user['id'], time() - 5, ['kind' => 'post', 'target_topic_id' => (int)$topic['id'], 'title' => '']);
    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['failed']);
    assertSame('failed', ScheduledTopic::find((int)$item['id'])['status']);
});

test('отложенные: удалённая тема → failed', function () {
    seedForum();
    $user  = User::create('author', 'a@example.com', 'secret123');
    $topic = Topic::create(1, (int)$user['id'], 'Тема');
    $item  = schedDraft(1, (int)$user['id'], time() - 5, ['kind' => 'post', 'target_topic_id' => (int)$topic['id'], 'title' => '']);
    Topic::delete((int)$topic['id']);
    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['failed']);
    assertSame('тема удалена', ScheduledTopic::find((int)$item['id'])['error']);
});