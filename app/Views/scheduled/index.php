<?php
/**
 * Отложенные публикации текущего пользователя: черновики, история
 * публикаций и отмен. Действия — по правам scheduled.edit / scheduled.delete.
 *
 * @var array $items
 * @var array $pagination
 */
$statusBadge = ['pending' => 'badge--unread', 'published' => 'badge--ok', 'failed' => 'badge--role'];
?>
<div class="page-head">
    <div>
        <h1 class="page-title">Отложенные публикации</h1>
        <p class="muted">Ваши темы, запланированные на дату и время. В назначенный срок тема появится в разделе автоматически.</p>
    </div>
</div>

<?php if ($items === []): ?>
    <div class="card empty">Отложенных публикаций нет. Нажмите «Отложенная публикация» в форме создания темы, чтобы запланировать выход.</div>
<?php else: ?>
    <div class="card">
        <table class="admin-table">
            <thead>
            <tr><th>#</th><th>Заголовок</th><th>Раздел</th><th>Время публикации</th><th>Статус</th><th>Действия</th></tr>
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
                                    <a class="btn btn--sm btn--ghost" href="<?= url('/scheduled/' . (int)$item['id'] . '/edit') ?>">Изменить</a>
                                    <form method="post" action="<?= url('/scheduled/' . (int)$item['id'] . '/publish') ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="return_to" value="/scheduled">
                                        <button class="btn btn--sm btn--primary" type="submit">Опубликовать сейчас</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($actions['delete']): ?>
                                    <form method="post" action="<?= url('/scheduled/' . (int)$item['id'] . '/delete') ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="return_to" value="/scheduled">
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

<p class="muted">Все действия с отложенными публикациями фиксируются в логе модерации.</p>