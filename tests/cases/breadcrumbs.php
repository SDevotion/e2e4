<?php
declare(strict_types=1);

use App\Core\View;
use App\Models\Post;
use App\Models\Section;
use App\Models\Topic;
use App\Models\User;
use App\ViewModels\Breadcrumbs;
use App\ViewModels\Layout;

/** Текущий адрес запроса: по нему крошки собираются автоматически. */
function crumbsGo(string $path): void
{
    $_SERVER['REQUEST_URI'] = $path;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
}

function crumbsTitles(string $path): array
{
    return array_column(Breadcrumbs::build($path), 'title');
}

/** Тема с первым сообщением во втором разделе (S2). */
function crumbsSeedTopic(string $title = 'Тема'): array
{
    $topic = Topic::create(2, 10, $title);
    $post  = Post::create((int)$topic['id'], 10, 'текст сообщения');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);

    return Topic::find((int)$topic['id']);
}

test('крошки: главная и корень админки — текущая страница без ссылки', function () {
    seedForum();

    $home = Breadcrumbs::build('/');
    assertSame(['Форум'], array_column($home, 'title'));
    assertSame(null, $home[0]['url'], 'текущая страница не должна быть ссылкой');

    $admin = Breadcrumbs::build('/admin');
    assertSame(['Панель администрации'], array_column($admin, 'title'));
    assertSame(null, $admin[0]['url'], 'текущая страница не должна быть ссылкой');
});

test('крошки: главная рисует блок в шапке', function () {
    seedForum();
    crumbsGo('/');

    $feed = \App\Models\Feed::page(1);
    $html = View::render('home/index', [
        'title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed,
        'reads' => [], 'readsBaseline' => 0,
    ]);

    assertSame(1, substr_count($html, 'aria-label="Хлебные крошки"'), 'блок крошек должен быть один');
    $header = substr($html, 0, (int)strpos($html, '</header>'));
    assertTrue(str_contains($header, 'aria-label="Хлебные крошки"'), 'крошки должны быть внутри header');
    assertTrue(str_contains($header, 'aria-current="page"'), 'главная — текущая страница, а не ссылка');
});

test('крошки: раздел и новая тема', function () {
    seedForum();
    crumbsGo('/section/2');

    $crumbs = Breadcrumbs::build();
    assertSame(['Форум', 'S2'], array_column($crumbs, 'title'));
    assertSame('/', $crumbs[0]['url']);
    assertSame(null, $crumbs[1]['url'], 'текущая страница не должна быть ссылкой');
    assertSame(['Форум', 'S2', 'Новая тема'], crumbsTitles('/section/2/new-topic'));
});

test('крошки: тема — форум → раздел → тема', function () {
    seedForum();
    $topic  = crumbsSeedTopic('Тема крошек');
    $crumbs = Breadcrumbs::build('/topic/' . (int)$topic['id']);

    assertSame(['Форум', 'S2', 'Тема крошек'], array_column($crumbs, 'title'));
    assertSame('/section/2', $crumbs[1]['url']);
    assertSame(null, $crumbs[2]['url']);
});

test('крошки: правка сообщения и жалобы продолжают цепочку темы', function () {
    seedForum();
    $id = (int)crumbsSeedTopic('Тема')['id'];

    assertSame(['Форум', 'S2', 'Тема', 'Редактирование сообщения'], crumbsTitles('/topic/' . $id . '/post/1/edit'));
    assertSame(['Форум', 'S2', 'Тема', 'Жалоба'], crumbsTitles('/report/topic/' . $id));
    assertSame(['Форум', 'S2', 'Тема', 'Жалоба'], crumbsTitles('/report/post/' . $id . '/1'));
});

test('крошки: профиль пользователя и жалоба на него', function () {
    seedForum();
    $user = User::create('reader', 'reader@example.com', 'secret123');
    $id   = (int)$user['id'];

    assertSame(['Форум', 'reader'], crumbsTitles('/user/' . $id));
    assertSame(['Форум', 'reader', 'Жалоба'], crumbsTitles('/report/user/' . $id));
    assertSame('/user/' . $id, Breadcrumbs::build('/report/user/' . $id)[1]['url']);
});

test('крошки: статичные страницы и лог модерации', function () {
    seedForum();
    assertSame(['Форум', 'Непрочитанные'], crumbsTitles('/unread'));
    assertSame(['Форум', 'Вход'], crumbsTitles('/login'));
    assertSame(['Форум', 'Модерация', 'Лог'], crumbsTitles('/moderation/log'));
    assertSame('/moderation', Breadcrumbs::build('/moderation/log')[1]['url']);
});

test('крошки: админка — свой корень и список перед формой', function () {
    seedForum();
    $crumbs = Breadcrumbs::build('/admin/sections/new');

    assertSame(['Панель администрации', 'Разделы', 'Новый раздел'], array_column($crumbs, 'title'));
    assertSame('/admin', $crumbs[0]['url']);
    assertSame('/admin/sections', $crumbs[1]['url']);
    assertSame(['Панель администрации', 'Категории', 'Новая категория'], crumbsTitles('/admin/categories/new'));
    assertSame(['Панель администрации', 'Роли и права', 'Редактирование'], crumbsTitles('/admin/roles/3/edit'));
});

test('крошки: неизвестный адрес и удалённая сущность — пусто', function () {
    seedForum();
    assertSame([], Breadcrumbs::build('/no-such-page'));
    assertSame([], Breadcrumbs::build('/section/99'));
    assertSame([], Breadcrumbs::build('/topic/99'));
});

test('крошки: каркас отдаёт их вместе с данными шапки', function () {
    seedForum();
    crumbsGo('/section/1');

    $data = Layout::data();
    assertSame(['Форум', 'S1'], array_column($data['layoutBreadcrumbs'], 'title'));
});

test('крошки: рисуются в шапке, а не в содержимом страницы', function () {
    seedForum();
    $topic = crumbsSeedTopic('Тема в шапке');
    $id    = (int)$topic['id'];
    crumbsGo('/topic/' . $id);

    $result = Post::page($id, 1);
    $html   = View::render('topic/show', [
        'title'          => $topic['title'],
        'topic'          => $topic,
        'section'        => Section::find(2),
        'leadPost'       => Post::first($id),
        'posts'          => $result['items'],
        'pagination'     => $result,
        'views'          => 0,
        'users'          => User::mapFor([10]),
        'moveCategories' => [],
        'moveSections'   => [],
        'canonical'      => '/topic/' . $id,
        'landing'        => false,
        'anchorPost'     => 0,
    ]);

    assertSame(1, substr_count($html, 'aria-label="Хлебные крошки"'), 'блок крошек должен быть один');
    $header = substr($html, 0, (int)strpos($html, '</header>'));
    assertTrue(str_contains($header, 'aria-label="Хлебные крошки"'), 'крошки должны быть внутри header');
    assertTrue(str_contains($header, 'Тема в шапке'), 'в крошках нет названия темы');
});

test('крошки: шаблоны страниц не рисуют их вручную', function () {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(APP_PATH . '/Views', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($files as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') continue;
        if (str_contains($file->getPathname(), '/partials/')) continue;
        assertFalse(
            str_contains((string)file_get_contents($file->getPathname()), 'class="breadcrumbs"'),
            'ручные крошки остались в ' . $file->getFilename()
        );
    }
});

test('крошки: корзина модерации', function () {
    seedForum();
    assertSame(['Форум', 'Модерация', 'Корзина'], crumbsTitles('/moderation/trash'));
    $crumbs = Breadcrumbs::build('/moderation/trash');
    assertSame('/moderation', $crumbs[1]['url']);
    assertSame(null, $crumbs[2]['url'], 'текущая страница не ссылка');
});

test('крошки: история правок продолжает цепочку темы', function () {
    seedForum();
    $id = (int)crumbsSeedTopic('Тема')['id'];
    assertSame(['Форум', 'S2', 'Тема', 'История правок'], crumbsTitles('/topic/' . $id . '/post/1/history'));
});

test('крошки: резервное копирование в админке', function () {
    seedForum();
    $crumbs = Breadcrumbs::build('/admin/backup');
    assertSame(['Панель администрации', 'Резервное копирование'], array_column($crumbs, 'title'));
    assertSame('/admin', $crumbs[0]['url']);
    assertSame(null, $crumbs[1]['url']);
});

test('крошки: вложения в админке', function () {
    seedForum();
    $crumbs = Breadcrumbs::build('/admin/attachments');
    assertSame(['Панель администрации', 'Вложения'], array_column($crumbs, 'title'));
    assertSame('/admin', $crumbs[0]['url']);
    assertSame(null, $crumbs[1]['url'], 'текущая страница не ссылка');
});