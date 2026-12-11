<?php
declare(strict_types=1);

use App\Core\View;
use App\Models\Authors;
use App\Models\Feed;
use App\Models\Post;
use App\Models\Reads;
use App\Models\Topic;
use App\Models\User;
use App\ViewModels\Layout;

test('лента: пустой форум — пустая лента', function () {
    seedForum();
    $result = Feed::page(1);
    assertSame(0, $result['total']);
    assertSame([], $result['items']);
});

test('лента: последнее сообщение темы, свежие сверху, счётчики и раздел', function () {
    seedForum();
    $t1 = Topic::create(1, 10, 'Первая');
    $p1 = Post::create((int)$t1['id'], 10, 'Привет, мир');
    Topic::onNewPost((int)$t1['id'], 10, (int)$p1['id']);

    $t2 = Topic::create(2, 20, 'Вторая');
    $p2 = Post::create((int)$t2['id'], 20, 'Текст второй темы');
    Topic::onNewPost((int)$t2['id'], 20, (int)$p2['id']);
    $p3 = Post::create((int)$t2['id'], 30, 'Ответ во второй теме');
    Topic::onNewPost((int)$t2['id'], 30, (int)$p3['id']);

    $result = Feed::page(1);
    assertSame(2, $result['total']);
    assertSame((int)$t2['id'], $result['items'][0]['topic_id']);
    assertSame((int)$p3['id'], $result['items'][0]['post_id']);
    assertSame(1, $result['items'][0]['replies']);
    assertSame(0, $result['items'][0]['views']);
    assertSame('<p>Ответ во второй теме</p>', $result['items'][0]['excerpt']);
    assertSame('S2', $result['items'][0]['section_title']);
});

test('лента: превью сообщения сохраняет форматирование и переносы', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Тема с форматированием');
    $post = Post::create((int)$topic['id'], 10, "**Жирный** и *курсив*\nвторая строка\n\n- пункт списка");
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);

    $excerpt = Feed::page(1)['items'][0]['excerpt'];
    assertTrue(str_contains($excerpt, '<strong>Жирный</strong>'), 'нет жирного');
    assertTrue(str_contains($excerpt, '<em>курсив</em>'), 'нет курсива');
    assertTrue(str_contains($excerpt, '<br>'), 'нет переноса строки');
    assertTrue(str_contains($excerpt, '<li>пункт списка</li>'), 'нет списка');
});

test('лента: удалённая тема исчезает без всякой миграции', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Удаляемая');
    $post = Post::create((int)$topic['id'], 10, 'текст');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    assertSame(1, Feed::page(1)['total']);

    Topic::delete((int)$topic['id']);
    assertSame(0, Feed::page(1)['total']);
});

test('лента: пагинация режет по PER_PAGE', function () {
    seedForum();
    for ($i = 0; $i < \App\Core\Paginator::PER_PAGE + 3; $i++) {
        $topic = Topic::create(1, 10, 'Тема ' . $i);
        $post = Post::create((int)$topic['id'], 10, 'текст');
        Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    }
    assertSame(\App\Core\Paginator::PER_PAGE, count(Feed::page(1)['items']));
    assertSame(3, count(Feed::page(2)['items']));
    assertSame(2, Feed::page(1)['pages']);
});

test('топ авторов: по числу тем, максимум пять', function () {
    seedForum();
    $ids = [];
    for ($i = 1; $i <= 7; $i++) {
        $user = User::create('author' . $i, 'a' . $i . '@example.com', 'secret123');
        $ids[$i] = (int)$user['id'];
        for ($k = 0; $k < $i; $k++) {
            $topic = Topic::create(1, $ids[$i], 'Тема ' . $i . '-' . $k);
            $post = Post::create((int)$topic['id'], $ids[$i], 'текст');
            Topic::onNewPost((int)$topic['id'], $ids[$i], (int)$post['id']);
        }
    }

    $top = Authors::top(5);
    assertSame(5, count($top));
    assertSame($ids[7], $top[0]['id']);
    assertSame(7, $top[0]['topics_count']);
    assertSame($ids[3], $top[4]['id']);
});

test('топ авторов: удалённый аккаунт не показывается', function () {
    seedForum();
    $user = User::create('gone', 'g@example.com', 'secret123');
    $topic = Topic::create(1, (int)$user['id'], 'Тема');
    $post = Post::create((int)$topic['id'], (int)$user['id'], 'текст');
    Topic::onNewPost((int)$topic['id'], (int)$user['id'], (int)$post['id']);
    assertSame(1, count(Authors::top(5)));

    User::delete((int)$user['id']);
    assertSame([], Authors::top(5));
});

test('топ авторов: rebuild восстанавливает агрегат по пользователям', function () {
    seedForum();
    $user = User::create('restored', 'r@example.com', 'secret123');
    $topic = Topic::create(1, (int)$user['id'], 'Тема');
    $post = Post::create((int)$topic['id'], (int)$user['id'], 'текст');
    Topic::onNewPost((int)$topic['id'], (int)$user['id'], (int)$post['id']);

    \App\Core\FileDB::jsonDelete('stats/authors');
    $map = Authors::rebuild();
    assertSame([ (int)$user['id'] => 1 ], $map);
});

test('шапка: счётчик непрочитанных совпадает со списком', function () {
    seedForum();
    for ($i = 0; $i < 3; $i++) {
        $topic = Topic::create(1, 10, 'Тема ' . $i);
        $post = Post::create((int)$topic['id'], 10, 'текст');
        Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    }
    assertSame(3, Reads::countUnread(99));
    assertSame(Reads::unreadPage(99, 1)['total'], Reads::countUnread(99));

    Reads::markAll(99);
    assertSame(0, Reads::countUnread(99));
});

test('каркас: категории с разделами и гостевой актор', function () {
    seedForum();
    $data = Layout::data();
    assertSame(1, count($data['layoutNav']));
    assertSame(2, count($data['layoutNav'][0]['sections']));
    assertSame(null, $data['layoutUser']);
    assertSame(0, $data['layoutUnread']);
    assertSame(0, $data['layoutSection']);
});

test('каркас: главная отдаёт шапку, ленту и оба блока сайдбара', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Тема ленты');
    $post = Post::create((int)$topic['id'], 10, 'текст сообщения');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);

    $feed = Feed::page(1);
    $html = View::render('home/index', [
        'title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed,
        'reads' => [], 'readsBaseline' => 0,
    ]);

    // Шапка на Tailwind: название форума в span.whitespace-nowrap (логотипа-картинки нет)
    assertTrue(str_contains($html, 'whitespace-nowrap'), 'нет названия форума в шапке');
    assertTrue(str_contains($html, '>Форум</span>'), 'нет названия форума в шапке');
    assertTrue(str_contains($html, 'Войти'), 'нет ссылки входа для гостя');
    assertTrue(str_contains($html, 'data-auth-open="login"'), 'кнопка входа должна открывать модалку');
    // Правая колонка — <aside data-current-category> (класс layout__sidebar заменён Tailwind)
    assertTrue(str_contains($html, 'data-current-category'), 'нет правой колонки');
    assertTrue(str_contains($html, 'Разделы форума'), 'нет блока категорий');
    assertTrue(str_contains($html, 'Топ авторов'), 'нет блока авторов');
    // Карточки ленты на Tailwind: ссылка «Читать →» вместо класса feed-item
    assertTrue(str_contains($html, 'Читать →'), 'нет карточек ленты');
    assertTrue(str_contains($html, 'Тема ленты'), 'нет заголовка сообщения');
});