<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Разделы</h1>
    <a class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer ml-auto hover:bg-yellow-500 hover:no-underline" href="<?= url('/admin/sections/new') ?>"><i class="fa-solid fa-plus"></i>Добавить</a>
</div>

<div class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <?php if (!$sections): ?>
        <div class="empty">Разделов пока нет.</div>
    <?php else: ?>
    <table class="w-full table-auto border-collapse text-xs/5">
        <thead class="bg-zinc-50 border-b border-zinc-200">
            <tr>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">ID</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Название</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Категория</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Позиция</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Тем</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Действия</th>
            </tr>
        </thead>
        <tbody class="bg-white">
        <?php foreach ($sections as $section): ?>
        <tr class="not-last:border-b not-last:border-zinc-200">
            <td class="p-4 text-left text-black/75"><?= (int)$section['id'] ?></td>
            <td class="p-4 text-left text-black/75">
                <span class="font-medium"><?= e($section['title']) ?></span>
                <div class="text-xs/5 text-black/50"><?= e($section['description'] ?? '') ?></div>
            </td>
            <td class="p-4 text-left text-black/75"><?= e($categories[(int)$section['category_id']]['title'] ?? '—') ?></td>
            <td class="p-4 text-left text-black/75"><?= (int)($section['position'] ?? 0) ?></td>
            <td class="p-4 text-left text-black/75"><?= (int)($stats[(int)$section['id']]['topics'] ?? 0) ?></td>
            <td class="p-4 text-left text-black/75">
                <div class="flex gap-2 items-center">
                    <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/admin/sections/' . $section['id'] . '/edit') ?>">Изменить</a>
                    <form method="post" action="<?= url('/admin/sections/' . $section['id'] . '/delete') ?>" class="flex gap-2 items-center"
                          onsubmit="return confirm('Удалить раздел?')">
                        <?= csrf_field() ?>
                        <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">Удалить</button>
                    </form>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>

<?= paginate_links($pagination) ?>