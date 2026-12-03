<h1 class="page-title">Сводка</h1>

<div class="stats-grid">
    <div class="card stat-card"><div class="stat-card__num"><?= (int)$stats['users'] ?></div><div class="muted">Пользователей</div></div>
    <div class="card stat-card"><div class="stat-card__num"><?= (int)$stats['categories'] ?></div><div class="muted">Категорий</div></div>
    <div class="card stat-card"><div class="stat-card__num"><?= (int)$stats['sections'] ?></div><div class="muted">Разделов</div></div>
    <div class="card stat-card"><div class="stat-card__num"><?= (int)$stats['topics'] ?></div><div class="muted">Тем</div></div>
    <div class="card stat-card"><div class="stat-card__num"><?= (int)$stats['posts'] ?></div><div class="muted">Сообщений</div></div>
</div>

<section class="card admin-block">
    <h2>Расход CPU сегодня</h2>
    <div class="cpu-meter">
        <div class="cpu-meter__fill <?= $cpu['percent'] > 80 ? 'is-danger' : ($cpu['percent'] > 50 ? 'is-warn' : '') ?>"
             style="width: <?= (int)round($cpu['percent']) ?>%"></div>
    </div>
    <p class="muted">
        <b><?= number_format($cpu['cpu_minutes'], 2) ?></b> мин из <?= (int)$cpu['limit_minutes'] ?> мин
        (<?= number_format($cpu['percent'], 1) ?>%) ·
        запросов: <b><?= (int)$cpu['requests'] ?></b> ·
        кэш: <b><?= e(['apcu' => 'APCu', 'php' => 'OPcache (PHP-массивы)', 'file' => 'файловый (serialize)'][$cpu['driver']] ?? $cpu['driver']) ?></b>
    </p>
    <table class="admin-table">
        <tr><td class="muted">Средняя CPU на запрос</td><td><b><?= number_format($cpu['avg_ms'], 1) ?></b> мс</td></tr>
        <tr><td class="muted">Максимальная CPU на запрос</td><td><?= number_format($cpu['max_ms'], 1) ?> мс</td></tr>
        <tr><td class="muted">Среднее ожидание I/O (не тарифицируется)</td><td><?= number_format($cpu['wait_ms'], 1) ?> мс</td></tr>
    </table>
    <p class="muted">Медленные запросы пишутся в <span class="role-name">storage/logs/slow_<?= date('Y-m-d') ?>.log</span></p>
</section>

<div class="admin-cols">
    <section class="card admin-block">
        <h2>Новые пользователи</h2>
        <table class="admin-table">
            <?php foreach ($recentUsers as $u): ?>
            <tr>
                <td><b><?= e($u['username']) ?></b></td>
                <td><span class="badge badge--role"><?= e(role_label($u['role'] ?? 'user')) ?></span></td>
                <td class="muted"><?= format_date((int)$u['created_at']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </section>

    <section class="card admin-block">
        <h2>Свежие темы</h2>
        <table class="admin-table">
            <?php foreach ($recentTopics as $t): ?>
            <tr>
                <td><a href="<?= url('/topic/' . $t['id']) ?>"><?= e($t['title']) ?></a></td>
                <td class="muted"><?= (int)$t['posts_count'] ?> сообщ.</td>
                <td class="muted"><?= format_date((int)$t['last_post_at']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </section>
</div>