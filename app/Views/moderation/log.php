<nav class="breadcrumbs"><a href="<?= url('/') ?>">Форум</a> <span>›</span> <a href="<?= url('/moderation') ?>">Модерация</a> <span>›</span> Лог</nav>

<div class="page-head">
    <h1 class="page-title">Лог модерации</h1>
    <a class="btn btn--ghost" href="<?= url('/moderation') ?>"><i class="fa-solid fa-flag"></i> Жалобы</a>
</div>

<?php if ($entries === []): ?>
    <div class="card empty">Записей пока нет.</div>
<?php else: ?>
    <div class="card">
        <table class="admin-table">
            <thead>
            <tr><th>Дата</th><th>Модератор</th><th>Действие</th><th>Подробности</th></tr>
            </thead>
            <tbody>
            <?php foreach ($entries as $entry): ?>
                <tr>
                    <td class="muted"><?= format_date((int)$entry['created_at']) ?></td>
                    <td><?= e($entry['actor_name']) ?></td>
                    <td><span class="badge badge--role"><?= e(\App\Models\ModerationLog::label((string)$entry['action'])) ?></span></td>
                    <td><?= e($entry['details']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= paginate_links($pagination) ?>
<?php endif; ?>

<p class="muted">Лог хранит снапшоты имён и названий, поэтому записи остаются читаемыми после удаления тем, сообщений и пользователей.</p>
