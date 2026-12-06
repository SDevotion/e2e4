<?php
declare(strict_types=1);

use App\Core\Paginator;
use App\Core\View;
use App\Models\Feed;
use App\Models\Post;
use App\Models\Section;
use App\Models\Topic;
use App\Models\User;

/** Рендер страницы темы как в TopicController::show (без сессии — гость). */
function viewsRenderTopic(int $topicId, int $page = 1, bool $landing = false, int $anchorPost = 0): string
{
    $topic  = Topic::find($topicId);
    $result = Post::page($topicId, $page);
    $lead   = Post::first($topicId);

    $ids = [(int)$topic['author_id']];
    if ($lead !== null) $ids[] = (int)$lead['author_id'];
    foreach ($result['items'] as $post) $ids[] = (int)$post['author_id'];

    return View::render('topic/show', [
        'title'          => $topic['title'],
        'topic'          => $topic,
        'section'        => Section::find((int)$topic['section_id']),
        'leadPost'       => $lead,
        'posts'          => $result['items'],
        'pagination'     => $result,
        'views'          => 0,
        'users'          => User::mapFor($ids),
        'moveCategories' => [],
        'moveSections'   => [],
        'canonical'      => '/topic/' . $topicId,
        'landing'        => $landing,
        'anchorPost'     => $anchorPost,
    ]);
}

/** Карточка темы для списков раздела/непрочитанных. */
function viewsSeedTopic(string $title = 'Тема'): array
{
    $topic = Topic::create(1, 10, $title);
    $post  = Post::create((int)$topic['id'], 10, 'текст сообщения');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);

    return Topic::find((int)$topic['id']);
}

test('лента: аватар слева, имя и дата отдельными строками', function () {
    seedForum();
    viewsSeedTopic('Тема ленты');

    $feed = Feed::page(1);
    $html = View::render('home/index', [
        'title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed,
        'reads' => [], 'readsBaseline' => 0,
    ]);

    assertTrue(str_contains($html, 'class="author"'), 'нет ячейки автора');
    assertTrue(str_contains($html, 'author__avatar'), 'аватар не слева отдельно');
    assertTrue(str_contains($html, 'author__name'), 'нет имени автора');
    assertTrue(str_contains($html, 'author__date'), 'нет даты автора');
    assertTrue(str_contains($html, 'avatar--lg'), 'нет крупного аватара в ленте');
});

test('раздел: темы теми же карточками, что и на главной', function () {
    seedForum();
    $topic  = viewsSeedTopic('Тема раздела');
    $result = Topic::forSection(1, 1);
    $items  = Feed::forTopics($result['items']);

    $html = View::render('section/show', [
        'title' => 'S1', 'section' => Section::find(1),
        'items' => $items, 'pagination' => $result,
        'reads' => [], 'readsBaseline' => 0,
    ]);

    assertTrue(str_contains($html, 'class="card feed-item"'), 'нет карточки темы');
    assertTrue(str_contains($html, 'feed-item__meta'), 'нет счётчиков просмотров/ответов');
    assertTrue(str_contains($html, 'author__date'), 'нет автора с датой');
    assertTrue(str_contains($html, 'Тема раздела'));
    assertFalse(str_contains($html, 'topic-row'), 'старая разметка списка не должна остаться');
    assertSame($items[0]['url'], Feed::forTopics([$topic])[0]['url'], 'ссылка как на главной');
});

test('непрочитанные: те же карточки, но ссылка на посадку в первое непрочитанное', function () {
    seedForum();
    $topic = viewsSeedTopic('Непрочитанная тема');

    $landingItems = Feed::forTopics([$topic], true);
    assertSame('/topic/' . (int)$topic['id'], $landingItems[0]['url'], 'лендинг не должен содержать ?page/#anchor');

    $html = View::render('unread/index', [
        'title' => 'Непрочитанные', 'items' => $landingItems,
        'pagination' => ['items' => $landingItems, 'total' => 1, 'page' => 1, 'pages' => 1],
        'total' => 1, 'reads' => [], 'readsBaseline' => 0,
    ]);

    assertTrue(str_contains($html, 'class="card feed-item"'), 'нет карточки темы');
    assertTrue(str_contains($html, 'К непрочитанным'), 'нет подписи перехода');
    assertFalse(str_contains($html, 'topic-row'), 'старая разметка списка не должна остаться');
});

test('тема: первое сообщение карточкой, остальные — комментарии в одном блоке', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Тема');
    foreach ([10, 20, 30] as $userId) {
        $post = Post::create((int)$topic['id'], $userId, 'текст ' . $userId);
        Topic::onNewPost((int)$topic['id'], $userId, (int)$post['id']);
    }

    $html = viewsRenderTopic((int)$topic['id']);
    assertSame(1, substr_count($html, 'post-lead'), 'первое сообщение должно быть одно');
    assertSame(1, substr_count($html, 'class="card comments"'), 'комментарии должны быть в одном блоке');
    assertSame(2, substr_count($html, 'class="comment"'), 'остальные сообщения — комментарии');
    assertSame(3, substr_count($html, 'menu--actions'), 'dropdown у каждого сообщения');
    assertTrue(str_contains($html, '<h1 class="feed-item__title">'), 'заголовок темы в карточке');
    assertFalse(str_contains($html, 'class="posts"'), 'старая разметка постов не должна остаться');
});

test('тема: первое сообщение нельзя удалить — пункта нет даже у автора', function () {
    seedForum();
    $topic = viewsSeedTopic();

    $html = viewsRenderTopic((int)$topic['id']);
    assertFalse(str_contains($html, '/post/1/delete'), 'у первого сообщения не должно быть удаления');
    assertTrue(str_contains($html, 'Ссылка на сообщение'), 'permalink доступен всем');
});

test('тема: первое сообщение видно и на второй странице', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Длинная тема');
    for ($i = 0; $i < Paginator::PER_PAGE + 2; $i++) {
        $post = Post::create((int)$topic['id'], 10, 'тело сообщения ' . $i);
        Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    }

    $html = viewsRenderTopic((int)$topic['id'], 2);
    assertTrue(str_contains($html, 'post-lead'), 'карточка первого сообщения нужна на любой странице');
    assertTrue(str_contains($html, 'id="post-1"'), 'первое сообщение должно быть с якорем');
    assertTrue(str_contains($html, 'тело сообщения 0'), 'текст первого сообщения не показан');
    assertTrue(str_contains($html, 'начало темы'), 'нет пометки, что это начало темы');
    assertSame(2, substr_count($html, 'class="comment"'), 'на второй странице два комментария');
    assertSame(3, substr_count($html, 'menu--actions'), 'меню у лида и у двух комментариев');
    assertTrue(str_contains($html, '#16'), 'нумерация комментариев сквозная');
});

test('тема: посадка отдаётся data-атрибутами, инлайн-скрипта больше нет', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Тема');
    for ($i = 0; $i < 3; $i++) {
        $post = Post::create((int)$topic['id'], 10, 'текст ' . $i);
        Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    }

    $html = viewsRenderTopic((int)$topic['id'], 1, true, 2);
    assertTrue(str_contains($html, 'data-landing'), 'нет блока посадки');
    assertTrue(str_contains($html, 'data-landing-post="2"'), 'нет id целевого сообщения');
    assertTrue(str_contains($html, 'data-landing-url='), 'нет целевого адреса');
    assertFalse(str_contains($html, 'history.replaceState'), 'посадка должна жить в ui.js');
});

test('css: карточки с меню не режут dropdown, есть подсветка цели', function () {
    $css = (string)file_get_contents(BASE_PATH . '/public/assets/css/layout.css');
    assertTrue(str_contains($css, '.feed-item, .comments { overflow: visible; }'), 'dropdown будет обрезан карточкой');
    assertTrue(str_contains($css, '.is-target'), 'нет подсветки целевого сообщения');
});

test('шапка: гостю кнопка «Непрочитанные» не показывается', function () {
    seedForum();
    viewsSeedTopic('Тема');

    $feed = Feed::page(1);
    $html = View::render('home/index', [
        'title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed,
        'reads' => [], 'readsBaseline' => 0,
    ]);

    assertFalse(str_contains($html, 'unread-link'), 'гость не должен видеть кнопку непрочитанных');
    assertFalse(str_contains($html, 'Непрочитанные'), 'текст кнопки не должен попадать в разметку гостя');
    assertTrue(str_contains($html, 'topbar__center'), 'центральная колонка шапки должна остаться');
    assertTrue(str_contains($html, 'Войти'), 'нет ссылки входа');
    assertTrue(str_contains($html, 'Регистрация'), 'нет ссылки регистрации');
});

test('шапка: авторизованному кнопка «Непрочитанные» со счётчиком показывается', function () {
    seedForum();
    viewsSeedTopic('Тема');
    $user = User::create('reader', 'reader@example.com', 'secret123');

    \App\Core\Session::start();
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['auth_stamp'] = (int)$user['password_changed_at'];
    $_SESSION['_token']     = 'test-token';

    $feed = Feed::page(1);
    $html = View::render('home/index', [
        'title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed,
        'reads' => [], 'readsBaseline' => 0,
    ]);

    assertTrue(str_contains($html, 'unread-link'), 'нет кнопки непрочитанных');
    assertTrue(str_contains($html, 'unread-link__count'), 'нет счётчика непрочитанных');
    assertTrue(str_contains($html, 'href="' . url('/unread') . '"'), 'кнопка должна вести на /unread');
    assertFalse(str_contains($html, 'Регистрация'), 'авторизованному не нужна регистрация');
});