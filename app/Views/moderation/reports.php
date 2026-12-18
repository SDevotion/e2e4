<?php
$statusBadge = ['open' => 'badge--unread', 'accepted' => 'badge--ok', 'rejected' => 'badge--role'];
$tabs = ['open' => 'Открытые', 'accepted' => 'Принятые', 'rejected' => 'Отклонённые', 'all' => 'Все'];
?>

<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Жалобы</h1>
    <div class="flex gap-2 items-center">
        <?php if (can('scheduled.edit') || can('scheduled.publish') || can('scheduled.delete')): ?>
            <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/moderation/scheduled') ?>">Отложенные публикации</a>
        <?php endif; ?>
        <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/moderation/log') ?>">Лог модерации</a>
        <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/moderation/trash') ?>">Корзина</a>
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
    <div class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
        <table class="w-full table-auto border-collapse text-xs/5">
            <thead class="bg-zinc-50 border-b border-zinc-200">
                <tr>
                    <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">#</th>
                    <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Объект жалобы</th>
                    <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Причина</th>
                    <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Автор</th>
                    <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Дата</th>
                    <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Статус</th>
                    <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Решение</th>
                </tr>
            </thead>
            <tbody class="bg-white">
            <?php foreach ($reports as $r): ?>
                <tr class="not-last:border-b not-last:border-zinc-200">
                    <td class="p-4 text-left text-black/75"><?= (int)$r['id'] ?></td>
                    <td class="p-4 text-left text-black/75">
                        <span class="badge badge--role"><?= e(\App\Models\Report::TYPES[$r['type']] ?? $r['type']) ?></span>
                        <?php if (!empty($r['target_url'])): ?>
                            <a href="<?= url($r['target_url']) ?>"><?= e($r['target_title']) ?></a>
                        <?php else: ?>
                            <span class="muted"><?= e($r['target_title']) ?> (удалён)</span>
                        <?php endif; ?>
                    </td>
                    <td class="p-4 text-left text-black/75"><?= nl2br(e($r['reason'])) ?></td>
                    <td class="p-4 text-left text-black/75"><?= e($r['author_name']) ?></td>
                    <td class="p-4 text-left text-black/75" class="muted"><?= format_date((int)$r['created_at']) ?></td>
                    <td class="p-4 text-left text-black/75"><span class="badge <?= e($statusBadge[$r['status']] ?? 'badge--role') ?>"><?= e(\App\Models\Report::STATUSES[$r['status']] ?? $r['status']) ?></span></td>
                    <td class="p-4 text-left text-black/75">
                        <?php if (($r['status'] ?? 'open') === 'open'): ?>
                            <?php if ($canResolve): ?>
                                <div class="flex gap-2 items-center">
                                    <form method="post" action="<?= url('/moderation/report/' . $r['id'] . '/accept') ?>" class="flex gap-2 items-center">
                                        <?= csrf_field() ?>
                                        <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Принять</button>
                                    </form>
                                    <form method="post" action="<?= url('/moderation/report/' . $r['id'] . '/reject') ?>" class="flex gap-2 items-center">
                                        <?= csrf_field() ?>
                                        <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">Отклонить</button>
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

<p class="p-4 text-xs/5 text-black/50">Принятие жалобы фиксирует нарушение, но не удаляет контент автоматически — используйте инструменты модерации (удаление темы/сообщения, блокировка пользователя).</p>