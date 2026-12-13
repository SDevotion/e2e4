<?php
$statusBadge = ['open' => 'badge--unread', 'accepted' => 'badge--ok', 'rejected' => 'badge--role'];
$tabs = ['open' => 'Открытые', 'accepted' => 'Принятые', 'rejected' => 'Отклонённые', 'all' => 'Все'];
?>

<div class="page-head">
    <h1 class="page-title">Жалобы</h1>
    <div class="row-actions">
        <?php if (can('scheduled.edit') || can('scheduled.publish') || can('scheduled.delete')): ?>
            <a class="btn btn--ghost" href="<?= url('/moderation/scheduled') ?>">⏰ Отложенные публикации</a>
        <?php endif; ?>
        <a class="btn btn--ghost" href="<?= url('/moderation/log') ?>">📜 Лог модерации</a>
        <a class="btn btn--ghost" href="<?= url('/moderation/trash') ?>">🗑 Корзина</a>
    </div>
</div>

<div class="mod-actions" style="margin-bottom:16px">
    <?php foreach ($tabs as $key => $label): ?>
        <a class="btn btn--sm <?= $status === $key ? 'btn--primary' : 'btn--ghost' ?>"
           href="<?= url('/moderation?status=' . $key) ?>">
            <?= e($label) ?> (<?= (int)($counts[$key] ?? 0) ?>)
        </a>
    <?php endforeach; ?>
</div>

<?php if ($reports === []): ?>
    <div class="card empty">Жалоб в этой категории нет.</div>
<?php else: ?>
    <div class="card">
        <table class="admin-table">
            <thead>
            <tr><th>#</th><th>Объект жалобы</th><th>Причина</th><th>Автор</th><th>Дата</th><th>Статус</th><th>Решение</th></tr>
            </thead>
            <tbody>
            <?php foreach ($reports as $r): ?>
                <tr>
                    <td><?= (int)$r['id'] ?></td>
                    <td>
                        <span class="badge badge--role"><?= e(\App\Models\Report::TYPES[$r['type']] ?? $r['type']) ?></span>
                        <?php if (!empty($r['target_url'])): ?>
                            <a href="<?= url($r['target_url']) ?>"><?= e($r['target_title']) ?></a>
                        <?php else: ?>
                            <span class="muted"><?= e($r['target_title']) ?> (удалён)</span>
                        <?php endif; ?>
                    </td>
                    <td><?= nl2br(e($r['reason'])) ?></td>
                    <td><?= e($r['author_name']) ?></td>
                    <td class="muted"><?= format_date((int)$r['created_at']) ?></td>
                    <td><span class="badge <?= e($statusBadge[$r['status']] ?? 'badge--role') ?>"><?= e(\App\Models\Report::STATUSES[$r['status']] ?? $r['status']) ?></span></td>
                    <td>
                        <?php if (($r['status'] ?? 'open') === 'open'): ?>
                            <?php if ($canResolve): ?>
                                <div class="row-actions">
                                    <form method="post" action="<?= url('/moderation/report/' . $r['id'] . '/accept') ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <button class="btn btn--sm btn--primary" type="submit">Принять</button>
                                    </form>
                                    <form method="post" action="<?= url('/moderation/report/' . $r['id'] . '/reject') ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <button class="btn btn--sm btn--ghost" type="submit">Отклонить</button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <span class="muted">на рассмотрении</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="muted"><?= e($r['resolved_name'] ?? '') ?> · <?= format_date((int)($r['resolved_at'] ?? 0)) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= paginate_links($pagination) ?>
<?php endif; ?>

<p class="muted">Принятие жалобы фиксирует нарушение, но не удаляет контент автоматически — используйте инструменты модерации (удаление темы/сообщения, блокировка пользователя).</p>