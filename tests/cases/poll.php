<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Db;
use App\Core\Files;
use App\Core\Installer;
use App\Core\Gate;
use App\Core\Session;
use App\Core\View;
use App\Models\Feed;
use App\Models\ModerationLog;
use App\Models\Poll;
use App\Models\Post;
use App\Models\Role;
use App\Models\Topic;
use App\Models\User;
use App\ViewModels\Breadcrumbs;

/**
 * Этап 2A: роли создаются/правятся в таблице roles через модель Role.
 * Этап 3D: опросы живут в таблицах polls/poll_votes; белоящичные правки
 * определения идут SQL, а legacy-совместимость проверяется через импортёр.
 */

/** Тема с опросом: [тема, опрос]. */
function pollSeed(array $input = [], int $authorId = 10): array
{
    $topic = Topic::create(1, $authorId, 'Тема с опросом');
    $post  = Post::create((int)$topic['id'], $authorId, 'текст сообщения');
    Topic::onNewPost((int)$topic['id'], $authorId, (int)$post['id']);

    $result = Poll::normalize($input + [
        'question'     => 'Какой язык выбрать?',
        'options'      => ['PHP', 'JavaScript', 'Python'],
        'type'         => 'single',
        'allow_revoke' => '1',
        'duration'     => 0,
    ]);
    assertSame([], $result['errors'], 'тестовый опрос должен быть валидным');

    return [Topic::find((int)$topic['id']), Poll::create((int)$topic['id'], $authorId, $result['data'])];
}

/** Роль с набором прав + вход под её пользователем. */
function pollLogin(array $permissions, string $name = 'member'): array
{
    Role::create($name, $name, 1, array_merge(Gate::emptyPermissions(), $permissions));
    Gate::flush();

    $user = User::create($name, $name . '@example.com', 'secret123');
    User::setRole((int)$user['id'], $name);

    Session::start();
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['auth_stamp'] = (int)$user['password_changed_at'];
    setStatic(Auth::class, 'resolved', false);

    return User::find((int)$user['id']);
}

test('опрос: создаётся с темой, по умолчанию бессрочный и одиночный', function () {
    seedForum();
    [$topic, $poll] = pollSeed();
    assertSame(3, count($poll['options']));
    assertSame(false, $poll['multiple']);
    assertSame(1, $poll['max_choices']);
    assertSame(0, (int)$poll['ends_at']);
    assertTrue(Poll::isOpen($poll));
    assertTrue(Poll::exists((int)$topic['id']));
    assertSame($poll['question'], Poll::find((int)$topic['id'])['question']);
});

test('опрос: минимум 2 и максимум 10 вариантов, пустые отбрасываются', function () {
    seedForum();
    $one = Poll::normalize(['question' => 'Вопрос?', 'options' => ['Только один']]);
    assertTrue($one['errors'] !== [], 'один вариант — ошибка');

    $many = Poll::normalize([
        'question' => 'Вопрос?',
        'options'  => array_map(static fn (int $i): string => 'Вариант ' . $i, range(1, 12)),
    ]);
    assertTrue($many['errors'] !== [], 'больше 10 — ошибка');
    assertSame(10, count($many['data']['options']));

    $empty = Poll::normalize(['question' => 'Вопрос?', 'options' => ['PHP', '', '   ', 'JS']]);
    assertSame([], $empty['errors']);
    assertSame(2, count($empty['data']['options']));
});

test('опрос: лимит выбора не больше числа вариантов', function () {
    seedForum();
    $data = Poll::normalize([
        'question' => 'Вопрос?', 'options' => ['A', 'B', 'C', 'D'],
        'type' => 'multiple', 'max_choices' => '10',
    ])['data'];
    assertSame(4, count($data['options']));
    assertSame(4, $data['max_choices'], 'выбирать можно не больше 4 из 4');
});

test('опрос: голос считается, повторный заменяет прежний', function () {
    seedForum();
    [$topic] = pollSeed();
    $id = (int)$topic['id'];

    assertTrue(Poll::vote($id, 10, [1])['ok']);
    assertTrue(Poll::vote($id, 20, [1])['ok']);
    assertTrue(Poll::vote($id, 30, [2])['ok']);

    $poll = Poll::find($id);
    assertSame(3, (int)$poll['voters']);
    assertSame(2, (int)$poll['counts'][1]);
    assertSame(1, (int)$poll['counts'][2]);

    assertTrue(Poll::vote($id, 10, [3])['ok'], 'смена голоса разрешена');
    $poll = Poll::find($id);
    assertSame(3, (int)$poll['voters'], 'при смене число проголосовавших не растёт');
    assertSame(1, (int)$poll['counts'][1]);
    assertSame(1, (int)$poll['counts'][3]);
    assertSame([3], Poll::votes($id)[10]);
});

test('опрос: снятие голоса уменьшает счётчики', function () {
    seedForum();
    [$topic] = pollSeed(['type' => 'multiple', 'max_choices' => '2']);
    $id = (int)$topic['id'];

    Poll::vote($id, 10, [1, 2]);
    Poll::vote($id, 20, [1]);
    assertTrue(Poll::revoke($id, 10)['ok']);

    $poll = Poll::find($id);
    assertSame(1, (int)$poll['voters']);
    assertSame(1, (int)$poll['counts'][1]);
    assertSame(0, (int)$poll['counts'][2]);
    assertFalse(isset(Poll::votes($id)[10]));

    assertTrue(Poll::vote($id, 10, [3])['ok'], 'после снятия можно голосовать заново');
    assertSame(2, (int)Poll::find($id)['voters']);
});

test('опрос: снимать и менять голос нельзя, если выключено', function () {
    seedForum();
    [$topic] = pollSeed(['allow_revoke' => '0']);
    $id = (int)$topic['id'];

    assertTrue(Poll::vote($id, 10, [1])['ok']);
    assertFalse(Poll::vote($id, 10, [2])['ok']);
    assertFalse(Poll::revoke($id, 10)['ok']);
    assertSame(1, (int)Poll::find($id)['counts'][1]);
    assertFalse(Poll::revoke($id, 20)['ok'], 'снимать нечего');
});

test('опрос: несколько вариантов, лимит выбора и проверка вариантов', function () {
    seedForum();
    [$topic] = pollSeed(['type' => 'multiple', 'max_choices' => '2']);
    $id = (int)$topic['id'];

    assertTrue(Poll::vote($id, 10, [1, 2])['ok']);
    assertSame(1, (int)Poll::find($id)['voters']);
    assertSame(2, array_sum(Poll::find($id)['counts']));

    assertFalse(Poll::vote($id, 20, [1, 2, 3])['ok'], 'больше лимита нельзя');
    assertFalse(Poll::vote($id, 20, [99])['ok'], 'несуществующий вариант');
    assertFalse(Poll::vote($id, 20, [])['ok'], 'пустой выбор');
});

test('опрос: в одиночном опросе нельзя выбрать два варианта', function () {
    seedForum();
    [$topic] = pollSeed();
    assertFalse(Poll::vote((int)$topic['id'], 10, [1, 2])['ok']);
});

test('опрос: срок вышел — голосование закрыто, результаты остались', function () {
    seedForum();
    [$topic, $poll] = pollSeed(['duration' => 60]);
    $id = (int)$topic['id'];
    assertTrue((int)$poll['ends_at'] > time());
    assertTrue(Poll::vote($id, 10, [1])['ok']);

    Db::run('UPDATE polls SET ends_at = ? WHERE topic_id = ?', [time() - 1, $id]);

    assertFalse(Poll::isOpen(Poll::find($id)));
    assertFalse(Poll::vote($id, 20, [1])['ok']);
    assertFalse(Poll::revoke($id, 10)['ok'], 'после завершения голос не снять');
    assertSame(1, (int)Poll::find($id)['voters']);
});

test('опрос: длительность из списка, неизвестная → бессрочно', function () {
    seedForum();
    assertSame('Бессрочно', Poll::DURATIONS[0]);
    foreach ([60, 360, 720, 1440, 10080] as $minutes) {
        assertTrue(isset(Poll::DURATIONS[$minutes]), 'нет длительности ' . $minutes);
    }
    $data = Poll::normalize(['question' => 'Вопрос?', 'options' => ['A', 'B'], 'duration' => 999])['data'];
    assertSame(0, $data['duration']);
});

test('опрос: правка сбрасывает все голоса', function () {
    seedForum();
    [$topic] = pollSeed();
    $id = (int)$topic['id'];
    Poll::vote($id, 10, [1]);
    Poll::vote($id, 20, [2]);

    $data    = Poll::normalize(['question' => 'Новый вопрос?', 'options' => ['Да', 'Нет']])['data'];
    $updated = Poll::replace($id, $data);

    assertSame('Новый вопрос?', $updated['question']);
    assertSame(0, (int)$updated['voters']);
    assertSame([], $updated['counts']);
    assertSame([], Poll::votes($id));
    assertTrue(Poll::vote($id, 10, [1])['ok'], 'после сброса можно голосовать заново');
});

test('опрос: удаление опроса и каскад при удалении темы', function () {
    seedForum();
    [$topic] = pollSeed();
    $id = (int)$topic['id'];
    Poll::vote($id, 10, [1]);

    assertTrue(Poll::forget($id));
    assertSame(null, Poll::find($id));
    assertFalse(Poll::exists($id));
    assertSame([], Poll::votes($id));

    [$topic2] = pollSeed();
    $id2 = (int)$topic2['id'];
    Poll::vote($id2, 10, [1]);
    Topic::delete($id2);
    assertSame(null, Poll::find($id2), 'опрос удаляется вместе с темой');
    assertSame([], Poll::votes($id2));
});

test('опрос: старая настройка allow_change читается как allow_revoke', function () {
    seedForum();
    [$topic] = pollSeed();
    $id = (int)$topic['id'];

    // Запись до переименования поля: legacy-файл без allow_revoke.
    $legacy = Poll::find($id);
    unset($legacy['allow_revoke']);
    $legacy['allow_change'] = true;
    Db::run('DELETE FROM polls WHERE topic_id = ?', [$id]);
    Files::put('polls/topic_' . $id . '.json', json_encode($legacy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $m = new ReflectionMethod(Installer::class, 'importLegacyPolls');
    $m->setAccessible(true);
    $m->invoke(null);

    assertTrue(Poll::find($id)['allow_revoke']);
    Poll::vote($id, 10, [1]);
    assertTrue(Poll::revoke($id, 10)['ok']);
});

test('опрос: права заведены в реестре', function () {
    $defs = Gate::definitions();
    assertSame('bool', $defs['poll.create']['type']);
    assertSame('bool', $defs['poll.vote']['type']);
    assertSame('level', $defs['poll.edit']['type']);
    assertSame('level', $defs['poll.delete']['type']);
    assertSame('forum', $defs['poll.vote']['group']);
});

test('опрос: без права «Участие в голосованиях» только результаты', function () {
    seedForum();
    [$topic] = pollSeed();
    pollLogin(['poll.create' => true]);

    $panel = Poll::panel((int)$topic['id'], Topic::find((int)$topic['id']));
    assertFalse($panel['may_vote']);
    assertFalse($panel['can_vote']);
    assertFalse($panel['can_revoke']);
});

test('опрос: с правом голоса панель разрешает голосовать и снимать', function () {
    seedForum();
    [$topic] = pollSeed();
    $user = pollLogin(['poll.vote' => true]);
    $id   = (int)$topic['id'];

    $panel = Poll::panel($id, Topic::find($id));
    assertTrue($panel['can_vote']);
    assertFalse($panel['can_revoke'], 'голоса ещё нет');

    Poll::vote($id, (int)$user['id'], [1]);
    $panel = Poll::panel($id, Topic::find($id));
    assertTrue($panel['voted']);
    assertTrue($panel['can_revoke']);
});

test('опрос: добавить в свою тему можно, в чужую — только с уровнем «все»', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Чужая тема');
    Post::create((int)$topic['id'], 10, 'текст');

    pollLogin(['poll.create' => true, 'poll.edit' => 'own'], 'owner');
    assertFalse(Poll::canAttach($topic), 'чужая тема при уровне «свои»');

    $own = Topic::create(1, auth_id(), 'Своя тема');
    assertTrue(Poll::canAttach($own));

    Gate::flush();
    Role::update(1, ['permissions' => array_merge(Gate::emptyPermissions(), [
        'poll.create' => true, 'poll.edit' => 'all',
    ])]);
    setStatic(Auth::class, 'resolved', false);

    assertTrue(Poll::canAttach($topic), 'уровень «все» разрешает чужую тему');
});

test('опрос: создание/изменение/удаление пишутся в лог модерации', function () {
    seedForum();
    foreach (['poll.create', 'poll.update', 'poll.delete'] as $action) {
        assertTrue(isset(ModerationLog::ACTIONS[$action]), 'нет действия ' . $action);
        ModerationLog::record($action, 'проверка ' . $action, 1);
    }
    $rows = ModerationLog::page(1)['items'];
    assertSame(3, count($rows));
    assertSame('poll.delete', $rows[0]['action']);
});

test('опрос: панель отдаёт результаты и проценты', function () {
    seedForum();
    [$topic] = pollSeed();
    $id = (int)$topic['id'];
    Poll::vote($id, 10, [1]);
    Poll::vote($id, 20, [1]);
    Poll::vote($id, 30, [2]);

    $panel = Poll::panel($id, Topic::find($id));
    assertSame(3, $panel['total']);
    assertSame(3, $panel['voters']);
    assertSame(67, $panel['options'][0]['percent']);
    assertSame(33, $panel['options'][1]['percent']);
    assertFalse($panel['can_vote'], 'гость не голосует');
});

test('опрос: значок и панель в карточках темы и ленты', function () {
    seedForum();
    [$topic] = pollSeed();
    $id = (int)$topic['id'];

    $item = Feed::item($id);
    assertTrue($item['is_poll'], 'карточка ленты должна знать об опросе');

    $card = View::partial('partials/feed/item', ['item' => $item, 'reads' => [], 'readsBaseline' => 0]);
    assertTrue(str_contains($card, 'fa-square-poll-vertical'), 'нет значка опроса в ленте');
    assertTrue(str_contains($card, 'Есть опрос'));

    $lead = View::partial('partials/post/lead', [
        'topic' => Topic::find($id), 'post' => Post::first($id), 'users' => [], 'views' => 0,
        'section' => null, 'isRepeated' => false, 'poll' => Poll::panel($id, Topic::find($id)),
    ]);
    assertTrue(str_contains($lead, 'id="poll"'), 'панель опроса должна быть внутри лида');
    assertTrue(str_contains($lead, 'Есть опрос'), 'нет значка опроса в лиде');
});

test('опрос: крошки на страницах нового опроса и правки', function () {
    seedForum();
    [$topic] = pollSeed();
    $id = (int)$topic['id'];

    assertSame(
        ['Форум', 'S1', 'Тема с опросом', 'Новый опрос'],
        array_column(Breadcrumbs::build('/topic/' . $id . '/poll/new'), 'title')
    );
    assertSame(
        ['Форум', 'S1', 'Тема с опросом', 'Редактирование опроса'],
        array_column(Breadcrumbs::build('/topic/' . $id . '/poll/edit'), 'title')
    );
});

test('опрос: поля формы — 10 строк вариантов и лимит по их числу', function () {
    seedForum();
    $html = View::partial('partials/poll/fields', ['poll' => null, 'required' => false]);
    assertSame(10, substr_count($html, 'name="poll[options][]"'));
    assertTrue(str_contains($html, 'name="poll[allow_revoke]"'));
    assertTrue(str_contains($html, '<option value="2"'), 'для нового опроса лимит 1..2');
    assertFalse(str_contains($html, '<option value="3"'), 'лимит не больше числа вариантов');

    [$topic, $poll] = pollSeed(['options' => ['A', 'B', 'C', 'D'], 'type' => 'multiple', 'max_choices' => '4']);
    $html = View::partial('partials/poll/fields', ['poll' => $poll, 'required' => true]);
    assertTrue(str_contains($html, '<option value="4" selected>4</option>'));
    assertFalse(str_contains($html, '<option value="5"'), 'лимит не должен превышать число вариантов');
});

test('опрос: модалка центрируется и поля не отправляются без «Готово»', function () {
    seedForum();
    pollLogin(['poll.create' => true, 'topic.create' => true, 'post.create' => true]);
    $html = View::partial('partials/poll/builder');
    assertTrue(str_contains($html, 'data-poll-modal'));
    assertTrue(str_contains($html, 'm-auto'), 'окно должно открываться по центру');
    assertTrue(str_contains($html, 'data-poll-fields disabled'), 'до «Готово» поля выключены');
    assertTrue(str_contains($html, 'name="poll_enabled" value="0"'));
});