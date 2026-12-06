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
function viewsRenderTopic(int $topicId, int $page = 1): string
{
    $topic  = Topic::find($topicId);
    $result = Post::page($topicId, $page);

    $ids = [(int)$topic['author_id']];
    foreach ($result['items'] as $post) $ids[] = (int)$post['author_id'];

    return View::render('topic/show', [
        'title'          => $topic['title'],
        'topic'          => $topic,
        'section'        => Section::find((int)$topic['section_id']),
        'posts'          => $result['items'],
        'pagination'     => $result,
        'views'          => 0,
        'users'          => User::mapFor($ids),
        'moveCategories' => [],
        'moveSections'   => [],
        'canonical'      => '/topic/' . $topicId,
        'landing'        => false,
        'anchorPost'     => 0,
    ]);
}

test('лента: аватар слева, имя и дата отдельными строками', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Тема ленты');
    $post  = Post::create((int)$topic['id'], 10, 'текст сообщения');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);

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
    $topic = Topic::create(1, 10, 'Тема');
    $post  = Post::create((int)$topic['id'], 10, 'текст');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);

    $html = viewsRenderTopic((int)$topic['id']);
    assertFalse(str_contains($html, '/post/1/delete'), 'у первого сообщения не должно быть удаления');
    assertTrue(str_contains($html, 'Ссылка на сообщение'), 'permalink доступен всем');
});

test('тема: на второй странице компактная шапка вместо первого сообщения', function () {
    seedForum();
    $topic = Topic::create(1, 10, 'Длинная тема');
    for ($i = 0; $i < Paginator::PER_PAGE + 2; $i++) {
        $post = Post::create((int)$topic['id'], 10, 'текст ' . $i);
        Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    }

    $html = viewsRenderTopic((int)$topic['id'], 2);
    assertTrue(str_contains($html, 'post-lead'), 'шапка темы нужна на любой странице');
    assertTrue(str_contains($html, '<h1 class="feed-item__title">'), 'заголовок страницы сохраняется');
    assertTrue(str_contains($html, 'К первому сообщению'), 'нет ссылки к началу темы');
    assertSame(2, substr_count($html, 'class="comment"'));
    assertSame(2, substr_count($html, 'menu--actions'), 'на второй странице первого сообщения нет');
});