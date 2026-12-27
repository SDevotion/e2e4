<?php
declare(strict_types=1);

namespace App\ViewModels;

use App\Core\Request;
use App\Models\Section;
use App\Models\Topic;
use App\Models\User;

/**
 * Хлебные крошки: цепочка собирается автоматически по текущему адресу.
 * Шаблоны страниц их не рисуют — блок живёт в шапке (partials/header.php;
 * каркас один на форум и админку — layouts/main.php).
 *
 * Крошка — ['title' => название, 'url' => путь|null]; у последней url = null
 * (текущая страница, не ссылка). Пустой массив — блока нет: неизвестный адрес
 * и страницы ошибок.
 *
 * Главные страницы тоже показывают крошки: одна крошка-текущая страница
 * («Форум» на /, «Панель администрации» на /admin). Она не ссылка — как и
 * последний пункт любой цепочки.
 *
 * Как и Layout, крошки не имеют права ронять страницу: при любом сбое
 * хранилища отдаём [] и пишем в error_log.
 */
final class Breadcrumbs
{
    /** Статичные страницы: путь => цепочка после корня, пары [название, путь]. */
    private const PAGES = [
        '/login'                => [['Вход', null]],
        '/register'             => [['Регистрация', null]],
        '/forgot-password'      => [['Восстановление пароля', null]],
        '/activate'             => [['Активация аккаунта', null]],
        '/profile'              => [['Профиль', null]],
        '/unread'               => [['Непрочитанные', null]],
        '/scheduled'            => [['Отложенные публикации', null]],
        '/moderation'           => [['Модерация', null]],
        '/moderation/log'       => [['Модерация', '/moderation'], ['Лог', null]],
        '/moderation/scheduled' => [['Модерация', '/moderation'], ['Отложенные публикации', null]],
        '/moderation/trash'     => [['Модерация', '/moderation'], ['Корзина', null]],
        '/reactions'            => [['Мои реакции', null]],
        '/reactions/new'        => [['Мои реакции', '/reactions'], ['Новая реакция', null]],
        '/admin/users'          => [['Пользователи', null]],
        '/admin/registration'   => [['Регистрация', null]],
        '/admin/registration/domains' => [['Регистрация', '/admin/registration'], ['Запрещённые домены', null]],
        '/admin/registration/params' => [['Регистрация', '/admin/registration'], ['Параметры регистрации', null]],
        '/admin/content'        => [['Темы', null]],
        '/admin/posts'          => [['Сообщения', null]],
        '/admin/attachments'    => [['Вложения', null]],
        '/admin/polls'          => [['Опросы', null]],
        '/admin/reactions'      => [['Реакции', null]],
        '/admin/reactions/personal' => [['Реакции', '/admin/reactions'], ['Личные реакции', null]],
        '/admin/mail'           => [['Почтовый сервер', null]],
        '/admin/cron'           => [['Диспетчер задач', null]],
        '/admin/backup'         => [['Резервное копирование', null]],
        '/admin/roles'          => [['Роли и права', null]],
        '/admin/roles/new'      => [['Роли и права', '/admin/roles'], ['Новая роль', null]],
        '/admin/categories'     => [['Категории', null]],
        '/admin/categories/new' => [['Категории', '/admin/categories'], ['Новая категория', null]],
        '/admin/sections'       => [['Разделы', null]],
        '/admin/sections/new'   => [['Разделы', '/admin/sections'], ['Новый раздел', null]],
    ];

    /** Списки админки: сегмент адреса => название для цепочки «список → форма». */
    private const ADMIN_LISTS = [
        'roles'      => 'Роли и права',
        'categories' => 'Категории',
        'sections'   => 'Разделы',
        'reactions'  => 'Реакции',
    ];

    /** @return array<int, array{title: string, url: string|null}> */
    public static function build(?string $path = null): array
    {
        try {
            return self::trail($path ?? Request::path());
        } catch (\Throwable $e) {
            error_log('[Breadcrumbs] цепочка не собрана: ' . $e->getMessage());
            return [];
        }
    }

    private static function trail(string $path): array
    {
        // Главные: одна крошка — текущая страница (без ссылки).
        if ($path === '/')      return [self::crumb('Форум', null)];
        if ($path === '/admin') return [self::crumb('Панель администрации', null)];

        $admin = str_starts_with($path, '/admin/');
        $root  = self::crumb($admin ? 'Панель администрации' : 'Форум', $admin ? '/admin' : '/');

        if (isset(self::PAGES[$path])) {
            $chain = [$root];
            foreach (self::PAGES[$path] as [$title, $url]) $chain[] = self::crumb($title, $url);
            return self::current($chain);
        }

        return self::current(self::dynamic($path, $root));
    }

    /** Адреса с id: раздел, тема, сообщение, опрос, профиль, жалоба, формы админки. */
    private static function dynamic(string $path, array $root): array
    {
        // /section/{id} и /section/{id}/new-topic
        if (preg_match('#^/section/(\d+)(/new-topic)?$#', $path, $m) === 1) {
            $chain = self::section((int)$m[1]);
            if ($chain !== [] && isset($m[2])) $chain[] = self::crumb('Новая тема', null);
            return $chain;
        }

        // /topic/{id}
        if (preg_match('#^/topic/(\d+)$#', $path, $m) === 1) {
            return self::topic((int)$m[1]);
        }

        // Правка сообщения и жалобы: продолжают цепочку темы
        if (preg_match('#^/topic/(\d+)/post/\d+/edit$#', $path, $m) === 1) {
            return self::append(self::topic((int)$m[1]), 'Редактирование сообщения');
        }
        // История правок сообщения: продолжает цепочку темы
        if (preg_match('#^/topic/(\d+)/post/\d+/history$#', $path, $m) === 1) {
            return self::append(self::topic((int)$m[1]), 'История правок');
        }
        // Опрос темы: добавление и правка продолжают цепочку темы
        if (preg_match('#^/topic/(\d+)/poll/(new|edit)$#', $path, $m) === 1) {
            return self::append(self::topic((int)$m[1]), $m[2] === 'new' ? 'Новый опрос' : 'Редактирование опроса');
        }
        if (preg_match('#^/report/topic/(\d+)$#', $path, $m) === 1) {
            return self::append(self::topic((int)$m[1]), 'Жалоба');
        }
        if (preg_match('#^/report/post/(\d+)/\d+$#', $path, $m) === 1) {
            return self::append(self::topic((int)$m[1]), 'Жалоба');
        }

        // /scheduled/{id}/edit — правка отложенной публикации продолжает цепочку списка
        if (preg_match('#^/scheduled/\d+/edit$#', $path) === 1) {
            return [$root, self::crumb('Отложенные публикации', '/scheduled'), self::crumb('Редактирование', null)];
        }

        // /reactions/{id}/edit — правка личной реакции продолжает цепочку списка
        if (preg_match('#^/reactions/\d+/edit$#', $path) === 1) {
            return [$root, self::crumb('Мои реакции', '/reactions'), self::crumb('Редактирование', null)];
        }

        // /user/{id} и /report/user/{id}
        if (preg_match('#^/(?:report/)?user/(\d+)$#', $path, $m) === 1) {
            $user = User::find((int)$m[1]);
            if ($user === null) return [];
            $chain = [$root, self::crumb((string)$user['username'], '/user/' . (int)$m[1])];
            return str_starts_with($path, '/report/') ? self::append($chain, 'Жалоба') : $chain;
        }

        // Ссылки из писем: токен в крошки не попадает
        if (preg_match('#^/reset-password/[^/]+$#', $path) === 1) {
            return [$root, self::crumb('Восстановление пароля', '/forgot-password'), self::crumb('Новый пароль', null)];
        }
        if (preg_match('#^/activate/[^/]+$#', $path) === 1) {
            return [$root, self::crumb('Активация аккаунта', null)];
        }

        // /admin/{roles|categories|sections|reactions}/{id}/edit
        if (preg_match('#^/admin/(roles|categories|sections|reactions)/\d+/edit$#', $path, $m) === 1) {
            return [$root, self::crumb(self::ADMIN_LISTS[$m[1]], '/admin/' . $m[1]), self::crumb('Редактирование', null)];
        }

        return [];
    }

    /** Форум → раздел; [] если раздел не найден. */
    private static function section(int $id): array
    {
        $section = Section::find($id);
        if ($section === null) return [];
        return [self::crumb('Форум', '/'), self::crumb((string)$section['title'], '/section/' . $id)];
    }

    /** Форум → раздел → тема; [] если тема или её раздел не найдены. */
    private static function topic(int $id): array
    {
        $topic = Topic::find($id);
        if ($topic === null) return [];

        $chain = self::section((int)$topic['section_id']);
        if ($chain === []) return [];

        $chain[] = self::crumb((string)$topic['title'], '/topic/' . $id);
        return $chain;
    }

    private static function append(array $chain, string $title): array
    {
        if ($chain !== []) $chain[] = self::crumb($title, null);
        return $chain;
    }

    /** @return array{title: string, url: string|null} */
    private static function crumb(string $title, ?string $url): array
    {
        return ['title' => $title, 'url' => $url];
    }

    /** Последняя крошка — текущая страница: ссылки у неё нет. */
    private static function current(array $crumbs): array
    {
        if ($crumbs !== []) $crumbs[count($crumbs) - 1]['url'] = null;
        return $crumbs;
    }
}