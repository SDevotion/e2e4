<div class="page-head">
    <h1 class="page-title">Лог модерации</h1>
    <div class="row-actions">
        <?php if (can('scheduled.edit') || can('scheduled.publish') || can('scheduled.delete')): ?>
            <a class="btn btn--ghost" href="<?= url('/moderation/scheduled') ?>">⏰ Отложенные публикации</a>
        <?php endif; ?>
        <a class="btn btn--ghost" href="<?= url('/moderation') ?>"><i class="fa-solid fa-flag"></i> Жалобы</a>
    </div>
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
