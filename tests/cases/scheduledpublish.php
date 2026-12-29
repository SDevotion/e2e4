<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Attachment;
use App\Models\ModerationLog;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Характеризационные тесты публикующей стороны отложенных публикаций (этап E.5).
 * Закрепляют ТЕКУЩЕЕ поведение ПЕРЕД выносом publishOne/publishDue/tick/fail/
 * claimTick/withItemLock в ScheduledPublish: выборка и лимит due(), лимит
 * publishDue(), сброс дросселя на create/replace, уборка закреплённых вложений
 * и лог при отмене, ветка внутренней ошибки, сводные счётчики прохода.
 *
 * Переиспользует schedDraft() из scheduled.php (грузится раньше по алфавиту).
 * Продакшн-код на момент добавления этих тестов не меняется.
 */

/** Черновик с вложением: возвращает [запись, вложение]. */
function spDraftWithFile(int $authorId): array
{
    $item = schedDraft(1, $authorId, time() - 5);
    $data = 'файл отложенной публикации';
    $hash = hash('sha256', $data);
    \App\Core\Blobs::acquire($hash, $data);
    Db::run(
        'INSERT INTO attachments(user_id, topic_id, post_id, scheduled_id, name, ext, size,
                is_image, width, height, thumb, created_at, hash, thumb_hash, src_key)
         VALUES(?, 0, 0, 0, ?, ?, ?, 0, 0, 0, 0, ?, ?, ?, ?)',
        [$authorId, 'draft.txt', 'txt', strlen($data), time(), $hash, '', '']
    );
    $attId = (int)Db::pdo()->lastInsertId();
    Attachment::reserve([$attId], $authorId, (int)$item['id']);
    return [$item, $attId];
}

test('отложенные due: только созревшие pending, порядок по сроку и id, лимит', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $uid  = (int)$user['id'];
    $late  = schedDraft(1, $uid, time() + 3600);          // ещё не созрела
    $first = schedDraft(1, $uid, time() - 100);
    $second = schedDraft(1, $uid, time() - 50);
    $third = schedDraft(1, $uid, time() - 50);            // тот же срок — старше id ниже

    $due = ScheduledTopic::due();
    assertSame([(int)$first['id'], (int)$second['id'], (int)$third['id']], array_column($due, 'id'),
        'срок по возрастанию, при равенстве — id по возрастанию');
    assertFalse(in_array((int)$late['id'], array_column($due, 'id'), true), 'несозревшая не выбрана');

    $limited = ScheduledTopic::due(2);
    assertSame([(int)$first['id'], (int)$second['id']], array_column($limited, 'id'), 'лимит выборки');

    ScheduledTopic::publishOne((int)$first['id']);
    assertFalse(in_array((int)$first['id'], array_column(ScheduledTopic::due(), 'id'), true),
        'опубликованная больше не выбирается');
});

test('отложенные publishDue: лимит за проход, остальные остаются pending', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $uid  = (int)$user['id'];
    $a = schedDraft(1, $uid, time() - 30);
    $b = schedDraft(1, $uid, time() - 20);
    $c = schedDraft(1, $uid, time() - 10);

    $done = ScheduledTopic::publishDue(1);
    assertSame(1, $done['published']);
    assertSame(0, $done['failed']);
    assertSame('published', ScheduledTopic::find((int)$a['id'])['status']);
    assertSame('pending', ScheduledTopic::find((int)$b['id'])['status']);
    assertSame('pending', ScheduledTopic::find((int)$c['id'])['status']);

    $rest = ScheduledTopic::publishDue(10);
    assertSame(2, $rest['published'], 'следующий проход добирает остаток');
});

test('отложенные: create и replace сбрасывают отметку дросселя планировщика', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $uid  = (int)$user['id'];
    Db::metaSet('scheduled_tick_at', (string)time());
    $item = schedDraft(1, $uid);
    assertTrue(Db::metaGet('scheduled_tick_at') === null, 'create снял отметку — запись выйдет без ожидания');

    Db::metaSet('scheduled_tick_at', (string)time());
    ScheduledTopic::replace((int)$item['id'], [
        'section_id' => 1, 'title' => 'Правка', 'body' => 'текст',
        'poll' => null, 'is_pinned' => false, 'is_closed' => false, 'publish_at' => time() + 7200,
    ]);
    assertTrue(Db::metaGet('scheduled_tick_at') === null, 'replace снял отметку');
});

test('отложенные: отмена убирает закреплённые вложения и пишет лог от Системы', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    [$item, $attId] = spDraftWithFile((int)$user['id']);
    // Раздел удалён — публикация отменена.
    $moved = ScheduledTopic::replace((int)$item['id'], [
        'section_id' => 999, 'title' => $item['title'], 'body' => $item['body'],
        'poll' => null, 'is_pinned' => false, 'is_closed' => false, 'publish_at' => time() - 5,
    ]);
    assertTrue($moved !== null);

    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['failed']);
    $fresh = ScheduledTopic::find((int)$item['id']);
    assertSame('failed', $fresh['status']);
    assertSame('раздел удалён', $fresh['error']);
    assertSame(0, (int)$fresh['topic_id'], 'тема не создавалась');
    assertTrue(Attachment::find($attId) === null, 'закреплённый файл удалён при отмене');

    $row = ModerationLog::find('scheduled.fail');
    assertTrue($row !== null, 'отмена залогирована');
    assertSame(ModerationLog::SYSTEM_ID, (int)$row['actor_id']);
    assertSame(ModerationLog::SYSTEM_NAME, (string)$row['actor_name']);
    assertTrue(str_contains((string)$row['details'], 'раздел удалён'));
});

test('отложенные: внутренняя ошибка публикации помечает запись failed, проход не падает', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $item = schedDraft(1, (int)$user['id'], time() - 5);
    // Ломаем целевую таблицу: Post::create бросает внутри своей транзакции.
    Db::run('DROP TABLE posts');

    $done = ScheduledTopic::publishDue();
    assertSame(0, $done['published']);
    assertSame(1, $done['failed'], 'исключение caught проходом, запись не потеряна');
    $fresh = ScheduledTopic::find((int)$item['id']);
    assertSame('failed', $fresh['status']);
    assertSame('внутренняя ошибка при публикации', $fresh['error']);
});

test('отложенные: сводные счётчики прохода — опубликованные и отменённые вместе', function () {
    seedForum();
    $ok      = User::create('ok', 'ok@example.com', 'secret123');
    $blocked = User::create('blocked', 'b@example.com', 'secret123');
    User::setBlocked((int)$blocked['id'], true);
    schedDraft(1, (int)$ok['id'], time() - 30);
    schedDraft(999, (int)$ok['id'], time() - 20);          // раздел удалён
    schedDraft(1, (int)$blocked['id'], time() - 10);       // автор заблокирован

    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['published']);
    assertSame(2, $done['failed']);
    assertSame(1, Topic::countBySection(1), 'создана только одна тема');
    assertSame(0, ScheduledTopic::countPendingBySection(1), 'ожидающих не осталось');
});