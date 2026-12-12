<?php
/**
 * «Диспетчер задач» (категория «Обслуживание»): очередь фоновых задач
 * и псевдо-cron с ручным запуском групп. Переехало с главной панели —
 * там остались только CPU, кэш и категории настроек.
 *
 * @var array $queue        сводка Queue::stats()
 * @var array $cron         сводка Cron::status()
 * @var bool  $cronDeferred режим «после отдачи ответа» (FPM)
 * @var int   $backupLast   время последнего снапшота хранилища
 */
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Диспетчер задач</h1>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <h2 class="font-medium text-sm/5 text-black/75 px-4 pt-4">Очередь фоновых задач</h2>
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
        <p class="text-xs/5 text-black/50 p-4">Очередь пуста.</p>
    <?php endif; ?>
    <p class="text-xs/5 text-black/50 p-4">Задачи выполняет псевдо-cron на веб-запросах (блок ниже). Настоящий cron при желании: <code>php bin/worker.php</code> каждую минуту, <code>php bin/cron.php</code> каждые 15 минут — замки исключают двойную работу.</p>
</section>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden mt-4">
    <h2 class="font-medium text-sm/5 text-black/75 px-4 pt-4">Псевдо-cron</h2>
    <p class="text-xs/5 text-black/50 px-4 pt-2">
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
                        <div class="text-xs/5 text-red-400">ошибка: <?= e($job['last_error']) ?></div>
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
                <td<?= $errors > 0 ? ' class="text-red-500 font-medium"' : '' ?>><?= $errors ?></td>
                <td class="muted"><?= (int)$job['last_duration_ms'] ?> мс</td>
                <td>
                    <form method="post" action="<?= url('/admin/cron/' . e($job['key']) . '/run') ?>" class="flex gap-2 items-center">
                        <?= csrf_field() ?>
                        <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500 disabled:opacity-60" type="submit"<?= $job['busy'] ? ' disabled' : '' ?>>Запустить сейчас</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <p class="text-xs/5 text-black/50 p-4">
        Резервная копия хранилища: <?= $backupLast > 0 ? format_date((int)$backupLast) : 'ещё не создавалась' ?>
        (ежедневно при проходе обслуживания, хранится 7 копий в <code>backups/</code>).
    </p>
</section>