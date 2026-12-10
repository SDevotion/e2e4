<?php
/**
 * Отложенные публикации в панели модерации: записи, которыми зритель может
 * управлять (уровень «все» — все пользователи, «свои» — только свои).
 *
 * @var array $items
 * @var array $pagination
 */
$statusBadge = ['pending' => 'badge--unread', 'published' => 'badge--ok', 'failed' => 'badge--role'];
$back = '/moderation/scheduled';
?>
<div class="page-head">
    <h1 class="page-title">Отложенные публикации</h1>
    <div class="row-actions">
        <a class="btn btn--ghost" href="<?= url('/moderation') ?>"><i class="fa-solid fa-flag"></i> Жалобы</a>
        <a class="btn btn--ghost" href="<?= url('/moderation/log') ?>">📜 Лог модерации</a>
    </div>
</div>

<?php if ($items === []): ?>
    <div class="card empty">Отложенных публикаций нет.</div>
<?php else: ?>
    <div class="card">
        <table class="admin-table">
            <thead>
            <tr><th>#</th><th>Заголовок</th><th>Раздел</th><th>Автор</th><th>Время публикации</th><th>Статус</th><th>Действия</th></tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <?php
                $section = \App\Models\Section::find((int)$item['section_id']);
                $actions = \App\Models\ScheduledTopic::actions($item);
                $status  = (string)$item['status'];
                ?>
                <tr>
                    <td><?= (int)$item['id'] ?></td>
                    <td>
                        <?php if ($status === 'published' && (int)$item['topic_id'] > 0): ?>
                            <a href="<?= url('/topic/' . (int)$item['topic_id']) ?>"><?= e($item['title']) ?></a>
                        <?php else: ?>
                            <?= e($item['title']) ?>
                        <?php endif; ?>
                        <?php if (!empty($item['poll'])): ?><span class="badge badge--role">опрос</span><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($section): ?>
                            <?= e($section['title']) ?>
                        <?php else: ?>
                            <span class="muted">удалён</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($item['author_name']) ?></td>
                    <td class="muted"><?= format_date((int)$item['publish_at']) ?></td>
                    <td>
                        <span class="badge <?= e($statusBadge[$status] ?? 'badge--role') ?>"><?= e(\App\Models\ScheduledTopic::statusLabel($status)) ?></span>
                        <?php if ($status === 'failed' && ($item['error'] ?? '') !== ''): ?>
                            <div class="muted"><?= e($item['error']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($actions['edit'] || $actions['delete']): ?>
                            <div class="row-actions">
                                <?php if ($actions['edit']): ?>
                                    <a class="btn btn--sm btn--ghost" href="<?= url('/scheduled/' . (int)$item['id'] . '/edit?return_to=' . urlencode($back)) ?>">Изменить</a>
                                    <form method="post" action="<?= url('/scheduled/' . (int)$item['id'] . '/publish') ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="return_to" value="<?= e($back) ?>">
                                        <button class="btn btn--sm btn--primary" type="submit">Опубликовать сейчас</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($actions['delete']): ?>
                                    <form method="post" action="<?= url('/scheduled/' . (int)$item['id'] . '/delete') ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="return_to" value="<?= e($back) ?>">
                                        <button class="btn btn--sm btn--ghost" type="submit">Удалить</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <span class="muted">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= paginate_links($pagination) ?>
<?php endif; ?>

<p class="muted">Показаны публикации, которыми вы можете управлять (право «Редактирование/Удаление отложенных публикаций»: уровень «все» — все пользователи, «свои» — только свои). Все действия фиксируются в логе модерации.</p>