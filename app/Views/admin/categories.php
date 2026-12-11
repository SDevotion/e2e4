<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Категории</h1>
    <a class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer ml-auto hover:bg-yellow-500 hover:no-underline" href="<?= url('/admin/categories/new') ?>"><i class="fa-solid fa-plus"></i>Добавить</a>
</div>

<div class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <?php if (!$categories): ?>
        <div class="empty">Категорий пока нет.</div>
    <?php else: ?>
    <table class="w-full table-auto border-collapse text-xs/5">
        <thead class="bg-zinc-50 border-b border-zinc-200">
            <tr>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">ID</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Название</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Описание</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Позиция</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Разделов</th>
                <th class="border-b border-zinc-200 p-4 text-left font-medium text-black/50">Действия</th>
            </tr>
        </thead>
        <tbody class="bg-white">
        <?php foreach ($categories as $category): ?>
        <tr class="not-last:border-b not-last:border-zinc-200">
            <td class="p-4 text-left text-black/75"><?= (int)$category['id'] ?></td>
            <td class="p-4 text-left text-black/75">
                <span class="font-medium"><?= e($category['title']) ?></span>
            </td>
            <td class="p-4 text-left text-black/75" class="muted"><?= e($category['description'] ?? '') ?></td>
            <td class="p-4 text-left text-black/75"><?= (int)($category['position'] ?? 0) ?></td>
            <td class="p-4 text-left text-black/75"><?= (int)($counts[(int)$category['id']] ?? 0) ?></td>
            <td class="p-4 text-left text-black/75">
                <div class="flex gap-2 items-center">
                    <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/admin/categories/' . $category['id'] . '/edit') ?>">Изменить</a>
                    <form method="post" action="<?= url('/admin/categories/' . $category['id'] . '/delete') ?>" class="flex gap-2 items-center"
                          onsubmit="return confirm('Удалить категорию?')">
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