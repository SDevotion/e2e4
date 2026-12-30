<?php
declare(strict_types=1);

/** @var App\Core\Router $router */

$router->get('/', 'HomeController@index');

$router->get('/login',     'AuthController@loginForm');
$router->post('/login',    'AuthController@login');
$router->get('/register',  'AuthController@registerForm');
$router->post('/register', 'AuthController@register');
$router->post('/logout',   'AuthController@logout');

// CSRF-токен для модальных окон входа/регистрации: гостевые страницы кэшируются
// без сессии, поэтому ui.js запрашивает токен лениво при первом открытии окна
$router->get('/auth/csrf', 'AuthController@csrf');

// ---- Активация аккаунта по e-mail ----
$router->get('/activate',         'ActivationController@form');
$router->post('/activate/resend', 'ActivationController@resend');
$router->get('/activate/{token}', 'ActivationController@activate');

// ---- Восстановление пароля ----
$router->get('/forgot-password',        'PasswordResetController@requestForm');
$router->post('/forgot-password',       'PasswordResetController@sendLink');
$router->get('/reset-password/{token}', 'PasswordResetController@resetForm');
$router->post('/reset-password/{token}','PasswordResetController@reset');

// ---- Профиль ----
$router->get('/profile',           'ProfileController@edit');
$router->post('/profile',          'ProfileController@update');
$router->post('/profile/password', 'ProfileController@password');
$router->get('/user/{id}',         'ProfileController@show');

// ---- Жалобы ----
$router->get('/report/topic/{id}',  'ReportController@topicForm');
$router->post('/report/topic/{id}', 'ReportController@topicStore');
$router->get('/report/user/{id}',   'ReportController@userForm');
$router->post('/report/user/{id}',  'ReportController@userStore');
$router->get('/report/post/{topicId}/{postId}',  'ReportController@postForm');
$router->post('/report/post/{topicId}/{postId}', 'ReportController@postStore');

// ---- Панель модерации ----
$router->get('/moderation',                    'ModerationController@index');
$router->get('/moderation/log',                'ModerationController@log');
$router->get('/moderation/scheduled',          'ModerationController@scheduled');
$router->post('/moderation/report/{id}/accept','ModerationController@accept');
$router->post('/moderation/report/{id}/reject','ModerationController@reject');
$router->get('/moderation/trash',            'ModerationController@trash');
$router->post('/moderation/trash/restore',   'ModerationController@restorePost');

// ---- Непрочитанное ----
$router->get('/unread',           'UnreadController@index');
$router->post('/unread/mark-all', 'UnreadController@markAll');

// ---- Отложенные публикации ----
$router->get('/scheduled',               'ScheduledController@index');
$router->get('/scheduled/{id}/edit',     'ScheduledController@edit');
$router->post('/scheduled/{id}/edit',    'ScheduledController@update');
$router->post('/scheduled/{id}/delete',  'ScheduledController@delete');
$router->post('/scheduled/{id}/publish', 'ScheduledController@publishNow');

$router->get('/section/{id}',            'SectionController@show');
$router->get('/section/{id}/new-topic',  'TopicController@create');
$router->post('/section/{id}/new-topic', 'TopicController@store');

// Быстрая публикация темы из блока «Что нового?» на главной и в разделе
$router->post('/new-topic', 'TopicController@storeQuick');

$router->get('/topic/{id}',        'TopicController@show');
// Гостевой бикон просмотра (должен быть ПОСЛЕ /topic/{id}, но путь длиннее — не конфликтует)
$router->get('/topic/{id}/view',   'ViewController@topic');
$router->post('/topic/{id}/reply', 'TopicController@reply');

// ---- Модерация тем ----
$router->post('/topic/{id}/pin',    'TopicController@pin');
$router->post('/topic/{id}/close',  'TopicController@close');
$router->post('/topic/{id}/news',   'TopicController@news');
$router->post('/topic/{id}/move',   'TopicController@move');
$router->post('/topic/{id}/delete', 'TopicController@delete');

// ---- Сообщения ----
$router->get('/topic/{topicId}/post/{postId}/edit',    'PostController@edit');
$router->post('/topic/{topicId}/post/{postId}/edit',   'PostController@update');
$router->post('/topic/{topicId}/post/{postId}/delete', 'PostController@delete');
$router->get('/topic/{topicId}/post/{postId}/history',  'PostController@history');
$router->post('/topic/{topicId}/post/{postId}/rollback','PostController@rollback');

// ---- Опросы ----
$router->get('/topic/{id}/poll/new',     'PollController@create');
$router->post('/topic/{id}/poll/new',    'PollController@store');
$router->post('/topic/{id}/poll/vote',   'PollController@vote');
$router->post('/topic/{id}/poll/revoke', 'PollController@revoke');
$router->get('/topic/{id}/poll/edit',    'PollController@edit');
$router->post('/topic/{id}/poll/edit',   'PollController@update');
$router->post('/topic/{id}/poll/delete', 'PollController@delete');

// ---- Реакции ----
// Тумблер под сообщением (fetch+JSON, без JS — форма с редиректом), раздача
// картинок из закрытого storage и страницы личных реакций пользователя.
$router->post('/topic/{topicId}/post/{postId}/react', 'ReactionController@toggle');
// Состав отметок сообщения для модалки «Реакции» (публичное чтение, JSON).
$router->get('/topic/{topicId}/post/{postId}/reactions', 'ReactionController@details');
$router->get('/reaction/{id}/file',                   'ReactionController@file');
$router->get('/reactions',             'ReactionController@mine');
$router->get('/reactions/new',         'ReactionController@create');
$router->post('/reactions/new',        'ReactionController@store');
$router->get('/reactions/{id}/edit',   'ReactionController@edit');
$router->post('/reactions/{id}/edit',  'ReactionController@update');
$router->post('/reactions/{id}/delete','ReactionController@delete');

// ---- Вложения ----
// Загрузка черновика из модалки (fetch, JSON), удаление, раздача файлов.
// Раздача — только через PHP: storage закрыт .htaccess, право attachment.view.
$router->post('/attachment/upload',        'AttachmentController@upload');
$router->get('/attachment/{id}',           'AttachmentController@file');
$router->get('/attachment/{id}/thumb',     'AttachmentController@thumb');
$router->post('/attachment/{id}/delete',   'AttachmentController@delete');

// ---- Админка ----
$router->get('/admin', 'Admin/DashboardController@index');

$router->get('/admin/users',                'Admin/UserController@index');
$router->post('/admin/users/{id}/role',     'Admin/UserController@role');
$router->post('/admin/users/{id}/block',    'Admin/UserController@block');
$router->post('/admin/users/{id}/activate', 'Admin/UserController@activate');
$router->post('/admin/users/{id}/delete',   'Admin/UserController@delete');

// ---- Админка: регистрация (метод, запрещённые домены и параметры — разные страницы) ----
$router->get('/admin/registration',          'Admin/RegistrationController@index');
$router->post('/admin/registration',         'Admin/RegistrationController@update');
$router->get('/admin/registration/domains',  'Admin/RegistrationController@domains');
$router->post('/admin/registration/domains', 'Admin/RegistrationController@updateDomains');
$router->get('/admin/registration/params',   'Admin/RegistrationController@params');
$router->post('/admin/registration/params',  'Admin/RegistrationController@updateParams');

$router->get('/admin/roles',              'Admin/RoleController@index');
$router->get('/admin/roles/new',          'Admin/RoleController@create');
$router->post('/admin/roles/new',         'Admin/RoleController@store');
$router->get('/admin/roles/{id}/edit',    'Admin/RoleController@edit');
$router->post('/admin/roles/{id}/edit',   'Admin/RoleController@update');
$router->post('/admin/roles/{id}/delete', 'Admin/RoleController@delete');

$router->get('/admin/categories',              'Admin/CategoryController@index');
$router->get('/admin/categories/new',          'Admin/CategoryController@create');
$router->post('/admin/categories/new',         'Admin/CategoryController@store');
$router->get('/admin/categories/{id}/edit',    'Admin/CategoryController@edit');
$router->post('/admin/categories/{id}/edit',   'Admin/CategoryController@update');
$router->post('/admin/categories/{id}/delete', 'Admin/CategoryController@delete');

$router->get('/admin/sections',              'Admin/SectionController@index');
$router->get('/admin/sections/new',          'Admin/SectionController@create');
$router->post('/admin/sections/new',         'Admin/SectionController@store');
$router->get('/admin/sections/{id}/edit',    'Admin/SectionController@edit');
$router->post('/admin/sections/{id}/edit',   'Admin/SectionController@update');
$router->post('/admin/sections/{id}/delete', 'Admin/SectionController@delete');

// ---- Админка: темы (горячие темы) ----
$router->get('/admin/content',  'Admin/ContentController@index');
$router->post('/admin/content', 'Admin/ContentController@update');

// ---- Админка: сообщения (размер и окно редактирования) ----
$router->get('/admin/posts',  'Admin/PostController@index');
$router->post('/admin/posts', 'Admin/PostController@update');

// ---- Админка: вложения (лимиты, форматы, изображения) ----
$router->get('/admin/attachments',  'Admin/AttachmentController@index');
$router->post('/admin/attachments', 'Admin/AttachmentController@update');

// ---- Админка: опросы (включение, лимиты, длительности) ----
$router->get('/admin/polls',  'Admin/PollController@index');
$router->post('/admin/polls', 'Admin/PollController@update');

// ---- Админка: реакции (включение, лимиты, каталог, личные) ----
$router->get('/admin/reactions',                  'Admin/ReactionController@index');
$router->post('/admin/reactions',                 'Admin/ReactionController@update');
$router->post('/admin/reactions/new',             'Admin/ReactionController@store');
$router->get('/admin/reactions/personal',         'Admin/ReactionController@personal');
$router->get('/admin/reactions/{id}/edit',        'Admin/ReactionController@edit');
$router->post('/admin/reactions/{id}/edit',       'Admin/ReactionController@updateRow');
$router->post('/admin/reactions/{id}/visibility', 'Admin/ReactionController@visibility');
$router->post('/admin/reactions/{id}/delete',     'Admin/ReactionController@delete');

// ---- Админка: почтовый сервер ----
$router->get('/admin/mail',       'Admin/MailController@index');
$router->post('/admin/mail',      'Admin/MailController@update');
$router->post('/admin/mail/test', 'Admin/MailController@test');

// ---- Админка: диспетчер задач (очередь, псевдо-cron, ручной запуск групп) ----
$router->get('/admin/cron',            'Admin/CronController@index');
$router->post('/admin/cron/{job}/run', 'Admin/CronController@run');

// ---- Админка: резервное копирование ----
$router->get('/admin/backup',      'Admin/BackupController@index');
$router->post('/admin/backup',     'Admin/BackupController@update');
$router->post('/admin/backup/run', 'Admin/BackupController@runNow');