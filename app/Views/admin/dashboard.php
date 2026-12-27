<?php
/**
 * Главная панели администрации: «CPU сегодня» и «Кэш и HTTP», ниже —
 * по отдельному блоку на каждую категорию настроек. Все категории
 * и их разделы видны сразу, без переключения вкладок.
 *
 * Разделы внутри категорий — ссылки на существующие страницы админки,
 * отфильтрованные по правам текущего администратора.
 *
 * @var array $cpu сводка Profiler::today()
 */
$percent    = (float)($cpu['percent'] ?? 0);
$meterClass = $percent >= 90 ? 'is-danger' : ($percent >= 70 ? 'is-warn' : '');
$sqlSeen    = (int)($cpu['sql_requests'] ?? 0);

/**
 * Категории и их разделы: адрес, подпись, описание, иконка, право доступа.
 * «Конфигурация» пока пуста — разделы появятся вместе с настройками системы.
 * «Диспетчер задач» доступен с правом admin.access (как и вся панель).
 */
$categories = [
    'config' => [
        'title'    => 'Конфигурация',
        'sections' => [],
    ],
    'forum' => [
        'title'    => 'Форум',
        'sections' => [
            ['url' => '/admin/categories', 'title' => 'Категории', 'icon' => 'fa-folder-tree', 'can' => 'admin.structure',
             'description' => 'Группы разделов форума: названия, описания и порядок.'],
            ['url' => '/admin/sections', 'title' => 'Разделы', 'icon' => 'fa-folder', 'can' => 'admin.structure',
             'description' => 'Разделы внутри категорий: создание, правка и порядок.'],
            ['url' => '/admin/content', 'title' => 'Темы', 'icon' => 'fa-comments', 'can' => 'admin.content',
             'description' => 'Поведение тем и сообщений: горячие темы и их параметры.'],
            ['url' => '/admin/posts', 'title' => 'Сообщения', 'icon' => 'fa-message', 'can' => 'admin.content',
             'description' => 'Максимальный размер сообщения и время для редактирования.'],
            ['url' => '/admin/attachments', 'title' => 'Вложения', 'icon' => 'fa-paperclip', 'can' => 'admin.content',
             'description' => 'Загрузка файлов: лимиты и форматы, миниатюры и размеры изображений.'],
            ['url' => '/admin/polls', 'title' => 'Опросы', 'icon' => 'fa-square-poll-vertical', 'can' => 'admin.content',
             'description' => 'Включение опросов, число вариантов, длина вопроса и ответов, сроки голосования.'],
            ['url' => '/admin/reactions', 'title' => 'Реакции', 'icon' => 'fa-face-smile', 'can' => 'admin.content',
             'description' => 'Включение реакций, лимиты и форматы картинок, каталог и личные реакции пользователей.'],
        ],
    ],
    'users' => [
        'title'    => 'Пользователи',
        'sections' => [
            ['url' => '/admin/users', 'title' => 'Пользователи', 'icon' => 'fa-users', 'can' => 'admin.users',
             'description' => 'Аккаунты: роли, блокировка, активация и удаление.'],
            ['url' => '/admin/registration', 'title' => 'Регистрация', 'icon' => 'fa-user-plus', 'can' => 'admin.users',
             'description' => 'Метод регистрации (с активацией или без), запрещённые почтовые домены и параметры имени/пароля.'],
            ['url' => '/admin/roles', 'title' => 'Роли и права', 'icon' => 'fa-shield-halved', 'can' => 'admin.roles',
             'description' => 'Роли и наборы прав: что разрешено пользователям форума.'],
        ],
    ],
    'maintenance' => [
        'title'    => 'Обслуживание',
        'sections' => [
            ['url' => '/admin/mail', 'title' => 'Почтовый сервер', 'icon' => 'fa-envelope', 'can' => 'admin.mail',
             'description' => 'SMTP для писем активации и восстановления, тестовая отправка.'],
            ['url' => '/admin/cron', 'title' => 'Диспетчер задач', 'icon' => 'fa-list-check', 'can' => 'admin.access',
             'description' => 'Очередь задач, расписание проходов и ручной запуск псевдо-cron.'],
            ['url' => '/admin/backup', 'title' => 'Резервное копирование', 'icon' => 'fa-database', 'can' => 'admin.access',
             'description' => 'Включение бэкапов, период и число копий, состав данных, ручной запуск.'],
        ],
    ],
];
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Сводка</h1>
</div>

<div class="admin-cols">
    <section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
        <h2 class="font-medium text-sm/5 text-black/75 px-4 pt-4">CPU сегодня</h2>
        <div class="px-4 pt-2">
            <div class="cpu-meter">
                <div class="cpu-meter__fill <?= $meterClass ?>" style="width: <?= max(0, min(100, $percent)) ?>%"></div>
            </div>
            <p class="text-xs/5 text-black/50">
                <?= number_format((float)($cpu['cpu_minutes'] ?? 0), 1) ?> /
                <?= (int)($cpu['limit_minutes'] ?? 0) ?> мин
                · запросов: <?= (int)($cpu['requests'] ?? 0) ?>
            </p>
        </div>
        <table class="admin-table">
            <tr><td>avg CPU</td><td><?= number_format((float)($cpu['avg_ms'] ?? 0), 1) ?> мс</td></tr>
            <tr><td>max CPU</td><td><?= number_format((float)($cpu['max_ms'] ?? 0), 1) ?> мс</td></tr>
            <tr><td>ожидание (wall−cpu)</td><td><?= number_format((float)($cpu['wait_ms'] ?? 0), 1) ?> мс</td></tr>
            <tr><td>SQL-запросов на запрос</td><td><?= number_format((float)($cpu['sql_avg_queries'] ?? 0), 1) ?></td></tr>
            <tr><td>SQL время на запрос</td><td><?= number_format((float)($cpu['sql_avg_ms'] ?? 0), 1) ?> мс</td></tr>
            <tr><td>максимум SQL-запросов</td><td><?= (int)($cpu['sql_max_queries'] ?? 0) ?></td></tr>
            <tr><td>кэш-драйвер</td><td><code><?= e((string)($cpu['driver'] ?? '')) ?></code></td></tr>
        </table>
        <p class="text-xs/5 text-black/50 px-4 pt-4">
            <?php if ($sqlSeen > 0): ?>
                SQL-метрики посчитаны по <?= $sqlSeen ?> запросам (быстрые пишутся выборкой 1 из 10 с весом 10, медленные — все).
            <?php else: ?>
                SQL-метрики появятся после первых запросов, записанных обновлённым профайлером.
            <?php endif; ?>
        </p>
        <?php if (($cpu['driver'] ?? '') !== 'apcu'): ?>
            <p class="text-xs/5 text-black/50 p-4">Рекомендуется APCu: меньше файловых операций и быстрее общий кэш.</p>
        <?php endif; ?>
    </section>

    <section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
        <h2 class="font-medium text-sm/5 text-black/75 px-4 pt-4">Кэш и HTTP</h2>
        <table class="admin-table">
            <tr>
                <td>Cache hit-ratio</td>
                <td><?= number_format((float)($cpu['cache_hit_percent'] ?? 0), 1) ?>%</td>
            </tr>
            <tr>
                <td>Cache hits / misses</td>
                <td><?= (int)($cpu['cache_hits'] ?? 0) ?> / <?= (int)($cpu['cache_misses'] ?? 0) ?></td>
            </tr>
            <tr>
                <td>Micro-cache hit-ratio</td>
                <td><?= number_format((float)($cpu['http_hit_percent'] ?? 0), 1) ?>%</td>
            </tr>
            <tr>
                <td>Micro-cache hits / misses</td>
                <td><?= (int)($cpu['http_hits'] ?? 0) ?> / <?= (int)($cpu['http_misses'] ?? 0) ?></td>
            </tr>
            <tr>
                <td>304 Not Modified</td>
                <td><?= (int)($cpu['not_modified'] ?? 0) ?></td>
            </tr>
        </table>
        <p class="text-xs/5 text-black/50 p-4">Счётчики агрегируются из CPU-лога за сегодня; попадание micro-cache не запускает диспетчеризацию.</p>
    </section>
</div>

<?php foreach ($categories as $key => $category):
    $sections = array_values(array_filter(
        $category['sections'],
        static fn (array $section): bool => can($section['can'])
    ));
?>
    <section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden mt-4" data-admin-category="<?= e($key) ?>">
        <h2 class="bg-zinc-50 border-b border-zinc-200 font-medium text-sm/5 text-black/75 p-4"><?= e($category['title']) ?></h2>
        <div class="p-4">
            <?php if ($sections === []): ?>
                <p class="text-xs/5 text-black/50">
                    <?= $category['sections'] === []
                        ? 'Разделов настройки пока нет — они появятся здесь.'
                        : 'Нет разделов, доступных с вашими правами.' ?>
                </p>
            <?php else: ?>
                <div class="grid grid-cols-3 gap-4">
                    <?php foreach ($sections as $section): ?>
                        <a class="flex items-start gap-4 p-4 border border-zinc-200 rounded-lg bg-white hover:border-yellow-500 hover:bg-yellow-500/5" href="<?= url($section['url']) ?>">
                            <span class="flex shrink items-center justify-center min-w-10 min-h-10 rounded-full bg-zinc-100 text-black/75 text-xs/5"><i class="fa-solid <?= e($section['icon']) ?>" aria-hidden="true"></i></span>
                            <span class="flex flex-col">
                                <span class="text-sm/5 text-black/75 font-medium"><?= e($section['title']) ?></span>
                                <span class="text-xs/5 text-black/50"><?= e($section['description']) ?></span>
                            </span>
                            <i class="fa-solid fa-chevron-right text-xs/5 self-center text-black/50" aria-hidden="true"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endforeach; ?>