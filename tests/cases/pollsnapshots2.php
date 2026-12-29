<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Poll;

/**
 * Характеризационные тесты архивной стороны опросов (этап E.4).
 * Закрепляют ТЕКУЩЕЕ поведение ПЕРЕД выносом snapshot/pruneSnapshots в
 * PollSnapshots: полнота снапшота (определение + счётчики + карта голосов),
 * монотонность id и нефатальность сбоя снапшота для правки.
 *
 * Переиспользует psPoll()/psSnapshots() из pollsnapshots.php (грузится раньше
 * по алфавиту). Продакшн-код на момент добавления этих тестов не меняется.
 */

test('опросы: снапшот хранит полное определение, счётчики и карту голосов', function () {
    psPoll(20);
    Poll::vote(20, 1, [1]);
    Poll::vote(20, 2, [2]);
    $n = Poll::normalize(['question' => 'Новый?', 'options' => ['X', 'Y'], 'type' => 'single', 'duration' => 0]);
    Poll::replace(20, $n['data']);

    $snaps = psSnapshots(20);
    assertSame(1, count($snaps));
    $p = $snaps[0]['poll'];
    assertSame('Вопрос?', $p['question'], 'прежнее определение');
    assertSame(2, (int)$p['voters'], 'число проголосовавших на момент снапшота');
    assertSame(2, count($p['options']), 'варианты сохранены');
    assertSame(1, (int)$p['counts'][1], 'счётчики сохранены');
    assertSame(1, (int)$p['counts'][2]);
    assertSame([1 => [1], 2 => [2]], $snaps[0]['votes'], 'полная карта голосов');
    assertTrue($snaps[0]['saved_at'] > 0, 'отметка времени сохранена');
});

test('опросы: снапшоты получают строго возрастающие id', function () {
    psPoll(21);
    for ($i = 0; $i < 5; $i++) {
        Poll::vote(21, 1, [1]);
        $n = Poll::normalize(['question' => 'В' . $i . '?', 'options' => ['A', 'B'], 'type' => 'single', 'duration' => 0]);
        Poll::replace(21, $n['data']);
    }
    $ids = array_map('intval', array_column(
        Db::rows('SELECT id FROM poll_snapshots WHERE topic_id = 21 ORDER BY id'), 'id'
    ));
    assertSame(5, count($ids), 'по снапшоту на каждую правку с голосами');
    for ($i = 1; $i < count($ids); $i++) {
        assertTrue($ids[$i] > $ids[$i - 1], 'id строго растёт даже в одну микросекунду');
    }
});

test('опросы: сбой снапшота не роняет правку', function () {
    psPoll(22);
    Poll::vote(22, 1, [1]);
    // Архивная таблица недоступна: snapshot бросает внутри своего savepoint,
    // try/catch гасит сбой, правка определения и сброс голосов продолжаются.
    Db::run('DROP TABLE poll_snapshots');
    $n = Poll::normalize(['question' => 'После сбоя?', 'options' => ['A', 'B'], 'type' => 'single', 'duration' => 0]);
    $updated = Poll::replace(22, $n['data']);
    assertTrue($updated !== null, 'правка прошла несмотря на сбой снапшота');
    assertSame('После сбоя?', $updated['question']);
    assertSame(0, (int)Poll::find(22)['voters'], 'голоса сброшены');
    assertSame([], Poll::votes(22));
});