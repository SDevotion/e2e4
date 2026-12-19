<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Gate;
use App\Core\Session;
use App\Core\View;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Role;
use App\Models\Settings;
use App\Models\Topic;
use App\Models\User;

/**
 * Настройки опросов (админка → Форум → Опросы): дефолты совпадают с прежними
 * константами Poll, normalize/canAttach/панель/формы следуют настройкам,
 * выключение блокирует создание и правку, но не голосование.
 */

function psDefaults(): array
{
    return [
        'enabled'             => true,
        'min_options'         => 2,
        'max_options'         => 10,
        'question_min_length' => 3,
        'question_max_length' => 200,
        'option_min_length'   => 1,
        'option_max_length'   => 120,
        'durations'           => [0, 60, 360, 720, 1440, 10080],
    ];
}

function psSave(array $override = []): void
{
    Settings::savePolls(array_merge(psDefaults(), $override));
}

function psReset(): void
{
    psSave();
}

function psLogin(array $permissions): array
{
    Role::create('psmember', 'psmember', 1, array_merge(Gate::emptyPermissions(), $permissions));
    Gate::flush();

    $user = User::create('psmember', 'psmember@example.com', 'secret123');
    User::setRole((int)$user['id'], 'psmember');

    Session::start();
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['auth_stamp'] = (int)$user['password_changed_at'];
    setStatic(Auth::class, 'resolved', false);

    return User::find((int)$user['id']);
}

test('опросы: настройки по умолчанию совпадают с прежними константами', function () {
    seedForum();
    psReset();

    $s = Settings::polls();
    assertTrue($s['enabled']);
    assertSame(Poll::MIN_OPTIONS, $s['min_options']);
    assertSame(Poll::MAX_OPTIONS, $s['max_options']);
    assertSame(3, $s['question_min_length']);
    assertSame(Poll::MAX_QUESTION, $s['question_max_length']);
    assertSame(1, $s['option_min_length']);
    assertSame(Poll::MAX_OPTION, $s['option_max_length']);
    assertSame([0, 60, 360, 720, 1440, 10080], $s['durations']);
    assertTrue(Poll::enabled());

    foreach (Poll::DURATIONS as $minutes => $label) {
        assertSame($label, Poll::durationLabel($minutes));
    }
    psReset();
});

test('опросы: normalize следует настроенным лимитам', function () {
    seedForum();
    psSave([
        'min_options' => 3, 'max_options' => 4,
        'question_min_length' => 5, 'question_max_length' => 20,
        'option_min_length' => 2, 'option_max_length' => 8,
    ]);

    $short = Poll::normalize(['question' => 'abc', 'options' => ['AA', 'BB', 'CC']]);
    assertTrue($short['errors'] !== [], 'короткий вопрос — ошибка');

    $ok = Poll::normalize(['question' => 'Вопрос?', 'options' => ['AA', 'BB', 'CC']]);
    assertSame([], $ok['errors']);
    assertSame(3, count($ok['data']['options']));

    $few = Poll::normalize(['question' => 'Вопрос?', 'options' => ['AA', 'BB']]);
    assertTrue($few['errors'] !== [], 'меньше минимума вариантов — ошибка');

    $many = Poll::normalize(['question' => 'Вопрос?', 'options' => ['AA', 'BB', 'CC', 'DD', 'EE']]);
    assertTrue($many['errors'] !== [], 'больше максимума вариантов — ошибка');
    assertSame(4, count($many['data']['options']));

    $tiny = Poll::normalize(['question' => 'Вопрос?', 'options' => ['A', 'BB', 'CC']]);
    assertTrue($tiny['errors'] !== [], 'короткий вариант — ошибка');

    psReset();
});

test('опросы: выключение блокирует normalize и canAttach', function () {
    seedForum();
    psReset();
    psLogin(['poll.create' => true]);

    $topic = Topic::create(1, auth_id(), 'Своя тема');
    Post::create((int)$topic['id'], auth_id(), 'текст');
    assertTrue(Poll::canAttach($topic));

    psSave(['enabled' => false]);
    assertFalse(Poll::enabled());
    assertFalse(Poll::canAttach($topic));

    $result = Poll::normalize(['question' => 'Вопрос?', 'options' => ['A', 'B']]);
    assertTrue(in_array('Опросы отключены администратором.', $result['errors'], true));

    psReset();
});

test('опросы: выключение скрывает правку, голосование остаётся', function () {
    seedForum();
    psReset();

    $topic = Topic::create(1, 10, 'Тема с опросом');
    Post::create((int)$topic['id'], 10, 'текст');
    $data = Poll::normalize(['question' => 'Вопрос?', 'options' => ['A', 'B']])['data'];
    Poll::create((int)$topic['id'], 10, $data);

    psLogin(['poll.vote' => true, 'poll.edit' => 'all']);
    $id = (int)$topic['id'];

    $panel = Poll::panel($id, Topic::find($id));
    assertTrue($panel['can_edit']);
    assertTrue($panel['can_vote']);

    psSave(['enabled' => false]);
    $panel = Poll::panel($id, Topic::find($id));
    assertFalse($panel['can_edit'], 'при выключенных опросах правка скрыта');
    assertTrue($panel['can_vote'], 'голосование в существующем опросе продолжается');
    assertTrue(Poll::vote($id, auth_id(), [1])['ok']);

    psReset();
});

test('опросы: длительности настраиваются, неизвестная → первая доступная', function () {
    seedForum();

    psSave(['durations' => [60, 120]]);
    assertSame([60, 120], array_keys(Poll::durations()));
    $data = Poll::normalize(['question' => 'Вопрос?', 'options' => ['A', 'B'], 'duration' => 0])['data'];
    assertSame(60, $data['duration'], 'бессрочно убрано — fallback на первую доступную');
    assertSame('2 часа', Poll::durationLabel(120));
    assertSame('1 день', Poll::durationLabel(1440), 'прежние пресеты остаются читаемыми');

    psSave(['durations' => [0, 30, 90]]);
    $data = Poll::normalize(['question' => 'Вопрос?', 'options' => ['A', 'B'], 'duration' => 999])['data'];
    assertSame(0, $data['duration']);
    assertSame('30 минут', Poll::durationLabel(30));
    assertSame('90 минут', Poll::durationLabel(90));

    psReset();
});

test('опросы: normalizeDurations чистит мусор и ограничивает список', function () {
    seedForum();
    assertSame([0, 30, 90], Settings::normalizeDurations('0, 30; 90  abc, -5, 999999999'));
    assertSame([0, 60, 360, 720, 1440, 10080], Settings::normalizeDurations(''));
    assertSame([0, 60, 360, 720, 1440, 10080], Settings::normalizeDurations(['мусор']));
    assertSame(12, count(Settings::normalizeDurations(range(0, 30))));
    psReset();
});

test('опросы: форма рисует настроенное число строк и data-лимиты', function () {
    seedForum();
    psSave(['max_options' => 5]);

    $html = View::partial('partials/poll/fields', ['poll' => null, 'required' => false]);
    assertSame(5, substr_count($html, 'name="poll[options][]"'));
    assertTrue(str_contains($html, 'data-min-options="2"'));
    assertTrue(str_contains($html, 'data-max-options="5"'));
    assertTrue(str_contains($html, 'maxlength="200"'));

    psReset();
});

test('опросы: модалка с локальным обработчиком скрыта при выключении', function () {
    seedForum();
    psReset();
    psLogin(['poll.create' => true, 'topic.create' => true, 'post.create' => true]);

    $html = View::partial('partials/poll/builder');
    assertTrue(str_contains($html, 'data-poll-modal'));
    assertTrue(str_contains($html, 'data-poll-done'));
    assertTrue(str_contains($html, 'name="poll_enabled" value="0"'));

    psSave(['enabled' => false]);
    $html = View::partial('partials/poll/builder');
    assertFalse(str_contains($html, 'data-poll-modal'), 'кнопка и модалка скрыты при выключении');

    psReset();
});