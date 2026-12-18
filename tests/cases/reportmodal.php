<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Legacy;
use App\Core\Gate;
use App\Core\View;
use App\Models\Feed;
use App\Models\Post;
use App\Models\Report;
use App\Models\Topic;
use App\Models\User;

/**
 * Жалобы в модальном окне. Контроллеры завершают запрос через exit, поэтому
 * гоняем их в дочернем процессе (job authrequest, общий с authmodals.php).
 * Если proc_open недоступен — тест пропускается, как тесты конкурентности.
 *
 * Этап 2A: роль создаётся прямо в таблице roles (напрямую SQL).
 */

function reportRequest(array $spec): array
{
    Legacy::mutate('test/authreq', static function (array &$data) use ($spec): void {
        $data = $spec;
    });
    $runs = runChildren('authrequest', 1, 1);
    if ($runs === []) return [];
    assertChildrenOk($runs);
    return childResult($runs[0]);
}

/** Роль user с правом report.create (по умолчанию оно выключено). */
function seedReportRole(): void
{
    Db::run(
        'INSERT INTO roles(name, label, position, is_system, permissions) VALUES(?, ?, ?, ?, ?)',
        ['user', 'Пользователь', 1, 1,
         json_encode(array_merge(Gate::emptyPermissions(), [
             'report.create' => true, 'topic.create' => true, 'post.create' => true,
         ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
    );
    Gate::flush();
}

function reportSession(array $user): array
{
    return ['user_id' => (int)$user['id'], 'auth_stamp' => (int)($user['password_changed_at'] ?? 0)];
}

test('жалоба: гостю окно не рендерится', function () {
    seedForum();
    $feed = Feed::page(1);
    $html = View::render('home/index', [
        'title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed,
        'reads' => [], 'readsBaseline' => 0,
    ]);
    assertFalse(str_contains($html, 'data-report-modal'), 'гостю окно жалобы не нужно');
});

test('жалоба: вошедшему окно рендерится с CSRF-токеном и ссылкой data-report-open', function () {
    seedReportRole();
    $author = User::create('author', 'author@example.com', 'secret123');
    $viewer = User::create('viewer', 'viewer@example.com', 'secret123');

    $r = reportRequest([
        'view' => 'profile/show',
        'viewData' => ['title' => 'Профиль', 'profile' => $author, 'canSeeEmail' => false],
        'session' => reportSession($viewer),
    ]);
    if ($r === []) return;

    assertTrue(str_contains($r['body'], 'data-report-modal'), 'нет окна жалобы');
    assertTrue(preg_match('/name="_token" value="[a-f0-9]{64}"/', $r['body']) === 1, 'CSRF должен быть вшит');
    assertTrue(str_contains($r['body'], 'data-report-open'), 'нет ссылки открытия окна');
    assertTrue(str_contains($r['body'], 'data-report-label="Пользователь — «author»"'), 'нет подписи объекта');
});

test('жалоба: AJAX-жалоба на тему — уведомление в окне, жалоба создана', function () {
    seedForum();
    seedReportRole();
    $author = User::create('author', 'a@example.com', 'secret123');
    $reporter = User::create('reporter', 'r@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Спорная тема');

    $r = reportRequest(['controller' => 'report', 'action' => 'topicStore', 'args' => [(string)$topic['id']],
        'ajax' => true, 'session' => reportSession($reporter), 'post' => ['reason' => 'Оскорбления в первом сообщении']]);
    if ($r === []) return;

    assertSame(200, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertTrue(str_contains($data['message'], 'Жалоба отправлена'));
    assertFalse(isset($data['redirect']), 'успех показывается в окне, без редиректа');

    resetLocalSnapshots();
    $reports = Report::all();
    assertSame(1, count($reports));
    assertSame('topic', $reports[0]['type']);
    assertSame((int)$topic['id'], (int)$reports[0]['target_id']);
});

test('жалоба: AJAX-жалоба на сообщение', function () {
    seedForum();
    seedReportRole();
    $author = User::create('author', 'a@example.com', 'secret123');
    $reporter = User::create('reporter', 'r@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Тема');
    $post = Post::create((int)$topic['id'], (int)$author['id'], 'Спорный текст');
    Topic::onNewPost((int)$topic['id'], (int)$author['id'], (int)$post['id']);

    $r = reportRequest(['controller' => 'report', 'action' => 'postStore',
        'args' => [(string)$topic['id'], (string)$post['id']],
        'ajax' => true, 'session' => reportSession($reporter), 'post' => ['reason' => 'Нарушение правил']]);
    if ($r === []) return;

    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);

    resetLocalSnapshots();
    $reports = Report::all();
    assertSame(1, count($reports));
    assertSame('post', $reports[0]['type']);
    assertSame((int)$topic['id'], (int)$reports[0]['topic_id']);
});

test('жалоба: короткая причина — JSON 422 и старое значение', function () {
    seedForum();
    seedReportRole();
    $author = User::create('author', 'a@example.com', 'secret123');
    $reporter = User::create('reporter', 'r@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Тема');

    $r = reportRequest(['controller' => 'report', 'action' => 'topicStore', 'args' => [(string)$topic['id']],
        'ajax' => true, 'session' => reportSession($reporter), 'post' => ['reason' => 'x']]);
    if ($r === []) return;

    assertSame(422, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(false, $data['ok']);
    assertTrue(str_contains($data['errors'][0], 'Опишите причину'));
    assertSame('x', $data['old']['reason']);
});

test('жалоба: повторная жалоба на тот же объект — ошибка', function () {
    seedForum();
    seedReportRole();
    $author = User::create('author', 'a@example.com', 'secret123');
    $reporter = User::create('reporter', 'r@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Тема');

    $spec = ['controller' => 'report', 'action' => 'topicStore', 'args' => [(string)$topic['id']],
        'ajax' => true, 'session' => reportSession($reporter), 'post' => ['reason' => 'Причина жалобы']];
    $first = reportRequest($spec);
    if ($first === []) return;

    $second = reportRequest($spec);
    $data = json_decode($second['body'], true);
    assertSame(422, $second['status']);
    assertTrue(str_contains($data['errors'][0], 'уже отправляли'));
});

test('жалоба: на собственный контент — ошибка', function () {
    seedForum();
    seedReportRole();
    $author = User::create('author', 'a@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Своя тема');

    $r = reportRequest(['controller' => 'report', 'action' => 'topicStore', 'args' => [(string)$topic['id']],
        'ajax' => true, 'session' => reportSession($author), 'post' => ['reason' => 'Причина жалобы']]);
    if ($r === []) return;

    assertSame(422, $r['status']);
    $data = json_decode($r['body'], true);
    assertTrue(str_contains($data['errors'][0], 'собственный контент'));
});

test('жалоба: без XHR-заголовка — всё равно JSON, без flash', function () {
    seedForum();
    seedReportRole();
    $author = User::create('author', 'a@example.com', 'secret123');
    $reporter = User::create('reporter', 'r@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Тема');

    $r = reportRequest(['controller' => 'report', 'action' => 'topicStore', 'args' => [(string)$topic['id']],
        'session' => reportSession($reporter), 'post' => ['reason' => 'Причина жалобы']]);
    if ($r === []) return;

    assertSame(200, $r['status'], 'формы только в модалках — ответ всегда JSON');
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertTrue(str_contains($data['message'], 'Жалоба отправлена'));
    assertSame([], $r['flash']);
});

test('жалоба: лимит — JSON 429', function () {
    seedForum();
    seedReportRole();
    $author = User::create('author', 'a@example.com', 'secret123');
    $reporter = User::create('reporter', 'r@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Тема');

    $r = reportRequest(['controller' => 'report', 'action' => 'topicStore', 'args' => [(string)$topic['id']],
        'ajax' => true, 'session' => reportSession($reporter), 'post' => ['reason' => 'Причина жалобы'],
        'throttle' => [['action' => 'report.create', 'limit' => 5, 'window' => 300, 'n' => 5, 'id' => (string)$reporter['id']]]]);
    if ($r === []) return;

    assertSame(429, $r['status']);
    $data = json_decode($r['body'], true);
    assertTrue(str_contains($data['errors'][0], 'Слишком много'));
});

test('жалоба: страница /report/... открывает окно с адресом и подписью объекта', function () {
    seedForum();
    seedReportRole();
    $author = User::create('author', 'a@example.com', 'secret123');
    $reporter = User::create('reporter', 'r@example.com', 'secret123');
    $topic = Topic::create(1, (int)$author['id'], 'Спорная тема');

    $r = reportRequest(['controller' => 'report', 'action' => 'topicForm', 'args' => [(string)$topic['id']],
        'method' => 'GET', 'session' => reportSession($reporter)]);
    if ($r === []) return;

    assertTrue(str_contains($r['body'], 'data-report-page'), 'нет маркера страницы жалобы');
    assertTrue(str_contains($r['body'], 'data-report-modal'), 'нет окна жалобы');
    assertTrue(str_contains($r['body'], 'action="' . url('/report/topic/' . $topic['id']) . '"'), 'нет адреса отправки');
    assertTrue(str_contains($r['body'], 'Спорная тема'), 'нет подписи объекта');
});