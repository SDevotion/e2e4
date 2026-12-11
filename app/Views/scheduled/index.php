<?php
/**
 * Отложенные публикации текущего пользователя: только ожидающие выхода.
 * Показываем и темы, и отложенные ответы (kind). Действия — по правам
 * scheduled.edit / scheduled.publish / scheduled.delete.
 *
 * @var array $items
 * @var array $pagination
 */
?>

<?php if ($items === []): ?>
    <div class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-visible">
        <span class="p-4 text-center text-xs/5 text-black/75">Ожидающих публикаций нет. Нажмите «Отложенная публикация» в форме создания темы или ответа, чтобы запланировать выход.</span>
    </div>
<?php else: ?>
    <div class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
        <table class="w-full table-auto border-collapse text-xs/5">
            <thead class="bg-zinc-50 border-b border-zinc-200">
            <tr>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">#</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Публикация</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Раздел</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Время публикации</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Действия</th>
            </tr>
            </thead>
            <tbody class="bg-white">
            <?php foreach ($items as $item): ?>
                <?php
                $isPost  = \App\Models\ScheduledTopic::isPost($item);
                $section = \App\Models\Section::find((int)$item['section_id']);
                $actions = \App\Models\ScheduledTopic::actions($item);
                ?>
                <tr class="not-last:border-b not-last:border-zinc-200">
                    <td class="p-4 text-left text-black/75"><?= (int)$item['id'] ?></td>
                    <td class="p-4 text-left text-black/75">
                        <span class="badge badge--role"><?= $isPost ? 'Сообщение' : 'Тема' ?></span>
                        <?php if ($isPost): ?>
                            <?= e(\App\Models\ScheduledTopic::displayTitle($item)) ?>
                        <?php else: ?>
                            <?= e($item['title']) ?>
                            <?php if (!empty($item['poll'])): ?>
                                <span class="text-black/50">· опрос</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td class="p-4 text-left text-black/75">
                        <?php if ($section): ?>
                            <?= e($section['title']) ?>
                        <?php else: ?>
                            <span class="muted">удалён</span>
                        <?php endif; ?>
                    </td>
                    <td class="p-4 text-left font-medium text-red-400"><?= format_date((int)$item['publish_at']) ?></td>
                    <td class="p-4 text-left">
                        <?php if ($actions['edit'] || $actions['publish'] || $actions['delete']): ?>
                            <div class="flex gap-2 items-center flex-wrap">
                                <?php if ($actions['edit']): ?>
                                    <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/scheduled/' . (int)$item['id'] . '/edit') ?>">Изменить</a>
                                <?php endif; ?>
                                <?php if ($actions['publish']): ?>
                                    <form method="post" action="<?= url('/scheduled/' . (int)$item['id'] . '/publish') ?>" class="flex gap-2 items-center">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="return_to" value="/scheduled">
                                        <button class="flex rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Опубликовать сейчас</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($actions['delete']): ?>
                                    <form method="post" action="<?= url('/scheduled/' . (int)$item['id'] . '/delete') ?>" class="flex gap-2 items-center">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="return_to" value="/scheduled">
                                        <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">Удалить</button>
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