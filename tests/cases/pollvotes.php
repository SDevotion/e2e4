<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Db;
use App\Core\Gate;
use App\Core\Session;
use App\Models\Feed;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Role;
use App\Models\Topic;
use App\Models\User;

/**
 * v6.6 (perf): пакетный прогрев «моего голоса» опросов для ленты.
 * Контракты: снапшот per-request, ключён пользователем, сбрасывается любой
 * записью опроса; vote()/revoke() читают prev свежим запросом внутри tx.
 * Панель читает голос ТЕКУЩЕГО вошедшего (Auth::id), поэтому тесты панели
 * голосуют и греют под тем же пользователем, под которым вошли.
 * Хелперы с префиксом pv*, чтобы не пересекаться с poll.php (pollSeed/pollLogin).
 */

/** Тема с опросом (одиночный выбор, снятие голоса разрешено). */
function pvTopic(int $authorId = 10): int
{
    $topic = Topic::create(1, $authorId, 'Тема с опросом');
    $post  = Post::create((int)$topic['id'], $authorId, 'текст');
    Topic::onNewPost((int)$topic['id'], $authorId, (int)$post['id']);

    $result = Poll::normalize([
        'question'     => 'Вопрос?',
        'options'      => ['PHP', 'JavaScript', 'Python'],
        'type'         => 'single',
        'allow_revoke' => '1',
        'duration'     => 0,
    ]);
    assertSame([], $result['errors']);
    Poll::create((int)$topic['id'], $authorId, $result['data']);
    return (int)$topic['id'];
}

/** Вход под пользователем с правом голоса (паттерн pollLogin). */
function pvLogin(): array
{
    Role::create('pvoter', 'pvoter', 1, array_merge(Gate::emptyPermissions(), ['poll.vote' => true]));
    Gate::flush();
    $user = User::create('pvoter', 'pvoter@example.com', 'secret123');
    User::setRole((int)$user['id'], 'pvoter');
    Session::start();
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['auth_stamp'] = (int)$user['password_changed_at'];
    setStatic(Auth::class, 'resolved', false);
    return User::find((int)$user['id']);
}

test('primeVotesForTopics: один запрос на страницу, панель без точечных SELECT', function () {
    seedForum();
    $uid = (int)pvLogin()['id'];
    $a = pvTopic();
    $b = pvTopic();
    assertTrue(Poll::vote($a, $uid, [2])['ok']);

    Poll::primeForTopics([$a, $b]);
    $q0 = Db::stats()['queries'];
    Poll::primeVotesForTopics([$a, $b, $a, 0, -5], $uid);
    $q1 = Db::stats()['queries'];
    assertSame(1, $q1 - $q0, 'прогрев страницы — ровно один запрос (дубли/мусор отброшены)');

    // Панели обеих тем берут голос из снапшота, включая «нет голоса».
    $pa = Poll::panel($a, Topic::find($a));
    $pb = Poll::panel($b, Topic::find($b));
    assertSame([2], $pa['my']);
    assertTrue($pa['voted']);
    assertSame([], $pb['my']);
    assertFalse($pb['voted']);
    $votesSnap = getStatic(Poll::class, 'votes');
    assertSame([2], $votesSnap[$uid][$a]);
    assertSame([], $votesSnap[$uid][$b]);

    // Повторный прогрев тех же тем — no-op (запросов не добавляет).
    $q2 = Db::stats()['queries'];
    Poll::primeVotesForTopics([$a, $b], $uid);
    assertSame($q2, Db::stats()['queries']);
});

test('primeVotesForTopics: снапшот ключён пользователем, чужой голос не виден', function () {
    seedForum();
    $a = pvTopic();
    assertTrue(Poll::vote($a, 10, [1])['ok']);
    assertTrue(Poll::vote($a, 20, [3])['ok']);

    Poll::primeVotesForTopics([$a], 10);
    $snap = getStatic(Poll::class, 'votes');
    assertSame([1], $snap[10][$a]);
    assertFalse(array_key_exists(20, $snap), 'чужой пользователь не прогревается');

    Poll::primeVotesForTopics([$a], 20);
    $snap = getStatic(Poll::class, 'votes');
    assertSame([1], $snap[10][$a]);
    assertSame([3], $snap[20][$a]);
});

test('primeVotesForTopics: гость — no-op, панель без голоса', function () {
    seedForum();
    $a = pvTopic();
    assertTrue(Poll::vote($a, 10, [1])['ok']);

    $q0 = Db::stats()['queries'];
    Poll::primeVotesForTopics([$a], 0);
    assertSame($q0, Db::stats()['queries'], 'гостю запрос голоса не нужен');
    assertSame([], getStatic(Poll::class, 'votes'));

    $panel = Poll::panel($a, Topic::find($a));
    assertSame([], $panel['my']);
    assertFalse($panel['voted']);
});

test('vote/revoke сбрасывают снапшот голосов: панель после записи свежая', function () {
    seedForum();
    $uid = (int)pvLogin()['id'];
    $a = pvTopic();
    Poll::primeVotesForTopics([$a], $uid);
    assertSame([], getStatic(Poll::class, 'votes')[$uid][$a]);

    assertTrue(Poll::vote($a, $uid, [2])['ok']);
    assertSame([], getStatic(Poll::class, 'votes'), 'запись голоса сбрасывает снапшот');
    $panel = Poll::panel($a, Topic::find($a));
    assertSame([2], $panel['my']);

    assertTrue(Poll::revoke($a, $uid)['ok']);
    assertSame([], getStatic(Poll::class, 'votes'));
    $panel = Poll::panel($a, Topic::find($a));
    assertSame([], $panel['my']);
    assertFalse($panel['voted']);
});

test('vote: prev читается свежим запросом даже при прогретом (устаревшем) снапшоте', function () {
    seedForum();
    $a = pvTopic();
    assertTrue(Poll::vote($a, 10, [1])['ok']);

    // Прогрев снапшота «мой голос = [1]».
    Poll::primeVotesForTopics([$a], 10);
    assertSame([1], getStatic(Poll::class, 'votes')[10][$a]);

    // Другой процесс меняет голос того же пользователя на [2] (в обход модели):
    // строка голоса и денормализованные счётчики согласованы между собой.
    Db::run('UPDATE poll_votes SET options = ? WHERE topic_id = ? AND user_id = ?', ['[2]', $a, 10]);
    Db::run('UPDATE polls SET counts = ?, voters = 1 WHERE topic_id = ?', ['{"2":1}', $a]);

    // Смена голоса на [3]: дельты должны считаться от СВЕЖЕГО prev=[2],
    // а не от устаревшего снапшота [1] — иначе счётчики уплывут.
    assertTrue(Poll::vote($a, 10, [3])['ok']);
    $poll = Poll::find($a);
    assertSame(1, (int)$poll['voters']);
    assertSame(0, (int)($poll['counts'][1] ?? 0));
    assertSame(0, (int)($poll['counts'][2] ?? 0));
    assertSame(1, (int)($poll['counts'][3] ?? 0));
    assertSame([3], Poll::votes($a)[10]);
});

test('лента вошедшего: голоса опросов страницы одним запросом, карточки корректны', function () {
    seedForum();
    $uid = (int)pvLogin()['id'];
    $a = pvTopic();
    $b = pvTopic();
    $plain = Topic::create(1, $uid, 'Без опроса');
    $plainId = (int)$plain['id'];
    $p = Post::create($plainId, $uid, 'текст');
    Topic::onNewPost($plainId, $uid, (int)$p['id']);
    assertTrue(Poll::vote($a, $uid, [1])['ok']);

    // Сброс per-request снапшотов — эмуляция нового запроса ленты.
    setStatic(Poll::class, 'defs', []);
    setStatic(Poll::class, 'votes', []);
    setStatic(\App\Models\Post::class, 'bodyMap', []);
    setStatic(\App\Core\RenderCache::class, 'maps', []);
    setStatic(\App\Core\RenderCache::class, 'dirty', []);

    $items = Feed::page(1)['items'];
    assertSame(3, count($items));
    $byTopic = [];
    foreach ($items as $it) $byTopic[(int)$it['topic_id']] = $it;
    assertSame([1], $byTopic[$a]['poll']['my']);
    assertTrue($byTopic[$a]['poll']['voted']);
    assertSame([], $byTopic[$b]['poll']['my']);
    assertSame(null, $byTopic[$plainId]['poll']);

    // Снапшот прогрет только для тем с опросом; plain в него не попадает.
    $snap = getStatic(Poll::class, 'votes');
    assertTrue(array_key_exists($a, $snap[$uid]));
    assertTrue(array_key_exists($b, $snap[$uid]));
    assertFalse(array_key_exists($plainId, $snap[$uid]));
});

test('лента без опросов: прогрев голосов не добавляет запросов', function () {
    seedForum();
    $uid = (int)pvLogin()['id'];
    $t = Topic::create(1, $uid, 'Обычная тема');
    $p = Post::create((int)$t['id'], $uid, 'текст');
    Topic::onNewPost((int)$t['id'], $uid, (int)$p['id']);

    setStatic(Poll::class, 'defs', []);
    setStatic(Poll::class, 'votes', []);

    // Если бы прогрев голосов вызвался для темы без опроса, снапшот получил
    // бы запись [] (прогрев запоминает отсутствие). Пустой снапшот = фильтр
    // по exists() отсёк тему и запроса poll_votes не было вовсе.
    $topics = Topic::findMany([(int)$t['id']]);
    $q0 = Db::stats()['queries'];
    Feed::forTopics($topics);
    $q1 = Db::stats()['queries'];
    assertSame([], getStatic(Poll::class, 'votes'), 'без опросов снапшот голосов пуст');
    assertTrue($q1 > $q0, 'лента отработала');
});