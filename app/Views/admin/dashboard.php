<div class="stats-grid">
    <div class="card stat-card">
        <div class="stat-card__num"><?= (int)$stats['users'] ?></div>
        <div class="muted">пользователей</div>
    </div>
    <div class="card stat-card">
        <div class="stat-card__num"><?= (int)$stats['categories'] ?></div>
        <div class="muted">категорий</div>
    </div>
    <div class="card stat-card">
        <div class="stat-card__num"><?= (int)$stats['sections'] ?></div>
        <div class="muted">разделов</div>
    </div>
    <div class="card stat-card">
        <div class="stat-card__num"><?= (int)$stats['topics'] ?></div>
        <div class="muted">тем</div>
    </div>
    <div class="card stat-card">
        <div class="stat-card__num"><?= (int)$stats['posts'] ?></div>
        <div class="muted">сообщений</div>
    </div>
</div>

<div class="admin-cols">
    <section class="card admin-block">
        <h2>CPU сегодня</h2>
        <?php
        $percent = (float)($cpu['percent'] ?? 0);
        $meterClass = $percent >= 90 ? 'is-danger' : ($percent >= 70 ? 'is-warn' : '');
        ?>
        <div class="cpu-meter">
            <div class="cpu-meter__fill <?= $meterClass ?>" style="width: <?= max(0, min(100, $percent)) ?>%"></div>
        </div>
        <p class="muted">
            <?= number_format((float)($cpu['cpu_minutes'] ?? 0), 1) ?> /
            <?= (int)($cpu['limit_minutes'] ?? 0) ?> мин
            · запросов: <?= (int)($cpu['requests'] ?? 0) ?>
        </p>
        <table class="admin-table">
            <tr><td>avg CPU</td><td><?= number_format((float)($cpu['avg_ms'] ?? 0), 1) ?> мс</td></tr>
            <tr><td>max CPU</td><td><?= number_format((float)($cpu['max_ms'] ?? 0), 1) ?> мс</td></tr>
            <tr><td>ожидание (wall−cpu)</td><td><?= number_format((float)($cpu['wait_ms'] ?? 0), 1) ?> мс</td></tr>
            <tr><td>кэш-драйвер</td><td><code><?= e((string)($cpu['driver'] ?? '')) ?></code></td></tr>
        </table>
        <?php if (($cpu['driver'] ?? '') !== 'apcu'): ?>
            <p class="muted">Рекомендуется APCu: меньше файловых операций и быстрее общий кэш.</p>
        <?php endif; ?>
    </section>

    <section class="card admin-block">
        <h2>Кэш и HTTP</h2>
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
        <p class="muted">Счётчики агрегируются из CPU-лога за сегодня; попадание micro-cache не запускает диспетчеризацию.</p>
    </section>
</div>

<div class="admin-cols">
    <section class="card admin-block">
        <h2>Очередь фоновых задач</h2>
        <table class="admin-table">
            <tr><td>всего активных</td><td><?= (int)($queue['total'] ?? 0) ?></td></tr>
            <tr><td>pending</td><td><?= (int)($queue['pending'] ?? 0) ?></td></tr>
            <tr><td>retryable</td><td><?= (int)($queue['retryable'] ?? 0) ?></td></tr>
            <tr><td>failed (всего)</td><td><?= (int)($queue['failed'] ?? 0) ?></td></tr>
            <tr><td>dead (исчерпан retry)</td><td><?= (int)($queue['dead'] ?? 0) ?></td></tr>
        </table>
        <?php if (!empty($queue['by_type'])): ?>
            <table class="admin-table">
                <tr><th>тип</th><th>pending</th><th>retryable</th><th>dead</th></tr>
                <?php foreach ($queue['by_type'] as $type => $row): ?>
                    <tr>
                        <td><code><?= e((string)$type) ?></code></td>
                        <td><?= (int)($row['pending'] ?? 0) ?></td>
                        <td><?= (int)($row['retryable'] ?? 0) ?></td>
                        <td><?= (int)($row['dead'] ?? 0) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        <?php else: ?>
            <p class="muted">Очередь пуста.</p>
        <?php endif; ?>
        <p class="muted">Задачи выполняет псевдо-cron на веб-запросах (блок ниже). Настоящий cron при желании: <code>php bin/worker.php</code> каждую минуту, <code>php bin/cron.php</code> каждые 15 минут — замки исключают двойную работу.</p>
    </section>

    <section class="card admin-block">
        <h2>Последние пользователи</h2>
        <?php if (!$recentUsers): ?>
            <p class="muted">Пока нет пользователей.</p>
        <?php else: ?>
            <table class="admin-table">
                <?php foreach ($recentUsers as $u): ?>
                    <tr>
                        <td><a href="<?= url('/user/' . (int)$u['id']) ?>"><?= e($u['username']) ?></a></td>
                        <td class="muted"><?= format_date((int)$u['created_at']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </section>
</div>

<section class="card admin-block">
    <h2>Псевдо-cron</h2>
    <p class="muted">
        Фоновые задачи выполняются автоматически на веб-запросах — настройка cron на хостинге не нужна.
        Режим: <strong><?= $cronDeferred ? 'после отдачи ответа (fastcgi_finish_request)' : 'внутри запроса, ограниченными батчами' ?></strong>.
        Ручной запуск фиксируется в логе модерации.
    </p>
    <table class="admin-table">
        <tr>
            <th>группа</th><th>интервал</th><th>последний проход</th><th>следующий не раньше</th>
            <th>проходов</th><th>выполнено</th><th>ошибок</th><th>длительность</th><th></th>
        </tr>
        <?php foreach ($cron as $job): ?>
            <?php
            $interval = (int)$job['interval'];
            $intervalLabel = $interval >= 60 ? intdiv($interval, 60) . ' мин' : $interval . ' сек';
            $errors = (int)$job['failed'] + (int)$job['scheduled_failed'];
            ?>
            <tr>
                <td>
                    <?= e($job['label']) ?>
                    <?php if ($job['busy']): ?><span class="badge badge--unread">выполняется</span><?php endif; ?>
                    <?php if ($job['last_error'] !== ''): ?>
                        <div class="muted">ошибка: <?= e($job['last_error']) ?></div>
                    <?php endif; ?>
                </td>
                <td class="muted"><?= e($intervalLabel) ?></td>
                <td class="muted"><?= $job['last_run'] > 0 ? format_date((int)$job['last_run']) : 'ещё не было' ?></td>
                <td class="muted"><?= $job['next_due'] > 0 ? format_date((int)$job['next_due']) : '—' ?></td>
                <td><?= (int)$job['runs'] ?></td>
                <td>
                    <?php if ($job['key'] === 'queue'): ?>
                        задач: <?= (int)$job['processed'] ?> · тем: <?= (int)$job['published'] ?>
                    <?php else: ?>
                        каталогов убрано: <?= (int)$job['purged'] ?>
                    <?php endif; ?>
                </td>
                <td<?= $errors > 0 ? ' class="is-danger"' : '' ?>><?= $errors ?></td>
                <td class="muted"><?= (int)$job['last_duration_ms'] ?> мс</td>
                <td>
                    <form method="post" action="<?= url('/admin/cron/' . e($job['key']) . '/run') ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <button class="btn btn--sm btn--ghost" type="submit"<?= $job['busy'] ? ' disabled' : '' ?>>Запустить сейчас</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <p class="muted">
        Резервная копия хранилища: <?= $backupLast > 0 ? format_date((int)$backupLast) : 'ещё не создавалась' ?>
        (ежедневно при проходе обслуживания, хранится 7 копий в <code>backups/</code>).
    </p>
</section>

<section class="card admin-block">
    <h2>Последние темы</h2>
    <?php if (!$recentTopics): ?>
        <p class="muted">Пока нет тем.</p>
    <?php else: ?>
        <table class="admin-table">
            <tr><th>тема</th><th>сообщений</th><th>последнее</th></tr>
            <?php foreach ($recentTopics as $t): ?>
                <tr>
                    <td><a href="<?= url('/topic/' . (int)$t['id']) ?>"><?= e($t['title']) ?></a></td>
                    <td><?= (int)$t['posts_count'] ?></td>
                    <td class="muted"><?= format_date((int)$t['last_post_at']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</section>