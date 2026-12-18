<?php
/**
 * Ожидающие отложенные публикации в панели модерации (темы и ответы).
 * @var array $items
 * @var array $pagination
 */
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
    <div class="card empty">Ожидающих публикаций нет.</div>
<?php else: ?>
    <div class="card">
        <table class="admin-table">
            <thead>
            <tr><th>#</th><th>Публикация</th><th>Раздел</th><th>Автор</th><th>Время публикации</th><th>Действия</th></tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <?php
                $isPost  = \App\Models\ScheduledTopic::isPost($item);
                $section = \App\Models\Section::find((int)$item['section_id']);
                $actions = \App\Models\ScheduledTopic::actions($item);
                ?>
                <tr>
                    <td><?= (int)$item['id'] ?></td>
                    <td>
                        <span class="badge badge--role"><?= $isPost ? 'Сообщение' : 'Тема' ?></span>
                        <?= e(\App\Models\ScheduledTopic::displayTitle($item)) ?>
                        <?php if (!$isPost && !empty($item['poll'])): ?><span class="badge badge--role">опрос</span><?php endif; ?>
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
                        <?php if ($actions['edit'] || $actions['publish'] || $actions['delete']): ?>
                            <div class="row-actions">
                                <?php if ($actions['edit']): ?>
                                    <a class="btn btn--sm btn--ghost" href="<?= url('/scheduled/' . (int)$item['id'] . '/edit?return_to=' . urlencode($back)) ?>">Изменить</a>
                                <?php endif; ?>
                                <?php if ($actions['publish']): ?>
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

<p class="muted">Показаны только ожидающие публикации, которыми вы можете управлять (права «Редактирование отложенных публикаций», «Досрочная публикация», «Удаление отложенных публикаций»: уровень «все» — все пользователи, «свои» — только свои). Все действия фиксируются в логе модерации.</p>