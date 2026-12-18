<?php
/** @var array $items @var array $pagination @var bool $canRestore */
?>
<div class="page-head">
    <h1 class="page-title">Корзина сообщений</h1>
    <div class="row-actions">
        <a class="btn btn--ghost" href="<?= url('/moderation') ?>"><i class="fa-solid fa-flag"></i> Жалобы</a>
        <a class="btn btn--ghost" href="<?= url('/moderation/log') ?>">📜 Лог модерации</a>
    </div>
</div>

<?php if ($items === []): ?>
    <div class="card empty">Корзина пуста. Удалённые сообщения хранятся здесь 7 дней, затем удаляются окончательно.</div>
<?php else: ?>
    <div class="card">
        <table class="admin-table">
            <thead>
            <tr><th>Тема</th><th>Сообщение</th><th>Автор</th><th>Удалено</th><th>Кем</th><th>Фрагмент</th><?php if ($canRestore): ?><th>Действие</th><?php endif; ?></tr>
            </thead>
            <tbody>
            <?php foreach ($items as $m): ?>
                <tr>
                    <td><?= e($m['topic_title'] ?? ('#' . ($m['topic_id'] ?? 0))) ?></td>
                    <td class="muted">#<?= (int)($m['post_id'] ?? 0) ?> · тема #<?= (int)($m['topic_id'] ?? 0) ?></td>
                    <td><?= e($m['author_name'] ?? '—') ?></td>
                    <td class="muted"><?= format_date((int)($m['deleted_at'] ?? 0)) ?></td>
                    <td><?= e($m['actor_name'] ?? '—') ?></td>
                    <td class="muted"><?= e($m['excerpt'] ?? '') ?></td>
                    <?php if ($canRestore): ?>
                        <td>
                            <form method="post" action="<?= url('/moderation/trash/restore') ?>" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="topic_id" value="<?= (int)($m['topic_id'] ?? 0) ?>">
                                <input type="hidden" name="post_id" value="<?= (int)($m['post_id'] ?? 0) ?>">
                                <button class="btn btn--sm btn--primary" type="submit">Восстановить</button>
                            </form>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= paginate_links($pagination) ?>
<?php endif; ?>

<p class="muted">Сообщения удаляются мягко: тело и метаданные хранятся в корзине 7 дней и попадают в суточный бэкап. Восстановление возвращает сообщение на своё место в теме. Окончательная очистка — планировщиком (обслуживание хранилища).</p>