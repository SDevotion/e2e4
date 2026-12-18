<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Poll;

/**
 * Снапшоты голосов опросов: перед сбросом (replace) и удалением (forget) голоса
 * архивируются в таблицу poll_snapshots (этап 3D) — вне корзины, не вычищаются
 * GC, попадают в бэкап снапшотом БД. Каталоги revisions/poll_{id}/ больше не
 * создаются.
 */

function psPoll(int $tid): array
{
    $n = Poll::normalize(['question' => 'Вопрос?', 'options' => ['A', 'B'], 'type' => 'single', 'duration' => 0]);
    return Poll::create($tid, 1, $n['data']);
}

/** Снапшоты темы, свежие сверху: reason + декодированные poll/votes. */
function psSnapshots(int $tid): array
{
    $out = [];
    foreach (Db::rows(
        'SELECT reason, poll, votes, saved_at FROM poll_snapshots WHERE topic_id = ? ORDER BY id DESC',
        [$tid]
    ) as $row) {
        $out[] = [
            'reason'   => (string)$row['reason'],
            'poll'     => json_decode((string)$row['poll'], true),
            'votes'    => json_decode((string)$row['votes'], true),
            'saved_at' => (int)$row['saved_at'],
        ];
    }
    return $out;
}

test('опросы: replace снапшотит голоса перед сбросом', function () {
    psPoll(10);
    Poll::vote(10, 1, [1]);
    Poll::vote(10, 2, [2]);
    assertSame(2, Poll::find(10)['voters']);

    $n = Poll::normalize(['question' => 'Новый вопрос?', 'options' => ['X', 'Y', 'Z'], 'type' => 'single', 'duration' => 0]);
    Poll::replace(10, $n['data']);

    assertSame(0, Poll::find(10)['voters'], 'голоса сброшены');
    assertSame([], Poll::votes(10), 'карта голосов очищена');
    $snaps = psSnapshots(10);
    assertSame(1, count($snaps), 'снапшот создан');
    assertSame('edit', $snaps[0]['reason']);
    assertSame([1 => [1], 2 => [2]], $snaps[0]['votes'], 'голоса сохранены в снапшоте');
    assertSame('Вопрос?', $snaps[0]['poll']['question'], 'прежнее определение сохранено');
    assertSame([], glob(STORAGE_PATH . '/revisions/poll_*') ?: [], 'файловых снапшотов нет');
});

test('опросы: forget снапшотит голоса перед удалением', function () {
    psPoll(11);
    Poll::vote(11, 5, [2]);
    Poll::forget(11);
    assertTrue(Poll::find(11) === null, 'опрос удалён');
    $snaps = psSnapshots(11);
    assertSame(1, count($snaps));
    assertSame('delete', $snaps[0]['reason']);
    assertSame([5 => [2]], $snaps[0]['votes']);
});

test('опросы: без голосов снапшот не создаётся', function () {
    psPoll(12);
    $n = Poll::normalize(['question' => 'Другой?', 'options' => ['A', 'B'], 'type' => 'single', 'duration' => 0]);
    Poll::replace(12, $n['data']);
    assertSame([], psSnapshots(12), 'пустых снапшотов нет');
});

test('опросы: retention — не более 20 снапшотов на тему', function () {
    psPoll(13);
    Poll::vote(13, 1, [1]);
    for ($i = 0; $i < 25; $i++) {
        $n = Poll::normalize(['question' => 'В' . $i . '?', 'options' => ['A', 'B'], 'type' => 'single', 'duration' => 0]);
        Poll::replace(13, $n['data']);
        Poll::vote(13, 1, [1]); // возвращаем голос, чтобы следующий replace снапшотил
    }
    assertSame(Poll::MAX_SNAPSHOTS, count(psSnapshots(13)), 'старые снапшоты вычищены');
    // Снапшот хранит определение ДО правки: последняя правка (В24) сняла В23.
    assertSame('В23?', psSnapshots(13)[0]['poll']['question'], 'свежий снапшот сверху');
});

test('опросы: снапшоты переживают удаление опроса и темы', function () {
    psPoll(14);
    Poll::vote(14, 7, [1]);
    Poll::forget(14);
    assertSame(1, count(psSnapshots(14)), 'история голосов остаётся после удаления опроса');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM poll_votes WHERE topic_id = 14'), 'живых голосов нет');
});