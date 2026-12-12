<?php
/**
 * Главная панели администрации: «CPU сегодня» и «Кэш и HTTP», ниже —
 * один блок на всю ширину с четырьмя категориями настроек.
 *
 * Категории — вкладки (assets/js/admin.js): без JS список вкладок скрыт,
 * все панели видны одна под другой с заголовками; с JS активна одна панель,
 * выбор запоминается (localStorage + hash) и переживает возврат из раздела.
 * Разделы внутри категорий — ссылки на существующие страницы админки.
 *
 * @var array $cpu сводка Profiler::today()
 */
$percent    = (float)($cpu['percent'] ?? 0);
$meterClass = $percent >= 90 ? 'is-danger' : ($percent >= 70 ? 'is-warn' : '');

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
        ],
    ],
    'users' => [
        'title'    => 'Пользователи',
        'sections' => [
            ['url' => '/admin/users', 'title' => 'Пользователи', 'icon' => 'fa-users', 'can' => 'admin.users',
             'description' => 'Аккаунты: роли, блокировка, активация и удаление.'],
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
            <tr><td>кэш-драйвер</td><td><code><?= e((string)($cpu['driver'] ?? '')) ?></code></td></tr>
        </table>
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

<section class="admin-cats flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden" data-admin-tabs>
    <div class="admin-tabs" role="tablist" aria-label="Категории настроек" data-admin-tablist hidden>
        <?php foreach ($categories as $key => $category): ?>
            <button type="button" class="admin-tabs__btn" role="tab" id="admin-tab-<?= e($key) ?>"
                    data-admin-tab="<?= e($key) ?>" aria-controls="admin-panel-<?= e($key) ?>"
                    aria-selected="false" tabindex="-1"><?= e($category['title']) ?></button>
        <?php endforeach; ?>
    </div>

    <?php foreach ($categories as $key => $category):
        $sections = array_values(array_filter(
            $category['sections'],
            static fn (array $section): bool => can($section['can'])
        ));
    ?>
        <div class="admin-tabpanel" role="tabpanel" id="admin-panel-<?= e($key) ?>"
             data-admin-panel="<?= e($key) ?>" aria-labelledby="admin-tab-<?= e($key) ?>">
            <h2 class="admin-tabpanel__title" data-admin-panel-title><?= e($category['title']) ?></h2>
            <?php if ($sections === []): ?>
                <p class="text-xs/5 text-black/50">
                    <?= $category['sections'] === []
                        ? 'Разделов настройки пока нет — они появятся здесь.'
                        : 'Нет разделов, доступных с вашими правами.' ?>
                </p>
            <?php else: ?>
                <div class="admin-navgrid">
                    <?php foreach ($sections as $section): ?>
                        <a class="admin-navcard" href="<?= url($section['url']) ?>">
                            <span class="admin-navcard__icon"><i class="fa-solid <?= e($section['icon']) ?>" aria-hidden="true"></i></span>
                            <span class="admin-navcard__body">
                                <span class="admin-navcard__title"><?= e($section['title']) ?></span>
                                <span class="admin-navcard__text"><?= e($section['description']) ?></span>
                            </span>
                            <i class="fa-solid fa-chevron-right admin-navcard__arrow" aria-hidden="true"></i>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>