<?php
declare(strict_types=1);

use App\Models\Poll;

/**
 * Снапшоты голосов опросов (шаг 4): перед сбросом (replace) и удалением (forget)
 * голоса архивируются в revisions/poll_{id}/ — вне trash, попадают в бэкап.
 */

function psPoll(int $tid): array
{
    $n = Poll::normalize(['question' => 'Вопрос?', 'options' => ['A', 'B'], 'type' => 'single', 'duration' => 0]);
    return Poll::create($tid, 1, $n['data']);
}

function psSnapshots(int $tid): array
{
    return glob(STORAGE_PATH . '/revisions/poll_' . $tid . '/*.json') ?: [];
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
    $data = json_decode(file_get_contents($snaps[0]), true);
    assertSame('edit', $data['reason']);
    assertSame([1 => [1], 2 => [2]], $data['votes'], 'голоса сохранены в снапшоте');
    assertSame('Вопрос?', $data['poll']['question'], 'прежнее определение сохранено');
});

test('опросы: forget снапшотит голоса перед удалением', function () {
    psPoll(11);
    Poll::vote(11, 5, [2]);
    Poll::forget(11);
    assertTrue(Poll::find(11) === null, 'опрос удалён');
    $snaps = psSnapshots(11);
    assertSame(1, count($snaps));
    $data = json_decode(file_get_contents($snaps[0]), true);
    assertSame('delete', $data['reason']);
    assertSame([5 => [2]], $data['votes']);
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
    assertTrue(count(psSnapshots(13)) <= 20, 'старые снапшоты вычищены');
});