<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Queue;
use App\Models\Attachment;
use App\Models\Authors;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Report;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Характеризационные тесты фонового каскада удаления аккаунта (этап E.6).
 * Закрепляют ТЕКУЩЕЕ поведение ПЕРЕД выносом purge в UserPurge: след
 * пользователя (свои темы + чужие темы с его сообщениями), батч/курсор и
 * возобновляемость, флаг scheduled_done, счётчик роли только в финале,
 * финальная уборка черновиков/жалоб/агрегата авторов, идемпотентность.
 *
 * Переиспользует attMake() из attachments.php и repFields() из reports.php
 * (грузятся раньше по алфавиту). Продакшн-код на момент добавления не меняется.
 */

/** Payload задачи user.purge для аккаунта (как его ставит User::delete). */
function upPayload(array $user, array $over = []): array
{
    return array_merge([
        'id'         => (int)$user['id'],
        'username'   => (string)$user['username'],
        'email'      => (string)$user['email'],
        'role'       => (string)($user['role'] ?? 'user'),
        'actor_id'   => 99,
        'actor_name' => 'admin',
    ], $over);
}

/** Прогон очереди до конца; возвращает контексты всех сводок user.purge. */
function upDrain(): array
{
    $summaries = [];
    for ($batch = 0; $batch < 40; $batch++) {
        $tasks = Queue::pending(50);
        if ($tasks === []) break;
        foreach ($tasks as $task) {
            $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
            switch ((string)$task['type']) {
                case 'user.purge':
                    User::purge($payload);
                    $row = ModerationLog::last('user.purge');
                    if ($row !== null) $summaries[] = $row['context'];
                    break;
                case 'topic.purge':
                    Topic::purgeTrash($payload);
                    break;
            }
            Queue::complete((int)$task['id']);
        }
        resetLocalSnapshots();
    }
    return $summaries;
}

/** Continuation-задача user.purge из очереди (или null). */
function upContinuation(int $id): ?array
{
    foreach (Queue::pending(50) as $task) {
        if ((string)$task['type'] !== 'user.purge') continue;
        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        if ((int)($payload['id'] ?? 0) === $id) return $payload;
    }
    return null;
}

test('каскад purge: свои темы удаляются, чужие остаются без сообщений жертвы', function () {
    seedForum();
    $victim = User::create('victim', 'v@example.com', 'secret123');
    $other  = User::create('other', 'o@example.com', 'secret123');
    $vid = (int)$victim['id'];
    $oid = (int)$other['id'];

    $own = Topic::create(1, $vid, 'Своя тема');
    Post::create((int)$own['id'], $vid, 'текст своей');
    Topic::onNewPost((int)$own['id'], $vid, 1);

    $foreign = Topic::create(1, $oid, 'Чужая тема');
    Post::create((int)$foreign['id'], $oid, 'чужой текст');
    Topic::onNewPost((int)$foreign['id'], $oid, 1);
    $vp = Post::create((int)$foreign['id'], $vid, 'ответ жертвы');
    Topic::onNewPost((int)$foreign['id'], $vid, (int)$vp['id']);

    User::purge(upPayload($victim));

    assertTrue(Topic::find((int)$own['id']) === null, 'своя тема удалена');
    $kept = Topic::find((int)$foreign['id']);
    assertTrue($kept !== null, 'чужая тема осталась');
    assertSame(1, (int)$kept['posts_count'], 'счётчик пересобран после удаления ответа');
    assertSame(1, Post::count((int)$foreign['id']));
    assertTrue(Post::find((int)$foreign['id'], (int)$vp['id']) === null, 'сообщение жертвы убрано');

    assertTrue(ModerationLog::find('topic.delete') !== null, 'удаление своей темы залогировано');
    assertTrue(ModerationLog::find('post.delete') !== null, 'удаление сообщений в чужой теме залогировано');
    $sum = ModerationLog::last('user.purge');
    assertTrue($sum !== null);
    assertSame(1, (int)$sum['context']['topics']);
    assertSame(2, (int)$sum['context']['posts'], 'своё сообщение + ответ в чужой теме');
});

test('каскад purge: батч ограничен, курсор и счётчики уходят в продолжение', function () {
    seedForum();
    $victim = User::create('victim', 'v@example.com', 'secret123');
    $vid = (int)$victim['id'];
    for ($i = 1; $i <= 30; $i++) {
        Topic::create(1, $vid, 'Тема ' . $i);
    }
    assertSame(30, Topic::countBySection(1));

    User::purge(upPayload($victim));

    $cont = upContinuation($vid);
    assertTrue($cont !== null, 'каскад возобновляем: поставлена следующая задача');
    assertTrue((int)$cont['cursor'] > 0, 'курсор прогресса передан');
    assertTrue(!empty($cont['scheduled_done']), 'отложенные уже обработаны — флаг передан');
    $done = (int)$cont['topics_deleted'];
    assertTrue($done > 0 && $done < 30, 'за вызов обработана только часть тем: ' . $done);
    assertSame(30 - $done, Topic::countBySection(1), 'остаток тем ещё жив');
    assertTrue(ModerationLog::last('user.purge') === null, 'сводка пишется только в финале');

    upDrain();
    assertSame(0, Topic::countBySection(1), 'все темы убраны после продолжений');
    $sum = ModerationLog::last('user.purge');
    assertTrue($sum !== null);
    assertSame(30, (int)$sum['context']['topics'], 'счётчики накоплены по всем батчам');
});

test('каскад purge: scheduled_done пропускает шаг отложенных и несёт их счётчик', function () {
    seedForum();
    $victim = User::create('victim', 'v@example.com', 'secret123');
    $vid = (int)$victim['id'];
    $draft = schedDraft(1, $vid);

    User::purge(upPayload($victim, ['scheduled_done' => true, 'scheduled_deleted' => 3]));

    assertTrue(ScheduledTopic::find((int)$draft['id']) !== null, 'шаг отложенных пропущен по флагу');
    assertTrue(ModerationLog::find('scheduled.delete') === null, 'логов отложенных нет');
    $sum = ModerationLog::last('user.purge');
    assertTrue($sum !== null);
    assertSame(3, (int)$sum['context']['scheduled'], 'счётчик отложенных пришёл из payload');
});

test('каскад purge: счётчик роли убавляется только в финале, не в delete()', function () {
    seedForum();
    $victim = User::create('victim', 'v@example.com', 'secret123');
    User::create('other', 'o@example.com', 'secret123');
    assertSame(2, User::roleCounts()['user']);

    assertTrue(User::delete((int)$victim['id'], 99, 'admin'));
    assertTrue(User::find((int)$victim['id']) === null, 'запись убрана сразу');
    assertSame(2, User::roleCounts()['user'], 'счётчик роли ещё не тронут');

    User::purge(upPayload($victim));
    assertSame(1, User::roleCounts()['user'], 'счётчик убавлен в финале каскада');
});

test('каскад purge: финал убирает черновики вложений, жалобы и агрегат авторов', function () {
    seedForum();
    $victim = User::create('victim', 'v@example.com', 'secret123');
    $other  = User::create('other', 'o@example.com', 'secret123');
    $vid = (int)$victim['id'];

    $t = Topic::create(1, $vid, 'Тема жертвы');
    assertSame(1, count(Authors::top(5)), 'агрегат авторов знает жертву');
    $draft = attMake($vid, 'draft.txt');
    $onProfile = Report::create(repFields(['type' => 'user', 'target_id' => $vid, 'author_id' => (int)$other['id']]));
    $own       = Report::create(repFields(['author_id' => $vid, 'target_id' => (int)$t['id']]));

    User::purge(upPayload($victim));

    assertTrue(Attachment::find((int)$draft['id']) === null, 'свободный черновик вложения убран');
    assertTrue(Report::find((int)$onProfile['id']) === null, 'жалоба на профиль снята');
    assertTrue(Report::find((int)$own['id']) === null, 'жалоба автора снята');
    assertSame([], Authors::top(5), 'агрегат авторов очищен');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM reads WHERE user_id = ?', [$vid]));
    $sum = ModerationLog::last('user.purge');
    assertSame(2, (int)$sum['context']['reports'], 'обе жалобы посчитаны в сводке');
});

test('каскад purge: повторный вызов идемпотентен', function () {
    seedForum();
    $victim = User::create('victim', 'v@example.com', 'secret123');
    $vid = (int)$victim['id'];
    $t = Topic::create(1, $vid, 'Тема');
    Post::create((int)$t['id'], $vid, 'текст');
    Topic::onNewPost((int)$t['id'], $vid, 1);

    User::purge(upPayload($victim));
    $first = ModerationLog::last('user.purge')['context'];
    assertSame(1, (int)$first['topics']);

    User::purge(upPayload($victim));
    $second = ModerationLog::last('user.purge')['context'];
    assertSame(0, (int)$second['topics'], 'повторный проход ничего не удаляет');
    assertSame(0, (int)$second['posts']);
    assertSame(0, Topic::countBySection(1));
    assertTrue(User::find($vid) === null);
    assertSame(0, User::roleCounts()['user'] ?? 0, 'счётчик роли не ушёл в минус');
});