<?php
declare(strict_types=1);

/**
 * Реестр прав — каталог возможностей форума.
 * Каждое право проверяется в конкретном месте кода (can / requirePermission / can_for).
 * Наборы прав ролей хранятся в БД (storage/roles.json) и редактируются в админке.
 *
 * type: 'bool'  — да/нет (чекбокс)
 *       'level' — нет/свои/все (селект), уровни в Gate::LEVELS
 */
return [
    'topic.create' => [
        'group' => 'forum', 'type' => 'bool',
        'label' => 'Создание тем',
        'description' => 'Создавать новые темы. Работает только при включённом «Создание сообщений».',
    ],
    'post.create' => [
        'group' => 'forum', 'type' => 'bool',
        'label' => 'Создание сообщений',
        'description' => 'Отвечать в темах. Если выключено — создание тем тоже недоступно.',
    ],
    'post.edit' => [
        'group' => 'forum', 'type' => 'level',
        'label' => 'Редактирование сообщений',
        'description' => 'Какие сообщения можно редактировать: никакие, только свои или все.',
    ],
    'post.delete' => [
        'group' => 'forum', 'type' => 'level',
        'label' => 'Удаление сообщений',
        'description' => 'Какие сообщения можно удалять. Первое сообщение темы удалить нельзя.',
    ],
    'topic.delete' => [
        'group' => 'forum', 'type' => 'level',
        'label' => 'Удаление тем',
        'description' => 'Удалять темы целиком вместе со всеми сообщениями и файлами. Действие необратимо.',
    ],
    'topic.pin' => [
        'group' => 'forum', 'type' => 'bool',
        'label' => 'Закрепление тем',
        'description' => 'Закреплять и откреплять темы в разделе.',
    ],
    'topic.close' => [
        'group' => 'forum', 'type' => 'bool',
        'label' => 'Закрытие тем',
        'description' => 'Закрывать и открывать темы для новых ответов.',
    ],
    'topic.move' => [
        'group' => 'forum', 'type' => 'bool',
        'label' => 'Перемещение тем',
        'description' => 'Переносить темы между разделами.',
    ],
    'admin.access' => [
        'group' => 'admin', 'type' => 'bool',
        'label' => 'Доступ в админку',
        'description' => 'Вход в панель управления.',
    ],
    'admin.users' => [
        'group' => 'admin', 'type' => 'bool',
        'label' => 'Управление пользователями',
        'description' => 'Список пользователей, смена ролей, блокировка.',
    ],
    'admin.roles' => [
        'group' => 'admin', 'type' => 'bool',
        'label' => 'Управление ролями',
        'description' => 'Создание, редактирование, удаление ролей и настройка их прав.',
    ],
    'admin.structure' => [
        'group' => 'admin', 'type' => 'bool',
        'label' => 'Структура форума',
        'description' => 'Управление категориями и разделами.',
    ],
    'admin.mail' => [
        'group' => 'admin', 'type' => 'bool',
        'label' => 'Настройки почты',
        'description' => 'SMTP-сервер для писем восстановления пароля и тестовая отправка.',
    ],
];