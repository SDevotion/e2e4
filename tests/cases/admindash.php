<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Cron;
use App\Core\Db;
use App\Core\Gate;
use App\Core\Profiler;
use App\Core\Queue;
use App\Core\Router;
use App\Core\Session;
use App\Core\View;
use App\Models\User;
use App\ViewModels\Breadcrumbs;

/**
 * Главная панели администрации и «Диспетчер задач» (/admin/cron).
 * Рендер как в контроллерах, но без HTTP: сессия админа подставляется вручную.
 * Этап 2A: роль создаётся прямо в таблице roles (напрямую SQL).
 */

/** Вход под ролью admin с заданным набором прав (роль создаётся с нуля). */
function adminDashLogin(array $permissions): array
{
    Db::run(
        'INSERT INTO roles(name, label, position, is_system, permissions) VALUES(?, ?, ?, ?, ?)',
        ['admin', 'Администратор', 3, 1,
         json_encode($permissions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
    );
    Gate::flush();

    $user = User::create('root', 'root@example.com', 'secret123');
    User::setRole((int)$user['id'], 'admin');
    $user = User::find((int)$user['id']);

    // Per-request мемоизация Auth переживает resetState между тестами.
    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
    setStatic(Auth::class, 'resolved', false);

    Session::start();
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['auth_stamp'] = (int)$user['password_changed_at'];
    $_SESSION['_token']     = 'test-token';

    return $user;
}

function adminDashRender(string $path, string $template, array $data): string
{
    $_SERVER['REQUEST_URI'] = $path;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    return View::render($template, $data);
}

function adminDashHtml(): string
{
    return adminDashRender('/admin', 'admin/dashboard', [
        'title' => 'Сводка',
        'cpu'   => Profiler::today(),
    ]);
}

function adminCronHtml(): string
{
    return adminDashRender('/admin/cron', 'admin/cron', [
        'title'      => 'Диспетчер задач',
        'queue'      => Queue::stats(),
        'cron'       => Cron::status(),
        'backupLast' => 0,
    ]);
}

test('админ-панель: на главной только CPU, кэш и категории настроек', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    $html = adminDashHtml();

    assertTrue(str_contains($html, 'CPU сегодня'), 'нет блока CPU');
    assertTrue(str_contains($html, 'Кэш и HTTP'), 'нет блока кэша');
    assertTrue(str_contains($html, 'data-admin-category'), 'нет блоков категорий');

    foreach (['stats-grid', 'Последние пользователи', 'Последние темы', 'Очередь фоновых задач', 'Планировщик (cron)', '/admin/cron/queue/run'] as $gone) {
        assertFalse(str_contains($html, $gone), 'на главной остался блок: ' . $gone);
    }
});

test('админ-панель: четыре отдельных блока категорий, все разделы видны сразу', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    $html = adminDashHtml();

    assertSame(4, substr_count($html, 'data-admin-category='), 'каждая категория — отдельный блок');
    foreach (['config' => 'Конфигурация', 'forum' => 'Форум', 'users' => 'Пользователи', 'maintenance' => 'Обслуживание'] as $key => $title) {
        assertTrue(str_contains($html, 'data-admin-category="' . $key . '"'), 'нет блока категории ' . $key);
        assertTrue(str_contains($html, $title), 'нет названия категории ' . $key);
    }

    foreach (['/admin/categories', '/admin/sections', '/admin/content', '/admin/posts', '/admin/users', '/admin/registration', '/admin/roles', '/admin/mail', '/admin/cron'] as $path) {
        assertTrue(str_contains($html, 'href="' . url($path) . '"'), 'нет ссылки раздела ' . $path);
    }

    assertTrue(str_contains($html, 'Разделов настройки пока нет'), 'категория «Конфигурация» должна быть пустой');
    assertFalse(str_contains($html, 'data-admin-tab'), 'вкладок-переключателей больше нет');
    assertFalse(str_contains($html, 'role="tablist"'), 'разметка вкладок должна быть удалена');
});

test('админ-панель: разделы скрыты без прав, обслуживание доступно всегда', function () {
    seedForum();
    adminDashLogin(array_merge(Gate::emptyPermissions(), ['admin.access' => true, 'admin.mail' => true]));
    $html = adminDashHtml();

    assertTrue(str_contains($html, 'href="' . url('/admin/mail') . '"'), 'почта разрешена');
    assertTrue(str_contains($html, 'href="' . url('/admin/cron') . '"'), 'диспетчер задач доступен с admin.access');
    foreach (['/admin/categories', '/admin/sections', '/admin/content', '/admin/posts', '/admin/users', '/admin/registration', '/admin/roles'] as $path) {
        assertFalse(str_contains($html, 'href="' . url($path) . '"'), 'раздел без права виден: ' . $path);
    }
    assertTrue(str_contains($html, 'Нет разделов, доступных с вашими правами'), 'нет заглушки пустой категории');
});

test('диспетчер задач: очередь, планировщик и ручной запуск групп', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    Queue::enqueue('topic.purge', ['trash' => 'trash/admin_probe', 'topic_id' => 1]);
    $html = adminCronHtml();

    assertTrue(str_contains($html, 'Диспетчер задач'), 'нет заголовка страницы');
    assertTrue(str_contains($html, 'Очередь фоновых задач'), 'нет блока очереди');
    assertTrue(str_contains($html, 'topic.purge'), 'нет разбивки очереди по типам');
    assertTrue(str_contains($html, 'Планировщик (cron)'), 'нет блока планировщика');
    assertTrue(str_contains($html, 'action="' . url('/admin/cron/queue/run') . '"'), 'нет формы запуска очереди');
    assertTrue(str_contains($html, 'action="' . url('/admin/cron/maintenance/run') . '"'), 'нет формы запуска обслуживания');
    assertTrue(str_contains($html, 'Запустить сейчас'), 'нет кнопки запуска');
    assertTrue(str_contains($html, 'name="_token"'), 'нет CSRF-токена в форме запуска');
    assertTrue(str_contains($html, 'Резервная копия хранилища'), 'нет строки о бэкапе');
    assertFalse(str_contains($html, 'CPU сегодня'), 'CPU остаётся на главной панели');
});

test('диспетчер задач: маршрут GET /admin/cron и крошки', function () {
    seedForum();
    $router = new Router();
    require APP_PATH . '/routes.php';
    $route = $router->resolve('GET', '/admin/cron');
    assertTrue($route !== null, 'маршрут не найден');
    assertSame('Admin/CronController@index', $route['handler']);

    $crumbs = Breadcrumbs::build('/admin/cron');
    assertSame(['Панель администрации', 'Диспетчер задач'], array_column($crumbs, 'title'));
    assertSame('/admin', $crumbs[0]['url']);
    assertSame(null, $crumbs[1]['url']);
    assertSame(['Панель администрации', 'Темы'], array_column(Breadcrumbs::build('/admin/content'), 'title'));
});

test('админ-панель: сайдбар удалён, контент на всю ширину', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    $html = adminCronHtml();

    assertFalse(is_file(APP_PATH . '/Views/partials/admin/sidebar.php'), 'файл админ-сайдбара должен быть удалён');
    assertFalse(str_contains($html, 'admin__link'), 'ссылки старого админ-меню не должны рендериться');
    assertFalse(str_contains($html, 'col-span-3'), 'админ-контент не должен сидеть в сетке с сайдбаром');
    assertFalse(str_contains($html, 'aria-label="Обслуживание"'), 'группы старого меню не должны рендериться');
    assertTrue(str_contains($html, '<main>'), 'контент должен быть в main на всю ширину');
    assertTrue(str_contains($html, 'Диспетчер задач'), 'содержимое страницы на месте');

    // Публичный сайдбар форума не задет.
    $feed = \App\Models\Feed::page(1);
    $public = adminDashRender('/', 'home/index', [
        'title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed,
        'reads' => [], 'readsBaseline' => 0,
    ]);
    assertTrue(str_contains($public, 'data-current-category'), 'публичный сайдбар должен остаться');
});

test('админ-панель: категории — серверная разметка, без вкладок и отдельных ассетов', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    $html = adminDashHtml();

    // Все категории — обычная серверная разметка, скрывать/переключать нечего.
    assertSame(4, substr_count($html, 'data-admin-category='), 'все четыре категории должны быть в разметке сразу');
    assertFalse(str_contains($html, 'data-admin-tablist'), 'списка вкладок быть не должно');
    assertFalse(str_contains($html, 'role="tablist"'), 'разметки вкладок быть не должно');

    // Отдельные админ-ассеты удалены: стили на Tailwind, JS не нужен.
    assertFalse(is_file(BASE_PATH . '/public/assets/css/admin.css'), 'admin.css должен быть удалён');
    assertFalse(is_file(BASE_PATH . '/public/assets/js/admin.js'), 'admin.js должен быть удалён');
    assertFalse(str_contains($html, 'assets/css/admin.css'), 'admin.css не должен подключаться');
    assertFalse(str_contains($html, 'assets/js/admin.js'), 'admin.js не должен подключаться');
});